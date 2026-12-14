<?php

namespace SocialPoster\Tests\Feature\RetryWindowTest;

use ArrayObject;
use Closure;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\MessageBag;
use Illuminate\Support\Sleep;
use SocialPoster\Capabilities\Capabilities;
use SocialPoster\Capabilities\CaptionRules;
use SocialPoster\Capabilities\CommentRules;
use SocialPoster\Capabilities\MediaRules;
use SocialPoster\Contracts\IdempotencyStore;
use SocialPoster\Contracts\MediaGateway;
use SocialPoster\Contracts\PlatformOptions;
use SocialPoster\Contracts\SupportsThreadMedia;
use SocialPoster\Enums\FailureReason;
use SocialPoster\Enums\Platform;
use SocialPoster\Events\PostDeduplicated;
use SocialPoster\Events\PostFailed;
use SocialPoster\Events\PostPublished;
use SocialPoster\Events\PostRetrying;
use SocialPoster\Exceptions\PermanentException;
use SocialPoster\Exceptions\TemporaryException;
use SocialPoster\Facades\SocialPoster;
use SocialPoster\Gateways\FilesystemMediaGateway;
use SocialPoster\Gateways\LocalMediaGateway;
use SocialPoster\Gateways\MediaPins;
use SocialPoster\Jobs\PublishThreadReplyJob;
use SocialPoster\Jobs\PublishToConnectionJob;
use SocialPoster\Platforms\AbstractPlatform;
use SocialPoster\Platforms\X\XOptions;
use SocialPoster\SocialManager;
use SocialPoster\SocialPosterServiceProvider;
use SocialPoster\Support\PublicUrl;
use SocialPoster\ValueObjects\CommentResult;
use SocialPoster\ValueObjects\Credentials;
use SocialPoster\ValueObjects\Media;
use SocialPoster\ValueObjects\Pending;
use SocialPoster\ValueObjects\PostResult;
use SocialPoster\ValueObjects\PreparedPost;
use SocialPoster\ValueObjects\PublishOutcome;
use SocialPoster\ValueObjects\SocialPost;
use SocialPoster\ValueObjects\ThreadReply;
use Throwable;

// --- Fakes --------------------------------------------------------------------

/** Each publish()/resume() follows the script; every run records when it ran and the media it was given. */
class WindowDriver extends AbstractPlatform
{
    /** @var list<mixed> A Throwable, a PublishOutcome, a Closure returning either, or null (published). */
    public static array $script = [];

    /** @var list<array{at: int, method: string, state: array<string, mixed>, sources: list<string>, urls: list<string>, bytes: list<string>, thumbnails: list<?string>}> */
    public static array $runs = [];

    /** Read the media through the gateway on every run (url and bytes), as a driver does. */
    public static bool $readMedia = false;

    public static function reset(): void
    {
        static::$script = [];
        static::$runs = [];
        static::$readMedia = false;
    }

    public function platform(): Platform
    {
        return Platform::X;
    }

    public function capabilities(): Capabilities
    {
        return new Capabilities(new CaptionRules(0, 5000), new MediaRules(0, 10));
    }

    public function validate(PreparedPost $post): MessageBag
    {
        return new MessageBag;
    }

    public function publish(PreparedPost $post): PublishOutcome
    {
        return $this->run($post, 'publish', []);
    }

    public function resume(PreparedPost $post, array $state): PublishOutcome
    {
        return $this->run($post, 'resume', $state);
    }

    /** @param  array<string, mixed>  $state */
    protected function run(PreparedPost $post, string $method, array $state): PublishOutcome
    {
        $run = ['at' => Carbon::now()->getTimestamp(), 'method' => $method, 'state' => $state, 'sources' => [], 'urls' => [], 'bytes' => [], 'thumbnails' => []];

        foreach ($post->media() as $media) {
            $run['sources'][] = $media->source;
            $run['thumbnails'][] = $media->thumbnail;

            if (static::$readMedia) {
                $run['urls'][] = $this->mediaUrl($media);
                $run['bytes'][] = (string) file_get_contents($this->mediaPath($media));
            }
        }

        static::$runs[] = $run;

        $step = static::$script !== [] ? array_shift(static::$script) : null;

        if ($step instanceof Closure) {
            $step = $step();
        }

        if ($step instanceof Throwable) {
            throw $step;
        }

        return $step instanceof PublishOutcome ? $step : PublishOutcome::published(PostResult::success(Platform::X, 'post-1'));
    }
}

// --- Helpers ------------------------------------------------------------------

const T0 = 1797235200; // 2026-12-14 08:00:00 UTC

