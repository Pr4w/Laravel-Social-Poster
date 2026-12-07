<?php

namespace SocialPoster\Jobs;

use Illuminate\Container\Container;
use Illuminate\Contracts\Bus\Dispatcher as BusDispatcher;
use Illuminate\Contracts\Bus\QueueingDispatcher;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Queue\Jobs\SyncJob;
use SocialPoster\Contracts\IdempotencyStore;
use SocialPoster\Enums\FailureReason;
use SocialPoster\Enums\Platform;
use SocialPoster\Events\CommentSkipped;
use SocialPoster\Events\ThreadReplyFailed;
use SocialPoster\Events\ThreadReplyPublished;
use SocialPoster\Events\ThreadReplySkipped;
use SocialPoster\Exceptions\PermanentException;
use SocialPoster\Exceptions\SocialPosterException;
use SocialPoster\SocialManager;
use SocialPoster\ValueObjects\CommentResult;
use SocialPoster\ValueObjects\Credentials;
use SocialPoster\ValueObjects\PostResult;
use SocialPoster\ValueObjects\SocialPost;
use Throwable;

/**
 * Adds one reply of a thread (->withThread()), then queues the next one. A
 * thread of five replies is five of these jobs, each replying to the one
 * before it (the first to the post).
 *
 * Each reply is its own step, with everything a first comment has
 * (AddFirstCommentJob): its retries, its run lock, its "sent" marker and the
 * driver's lookup in a recovery, and its own store record
 * ('{key}:reply:{position}'). So a reply that fails is retried alone, and a
 * reply never goes out twice:
 *
 * - a reply that gives up reports ThreadReplyFailed and the thread stops
 *   there; the replies before it stay;
 * - a publish dispatched again with the same idempotency key resumes the
 *   thread at the first reply the store does not record (resumePoint()),
 *   never at the first one;
 * - a job the queue delivers again after its reply was recorded (its worker
 *   died before queueing the next one) finds the record, reports the reply
 *   again (ThreadReplyPublished, payload recovered) and goes on from it; so
 *   does a worker that gives up on such a job (failed());
 * - when the store cannot be read, the reply is not sent blind: the job
 *   retries later, and its last attempt reports ThreadReplyFailed.
 *
 * The next reply is queued without the unique lock (the run lock and the
 * store record keep it single), so a lock left behind by a lost job cannot
 * swallow it. The first reply of a dispatch keeps the unique lock, so a
 * publish sent again while the thread is queued adds no second chain.
 *
 * Events: ThreadReplyPublished per reply, ThreadReplyFailed or
 * ThreadReplySkipped when the thread stops early. Not the Comment* events.
 */
class AddThreadReplyJob extends AddFirstCommentJob
{
    /** This reply's place in the thread, from 1. */
    public int $position = 1;

    /** The published post the thread hangs under. */
    public string $rootPostId = '';

    /** The platform's minimum seconds between two replies (CommentRules::$minDelaySeconds). */
    public int $minDelay = 0;

    /**
     * @param  string  $parentId  What this reply answers: the post for the first reply, the previous reply after that.
     * @param  array<string, mixed>  $metadata
     */
    public function __construct(
        Platform $platform,
        string $parentId,
        string $text,
        Credentials $credentials,
        array $metadata,
        SocialPost $post,
        PostResult $parent,
        ?string $idempotencyKey,
        ?string $correlationId,
        int $position,
        string $rootPostId,
    ) {
        parent::__construct($platform, $parentId, $text, $credentials, $metadata, $post, $parent, $idempotencyKey, $correlationId);

        $this->position = max(1, $position);
        $this->rootPostId = $rootPostId;
    }

    /** The store key reply $position of a publish's thread is recorded under. */
    public static function replyKeyFor(string $idempotencyKey, int $position): string
    {
        return $idempotencyKey.':reply:'.$position;
    }

    /**
     * Where a thread starts or resumes: the first reply the store does not
     * record, with what it answers (the post, or the recorded reply before
     * it). [$total + 1, last record] when every reply is recorded; [1, post]
     * without a key or a store. Null when the store cannot be read: nothing
     * may then be sent, since any reply could already be live.
     *
     * @return array{0: int, 1: PostResult}|null
     */
    public static function resumePoint(?IdempotencyStore $store, ?string $key, PostResult $post, int $total): ?array
    {
        $parent = $post;

        if ($store === null || $key === null || $key === '') {
            return [1, $parent];
        }

        for ($position = 1; $position <= $total; $position++) {
            try {
                $record = $store->completed(static::replyKeyFor($key, $position));
            } catch (Throwable $e) {
                report($e);

                return null;
            }

            if ($record === null) {
                return [$position, $parent];
            }

            $parent = $record;
        }

        return [$total + 1, $parent];
    }

    public function commentKey(): string
    {
        return $this->idempotencyKey !== null
            ? static::replyKeyFor($this->idempotencyKey, $this->position)
            : 'social-poster:reply:'.$this->platform->value.':'.$this->rootPostId.':'.$this->position;
    }

    /** @return list<string> */
    public function tags(): array
    {
        return ['social-poster', 'social-poster:thread', 'social-poster:'.$this->platform->value];
    }

    /** The number of replies in the thread. */
    public function total(): int
    {
        return count($this->post->thread ?? []);
    }

