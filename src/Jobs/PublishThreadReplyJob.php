<?php

namespace SocialPoster\Jobs;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Queue\Jobs\SyncJob;
use SocialPoster\Contracts\AtomicIdempotencyStore;
use SocialPoster\Contracts\IdempotencyStore;
use SocialPoster\Contracts\SocialPlatform;
use SocialPoster\Contracts\SupportsFirstComment;
use SocialPoster\Enums\Platform;
use SocialPoster\Events\CommentFailed;
use SocialPoster\Events\CommentSkipped;
use SocialPoster\Events\PostDeduplicated;
use SocialPoster\Events\PostFailed;
use SocialPoster\Events\PostProcessing;
use SocialPoster\Events\PostPublished;
use SocialPoster\Events\PostRetrying;
use SocialPoster\Events\ThreadReplyFailed;
use SocialPoster\Events\ThreadReplyPublished;
use SocialPoster\Events\ThreadReplySkipped;
use SocialPoster\Exceptions\SocialPosterException;
use SocialPoster\ValueObjects\Credentials;
use SocialPoster\ValueObjects\Pending;
use SocialPoster\ValueObjects\PostResult;
use SocialPoster\ValueObjects\PreparedPost;
use SocialPoster\ValueObjects\SocialPost;
use Throwable;

/**
 * Publishes one reply of a thread that carries media (a ThreadReply with
 * media), then queues the next reply. The reply is published as a post is,
 * through this job's parent: the driver's publish() / resume() steps (media
 * uploads, the platform's processing, its continuations), the claim on the
 * key, the commit-phase recovery that looks a lost create up before sending
 * it again, and the record. Its key is the reply's ('{key}:reply:{position}',
 * ThreadChain::replyKey()), the one a reply without media is recorded under,
 * so a thread resumes the same way whatever its replies carry:
 *
 * - a reply that fails is retried alone (its own steps and tries); when it
 *   gives up, ThreadReplyFailed and the thread stops there, the replies
 *   before it untouched;
 * - one that may have gone out (possibly_published) keeps its key 'failed':
 *   a publish dispatched again with the same key reopens it as reconcile()
 *   would, so the driver looks for it on the platform before creating it
 *   again; without a state to recover from, it stops there (OutcomeUnknown);
 * - a run the queue delivers again after the reply was recorded announces it
 *   again (ThreadReplyPublished, payload recovered) and goes on.
 *
 * The post's own events would be mistaken for the post's: PostFailed becomes
 * ThreadReplyFailed, PostPublished ThreadReplyPublished, and PostProcessing,
 * PostRetrying and PostDeduplicated are not sent. CredentialsRejected is.
 */
class PublishThreadReplyJob extends PublishToConnectionJob
{
    /** This reply's place in the thread, from 1. */
    public int $position = 1;

    /** The published post the thread hangs under. */
    public string $rootPostId = '';

    /** What this reply answers: the post for the first reply, the reply before it after that. */
    public string $parentId = '';

    /** That parent, as published or recorded (what the driver's comment rules are asked about). */
    public ?PostResult $parent = null;

    /** The post whose thread this is (its replies, metadata and options). */
    public ?SocialPost $root = null;

    /** The idempotency key of the post's publish; the replies' keys derive from it. */
    public ?string $rootKey = null;

    /** The platform's minimum seconds between two replies (CommentRules::$minDelaySeconds). */
    public int $minDelay = 0;

    /** The post was dispatched without validation (withoutValidation()): so are its replies. */
    public bool $skipReplyValidation = false;