const DAY_SCHEDULE = [60, 300, 900, 1800, 3600, 7200, 14400, 28800];

function useWindowDriver(): void
{
    app(SocialManager::class)->extend('x', fn () => new WindowDriver(null, app(MediaGateway::class)));
}

function events(): ArrayObject
{
    $log = new ArrayObject;

    foreach ([PostRetrying::class, PostFailed::class, PostPublished::class] as $class) {
        Event::listen($class, function ($event) use ($log) {
            $log[] = $event;
        });
    }

    return $log;
}

/** @return list<object> */
function of(ArrayObject $log, string $class): array
{
    return array_values(array_filter($log->getArrayCopy(), fn ($event) => $event instanceof $class));
}

function databaseQueue(): void
{
    Schema::create('jobs', function (Blueprint $table) {
        $table->id();
        $table->string('queue')->index();
        $table->longText('payload');
        $table->unsignedTinyInteger('attempts');
        $table->unsignedInteger('reserved_at')->nullable();
        $table->unsignedInteger('available_at');
        $table->unsignedInteger('created_at');
    });

    config([
        'queue.default' => 'database',
        'queue.connections.database' => [
            'driver' => 'database', 'connection' => null, 'table' => 'jobs',
            'queue' => 'default', 'retry_after' => 90000, 'after_commit' => false,
        ],
    ]);
}

function runQueue(int $max = 200): int
{
    $worker = app('queue.worker');
    $options = new WorkerOptions('default', 0, 512, 0, 0, 0, true);
    $ran = 0;

    while ($ran < $max) {
        $next = DB::table('jobs')->whereNull('reserved_at')->orderBy('available_at')->orderBy('id')->first();

        if ($next === null) {
            break;
        }

        if ($next->available_at > now()->getTimestamp()) {
            Carbon::setTestNow(Carbon::createFromTimestamp($next->available_at));
        }

        $worker->runNextJob('database', 'default', $options);
        $ran++;
    }

    return $ran;
}

/** @return list<int> Seconds from T0 of each run of the driver. */
function offsets(): array
{
    return array_map(fn (array $run) => $run['at'] - T0, WindowDriver::$runs);
}

function busy(): TemporaryException
{
    return new TemporaryException('Busy', Platform::X, FailureReason::ServerError, null, ['request_sent' => false]);
}

/** @return list<TemporaryException> */
function busyTimes(int $times): array
{
    return array_map(fn () => busy(), range(1, $times));
}

function send(?Closure $tune = null): void
{
    $builder = SocialPoster::on('x')->using(['user_id' => 'u-1', 'access_token' => 'x-token'])->caption('Hello')->withMetadata(['row' => 7]);

    ($tune ?? fn ($b) => $b)($builder)->post();
}

beforeEach(function () {
    WindowDriver::reset();
    Sleep::fake();
    Carbon::setTestNow(Carbon::createFromTimestamp(T0));
    databaseQueue();
    useWindowDriver();

    config([
        'social.tries' => 5,
        'social.backoff' => DAY_SCHEDULE,
        'social.retry_for' => 86400,
        // One hop per wait: the chaining of long waits has its own test.
        'social.max_recheck_after' => 86400,
    ]);
});

afterEach(function () {
    Carbon::setTestNow();
    PublicUrl::resolveUsing(null);
});

// --- The window ---------------------------------------------------------------

it('retries a passing failure on the schedule for the whole window, whatever social.tries says', function () {
    $events = events();
    WindowDriver::$script = busyTimes(9);

    send();
    runQueue();

    $retrying = of($events, PostRetrying::class);

    expect(offsets())->toBe([0, 60, 360, 1260, 3060, 6660, 13860, 28260, 57060, 85860])
        ->and($retrying)->toHaveCount(9)
        ->and(array_map(fn (PostRetrying $e) => Carbon::parse($e->nextRetryAt)->getTimestamp() - T0, $retrying))
        ->toBe([60, 360, 1260, 3060, 6660, 13860, 28260, 57060, 85860])
        ->and(array_unique(array_map(fn (PostRetrying $e) => Carbon::parse($e->retryUntil)->getTimestamp(), $retrying)))->toBe([T0 + 86400])
        ->and(array_map(fn (PostRetrying $e) => $e->attempt, $retrying))->toBe(range(1, 9))
        ->and($retrying[0]->metadata)->toBe(['row' => 7])
        ->and(of($events, PostPublished::class))->toHaveCount(1)
        ->and(of($events, PostFailed::class))->toBe([])
        ->and(DB::table('jobs')->count())->toBe(0);
});

