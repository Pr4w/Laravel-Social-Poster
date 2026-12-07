<?php

namespace SocialPoster\Tests\Feature\ThreadMediaTest;

use ArrayObject;
use Closure;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\MessageBag;
use Illuminate\Support\Sleep;
use InvalidArgumentException;
use PHPUnit\Framework\AssertionFailedError;
use SocialPoster\Capabilities\Capabilities;
use SocialPoster\Capabilities\CaptionRules;
use SocialPoster\Capabilities\CommentRules;
use SocialPoster\Capabilities\MediaRules;
use SocialPoster\Contracts\IdempotencyStore;
use SocialPoster\Contracts\PlatformOptions;
use SocialPoster\Contracts\SupportsThreadMedia;
use SocialPoster\Contracts\SupportsThreads;
use SocialPoster\Enums\FailureReason;
use SocialPoster\Enums\MediaType;
use SocialPoster\Enums\Platform;
use SocialPoster\Events\CommentSkipped;
use SocialPoster\Events\PostFailed;
use SocialPoster\Events\PostProcessing;
use SocialPoster\Events\PostPublished;
use SocialPoster\Events\PostRetrying;
use SocialPoster\Events\ThreadReplyFailed;
use SocialPoster\Events\ThreadReplyPublished;
use SocialPoster\Events\ThreadReplySkipped;
use SocialPoster\Exceptions\PermanentException;
use SocialPoster\Exceptions\TemporaryException;
use SocialPoster\Facades\SocialPoster;
use SocialPoster\Jobs\AddThreadReplyJob;
use SocialPoster\Jobs\PublishThreadReplyJob;
use SocialPoster\Jobs\PublishToConnectionJob;
use SocialPoster\Jobs\ThreadChain;
use SocialPoster\Platforms\AbstractPlatform;
use SocialPoster\Platforms\X\XOptions;
use SocialPoster\SocialManager;
use SocialPoster\Tests\Fixtures\x\XFixtures;
use SocialPoster\Tests\Fixtures\x\XTestDriver;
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

/**
 * Publishes the post as 'post-1'. A post published as a reply (a thread reply
 * with media) follows a script; a reply without media goes through
 * addFirstComment().
 */
class MediaThreadDriver extends AbstractPlatform implements SupportsThreadMedia
{
    /** @var list<array{caption: ?string, media: list<string>, reply_to: ?string}> Every publish() call. */
    public static array $posts = [];

    /** @var list<array{parent: string, text: string}> Every addFirstComment() call. */
    public static array $replies = [];

    /** @var list<mixed> Per publish()/resume() of a reply: a Throwable, a PublishOutcome, a Closure, or null (published). */
    public static array $script = [];

    /** @var list<array<string, mixed>> Every resume() state. */
    public static array $resumed = [];

    public static ?Closure $validator = null;

    public static int $published = 0;

    public static ?CommentRules $rules = null;

    /** The post itself takes a continuation step before it is live. */
    public static bool $rootWaits = false;

    public static function reset(): void
    {
        static::$posts = [];
        static::$replies = [];
        static::$script = [];
        static::$resumed = [];
        static::$validator = null;
        static::$published = 0;
        static::$rules = null;
        static::$rootWaits = false;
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
        return static::$validator !== null ? (static::$validator)($post) : new MessageBag;
    }

    public function publish(PreparedPost $post): PublishOutcome
    {
        $options = $post->post->optionsFor(Platform::X);
        $replyTo = $options instanceof XOptions ? $options->replyToTweetId : null;

        static::$posts[] = [
            'caption' => $post->caption(),
            'media' => array_map(fn (Media $media) => $media->source, $post->post->media),
            'reply_to' => $replyTo,
        ];

        if ($replyTo === null) {
            return static::$rootWaits
                ? PublishOutcome::pending(['phase' => 'root'], 5)
                : PublishOutcome::published(PostResult::success(Platform::X, 'post-1'));
        }

        return $this->step();
    }

    public function resume(PreparedPost $post, array $state): PublishOutcome
    {
        if (($state['phase'] ?? null) === 'root') {
            return PublishOutcome::published(PostResult::success(Platform::X, 'post-1'));
        }

        static::$resumed[] = $state;

        return $this->step();
    }

    public function commentRules(PreparedPost $post, ?PostResult $parent = null): ?CommentRules
    {
        return static::$rules ?? new CommentRules(280);
    }

