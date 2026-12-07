<?php

namespace SocialPoster\Tests\Feature\ThreadTest;

use ArrayObject;
use Closure;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\MessageBag;
use Illuminate\Support\Sleep;
use InvalidArgumentException;
use SocialPoster\Capabilities\Capabilities;
use SocialPoster\Capabilities\CaptionRules;
use SocialPoster\Capabilities\CommentRules;
use SocialPoster\Capabilities\MediaRules;
use SocialPoster\Contracts\IdempotencyStore;
use SocialPoster\Contracts\SupportsFirstComment;
use SocialPoster\Contracts\SupportsThreads;
use SocialPoster\Enums\FailureReason;
use SocialPoster\Enums\Platform;
use SocialPoster\Events\CommentFailed;
use SocialPoster\Events\CommentPublished;
use SocialPoster\Events\CommentSkipped;
use SocialPoster\Events\PostPublished;
use SocialPoster\Events\ThreadReplyFailed;
use SocialPoster\Events\ThreadReplyPublished;
use SocialPoster\Events\ThreadReplySkipped;
use SocialPoster\Exceptions\PermanentException;
use SocialPoster\Exceptions\TemporaryException;
use SocialPoster\Facades\SocialPoster;
use SocialPoster\Jobs\AddThreadReplyJob;
use SocialPoster\Platforms\AbstractPlatform;
use SocialPoster\SocialManager;
use SocialPoster\Tests\Fixtures\x\XFixtures;
use SocialPoster\Tests\Fixtures\x\XTestDriver;
use SocialPoster\ValueObjects\CommentResult;
use SocialPoster\ValueObjects\Credentials;
use SocialPoster\ValueObjects\PostResult;
use SocialPoster\ValueObjects\PreparedPost;
use SocialPoster\ValueObjects\PublishOutcome;
use SocialPoster\ValueObjects\SocialPost;
use Throwable;

// --- Fakes --------------------------------------------------------------------

/** Publishes 'post-1'; its replies (and first comments) follow a script. */
class ThreadingDriver extends AbstractPlatform implements SupportsThreads
{
    /** @var list<mixed> Per reply call: a Throwable to throw, a CommentResult to return, or null for the default. */
    public static array $script = [];

    /** @var list<array{parent: string, text: string, payload: array<string, mixed>}> */
    public static array $replies = [];

    public static ?CommentRules $rules = null;

    public static ?PostResult $published = null;

    public function __construct(protected Platform $case = Platform::X)
    {
        parent::__construct();
    }

    public static function reset(): void
    {
        static::$script = [];
        static::$replies = [];
        static::$rules = null;
        static::$published = null;
    }

    public function platform(): Platform
    {
        return $this->case;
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
        return PublishOutcome::published(static::$published ?? PostResult::success($this->case, 'post-1'));
    }

    public function commentRules(PreparedPost $post, ?PostResult $parent = null): ?CommentRules
    {
        return static::$rules ?? new CommentRules(20);
    }

    public function addFirstComment(PreparedPost $context, PostResult $parent, string $text): CommentResult
    {
        static::$replies[] = ['parent' => (string) $parent->platformPostId, 'text' => $text, 'payload' => $parent->payload];
        $step = static::$script !== [] ? array_shift(static::$script) : null;

        if ($step instanceof Closure) {
            $step = $step();
        }

        if ($step instanceof Throwable) {
            throw $step;
        }

        $n = count(static::$replies);

        return $step instanceof CommentResult ? $step : new CommentResult('reply-'.$n, 'https://example.test/r/'.$n, ['n' => $n]);
    }
}

/** A platform with first comments but no threads. */
class NoThreadDriver extends AbstractPlatform implements SupportsFirstComment
{
    /** @var list<array{parent: string, text: string}> */
    public static array $comments = [];

    public function __construct(protected Platform $case = Platform::LinkedIn)
    {
        parent::__construct();
    }

    public function platform(): Platform
    {
        return $this->case;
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
        return PublishOutcome::published(PostResult::success($this->case, 'li-post'));
    }

    public function commentRules(PreparedPost $post, ?PostResult $parent = null): ?CommentRules
    {
        return new CommentRules(1250);
    }

    public function addFirstComment(PreparedPost $context, PostResult $parent, string $text): CommentResult
    {
        static::$comments[] = ['parent' => (string) $parent->platformPostId, 'text' => $text];

        return new CommentResult('li-comment');
    }
}