it('fails for good with the platform reason once the next try would come after the window', function () {
    $events = events();
    WindowDriver::$script = busyTimes(30);

    send();
    runQueue();

    $failed = of($events, PostFailed::class);

    expect(offsets())->toBe([0, 60, 360, 1260, 3060, 6660, 13860, 28260, 57060, 85860])
        ->and($failed)->toHaveCount(1)
        ->and($failed[0]->exception->reason)->toBe(FailureReason::ServerError)
        ->and($failed[0]->exception->context)->toMatchArray(['retry_window_passed' => true, 'retry_until' => gmdate(DATE_ATOM, T0 + 86400)])
        ->and($failed[0]->possiblyPublished)->toBeFalse()
        ->and($failed[0]->metadata)->toBe(['row' => 7])
        ->and(DB::table('jobs')->count())->toBe(0);
});

it('stops at the moment ->retryUntil() sets, with or without social.retry_for', function (?int $retryFor) {
    config(['social.retry_for' => $retryFor]);
    $events = events();
    WindowDriver::$script = busyTimes(30);

    // A try due exactly at the end still runs.
    send(fn ($builder) => $builder->retryUntil(Carbon::createFromTimestamp(T0 + 3060)));
    runQueue();

    $failed = of($events, PostFailed::class);

    expect(offsets())->toBe([0, 60, 360, 1260, 3060])
        ->and(Carbon::parse(of($events, PostRetrying::class)[0]->retryUntil)->getTimestamp())->toBe(T0 + 3060)
        ->and($failed[0]->exception->context['retry_until'])->toBe(gmdate(DATE_ATOM, T0 + 3060));
})->with(['a day by config' => [86400], 'no config' => [null]]);

it('honours a Retry-After past an hour within the window', function () {
    WindowDriver::$script = [new TemporaryException('Slow down', Platform::X, FailureReason::RateLimited, 7200, ['request_sent' => false])];

    send();
    runQueue();

    expect(offsets())->toBe([0, 7200]);
});

it('counts social.tries for a failure outside the retry category, and never retries a permanent one', function () {
    $events = events();
    WindowDriver::$script = array_map(fn () => new TemporaryException('Odd', Platform::X, FailureReason::Unknown, null, ['request_sent' => false]), range(1, 10));

    send();
    runQueue();

    expect(offsets())->toBe([0, 60, 360, 1260, 3060])
        ->and(of($events, PostFailed::class)[0]->exception->context)->not->toHaveKey('retry_window_passed');

    WindowDriver::reset();
    Carbon::setTestNow(Carbon::createFromTimestamp(T0));
    WindowDriver::$script = [new PermanentException('Bad text', Platform::X, FailureReason::InvalidContent)];

    send(fn ($builder) => $builder->caption('Other'));
    runQueue();

    expect(WindowDriver::$runs)->toHaveCount(1);
});

it('never stretches the retries of a post that may be live over the window', function () {
    $events = events();
    // A create step whose answer is lost: each repeat looks the post up first,
    // so it keeps the short count; it ends as possibly published.
    WindowDriver::$script = [PublishOutcome::commit(['phase' => 'create']), ...array_map(fn () => new ConnectionException('cURL error 28: timed out'), range(1, 10))];

    send();
    runQueue();

    $failed = of($events, PostFailed::class);

    // The day's schedule, capped at RECOVERY_RETRY_DELAY (900 s).
    expect(offsets())->toBe([0, 0, 60, 360, 1260, 2160])
        ->and($failed)->toHaveCount(1)
        ->and($failed[0]->possiblyPublished)->toBeTrue()
        ->and($failed[0]->exception->errorSummary()['category'])->toBe('verify')
        ->and($failed[0]->exception->context)->not->toHaveKey('retry_window_passed');

    // A temporary failure flagged possibly published keeps the count too.
    WindowDriver::reset();
    Carbon::setTestNow(Carbon::createFromTimestamp(T0));
    WindowDriver::$script = array_map(fn () => new TemporaryException('Unclear', Platform::X, FailureReason::ServerError, null, ['possibly_published' => true]), range(1, 10));

    send(fn ($builder) => $builder->caption('Other'));
    runQueue();

    expect(offsets())->toBe([0, 60, 360, 1260, 2160]);
});

it('behaves as before without a window', function () {
    config(['social.retry_for' => null, 'social.backoff' => [30, 120, 300, 900]]);
    $events = events();
    WindowDriver::$script = busyTimes(10);

    send();
    runQueue();

    $retrying = of($events, PostRetrying::class);
    $failed = of($events, PostFailed::class);

    expect(offsets())->toBe([0, 30, 150, 450, 1350])
        ->and(array_map(fn (PostRetrying $e) => $e->retryUntil, $retrying))->toBe([null, null, null, null])
        ->and($failed[0]->exception->context)->not->toHaveKey('retry_window_passed')
        ->and($failed[0]->attempt)->toBe(5);
});