    public function addFirstComment(PreparedPost $context, PostResult $parent, string $text): CommentResult
    {
        static::$replies[] = ['parent' => (string) $parent->platformPostId, 'text' => $text];
        $n = count(static::$replies);

        return new CommentResult('reply-'.$n, null, ['n' => $n]);
    }

    public function threadReplyOptions(PreparedPost $context, PostResult $parent): PlatformOptions
    {
        return new XOptions(replyToTweetId: (string) $parent->platformPostId);
    }

    protected function step(): PublishOutcome
    {
        $step = static::$script !== [] ? array_shift(static::$script) : null;

        if ($step instanceof Closure) {
            $step = $step();
        }

        if ($step instanceof Throwable) {
            throw $step;
        }

        if ($step instanceof PublishOutcome) {
            return $step;
        }

        $n = ++static::$published;

        return PublishOutcome::published(PostResult::success(Platform::X, 'media-'.$n, 'https://example.test/m/'.$n, ['n' => $n]));
    }
}

/** Threads, but text replies only (SupportsThreads without SupportsThreadMedia). */
class TextOnlyDriver extends AbstractPlatform implements SupportsThreads
{
    /** @var list<string> */
    public static array $texts = [];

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
        return PublishOutcome::published(PostResult::success(Platform::X, 'post-1'));
    }

    public function commentRules(PreparedPost $post, ?PostResult $parent = null): ?CommentRules
    {
        return new CommentRules(280);
    }

    public function addFirstComment(PreparedPost $context, PostResult $parent, string $text): CommentResult
    {
        static::$texts[] = $text;

        return new CommentResult('reply-'.count(static::$texts));
    }
}

// --- Helpers ------------------------------------------------------------------

function useMediaThreads(): void
{
    app(SocialManager::class)->extend('x', fn () => new MediaThreadDriver);
}