    protected function subject(): string
    {
        return "reply {$this->position} of {$this->total()} of the thread";
    }

    protected function recordKind(): string
    {
        return 'reply';
    }

    protected function publishedEvent(CommentResult $result): object
    {
        return new ThreadReplyPublished(
            $this->platform,
            $this->rootPostId,
            $result->id,
            $this->position,
            $this->total(),
            $this->postId,
            $this->metadata,
            $result->url,
            $result->payload,
        );
    }

    protected function failedEvent(SocialPosterException $e): object
    {
        return new ThreadReplyFailed($this->platform, $this->rootPostId, $e, $this->position, $this->total(), $this->metadata, max(1, (int) $this->attempts()));
    }

    protected function skippedEvent(string $reason, ?string $postId): object
    {
        return new ThreadReplySkipped($this->platform, $this->rootPostId, $reason, $this->position, $this->total(), $this->metadata);
    }

    protected function afterPublished(PostResult $record, SocialManager $platforms, Dispatcher $events): void
    {
        $this->queueNext($record, $platforms, $events);
    }

    /**
     * A redelivered job whose reply was recorded (its worker died before it
     * announced the reply or queued the next one): announce it from the
     * record, flagged recovered, and go on from it.
     */
    protected function alreadyDone(PostResult $record, SocialManager $platforms, Dispatcher $events): void
    {
        $this->announce($events, $this->publishedEvent(new CommentResult(
            $record->platformPostId,
            $record->url,
            $record->payload + ['recovered' => true],
        )));

        $this->queueNext($record, $platforms, $events);
    }

    /** Never sent blind: any reply could already be live. */
    protected function proceedWithoutStore(): bool
    {
        return false;
    }

    /**
     * The worker gave up on this job. When its reply is recorded, the thread
     * goes on from it instead of stopping without a word; otherwise the
     * failure is reported (ThreadReplyFailed).
     */
    public function failed(?Throwable $e = null): void
    {
        if (! $e instanceof SocialPosterException) {
            try {
                $record = $this->store()?->completed($this->commentKey());
            } catch (Throwable $inner) {
                report($inner);
                $record = null;
            }

            if ($record !== null) {
                try {
                    $container = Container::getInstance();
                    // Queued, not run here: a worker's failure handler is no place for a platform call.
                    $this->queueNext($record, $container->make(SocialManager::class), $container->make(Dispatcher::class), false);
                } catch (Throwable $inner) {
                    report($inner);
                }

                return;
            }
        }

        parent::failed($e);
    }

    /**
     * Queue the next reply, answering $previous (this reply, as recorded).
     * Run in-process when this one was (postNow() with inlineComment()). A
     * reply whose id is unknown (recovered from a duplicate refusal) cannot
     * be answered: the thread stops with ThreadReplySkipped (no_post_id).
     */
    protected function queueNext(PostResult $previous, SocialManager $platforms, Dispatcher $events, ?bool $inline = null): void
    {
        $inline ??= $this->job === null;

        $thread = $this->post->thread ?? [];
        $position = $this->position + 1;

        if ($position > count($thread)) {
            return;
        }

        $parentId = trim((string) $previous->platformPostId);

        if ($parentId === '') {
            $this->announce($events, new ThreadReplySkipped($this->platform, $this->rootPostId, CommentSkipped::REASON_NO_POST_ID, $position, count($thread), $this->metadata));

            return;
        }

        try {
            $next = new self(
                $this->platform,
                $parentId,
                $thread[$position - 1],
                $this->credentials,
                $this->metadata,
                $this->post ?? new SocialPost,
                $previous->withMetadata([]),
                $this->idempotencyKey,
                $this->correlationId,
                $position,
                $this->rootPostId,
            );

            $next->connection = $this->connection;
            $next->queue = $this->queue;
            $next->minDelay = $this->minDelay;

            if ($inline) {
                $next->handle($platforms, $events);

                return;
            }

            $delay = max(static::threadDelay(), $this->minDelay);
            $next->uniqueFor = max($next->uniqueFor, $delay + 3600);

            if ($delay > 0 && ! $this->job instanceof SyncJob) {
                $next->delay($delay);
            }

            // Straight to the queue, without the unique lock: the run lock and
            // the store record keep the reply single, and a lock a lost job
            // left behind cannot swallow the rest of the thread.
            $bus = Container::getInstance()->make(BusDispatcher::class);

            if ($bus instanceof QueueingDispatcher) {
                $bus->dispatchToQueue($next);
            } else {
                $bus->dispatch($next);
            }
        } catch (Throwable $e) {
            report($e);

            $this->announce($events, new ThreadReplyFailed($this->platform, $this->rootPostId, new PermanentException(
                "Reply {$position} of the thread could not be queued: ".$e->getMessage(),
                $this->platform,
                FailureReason::Unknown,
                ['unexpected' => true, 'exception' => $e::class],
                $e,
            ), $position, count($thread), $this->metadata));
        }
    }

    /** Seconds between two replies (and before the first): social.thread_delay. */
    public static function threadDelay(): int
    {
        $delay = static::config()('social.thread_delay', 0);

        return is_numeric($delay) ? max(0, (int) $delay) : 0;
    }

    protected function announce(Dispatcher $events, object $event): void
    {
        try {
            $events->dispatch($event);
        } catch (Throwable $e) {
            report($e);
        }
    }
}