it('chains a wait longer than social.max_recheck_after, as SQS needs', function () {
    config(['social.max_recheck_after' => 900, 'social.backoff' => [3600]]);
    WindowDriver::$script = [busy()];

    send();
    $jobs = runQueue();

    // The driver ran twice, an hour apart; the hops in between did not call it.
    expect(offsets())->toBe([0, 3600])
        ->and($jobs)->toBeGreaterThan(2);
});

// --- Media kept for the window ------------------------------------------------

function useKeptMedia(): void
{
    config([
        'social.gateway' => FilesystemMediaGateway::class,
        'social.media.rehost_disk' => 'sp-rw-rehost',
        'social.media.block_private_networks' => true,
        'social.temp_dir' => sys_get_temp_dir().'/sp-rw-'.bin2hex(random_bytes(4)),
        'filesystems.disks.sp-rw-rehost' => ['driver' => 'local', 'root' => sys_get_temp_dir().'/sp-rw-rehost'],
    ]);

    Storage::fake('sp-rw-rehost', ['url' => 'https://media.example.test/storage']);
    PublicUrl::resolveUsing(fn () => ['93.184.216.34']);
    app()->forgetInstance(MediaGateway::class);
    useWindowDriver();
    WindowDriver::$readMedia = true;
}

/** Serve the signed URL once; afterwards it has expired (403). */
function signedUrlServedOnce(): void
{
    $served = 0;

    Http::fake(['cdn.example.test/*' => function () use (&$served) {
        return ++$served === 1 ? Http::response('IMG-BYTES', 200, ['Content-Type' => 'image/jpeg']) : Http::response('expired', 403);
    }]);
}

function sourceRequests(): int
{
    return Http::recorded(fn (Request $request) => str_contains($request->url(), 'cdn.example.test'))->count();
}

it('fetches a remote media once and uses the copy for every try of the window', function () {
    useKeptMedia();
    signedUrlServedOnce();
    WindowDriver::$script = busyTimes(8);

    send(fn ($builder) => $builder->media(Media::image('https://cdn.example.test/notion/chart.jpg?X-Amz-Signature=abc')));
    runQueue();

    $disk = Storage::disk('sp-rw-rehost');
    $directories = $disk->directories('social-poster/pinned');

    expect(WindowDriver::$runs)->toHaveCount(9)
        ->and(WindowDriver::$runs[8]['at'] - T0)->toBe(57060)
        ->and(sourceRequests())->toBe(1)
        ->and($directories)->toHaveCount(1)
        ->and(array_unique(array_merge(...array_column(WindowDriver::$runs, 'bytes'))))->toBe(['IMG-BYTES'])
        ->and(array_unique(array_merge(...array_column(WindowDriver::$runs, 'urls'))))->toHaveCount(1)
        ->and(WindowDriver::$runs[8]['urls'][0])->toStartWith('https://media.example.test/storage/'.$directories[0].'/p-')
        ->and(WindowDriver::$runs[8]['urls'][0])->toEndWith('.jpg')
        ->and($disk->get($directories[0].'/'.MediaPins::MANIFEST))->toBe((string) (T0 + 86400 + MediaPins::MARGIN));

    // prune-temp keeps them until the window ends plus a day, then deletes them.
    Carbon::setTestNow(Carbon::createFromTimestamp(T0 + 86400 + MediaPins::MARGIN - 1));
    Artisan::call('social-poster:prune-temp');

    expect($disk->directories('social-poster/pinned'))->toHaveCount(1);

    Carbon::setTestNow(Carbon::createFromTimestamp(T0 + 86400 + MediaPins::MARGIN + 1));
    Artisan::call('social-poster:prune-temp');

    expect($disk->directories('social-poster/pinned'))->toBe([]);
});

it('keeps the copy over a restart from scratch', function () {
    useKeptMedia();
    signedUrlServedOnce();
    WindowDriver::$script = [new TemporaryException('Container expired', Platform::X, FailureReason::ProcessingTimeout, null, ['restart' => true])];

    send(fn ($builder) => $builder->media(Media::image('https://cdn.example.test/notion/chart.jpg?sig=1')));
    runQueue();

    $events = of(events(), PostRetrying::class);

    expect(WindowDriver::$runs)->toHaveCount(2)
        ->and(sourceRequests())->toBe(1)
        ->and(WindowDriver::$runs[1]['bytes'])->toBe(['IMG-BYTES']);
});