    /**
     * The job for reply $position of $root's thread: $reply is the post that
     * publishes it (ThreadReply::toPost(), with the driver's reply options).
     */
    public static function forReply(
        Platform $platform,
        SocialPost $reply,
        SocialPost $root,
        Credentials $credentials,
        ?string $key,
        ?string $correlationId,
        int $position,
        string $rootPostId,
        string $parentId,
        bool $skipValidation = false,
        ?PostResult $parent = null,
        ?int $retryDeadline = null,
    ): static {
        $job = new static(
            $platform,
            $reply,
            $credentials,
            $skipValidation,
            null,
            0,
            $correlationId,
            ThreadChain::replyKey($key, $platform, $rootPostId, $position),
        );

        $job->position = max(1, $position);
        $job->rootPostId = $rootPostId;
        $job->parentId = $parentId;
        $job->parent = $parent;
        // The post's window: the thread's replies retry until it ends too.
        $job->retryDeadline = $retryDeadline;
        $job->root = $root;
        $job->rootKey = $key !== null && $key !== '' ? $key : null;
        $job->skipReplyValidation = $skipValidation;

        return $job;
    }

    /** The number of replies in the thread. */
    public function total(): int
    {
        return count($this->root->thread ?? []);
    }

    /** @return list<string> */
    public function tags(): array
    {
        return [...parent::tags(), 'social-poster:thread'];
    }

    /**
     * The first step of the reply. As a reply without media would be, it is
     * skipped when the driver's comment rules say so (a missing scope such as
     * Threads' threads_manage_replies, a story): ThreadReplySkipped, and the
     * thread stops. And a reply an earlier dispatch left 'failed' with an
     * unknown outcome is reopened as Poster::reconcile() reopens a post: its
     * create step runs as a recovery, so the driver looks for it on the
     * platform before creating it again. Without a state to recover from it
     * stays refused (OutcomeUnknown).
     */
    protected function runStep(SocialPlatform $driver, IdempotencyStore $store, string $key): void
    {
        if (! $this->isContinuation() && ! $this->recordedIn($store, $key)) {
            $reason = $this->skipReason($driver);

            if ($reason !== null) {
                $this->safeDispatch(new ThreadReplySkipped($this->platform, $this->rootPostId, $reason, $this->position, $this->total(), $this->post->metadata));

                return;
            }

            if ($store instanceof AtomicIdempotencyStore) {
                $this->reopenUnknownOutcome($store, $key);
            }
        }

        parent::runStep($driver, $store, $key);
    }

    /** Whether the store records this reply; false when it cannot tell (runStep() reads it again). */
    protected function recordedIn(IdempotencyStore $store, string $key): bool
    {
        try {
            return $store->completed($key) !== null;
        } catch (Throwable) {
            return false;
        }
    }

    /** Why the driver's comment rules skip this reply (CommentSkipped::REASON_*), or null. */
    protected function skipReason(SocialPlatform $driver): ?string
    {
        if (! $driver instanceof SupportsFirstComment) {
            return null;
        }

        try {
            $credentials = $this->resolveCredentials();
            $rules = $driver->commentRules(new PreparedPost($this->platform, $this->root ?? new SocialPost, $credentials), $this->parent);
        } catch (Throwable) {
            // The publish reports it (credentials) or goes on (the rules are advisory here).
            return null;
        }

        return $rules === null ? CommentSkipped::REASON_STORY : $rules->skipReason($credentials);
    }

    /** A 'failed' row with a recoverable state becomes 'committing' (or 'pending') again, as reconcile() does. */
    protected function reopenUnknownOutcome(AtomicIdempotencyStore $store, string $key): void
    {
        try {
            if ($store->status($key) !== AtomicIdempotencyStore::STATUS_FAILED || ! method_exists($store, 'record')) {
                return;
            }

            $record = $store->record($key);
            $state = is_array($record) && is_array($record['state'] ?? null) ? $record['state'] : null;

            if ($state === null || Pending::withoutReservedKeys($state) === []) {
                return;
            }

            // A fresh wait window: the old clock already ran out.
            unset($state['_deadline'], $state[Pending::STARTED_AT]);

            if ((bool) ($state['_commits'] ?? false)) {
                $store->markCommitting($key, $state);
            } else {
                $store->markPending($key, $state);
            }
        } catch (Throwable $e) {
            $this->reportQuietly($e);
        }
    }