function events(): ArrayObject
{
    $log = new ArrayObject;

    foreach ([
        ThreadReplyPublished::class, ThreadReplyFailed::class, ThreadReplySkipped::class, CommentSkipped::class,
        PostPublished::class, PostFailed::class, PostProcessing::class, PostRetrying::class,
    ] as $class) {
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

/** @return list<array{0: int, 1: ?string, 2: string}> [position, reply id, parent id] of each ThreadReplyPublished */
function chain(ArrayObject $log): array
{
    return array_map(fn (ThreadReplyPublished $e) => [$e->position, $e->replyId, $e->parentId], of($log, ThreadReplyPublished::class));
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

function runQueue(int $max = 40): int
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

/** @return array<string, string> */
function creds(): array
{
    return ['user_id' => 'u-1', 'access_token' => 'x-token'];
}

/** @return list<string|ThreadReply> */
function mixedThread(): array
{
    return ['1/3 Text', ThreadReply::make('2/3 Chart', Media::image('https://cdn.example.test/chart.png')), '3/3 Text'];
}

function root(): SocialPost
{
    return new SocialPost(caption: 'Hello', metadata: ['row' => 7], thread: mixedThread());
}

function mediaJob(string $parentId = 'reply-1', ?string $key = 'k', ?string $correlationId = 'corr-1'): PublishThreadReplyJob
{
    $job = ThreadChain::job(
        new MediaThreadDriver,
        Platform::X,
        root(),
        Credentials::make(creds()),
        PostResult::success(Platform::X, $parentId, null, [], PostResult::STATE_PUBLISHED),
        $key,
        $correlationId,
        2,
        'post-1',
    );

    expect($job)->toBeInstanceOf(PublishThreadReplyJob::class);

    return $job;
}

beforeEach(function () {
    MediaThreadDriver::reset();
    TextOnlyDriver::$texts = [];
    Sleep::fake();
});

// --- The reply ------------------------------------------------------------------

it('carries replies with media on the post, and refuses anything else', function () {
    $reply = ThreadReply::make('Chart', 'https://cdn.example.test/chart.png', Media::video('https://cdn.example.test/clip.mp4'));

    expect($reply->hasMedia())->toBeTrue()
        ->and(array_map(fn (Media $m) => $m->type, $reply->media))->toBe([MediaType::Image, MediaType::Video])
        ->and(ThreadReply::from('plain'))->toEqual(new ThreadReply('plain'))
        ->and(ThreadReply::from('plain')->hasMedia())->toBeFalse()
        ->and(fn () => new ThreadReply('x', ['nope']))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new ThreadReply('x', ['a' => Media::image('a.png')]))->toThrow(InvalidArgumentException::class)
        ->and(fn () => SocialPoster::on('x')->withThread(['a', 3]))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new SocialPost(thread: ['a', new \stdClass]))->toThrow(InvalidArgumentException::class);

    $post = unserialize(serialize(root()));
    $prepared = new PreparedPost(Platform::X, $post, new Credentials([]));

    expect($post->thread)->toEqual(mixedThread())
        ->and($prepared->thread())->toBe(['1/3 Text', '2/3 Chart', '3/3 Text'])
        ->and($prepared->threadReplies()[0])->toEqual(new ThreadReply('1/3 Text'))
        ->and($prepared->threadReplies()[1]->media[0]->source)->toBe('https://cdn.example.test/chart.png');

    // The post that publishes a reply: the text as its caption (none when blank), its media.
    $published = ThreadReply::make('  ', 'https://cdn.example.test/a.png')->toPost(['row' => 7], [new XOptions(replyToTweetId: '5')]);

    expect($published->caption)->toBeNull()
        ->and($published->metadata)->toBe(['row' => 7])
        ->and($published->optionsFor(Platform::X))->toBeInstanceOf(XOptions::class)
        ->and($published->thread)->toBe([])
        ->and($published->comment)->toBeNull();
});

it('validates a reply with media as the post that publishes it', function () {
    useMediaThreads();
    MediaThreadDriver::$validator = function (PreparedPost $post) {
        $errors = new MessageBag;

        if (count($post->post->media) > 1) {
            $errors->add('media.1', 'Only one image.');
        }

        if ($post->caption() === 'BAD') {
            $errors->add('caption', 'The caption is bad.');
        }

        if ($post->post->media !== []) {
            $errors->add('credentials.scopes', 'The token lacks media.write.');
        }

        return $errors;
    };

    $result = SocialPoster::on('x')->using(creds())->caption('Hello')
        ->withThread([
            str_repeat('a', 281),
            ThreadReply::make('BAD', 'https://cdn.example.test/a.png', 'https://cdn.example.test/b.png'),
            ThreadReply::make(str_repeat('b', 400), 'https://cdn.example.test/c.png'),
        ])
        ->validate()['x'];

    expect($result->passes())->toBeFalse()
        // A text reply: the comment rules (280).
        ->and($result->errors()->get('thread.0'))->toBe(['Reply 1 of 3: The reply is 281 characters long; the limit is 280 (counted in Unicode characters).'])
        // A reply with media: the post's rules, under its index.
        ->and($result->errors()->get('thread.1'))->toBe(['Reply 2 of 3: The caption is bad.'])
        ->and($result->errors()->get('thread.1.media.1'))->toBe(['Reply 2 of 3: Only one image.'])
        // Not the comment limit: it is published as a post.
        ->and($result->errors()->has('thread.2'))->toBeFalse()
        // A scope only media needs is said once, under its own key.
        ->and($result->errors()->get('credentials.scopes'))->toBe(['The token lacks media.write.']);
});

it('refuses media in the replies of a driver that takes text replies only', function () {
    app(SocialManager::class)->extend('x', fn () => new TextOnlyDriver);

    $result = SocialPoster::on('x')->using(creds())->caption('Hello')
        ->withThread(['1/2', ThreadReply::make('2/2', 'https://cdn.example.test/a.png')])
        ->validate()['x'];

    expect($result->errors()->get('thread.1'))->toBe(['Reply 2 of 2: x takes no media in thread replies.']);

    // Sent without validation: the reply fails, the one before it stands.
    $events = events();
    SocialPoster::on('x')->using(creds())->caption('Hello')->withoutValidation()
        ->withThread(['1/2', ThreadReply::make('2/2', 'https://cdn.example.test/a.png')])
        ->inlineComment()->postNow();

    $failed = of($events, ThreadReplyFailed::class);

    expect(TextOnlyDriver::$texts)->toBe(['1/2'])
        ->and($failed)->toHaveCount(1)
        ->and([$failed[0]->position, $failed[0]->exception->reason])->toBe([2, FailureReason::InvalidContent]);
});

// --- The chain ----------------------------------------------------------------

it('publishes a reply with media as a post replying to the one before, in-process', function () {
    useMediaThreads();
    $events = events();

    $result = SocialPoster::on('x')->using(creds())->caption('Hello')->withMetadata(['row' => 7])
        ->idempotencyKey('row-7')->withThread(mixedThread())->inlineComment()->postNow()['x'];

    expect($result->success)->toBeTrue()
        ->and(MediaThreadDriver::$posts)->toBe([
            ['caption' => 'Hello', 'media' => [], 'reply_to' => null],
            ['caption' => '2/3 Chart', 'media' => ['https://cdn.example.test/chart.png'], 'reply_to' => 'reply-1'],
        ])
        ->and(MediaThreadDriver::$replies)->toBe([
            ['parent' => 'post-1', 'text' => '1/3 Text'],
            ['parent' => 'media-1', 'text' => '3/3 Text'],
        ])
        ->and(chain($events))->toBe([[1, 'reply-1', 'post-1'], [2, 'media-1', 'reply-1'], [3, 'reply-2', 'media-1']])
        ->and(of($events, ThreadReplyPublished::class)[1]->metadata)->toBe(['row' => 7])
        ->and(of($events, ThreadReplyPublished::class)[1]->url)->toBe('https://example.test/m/1')
        // The post's events are the post's only.
        ->and(of($events, PostPublished::class))->toHaveCount(1)
        ->and(of($events, PostPublished::class)[0]->result->platformPostId)->toBe('post-1');
});

it('waits out the platform processing a reply, then goes on, on the queue', function () {
    databaseQueue();
    useMediaThreads();
    $events = events();
    MediaThreadDriver::$script = [
        PublishOutcome::pending(['phase' => 'processing'], 20),
        PublishOutcome::commit(['phase' => 'create']),
        null,
    ];

    SocialPoster::on('x')->using(creds())->caption('Hello')->withThread(mixedThread())->post();
    runQueue();

    expect(MediaThreadDriver::$posts)->toHaveCount(2)
        ->and(array_column(MediaThreadDriver::$resumed, 'phase'))->toBe(['processing', 'create'])
        ->and(chain($events))->toBe([[1, 'reply-1', 'post-1'], [2, 'media-1', 'reply-1'], [3, 'reply-2', 'media-1']])
        ->and(of($events, PostProcessing::class))->toBe([])
        ->and(of($events, PostPublished::class))->toHaveCount(1)
        ->and(of($events, ThreadReplyFailed::class))->toBe([])
        ->and(DB::table('jobs')->count())->toBe(0);
});

it('retries a reply with media alone, never posting an earlier one again', function () {
    databaseQueue();
    useMediaThreads();
    $events = events();
    MediaThreadDriver::$script = [new TemporaryException('Busy', Platform::X, FailureReason::ServerError, 30, ['request_sent' => false]), null];

    SocialPoster::on('x')->using(creds())->caption('Hello')->withThread(mixedThread())->post();
    runQueue();

    expect(MediaThreadDriver::$replies)->toBe([
        ['parent' => 'post-1', 'text' => '1/3 Text'],
        ['parent' => 'media-1', 'text' => '3/3 Text'],
    ])
        ->and(array_column(MediaThreadDriver::$posts, 'reply_to'))->toBe([null, 'reply-1', 'reply-1'])
        ->and(chain($events))->toBe([[1, 'reply-1', 'post-1'], [2, 'media-1', 'reply-1'], [3, 'reply-2', 'media-1']])
        ->and(of($events, PostRetrying::class))->toBe([])
        ->and(of($events, ThreadReplyFailed::class))->toBe([]);
});

it('stops at a reply with media that gives up, and a new dispatch resumes there', function () {
    databaseQueue();
    useMediaThreads();
    $events = events();
    MediaThreadDriver::$script = [new PermanentException('Image refused', Platform::X, FailureReason::MediaRejected)];

    $send = fn () => SocialPoster::on('x')->using(creds())->caption('Hello')->withMetadata(['row' => 7])
        ->idempotencyKey('row-7')->withThread(mixedThread())->post();

    $send();
    runQueue();

    $failed = of($events, ThreadReplyFailed::class);

    expect(MediaThreadDriver::$replies)->toHaveCount(1)
        ->and($failed)->toHaveCount(1)
        ->and([$failed[0]->position, $failed[0]->total, $failed[0]->postId, $failed[0]->metadata])->toBe([2, 3, 'post-1', ['row' => 7]])
        ->and($failed[0]->exception->reason)->toBe(FailureReason::MediaRejected)
        ->and(of($events, PostFailed::class))->toBe([]);

    $send();
    runQueue();

    // The post is replayed from its record and reply 1 is not posted again;
    // reply 2 is, then reply 3 answers it.
    expect(MediaThreadDriver::$replies)->toBe([
        ['parent' => 'post-1', 'text' => '1/3 Text'],
        ['parent' => 'media-1', 'text' => '3/3 Text'],
    ])
        ->and(array_column(MediaThreadDriver::$posts, 'reply_to'))->toBe([null, 'reply-1', 'reply-1'])
        ->and(array_map(fn ($e) => $e->position, of($events, ThreadReplyPublished::class)))->toBe([1, 2, 3]);

    // Every reply is recorded, the one with media too: another dispatch posts nothing.
    $send();
    runQueue();

    $skips = of($events, ThreadReplySkipped::class);

    expect(MediaThreadDriver::$posts)->toHaveCount(3)
        ->and(MediaThreadDriver::$replies)->toHaveCount(2)
        ->and($skips)->toHaveCount(1)
        ->and([$skips[0]->reason, $skips[0]->position])->toBe([CommentSkipped::REASON_ALREADY_DONE, 3]);
});

it('carries a post sent without validation to its replies when the publish job queues them', function (bool $skip) {
    Queue::fake();
    useMediaThreads();
    $root = new SocialPost(caption: 'Hello', thread: [ThreadReply::make('1/2 Chart', 'https://cdn.example.test/a.png'), '2/2']);

    (new PublishToConnectionJob(Platform::X, $root, Credentials::make(creds()), $skip))
        ->handle(app(SocialManager::class), app('events'), app(IdempotencyStore::class));

    Queue::assertPushed(PublishThreadReplyJob::class, fn (PublishThreadReplyJob $job) => $job->position === 1
        && $job->skipValidation === $skip
        && $job->skipReplyValidation === $skip);
})->with(['without validation' => [true], 'validated' => [false]]);

it('never sends again a reply with media whose outcome cannot be checked', function () {
    databaseQueue();
    useMediaThreads();
    $events = events();
    MediaThreadDriver::$script = [new PermanentException('Lost answer', Platform::X, FailureReason::OutcomeUnknown, ['possibly_published' => true])];

    $send = fn () => SocialPoster::on('x')->using(creds())->caption('Hello')
        ->idempotencyKey('row-7')->withThread(mixedThread())->post();

    $send();
    runQueue();

    $first = of($events, ThreadReplyFailed::class);

    expect($first)->toHaveCount(1)
        ->and($first[0]->exception->possiblyPublished())->toBeTrue();

    $send();
    runQueue();

    $failed = of($events, ThreadReplyFailed::class);

    // The same key stops at reply 2: it is not published blind a second time.
    expect(array_column(MediaThreadDriver::$posts, 'reply_to'))->toBe([null, 'reply-1'])
        ->and($failed)->toHaveCount(2)
        ->and([$failed[1]->position, $failed[1]->exception->reason])->toBe([2, FailureReason::OutcomeUnknown])
        ->and(MediaThreadDriver::$replies)->toHaveCount(1);
});

it('goes on from a recorded reply with media when the queue delivers its job again', function () {
    useMediaThreads();
    $events = events();
    app(IdempotencyStore::class)->markPublished('k:reply:2', PostResult::success(Platform::X, 'media-9', null, ['n' => 9], PostResult::STATE_PUBLISHED));

    mediaJob()->handle(app(SocialManager::class), app('events'), app(IdempotencyStore::class));

    $published = of($events, ThreadReplyPublished::class);

    expect(MediaThreadDriver::$posts)->toBe([])
        ->and(MediaThreadDriver::$replies)->toBe([['parent' => 'media-9', 'text' => '3/3 Text']])
        ->and(array_map(fn ($e) => [$e->position, $e->replyId], $published))->toBe([[2, 'media-9'], [3, 'reply-1']])
        ->and($published[0]->payload)->toBe(['n' => 9, 'recovered' => true]);
});

it('goes on when the worker gives up on a reply with media that was recorded', function () {
    Queue::fake();
    $events = events();
    useMediaThreads();
    app(IdempotencyStore::class)->markPublished('k:reply:2', PostResult::success(Platform::X, 'media-1', null, [], PostResult::STATE_PUBLISHED));

    mediaJob()->failed(new MaxAttemptsExceededException('too many'));

    Queue::assertPushed(AddThreadReplyJob::class, fn (AddThreadReplyJob $job) => $job->position === 3 && $job->postId === 'media-1' && $job->comment === '3/3 Text');
    expect(of($events, ThreadReplyFailed::class))->toBe([]);

    // Not recorded: the failure is reported as the thread's.
    mediaJob('reply-1', 'other-key')->failed(new MaxAttemptsExceededException('too many'));

    expect(of($events, ThreadReplyFailed::class))->toHaveCount(1)
        ->and(of($events, PostFailed::class))->toBe([]);
});

it('queues the next reply only when the store does not already record it', function () {
    Queue::fake();
    useMediaThreads();
    app(IdempotencyStore::class)->markPublished('k:reply:2', PostResult::success(Platform::X, 'media-1', null, [], PostResult::STATE_PUBLISHED));
    app(IdempotencyStore::class)->markPublished('k:reply:3', PostResult::success(Platform::X, 'reply-3', null, [], PostResult::STATE_PUBLISHED));

    // A copy of reply 2's step after the chain went past reply 3: nothing to queue.
    mediaJob()->failed(new MaxAttemptsExceededException('too many'));

    Queue::assertNothingPushed();
});

it('builds each reply job from the reply, carrying the thread and the post settings', function () {
    Queue::fake();
    useMediaThreads();

    SocialPoster::on('x')->using(creds())->caption('Hello')->idempotencyKey('row-7')
        ->withThread([ThreadReply::make('1/2 Chart', 'https://cdn.example.test/a.png'), '2/2'])->postNow();

    Queue::assertPushed(PublishThreadReplyJob::class, function (PublishThreadReplyJob $job) {
        return $job->position === 1
            && $job->parentId === 'post-1'
            && $job->rootPostId === 'post-1'
            && $job->total() === 2
            && $job->post->caption === '1/2 Chart'
            && $job->post->optionsFor(Platform::X) instanceof XOptions
            && $job->post->optionsFor(Platform::X)->replyToTweetId === 'post-1'
            && $job->rootKey !== null
            && $job->idempotencyKey() === $job->rootKey.':reply:1'
            // The builder validated it already (validateThread()).
            && $job->skipValidation
            && in_array('social-poster:thread', $job->tags(), true);
    });
});

it('validates a reply with media when it runs, unless the post was sent without validation', function () {
    useMediaThreads();
    $events = events();
    MediaThreadDriver::$validator = fn (PreparedPost $post) => new MessageBag($post->post->media !== [] ? ['media.0' => ['Too big.']] : []);

    $job = mediaJob();
    $job->handle(app(SocialManager::class), app('events'), app(IdempotencyStore::class));

    $failed = of($events, ThreadReplyFailed::class);

    expect(MediaThreadDriver::$posts)->toBe([])
        ->and($failed)->toHaveCount(1)
        ->and($failed[0]->exception->reason)->toBe(FailureReason::Validation);
});

it('never takes the post record of a v1.0 correlation key for its own', function () {
    useMediaThreads();
    $events = events();
    // What v1.0 recorded the post under: '{correlationId}:{platform}'.
    app(IdempotencyStore::class)->markPublished('corr-1:x', PostResult::success(Platform::X, 'post-1', null, [], PostResult::STATE_PUBLISHED));

    mediaJob()->handle(app(SocialManager::class), app('events'), app(IdempotencyStore::class));

    expect(array_column(MediaThreadDriver::$posts, 'reply_to'))->toBe(['reply-1'])
        ->and(of($events, ThreadReplyPublished::class)[0]->replyId)->toBe('media-1');
});

it('keeps a reply with media under the key a reply without media would use', function () {
    $job = mediaJob();

    expect($job->idempotencyKey())->toBe('k:reply:2')
        ->and(mediaJob('reply-1', null)->idempotencyKey())->toBe('social-poster:reply:x:post-1:2')
        ->and(ThreadChain::replyKey(null, Platform::X, 'post-1', 2))->toBe('social-poster:reply:x:post-1:2');

    // A continuation keeps the thread.
    $next = (fn () => $this->replicate(['pollCount' => 1]))->call($job);

    expect([$next->position, $next->rootPostId, $next->parentId, $next->rootKey, $next->total()])->toBe([2, 'post-1', 'reply-1', 'k', 3])
        ->and($next->idempotencyKey())->toBe('k:reply:2');
});

it('asserts a thread with media on the fake', function () {
    $fake = SocialPoster::fake();

    SocialPoster::on('x')->caption('Hello')->withThread(mixedThread())->post();

    $fake->assertThreaded('x', mixedThread());
    $fake->assertThreaded('x', fn (array $texts, PreparedPost $post) => $texts[1] === '2/3 Chart' && $post->threadReplies()[1]->hasMedia());

    expect(fn () => $fake->assertThreaded('x', ['1/3 Text', '2/3 Chart', '3/3 Text']))->toThrow(AssertionFailedError::class);
});

// --- X ------------------------------------------------------------------------

it('publishes a reply with an image on X, replying to the tweet before', function () {
    app(SocialManager::class)->extend('x', fn () => new XTestDriver);
    $ids = ['100', '101', '102'];
    Http::fake(XFixtures::routes(['api.x.com/2/tweets' => function (Request $request) use (&$ids) {
        return Http::response(['data' => ['id' => array_shift($ids), 'text' => $request['text'] ?? '']], 201);
    }]));

    SocialPoster::on('x')->using(XFixtures::credentials()->values)->caption('Hello')
        ->withThread(['1/2 One', ThreadReply::make('2/2 Pixel', Media::image(XFixtures::png()))])
        ->inlineComment()->postNow();

    $sent = array_map(fn (Request $request) => $request->data(), XFixtures::sent('/2/tweets'));

    expect($sent)->toHaveCount(3)
        ->and($sent[0])->toBe(['text' => 'Hello'])
        ->and($sent[1])->toBe(['text' => '1/2 One', 'reply' => ['in_reply_to_tweet_id' => '100']])
        ->and($sent[2]['text'])->toBe('2/2 Pixel')
        ->and($sent[2]['reply'])->toBe(['in_reply_to_tweet_id' => '101'])
        ->and($sent[2]['media']['media_ids'])->toHaveCount(1);

    XFixtures::cleanup();
});

// --- Review fixes ---------------------------------------------------------------

it('skips a reply with media the comment rules skip, as a reply without media', function () {
    useMediaThreads();
    $events = events();
    MediaThreadDriver::$rules = new CommentRules(280, null, 0, [['manage_replies']], CommentRules::SKIP);

    SocialPoster::on('x')->using(creds() + ['scopes' => 'publish'])->caption('Hello')
        ->withThread([ThreadReply::make('1/2 Chart', 'https://cdn.example.test/a.png'), '2/2'])
        ->inlineComment()->postNow();

    $skips = of($events, ThreadReplySkipped::class);

    expect(MediaThreadDriver::$posts)->toHaveCount(1)
        ->and(MediaThreadDriver::$replies)->toBe([])
        ->and($skips)->toHaveCount(1)
        ->and([$skips[0]->reason, $skips[0]->position, $skips[0]->total])->toBe([CommentSkipped::REASON_MISSING_SCOPE, 1, 2])
        ->and(of($events, ThreadReplyFailed::class))->toBe([]);
});

it('reports a reply that cannot be started at its own position', function () {
    app(SocialManager::class)->extend('x', fn () => new TextOnlyDriver);
    $events = events();

    $send = fn () => SocialPoster::on('x')->using(creds())->caption('Hello')->withoutValidation()->idempotencyKey('row-7')
        ->withThread(['1/2', ThreadReply::make('2/2', 'https://cdn.example.test/a.png')])->inlineComment()->postNow();

    $send();
    $send();

    $failed = of($events, ThreadReplyFailed::class);

    expect(TextOnlyDriver::$texts)->toBe(['1/2'])
        ->and(array_map(fn ($e) => [$e->position, $e->exception->reason], $failed))->toBe([
            [2, FailureReason::InvalidContent],
            [2, FailureReason::InvalidContent],
        ]);

    // The same from the publish job, on a dispatch that resumes there.
    Queue::fake();
    $root = new SocialPost(caption: 'Hello', thread: ['1/2', ThreadReply::make('2/2', 'https://cdn.example.test/a.png')]);
    app(IdempotencyStore::class)->markPublished('direct:reply:1', PostResult::success(Platform::X, 'reply-1', null, [], PostResult::STATE_PUBLISHED));

    (new PublishToConnectionJob(Platform::X, $root, Credentials::make(creds()), true, null, 0, null, 'direct'))
        ->handle(app(SocialManager::class), app('events'), app(IdempotencyStore::class));

    $last = of($events, ThreadReplyFailed::class)[2];

    expect([$last->position, $last->exception->reason])->toBe([2, FailureReason::InvalidContent]);
});

it('checks the platform for a reply with media left in doubt before creating it again', function () {
    databaseQueue();
    useMediaThreads();
    $events = events();
    // Reply 2: its create step runs, and its answer is lost.
    MediaThreadDriver::$script = [
        PublishOutcome::commit(['phase' => 'create']),
        new PermanentException('Lost answer', Platform::X, FailureReason::OutcomeUnknown, ['possibly_published' => true]),
    ];

    $send = fn () => SocialPoster::on('x')->using(creds())->caption('Hello')
        ->idempotencyKey('row-7')->withThread(mixedThread())->post();

    $send();
    runQueue();

    expect(of($events, ThreadReplyFailed::class))->toHaveCount(1)
        ->and(of($events, ThreadReplyFailed::class)[0]->exception->possiblyPublished())->toBeTrue();

    // A new dispatch reopens it: the create step runs as a recovery (the driver
    // looks for the reply first), here finding it, and the thread goes on.
    $send();
    runQueue();

    $last = MediaThreadDriver::$resumed[array_key_last(MediaThreadDriver::$resumed)];

    expect(array_column(MediaThreadDriver::$posts, 'reply_to'))->toBe([null, 'reply-1'])
        ->and($last['phase'])->toBe('create')
        ->and(Pending::isRecovering($last))->toBeTrue()
        ->and(chain($events))->toBe([[1, 'reply-1', 'post-1'], [2, 'media-1', 'reply-1'], [3, 'reply-2', 'media-1']])
        ->and(of($events, ThreadReplyFailed::class))->toHaveCount(1);
});

it('validates replies with media when they run if the post was dispatched validated, even after a wait', function (bool $skip, bool $published) {
    databaseQueue();
    useMediaThreads();
    $events = events();
    MediaThreadDriver::$rootWaits = true;
    MediaThreadDriver::$validator = fn (PreparedPost $post) => new MessageBag($post->post->media !== [] ? ['media.0' => ['Too big.']] : []);
    $root = new SocialPost(caption: 'Hello', thread: [ThreadReply::make('1/1 Chart', 'https://cdn.example.test/a.png')]);

    dispatch(new PublishToConnectionJob(Platform::X, $root, Credentials::make(creds()), $skip));
    runQueue();

    expect(count(MediaThreadDriver::$posts) === 2)->toBe($published)
        ->and(count(of($events, ThreadReplyFailed::class)) === 1)->toBe(! $published);
})->with([
    'validated' => [false, false],
    'without validation' => [true, true],
]);

it('compares the replies of a fake thread strictly', function () {
    $fake = SocialPoster::fake();

    SocialPoster::on('x')->caption('Hello')->withThread([new ThreadReply('1e3')])->post();

    $fake->assertThreaded('x', [new ThreadReply('1e3')]);

    expect(fn () => $fake->assertThreaded('x', ['1000']))->toThrow(AssertionFailedError::class);
});

it('unserializes a reply whose payload lacks a field', function () {
    $reply = (new \ReflectionClass(ThreadReply::class))->newInstanceWithoutConstructor();
    $reply->__unserialize(['text' => 'Old']);

    expect($reply->text)->toBe('Old')
        ->and($reply->media)->toBe([])
        ->and(unserialize(serialize(ThreadReply::make('a', 'https://cdn.example.test/a.png')))->media[0]->source)->toBe('https://cdn.example.test/a.png');
});

it('unserializes both reply jobs from a queue payload on every supported PHP', function () {
    // Before PHP 8.4 only the declaring class may initialize a readonly
    // property: the parent's, set from the subclass, used to throw.
    $media = unserialize(serialize(mediaJob()));
    $text = unserialize(serialize(ThreadChain::job(new MediaThreadDriver, Platform::X, root(), Credentials::make(creds()), PostResult::success(Platform::X, 'post-1'), 'k', null, 1, 'post-1')));

    expect($media)->toBeInstanceOf(PublishThreadReplyJob::class)
        ->and([$media->platform, $media->post->caption, $media->position, $media->rootKey, $media->total()])->toBe([Platform::X, '2/3 Chart', 2, 'k', 3])
        ->and($text)->toBeInstanceOf(AddThreadReplyJob::class)
        ->and([$text->platform, $text->comment, $text->position, $text->commentKey()])->toBe([Platform::X, '1/3 Text', 1, 'k:reply:1']);
});