it('says when a restart ends on PostRetrying, within the window', function () {
    $events = events();
    WindowDriver::$script = [new TemporaryException('Container expired', Platform::X, FailureReason::ProcessingTimeout, null, ['restart' => true])];

    send();
    runQueue();

    expect(Carbon::parse(of($events, PostRetrying::class)[0]->retryUntil)->getTimestamp())->toBe(T0 + 86400);
});

it('copies a remote video thumbnail too, and leaves local media alone', function () {
    useKeptMedia();
    Http::fake(['cdn.example.test/*' => fn () => Http::response('BYTES', 200)]);
    $local = sys_get_temp_dir().'/sp-rw-local-'.bin2hex(random_bytes(4)).'.jpg';
    file_put_contents($local, 'LOCAL');

    send(fn ($builder) => $builder->media(
        Media::video('https://cdn.example.test/clip.mp4?sig=1', 'https://cdn.example.test/cover.jpg?sig=1'),
        Media::image($local),
    ));
    runQueue();
    @unlink($local);

    $run = WindowDriver::$runs[0];

    expect($run['sources'][0])->not->toContain('cdn.example.test')
        ->and($run['thumbnails'][0])->toStartWith('https://media.example.test/storage/social-poster/pinned/')
        ->and($run['thumbnails'][0])->toContain('/p-')
        ->and($run['sources'][1])->toBe($local);
});

it('fetches the source on every try when media are not kept', function (array $config) {
    useKeptMedia();
    config($config);
    Http::fake(['cdn.example.test/*' => fn () => Http::response('IMG-BYTES', 200)]);
    WindowDriver::$script = [busy()];

    send(fn ($builder) => $builder->media(Media::image('https://cdn.example.test/a.jpg')));
    runQueue();

    expect(WindowDriver::$runs)->toHaveCount(2)
        ->and(sourceRequests())->toBe(2)
        ->and(WindowDriver::$runs[1]['sources'])->toBe(['https://cdn.example.test/a.jpg']);
})->with([
    'pinning off' => [['social.media.pin' => false]],
    'no window' => [['social.retry_for' => null, 'social.backoff' => [30]]],
]);

it('does not keep copies without a disk to serve them from', function () {
    config(['social.gateway' => LocalMediaGateway::class, 'social.media.pin_disk' => null]);
    app()->forgetInstance(MediaGateway::class);

    expect(MediaPins::forGateway(new LocalMediaGateway))->toBeNull()
        ->and(MediaPins::forGateway(new FilesystemMediaGateway))->not->toBeNull();

    config(['social.media.pin_disk' => 'sp-rw-other']);

    expect(MediaPins::forGateway(new LocalMediaGateway)?->disk)->toBe('sp-rw-other');
});

// --- Configuration warnings -----------------------------------------------------

it('warns when the window outlives the idempotency record, or media cannot be kept', function () {
    $provider = new SocialPosterServiceProvider(app());

    config(['social.retry_for' => 604800, 'social.idempotency_ttl' => 604800, 'social.gateway' => FilesystemMediaGateway::class]);
    app()->forgetInstance(MediaGateway::class);
    $warnings = implode("\n", $provider->configurationWarnings());

    expect($warnings)->toContain('social.retry_for (604800s) is not shorter than social.idempotency_ttl')
        ->and($warnings)->not->toContain('remote media cannot be kept');

    config(['social.retry_for' => 86400, 'social.gateway' => LocalMediaGateway::class]);
    app()->forgetInstance(MediaGateway::class);
    $warnings = implode("\n", $provider->configurationWarnings());

    expect($warnings)->not->toContain('idempotency_ttl')
        ->and($warnings)->toContain('remote media cannot be kept for the retries');

    config(['social.retry_for' => null]);

    expect(implode("\n", $provider->configurationWarnings()))->not->toContain('retry_for');
});

it('gives a publish with nothing on the platform yet a fresh processing clock after a long wait', function () {
    config(['social.backoff' => [7200], 'social.async.max_wait' => 3600]);
    $events = events();
    // The first try fails; two hours later the platform takes it and processes it for a while.
    WindowDriver::$script = [busy(), PublishOutcome::pending(['phase' => 'processing'], 30), null];

    send();
    runQueue();

    expect(offsets())->toBe([0, 7200, 7230])
        ->and(of($events, PostPublished::class))->toHaveCount(1)
        ->and(of($events, PostFailed::class))->toBe([]);
});