    /**
     * The reply is live (or was already recorded): record it, announce it,
     * and queue the next one. Never the post's first comment or thread.
     */
    protected function complete(SocialPlatform $driver, PostResult $result, bool $replayed): void
    {
        if (! $replayed) {
            try {
                $this->store()->markPublished($this->key(), $result);
            } catch (Throwable $e) {
                $this->reportQuietly($e);
            }
        }

        $this->releaseLease();
        $this->cleanupMedia();

        $this->safeDispatch(new ThreadReplyPublished(
            $this->platform,
            $this->rootPostId,
            $result->platformPostId,
            $this->position,
            $this->total(),
            $this->parentId,
            $this->post->metadata,
            $result->url,
            $replayed ? $result->payload + ['recovered' => true] : $result->payload,
        ));

        $this->queueNext($result, $this->events());
    }

    /**
     * The worker gave up on this job. When its reply is recorded, the thread
     * goes on from it (unless another run of this step already moved it on)
     * instead of stopping without a word; otherwise the failure is reported
     * (ThreadReplyFailed).
     */
    public function failed(?Throwable $e = null): void
    {
        if (! $e instanceof SocialPosterException) {
            try {
                $record = $this->resolveStore()?->completed($this->idempotencyKey());
            } catch (Throwable $inner) {
                $this->reportQuietly($inner);
                $record = null;
            }

            if ($record !== null) {
                if (! $this->stepHandedOver()) {
                    // Queued, not run here: a worker's failure handler is no place for a platform call.
                    $this->queueNext($record, $this->events(), false);
                }

                return;
            }
        }

        parent::failed($e);
    }

    /**
     * No v1.0 record to adopt: '{correlationId}:{platform}' would be the
     * post's own, never a reply's.
     */
    protected function legacyRecord(IdempotencyStore $store, string $key): ?PostResult
    {
        return null;
    }

    /** Copies of this job for its next steps keep the thread. */
    protected function replicate(array $overrides = []): static
    {
        $next = parent::replicate($overrides);

        $next->position = $this->position;
        $next->rootPostId = $this->rootPostId;
        $next->parentId = $this->parentId;
        $next->parent = $this->parent;
        $next->root = $this->root;
        $next->rootKey = $this->rootKey;
        $next->minDelay = $this->minDelay;
        $next->skipReplyValidation = $this->skipReplyValidation;

        return $next;
    }

    /** The post's events, as the thread's. */
    protected function safeDispatch(object $event, ?Dispatcher $events = null): void
    {
        if ($event instanceof PostFailed) {
            $event = new ThreadReplyFailed(
                $this->platform,
                $this->rootPostId,
                $event->exception,
                $this->position,
                $this->total(),
                $this->post->metadata,
                $event->attempt,
            );
        }

        if ($event instanceof PostPublished
            || $event instanceof PostProcessing
            || $event instanceof PostRetrying
            || $event instanceof PostDeduplicated
            || $event instanceof CommentFailed
            || $event instanceof CommentSkipped) {
            return;
        }

        parent::safeDispatch($event, $events);
    }

    /** Queue the next reply (or run it here, when this one ran in-process). */
    protected function queueNext(PostResult $previous, Dispatcher $events, ?bool $inline = null): void
    {
        ThreadChain::next(
            $this->platform,
            $this->root ?? new SocialPost,
            $this->credentials,
            $previous,
            $this->rootKey,
            $this->correlationId,
            $this->position,
            $this->rootPostId,
            $this->minDelay,
            $this->skipReplyValidation,
            $this->connection,
            $this->queue,
            $inline ?? $this->job === null,
            ! $this->job instanceof SyncJob,
            $events,
            $this->retryDeadline,
        );
    }
}