// --- Helpers ------------------------------------------------------------------

function useThreading(Platform $platform = Platform::X): void
{
    app(SocialManager::class)->extend($platform->value, fn () => new ThreadingDriver($platform));
}

function useNoThreads(Platform $platform = Platform::LinkedIn): void
{
    app(SocialManager::class)->extend($platform->value, fn () => new NoThreadDriver($platform));
}

function events(): ArrayObject
{
    $log = new ArrayObject;

    foreach ([
        ThreadReplyPublished::class, ThreadReplyFailed::class, ThreadReplySkipped::class,
        CommentPublished::class, CommentFailed::class, CommentSkipped::class, PostPublished::class,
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

/** @return list<string> */
function texts(): array
{
    return array_column(ThreadingDriver::$replies, 'text');
}

/** @return list<string> */
function parents(): array
{
    return array_column(ThreadingDriver::$replies, 'parent');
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
function xCreds(): array
{
    return ['user_id' => 'u-1', 'access_token' => 'x-token'];
}

function replyJob(int $position, string $parentId, ?string $key = 'thread-key'): AddThreadReplyJob
{
    $post = new SocialPost(caption: 'Hello', metadata: ['row' => 7], thread: ['1/3 One', '2/3 Two', '3/3 Three']);

    return new AddThreadReplyJob(
        Platform::X,
        $parentId,
        $post->thread[$position - 1],
        Credentials::make(xCreds()),
        ['row' => 7],
        $post,
        PostResult::success(Platform::X, $parentId, null, [], PostResult::STATE_PUBLISHED),
        $key,
        'corr-1',
        $position,
        'post-1',
    );
}

beforeEach(function () {
    ThreadingDriver::reset();
    NoThreadDriver::$comments = [];
    Sleep::fake();
});

// --- The builder --------------------------------------------------------------

it('carries the thread on the post, in order, and refuses anything but strings', function () {
    $post = new SocialPost(caption: 'x', thread: ['a', 'b']);
    $copy = unserialize(serialize($post));

    expect($copy->thread)->toBe(['a', 'b'])
        ->and((new PreparedPost(Platform::X, $post, new Credentials([])))->thread())->toBe(['a', 'b'])
        ->and(fn () => SocialPoster::on('x')->withThread(['a', 3]))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new SocialPost(thread: ['a', 3]))->toThrow(InvalidArgumentException::class);

    // A payload queued before threads existed has none.
    $legacy = new SocialPost(caption: 'x');
    $data = $legacy->__serialize();
    unset($data['thread']);
    $restored = (new \ReflectionClass(SocialPost::class))->newInstanceWithoutConstructor();
    $restored->__unserialize($data);

    expect($restored->thread)->toBe([]);
});

it('validates every reply like a first comment, and their number', function () {
    useThreading();
    config(['social.thread_max_replies' => 2]);

    $result = SocialPoster::on('x')->using(xCreds())->caption('Hello')
        ->withThread(['1/3 fits', str_repeat('a', 21), '3/3'])
        ->validate()['x'];

    expect($result->passes())->toBeFalse()
        ->and($result->errors()->get('thread'))->toBe(['A thread takes at most 2 replies; this one has 3.'])
        ->and($result->errors()->get('thread.1'))->toBe(['Reply 2 of 3: The reply is 21 characters long; the limit is 20 (counted in Unicode characters).'])
        ->and($result->errors()->has('thread.0'))->toBeFalse()
        ->and($result->errors()->has('thread.2'))->toBeFalse();

    $blank = SocialPoster::on('x')->using(xCreds())->caption('Hello')->withThread(['ok', '  '])->validate()['x'];

    expect($blank->errors()->get('thread.1'))->toBe(['Reply 2 of 2: The reply is empty.']);
});

it('warns where the thread is not posted, or replaces the first comment', function () {
    useThreading();
    useNoThreads();

    $results = SocialPoster::on('x', 'linkedin')->using(['x' => xCreds(), 'linkedin' => ['author' => 'urn:li:person:1', 'access_token' => 't']])
        ->caption('Hello')->withComment('Link in bio')->withThread(['1/2', '2/2'])
        ->validate();

    expect($results['x']->passes())->toBeTrue()
        ->and($results['x']->warnings()->get('comment'))->toBe(['On x the thread is posted instead of the first comment.'])
        ->and($results['linkedin']->passes())->toBeTrue()
        ->and($results['linkedin']->warnings()->get('thread'))->toBe(['linkedin has no threads: the post is published without its replies.']);
});

// --- postNow() ----------------------------------------------------------------

it('chains every reply under the post in-process with inlineComment()', function () {
    useThreading();
    $events = events();

    $result = SocialPoster::on('x')->using(xCreds())->caption('Hello')
        ->withThread(['1/3 One', '2/3 Two', '3/3 Three'])
        ->inlineComment()->postNow()['x'];

    $published = of($events, ThreadReplyPublished::class);

    expect($result->success)->toBeTrue()
        ->and(texts())->toBe(['1/3 One', '2/3 Two', '3/3 Three'])
        ->and(parents())->toBe(['post-1', 'reply-1', 'reply-2'])
        ->and(ThreadingDriver::$replies[1]['payload'])->toBe(['n' => 1])
        ->and(array_map(fn ($e) => [$e->position, $e->total, $e->replyId, $e->parentId, $e->postId], $published))->toBe([
            [1, 3, 'reply-1', 'post-1', 'post-1'],
            [2, 3, 'reply-2', 'reply-1', 'post-1'],
            [3, 3, 'reply-3', 'reply-2', 'post-1'],
        ])
        ->and($published[2]->isLast())->toBeTrue()
        ->and(of($events, CommentPublished::class))->toBe([])
        ->and(of($events, ThreadReplyFailed::class))->toBe([]);
});

it('queues the first reply after a postNow() by default, answering the post', function () {
    Queue::fake();
    useThreading();

    SocialPoster::on('x')->using(xCreds())->caption('Hello')->withThread(['1/2', '2/2'])->postNow();

    Queue::assertPushed(AddThreadReplyJob::class, 1);
    Queue::assertPushed(AddThreadReplyJob::class, fn (AddThreadReplyJob $job) => $job->position === 1
        && $job->postId === 'post-1'
        && $job->rootPostId === 'post-1'
        && $job->comment === '1/2'
        && $job->idempotencyKey !== null
        && $job->commentKey() === $job->idempotencyKey.':reply:1'
        && $job->delay === null);
});

it('posts the thread instead of the first comment, and the comment where there are no threads', function () {
    useThreading();
    useNoThreads();
    $events = events();

    SocialPoster::on('x', 'linkedin')->using(['x' => xCreds(), 'linkedin' => ['author' => 'urn:li:person:1', 'access_token' => 't']])
        ->caption('Hello')->withComment('Link in bio')->withThread(['1/2', '2/2'])
        ->inlineComment()->postNow();

    $commentSkips = of($events, CommentSkipped::class);
    $threadSkips = of($events, ThreadReplySkipped::class);

    expect(texts())->toBe(['1/2', '2/2'])
        ->and($commentSkips)->toHaveCount(1)
        ->and($commentSkips[0]->platform)->toBe(Platform::X)
        ->and($commentSkips[0]->reason)->toBe(CommentSkipped::REASON_THREAD)
        ->and(NoThreadDriver::$comments)->toBe([['parent' => 'li-post', 'text' => 'Link in bio']])
        ->and($threadSkips)->toHaveCount(1)
        ->and($threadSkips[0]->platform)->toBe(Platform::LinkedIn)
        ->and($threadSkips[0]->reason)->toBe(CommentSkipped::REASON_UNSUPPORTED)
        ->and([$threadSkips[0]->position, $threadSkips[0]->total])->toBe([1, 2]);
});

it('skips the thread of a scheduled post', function () {
    useThreading();
    ThreadingDriver::$published = PostResult::success(Platform::X, 'post-1', null, [], PostResult::STATE_SCHEDULED);
    $events = events();

    SocialPoster::on('x')->using(xCreds())->caption('Hello')->withThread(['1/2', '2/2'])->inlineComment()->postNow();

    expect(ThreadingDriver::$replies)->toBe([])
        ->and(of($events, ThreadReplySkipped::class)[0]->reason)->toBe(CommentSkipped::REASON_SCHEDULED);
});

// --- A reply that fails -------------------------------------------------------

it('retries a failing reply alone, never posting an earlier one again', function () {
    databaseQueue();
    useThreading();
    $events = events();
    ThreadingDriver::$script = [null, new TemporaryException('Busy', Platform::X, FailureReason::ServerError, 30, ['request_sent' => false]), null, null];

    SocialPoster::on('x')->using(xCreds())->caption('Hello')->withThread(['1/3 One', '2/3 Two', '3/3 Three'])->post();
    runQueue();

    expect(texts())->toBe(['1/3 One', '2/3 Two', '2/3 Two', '3/3 Three'])
        ->and(parents())->toBe(['post-1', 'reply-1', 'reply-1', 'reply-3'])
        ->and(array_map(fn ($e) => $e->position, of($events, ThreadReplyPublished::class)))->toBe([1, 2, 3])
        ->and(of($events, ThreadReplyFailed::class))->toBe([])
        ->and(DB::table('jobs')->count())->toBe(0);
});

it('stops the thread at a reply that gives up, and a new dispatch with the same key resumes there', function () {
    databaseQueue();
    useThreading();
    $events = events();
    ThreadingDriver::$script = [null, new PermanentException('Refused', Platform::X, FailureReason::InvalidContent)];

    $send = fn () => SocialPoster::on('x')->using(xCreds())->caption('Hello')
        ->idempotencyKey('row-7')->withThread(['1/3 One', '2/3 Two', '3/3 Three'])->post();

    $send();
    runQueue();

    $failed = of($events, ThreadReplyFailed::class);

    expect(texts())->toBe(['1/3 One', '2/3 Two'])
        ->and($failed)->toHaveCount(1)
        ->and([$failed[0]->position, $failed[0]->total, $failed[0]->postId])->toBe([2, 3, 'post-1'])
        ->and($failed[0]->errorSummary()['reason'])->toBe('invalid_content');

    // The app fixes the cause and sends the same post again: the post is
    // replayed, reply 1 is not posted again, the thread resumes at reply 2.
    $send();
    runQueue();

    // Resumed at reply 2 directly: reply 1 is not even looked at again.
    expect(texts())->toBe(['1/3 One', '2/3 Two', '2/3 Two', '3/3 Three'])
        ->and(parents())->toBe(['post-1', 'reply-1', 'reply-1', 'reply-3'])
        ->and(array_map(fn ($e) => $e->position, of($events, ThreadReplyPublished::class)))->toBe([1, 2, 3])
        ->and(of($events, ThreadReplySkipped::class))->toBe([]);

    // Once complete, another dispatch posts nothing, and says so once.
    $send();
    runQueue();

    $skips = of($events, ThreadReplySkipped::class);

    expect(texts())->toHaveCount(4)
        ->and($skips)->toHaveCount(1)
        ->and([$skips[0]->reason, $skips[0]->position])->toBe([CommentSkipped::REASON_ALREADY_DONE, 3]);
});

it('stops the thread when a reply comes back without an id', function () {
    useThreading();
    $events = events();
    ThreadingDriver::$script = [new CommentResult(null, null, ['recovered' => true])];

    SocialPoster::on('x')->using(xCreds())->caption('Hello')->withThread(['1/3', '2/3', '3/3'])->inlineComment()->postNow();

    $skips = of($events, ThreadReplySkipped::class);

    expect(texts())->toBe(['1/3'])
        ->and(of($events, ThreadReplyPublished::class)[0]->replyId)->toBeNull()
        ->and($skips)->toHaveCount(1)
        ->and([$skips[0]->reason, $skips[0]->position, $skips[0]->total])->toBe([CommentSkipped::REASON_NO_POST_ID, 2, 3]);
});

it('stops the thread with post_deleted when the post was deleted', function () {
    useThreading();
    $events = events();
    ThreadingDriver::$script = [new PermanentException('Gone', Platform::X, FailureReason::NotFound, ['parent_deleted' => true])];

    SocialPoster::on('x')->using(xCreds())->caption('Hello')->withThread(['1/2', '2/2'])->inlineComment()->postNow();

    $skips = of($events, ThreadReplySkipped::class);

    expect(texts())->toBe(['1/2'])
        ->and([$skips[0]->reason, $skips[0]->position])->toBe([CommentSkipped::REASON_POST_DELETED, 1])
        ->and(of($events, ThreadReplyFailed::class))->toBe([]);
});

// --- The reply job ------------------------------------------------------------

it('keeps each reply under its own key', function () {
    expect(replyJob(1, 'post-1')->commentKey())->toBe('thread-key:reply:1')
        ->and(replyJob(2, 'reply-1')->uniqueId())->toBe('thread-key:reply:2')
        ->and(replyJob(2, 'reply-1', null)->commentKey())->toBe('social-poster:reply:x:post-1:2')
        ->and(replyJob(1, 'post-1')->sentMarkerKey())->not->toBe(replyJob(2, 'reply-1')->sentMarkerKey())
        ->and(replyJob(1, 'post-1')->tags())->toContain('social-poster:thread');
});

it('finds where a thread resumes from the store', function () {
    $store = app(IdempotencyStore::class);
    $post = PostResult::success(Platform::X, 'post-1', null, [], PostResult::STATE_PUBLISHED);

    expect(AddThreadReplyJob::resumePoint($store, 'k', $post, 3))->toBe([1, $post])
        ->and(AddThreadReplyJob::resumePoint(null, 'k', $post, 3))->toBe([1, $post]);

    $store->markPublished('k:reply:1', PostResult::success(Platform::X, 'reply-1', null, ['cid' => 'c1'], PostResult::STATE_PUBLISHED, 'reply'));
    $store->markPublished('k:reply:2', PostResult::success(Platform::X, 'reply-2', null, [], PostResult::STATE_PUBLISHED, 'reply'));

    [$position, $parent] = AddThreadReplyJob::resumePoint($store, 'k', $post, 3);

    expect($position)->toBe(3)->and($parent->platformPostId)->toBe('reply-2');

    $store->markPublished('k:reply:3', PostResult::success(Platform::X, 'reply-3', null, [], PostResult::STATE_PUBLISHED, 'reply'));

    expect(AddThreadReplyJob::resumePoint($store, 'k', $post, 3)[0])->toBe(4);
});

it('goes on from a recorded reply when the queue delivers its job again', function () {
    useThreading();
    $events = events();
    app(IdempotencyStore::class)->markPublished('thread-key:reply:1', PostResult::success(Platform::X, 'reply-9', null, ['n' => 9], PostResult::STATE_PUBLISHED, 'reply'));

    replyJob(1, 'post-1')->handle(app(SocialManager::class), app('events'));

    $published = of($events, ThreadReplyPublished::class);

    // Reply 1 is announced again from its record (its worker may have died
    // before announcing it), then the thread goes on.
    expect(texts())->toBe(['2/3 Two', '3/3 Three'])
        ->and(parents())->toBe(['reply-9', 'reply-1'])
        ->and(of($events, ThreadReplySkipped::class))->toBe([])
        ->and(array_map(fn ($e) => [$e->position, $e->replyId], $published))->toBe([[1, 'reply-9'], [2, 'reply-1'], [3, 'reply-2']])
        ->and($published[0]->payload)->toBe(['n' => 9, 'recovered' => true]);
});

it('records each reply with its payload, so the next one can answer it', function () {
    useThreading();

    replyJob(1, 'post-1')->handle(app(SocialManager::class), app('events'));

    $record = app(IdempotencyStore::class)->completed('thread-key:reply:2');

    expect($record?->platformPostId)->toBe('reply-2')
        ->and($record?->payload)->toBe(['n' => 2])
        ->and($record?->idKind)->toBe('reply');
});

// --- A real driver ------------------------------------------------------------

it('chains the replies on X, each answering the tweet before it', function () {
    app(SocialManager::class)->extend('x', fn () => new XTestDriver);
    $ids = ['100', '101', '102'];
    Http::fake(['api.x.com/2/tweets' => function (Request $request) use (&$ids) {
        return Http::response(['data' => ['id' => array_shift($ids), 'text' => $request['text']]], 201);
    }]);

    SocialPoster::on('x')->using(XFixtures::credentials()->values)->caption('Hello')
        ->withThread(['1/2 One', '2/2 Two'])->inlineComment()->postNow();

    $sent = array_map(fn (Request $request) => $request->data(), XFixtures::sent('/2/tweets'));

    expect($sent)->toBe([
        ['text' => 'Hello'],
        ['text' => '1/2 One', 'reply' => ['in_reply_to_tweet_id' => '100']],
        ['text' => '2/2 Two', 'reply' => ['in_reply_to_tweet_id' => '101']],
    ]);
});

// --- Review fixes ------------------------------------------------------------

it('does not check the first comment where the thread replaces it', function () {
    useThreading();
    useNoThreads();

    $results = SocialPoster::on('x', 'linkedin')->using(['x' => xCreds(), 'linkedin' => ['author' => 'urn:li:person:1', 'access_token' => 't']])
        ->caption('Hello')->withComment(str_repeat('a', 400))->withThread(['1/2', '2/2'])
        ->validate();

    // 400 characters is over the X reply limit (20 here), but that comment is never sent on X.
    expect($results['x']->passes())->toBeTrue()
        ->and($results['linkedin']->passes())->toBeTrue();

    $alone = SocialPoster::on('x')->using(xCreds())->caption('Hello')->withComment(str_repeat('a', 400))->validate()['x'];

    expect($alone->errors()->has('comment'))->toBeTrue();
});

it('sends no reply when the store cannot be read, since any could already be live', function () {
    useThreading();
    $events = events();
    app()->instance(IdempotencyStore::class, new class implements IdempotencyStore
    {
        public function completed(string $key): ?PostResult
        {
            if (str_contains($key, ':reply:')) {
                throw new \RuntimeException('Redis shard down');
            }

            return null;
        }

        public function markPublished(string $key, PostResult $result): void {}

        public function pendingState(string $key): ?array
        {
            return null;
        }

        public function markPending(string $key, array $state): void {}

        public function forget(string $key): void {}
    });

    Queue::fake();

    SocialPoster::on('x')->using(xCreds())->caption('Hello')->withThread(['1/2', '2/2'])->postNow();

    $failed = of($events, ThreadReplyFailed::class);

    // Not even queued: the dispatch could not tell where the thread stands.
    Queue::assertNotPushed(AddThreadReplyJob::class);
    expect($failed)->toHaveCount(1)
        ->and($failed[0]->exception->context['store_unreadable'])->toBeTrue();

    // A reply job that cannot read the store does not send blind either.
    replyJob(2, 'reply-1')->handle(app(SocialManager::class), app('events'));

    expect(ThreadingDriver::$replies)->toBe([])
        ->and(of($events, ThreadReplyFailed::class))->toHaveCount(2)
        ->and(of($events, ThreadReplyFailed::class)[1]->position)->toBe(2);
});

it('goes on from the reply when the worker gives up on a job whose reply was recorded', function () {
    Queue::fake();
    $events = events();
    app(IdempotencyStore::class)->markPublished('thread-key:reply:1', PostResult::success(Platform::X, 'reply-1', null, [], PostResult::STATE_PUBLISHED, 'reply'));

    replyJob(1, 'post-1')->failed(new MaxAttemptsExceededException('too many'));

    Queue::assertPushed(AddThreadReplyJob::class, fn (AddThreadReplyJob $job) => $job->position === 2 && $job->postId === 'reply-1');
    expect(of($events, ThreadReplyFailed::class))->toBe([]);

    // A job whose reply is not recorded still reports the failure.
    replyJob(2, 'reply-1')->failed(new MaxAttemptsExceededException('too many'));

    expect(of($events, ThreadReplyFailed::class))->toHaveCount(1);
});

it('queues the next reply even when a lost job left its unique lock behind', function () {
    databaseQueue();
    useThreading();
    $events = events();
    $first = replyJob(1, 'post-1');
    // The lock a lost copy of reply 2's job would have left.
    Cache::lock('laravel_unique_job:'.AddThreadReplyJob::class.':thread-key:reply:2', 7200)->get();

    dispatch($first);
    runQueue();

    expect(texts())->toBe(['1/3 One', '2/3 Two', '3/3 Three'])
        ->and(array_map(fn ($e) => $e->position, of($events, ThreadReplyPublished::class)))->toBe([1, 2, 3]);
});

it('waits the platform minimum between replies, and says so on sync when it cannot', function () {
    Queue::fake();
    useThreading();
    ThreadingDriver::$rules = new CommentRules(20, null, 45);

    SocialPoster::on('x')->using(xCreds())->caption('Hello')->withThread(['1/2', '2/2'])->postNow();

    Queue::assertPushed(AddThreadReplyJob::class, fn (AddThreadReplyJob $job) => $job->minDelay === 45 && $job->delay === 45);
});

it('reports a thread the sync queue cannot delay as ThreadReplyFailed', function () {
    useThreading();
    ThreadingDriver::$rules = new CommentRules(20, null, 500);
    $events = events();

    SocialPoster::on('x')->using(xCreds())->caption('Hello')->withThread(['1/2', '2/2'])->post();

    $failed = of($events, ThreadReplyFailed::class);

    expect(ThreadingDriver::$replies)->toBe([])
        ->and($failed)->toHaveCount(1)
        ->and($failed[0]->exception->reason)->toBe(FailureReason::Misconfigured)
        ->and(of($events, CommentFailed::class))->toBe([]);
});