it('keeps the window and the kept media in the stored state, for a dispatch that resumes it', function () {
    $job = new PublishToConnectionJob(Platform::X, new SocialPost(caption: 'x'), Credentials::make([]));
    $job->retryDeadline = T0 + 86400;
    $job->pinnedMedia = ['https://cdn.example.test/a.jpg' => ['disk' => 'public', 'path' => 'social-poster/pinned/x/p-a.jpg']];

    $stored = (fn () => $this->storedState(['phase' => 'poll'], false, false, null))->call($job);
    $fresh = new PublishToConnectionJob(Platform::X, new SocialPost(caption: 'x'), Credentials::make([]));
    $state = (fn () => $this->restoreStoredState($stored))->call($fresh);

    expect($stored)->toMatchArray(['_retry_until' => T0 + 86400, '_pins' => $job->pinnedMedia])
        ->and($state)->toBe(['phase' => 'poll'])
        ->and([$fresh->retryDeadline, $fresh->pinnedMedia])->toBe([T0 + 86400, $job->pinnedMedia]);
});

it('leaves the media of a chain that started elsewhere as they are', function () {
    useKeptMedia();
    Http::fake(['cdn.example.test/*' => fn () => Http::response('IMG-BYTES', 200)]);
    // A postNow() hand-off: a later step of an upload that began with the source.
    $post = new SocialPost([Media::image('https://cdn.example.test/a.jpg')], 'x');
    $job = new PublishToConnectionJob(Platform::X, $post, Credentials::make([]), true, ['phase' => 'upload'], 1);
    $job->retryDeadline = T0 + 86400;

    $job->handle(app(SocialManager::class), app('events'), app(IdempotencyStore::class));

    expect(WindowDriver::$runs[0]['sources'])->toBe(['https://cdn.example.test/a.jpg'])
        ->and(Storage::disk('sp-rw-rehost')->directories('social-poster/pinned'))->toBe([]);
});

// --- Review fixes ---------------------------------------------------------------

/** The bound store, failing its first completed() read (a cache blip before the step's state is read). */
function storeFailingOnce(): void
{
    $real = app(IdempotencyStore::class);

    app()->instance(IdempotencyStore::class, new class($real) implements IdempotencyStore
    {
        private bool $failed = false;

        public function __construct(private IdempotencyStore $real) {}

        public function completed(string $key): ?PostResult
        {
            if (! $this->failed) {
                $this->failed = true;

                throw new \RuntimeException('cache blip');
            }

            return $this->real->completed($key);
        }

        public function markPublished(string $key, PostResult $result): void
        {
            $this->real->markPublished($key, $result);
        }

        public function pendingState(string $key): ?array
        {
            return $this->real->pendingState($key);
        }

        public function markPending(string $key, array $state): void
        {
            $this->real->markPending($key, $state);
        }

        public function forget(string $key): void
        {
            $this->real->forget($key);
        }
    });
}

it('retries a step that failed before its state was read with that state, not from scratch', function () {
    // A continuation (a status poll of a post that exists) of a window chain,
    // whose run hits a store error before it reads the state.
    $job = new PublishToConnectionJob(Platform::X, new SocialPost(caption: 'x'), Credentials::make([]), true, ['phase' => 'poll'], 3);
    $job->retryDeadline = T0 + 86400;
    dispatch($job);
    storeFailingOnce();

    runQueue();

    expect(array_column(WindowDriver::$runs, 'method'))->toBe(['resume'])
        ->and(WindowDriver::$runs[0]['state'])->toMatchArray(['phase' => 'poll']);
});

it('does not charge the wait of a window retry to the processing deadline', function () {
    config(['social.async.max_wait' => 3600]);
    $events = events();
    // The create is refused for two hours, then taken; the platform then processes it.
    WindowDriver::$script = [
        PublishOutcome::commit(['phase' => 'create']),
        new TemporaryException('Slow down', Platform::X, FailureReason::RateLimited, 7200, ['request_sent' => false]),
        PublishOutcome::pending(['phase' => 'processing'], 30, true),
        null,
    ];

    send();
    runQueue();

    expect(offsets())->toBe([0, 0, 7200, 7230])
        ->and(of($events, PostPublished::class))->toHaveCount(1)
        ->and(of($events, PostFailed::class))->toBe([]);
});

it('keeps social.tries for a step whose failures start after the window', function () {
    $events = events();
    // The post is created just before the deadline; a status poll then hits a 503.
    WindowDriver::$script = [PublishOutcome::pending(['phase' => 'poll'], 120, true), busy(), null];

    send(fn ($builder) => $builder->retryUntil(Carbon::createFromTimestamp(T0 + 60)));
    runQueue();

    expect(offsets())->toBe([0, 120, 180])
        ->and(of($events, PostPublished::class))->toHaveCount(1)
        ->and(of($events, PostFailed::class))->toBe([]);
});

it('counts social.tries apart from the window, and looks a lost create up soon', function () {
    config(['social.tries' => 8]);
    $events = events();
    // Five window retries of a 429 on the create; then its answer is lost (the
    // post may exist): the repeat looks it up a minute later, not hours later.
    WindowDriver::$script = [
        PublishOutcome::commit(['phase' => 'create']),
        ...array_map(fn () => new TemporaryException('Slow down', Platform::X, FailureReason::RateLimited, null, ['request_sent' => false]), range(1, 5)),
        new ConnectionException('cURL error 28: timed out'),
        null,
    ];

    send();
    runQueue();

    $runs = WindowDriver::$runs;
    $last = $runs[array_key_last($runs)];
    $before = $runs[array_key_last($runs) - 1];

    expect($last['at'] - $before['at'])->toBe(60)
        ->and(Pending::isRecovering($last['state']))->toBeTrue()
        ->and(of($events, PostPublished::class))->toHaveCount(1);

    // An 'operator' failure after window retries still gets its own tries.
    WindowDriver::reset();
    Carbon::setTestNow(Carbon::createFromTimestamp(T0));
    WindowDriver::$script = [...busyTimes(5), new TemporaryException('Odd', Platform::X, FailureReason::Unknown, null, ['request_sent' => false]), null];

    send(fn ($builder) => $builder->caption('Other'));
    runQueue();

    expect(WindowDriver::$runs)->toHaveCount(7)
        ->and(of($events, PostPublished::class))->toHaveCount(2);
});

it('never loops on a Retry-After of zero', function () {
    WindowDriver::$script = [new TemporaryException('Now', Platform::X, FailureReason::RateLimited, 0, ['request_sent' => false])];

    send();
    runQueue();

    expect(offsets())->toBe([0, 60]);
});

it('keeps its claim on the key over a window wait', function () {
    config(['social.backoff' => [3600]]);
    $events = events();
    Event::listen(PostDeduplicated::class, fn ($e) => $events[] = $e);
    WindowDriver::$script = [busy()];

    send(fn ($builder) => $builder->idempotencyKey('row-7'));
    runQueue(1);

    // The same post sent again during the wait steps aside.
    Carbon::setTestNow(Carbon::createFromTimestamp(T0 + 1800));
    send(fn ($builder) => $builder->idempotencyKey('row-7'));
    runQueue();

    expect(offsets())->toBe([0, 3600])
        ->and(of($events, PostPublished::class))->toHaveCount(1)
        ->and(of($events, PostDeduplicated::class))->not->toBe([]);
});

it('has no window, and keeps no copy, with a moment already past', function () {
    useKeptMedia();
    Http::fake(['cdn.example.test/*' => fn () => Http::response('IMG-BYTES', 200)]);
    WindowDriver::$script = busyTimes(10);

    send(fn ($builder) => $builder->media(Media::image('https://cdn.example.test/a.jpg'))->retryUntil(0));
    runQueue();

    expect(offsets())->toBe([0, 60, 360, 1260, 3060])
        ->and(Storage::disk('sp-rw-rehost')->directories('social-poster/pinned'))->toBe([]);
});

it('keeps the window a takeover finds in the store', function () {
    $events = events();
    $store = app(IdempotencyStore::class);
    $key = PublishToConnectionJob::makeIdempotencyKey(Platform::X, 'row-7', '');
    $store->markPending($key, ['phase' => 'poll', '_retry_until' => T0 + 500, '_step' => 2]);
    WindowDriver::$script = [busy()];

    dispatch(new PublishToConnectionJob(Platform::X, new SocialPost(caption: 'x'), Credentials::make([]), true, null, 0, null, $key));
    runQueue(1);

    expect(Carbon::parse(of($events, PostRetrying::class)[0]->retryUntil)->getTimestamp())->toBe(T0 + 500);
});

it('never makes a copy the platforms could not fetch', function (array $config, bool $url) {
    useKeptMedia();
    config($config);
    app()->forgetInstance(MediaGateway::class);
    useWindowDriver();

    if (! $url) {
        Storage::fake('sp-rw-rehost'); // no absolute URL
    }

    Http::fake(['cdn.example.test/*' => fn () => Http::response('IMG-BYTES', 200)]);

    send(fn ($builder) => $builder->media(Media::image('https://cdn.example.test/a.jpg')));
    runQueue();

    expect(WindowDriver::$runs[0]['sources'])->toBe(['https://cdn.example.test/a.jpg'])
        ->and(WindowDriver::$runs[0]['urls'])->toBe(['https://cdn.example.test/a.jpg']);
})->with([
    'a gateway that serves no disk copy' => [['social.gateway' => LocalMediaGateway::class, 'social.media.pin_disk' => 'sp-rw-rehost'], true],
    'rehost never' => [['social.media.rehost' => 'never'], true],
    'a disk without absolute URLs' => [[], false],
]);

it('never takes a copy cut short for the media', function () {
    useKeptMedia();
    Http::fake(['cdn.example.test/*' => fn () => Http::response('IMG-BYTES', 200)]);
    // A disk whose writes stop after four bytes (a full disk, a killed worker).
    $fake = Storage::disk('sp-rw-rehost');
    Storage::set('sp-rw-rehost', new class($fake->getDriver(), $fake->getAdapter(), $fake->getConfig()) extends FilesystemAdapter
    {
        public function writeStream($path, $resource, array $options = [])
        {
            return $this->put($path, substr((string) stream_get_contents($resource), 0, 4), $options);
        }
    });

    send(fn ($builder) => $builder->media(Media::image('https://cdn.example.test/notion/chart.jpg?sig=1')));
    runQueue();

    $files = array_filter(Storage::disk('sp-rw-rehost')->allFiles('social-poster/pinned'), fn ($file) => basename($file) !== MediaPins::MANIFEST);

    // No copy: the source is used, as without a window.
    expect($files)->toBe([])
        ->and(WindowDriver::$runs[0]['sources'])->toBe(['https://cdn.example.test/notion/chart.jpg?sig=1'])
        ->and(WindowDriver::$runs[0]['bytes'])->toBe(['IMG-BYTES']);
});

it('copies the media of the thread replies with the post, and gives them its window', function () {
    useKeptMedia();
    config(['social.encrypt_jobs' => false]);
    app(SocialManager::class)->extend('x', fn () => new ThreadWindowDriver(null, app(MediaGateway::class)));
    ThreadWindowDriver::$deadlines = [];
    Event::listen(JobProcessing::class, function ($event) {
        $command = unserialize($event->job->payload()['data']['command']);

        if ($command instanceof PublishThreadReplyJob) {
            ThreadWindowDriver::$deadlines[] = $command->retryDeadline;
        }
    });
    $served = [];
    Http::fake(['cdn.example.test/*' => function (Request $request) use (&$served) {
        $served[] = $request->url();

        return Http::response('IMG-BYTES', 200);
    }]);

    send(fn ($builder) => $builder->retryUntil(Carbon::createFromTimestamp(T0 + 7200))
        ->withThread([ThreadReply::make('1/1 Chart', 'https://cdn.example.test/reply.jpg')]));
    runQueue();

    $reply = WindowDriver::$runs[1];

    expect(count(WindowDriver::$runs))->toBe(2)
        ->and($reply['sources'][0])->not->toContain('cdn.example.test')
        ->and($served)->toHaveCount(1)
        ->and(ThreadWindowDriver::$deadlines)->toBe([T0 + 7200]);
});

/** WindowDriver with threads whose replies may carry media. */
class ThreadWindowDriver extends WindowDriver implements SupportsThreadMedia
{
    /** @var list<?int> The retry window of each reply job. */
    public static array $deadlines = [];

    public function commentRules(PreparedPost $post, ?PostResult $parent = null): ?CommentRules
    {
        return new CommentRules(280);
    }

    public function addFirstComment(PreparedPost $context, PostResult $parent, string $text): CommentResult
    {
        return new CommentResult('reply-1');
    }

    public function threadReplyOptions(PreparedPost $context, PostResult $parent): PlatformOptions
    {
        return new XOptions(replyToTweetId: (string) $parent->platformPostId);
    }
}

it('reads the copy in a later step of the publish, not the source', function () {
    useKeptMedia();
    signedUrlServedOnce();
    // An upload in two runs: the second reads the media again.
    WindowDriver::$script = [PublishOutcome::pending(['phase' => 'upload'], 30), null];

    send(fn ($builder) => $builder->media(Media::image('https://cdn.example.test/notion/chart.jpg?sig=1')));
    runQueue();

    expect(array_column(WindowDriver::$runs, 'method'))->toBe(['publish', 'resume'])
        ->and(WindowDriver::$runs[1]['bytes'])->toBe(['IMG-BYTES'])
        ->and(sourceRequests())->toBe(1);
});
