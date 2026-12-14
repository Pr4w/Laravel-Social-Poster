<?php

namespace SocialPoster\Jobs;

use Illuminate\Container\Container;
use Illuminate\Contracts\Bus\Dispatcher as BusDispatcher;
use Illuminate\Contracts\Bus\QueueingDispatcher;
use Illuminate\Contracts\Events\Dispatcher;
use SocialPoster\Contracts\IdempotencyStore;
use SocialPoster\Contracts\SupportsThreadMedia;
use SocialPoster\Contracts\SupportsThreads;
use SocialPoster\Enums\FailureReason;
use SocialPoster\Enums\Platform;
use SocialPoster\Events\CommentSkipped;
use SocialPoster\Events\ThreadReplyFailed;
use SocialPoster\Events\ThreadReplySkipped;
use SocialPoster\Exceptions\PermanentException;
use SocialPoster\Exceptions\SocialPosterException;
use SocialPoster\SocialManager;
use SocialPoster\ValueObjects\Credentials;
use SocialPoster\ValueObjects\PostResult;
use SocialPoster\ValueObjects\PreparedPost;
use SocialPoster\ValueObjects\SocialPost;
use SocialPoster\ValueObjects\ThreadReply;
use Throwable;

/**
 * The links of a thread (->withThread()): the job that posts a reply, and
 * how the next one is queued. A reply without media is an AddThreadReplyJob
 * (posted as a comment is); one with media a PublishThreadReplyJob (published
 * as a post is). Both record the reply under the same key, so a thread
 * resumes the same way whatever its replies carry.
 *
 * @internal
 */
final class ThreadChain
{
    /** The store key reply $position of a thread is recorded under. */
    public static function replyKey(?string $key, Platform $platform, string $rootPostId, int $position): string
    {
        return $key !== null && $key !== ''
            ? AddThreadReplyJob::replyKeyFor($key, $position)
            : 'social-poster:reply:'.$platform->value.':'.$rootPostId.':'.$position;
    }

    /**
     * The job that posts reply $position of $root's thread, answering
     * $parent (the post, or the reply before it as recorded).
     *
     * @throws SocialPosterException When the reply has media and the driver takes none in a thread, or cannot answer $parent.
     */
    public static function job(
        SupportsThreads $driver,
        Platform $platform,
        SocialPost $root,
        Credentials $credentials,
        PostResult $parent,
        ?string $key,
        ?string $correlationId,
        int $position,
        string $rootPostId,
        bool $skipValidation = false,
        ?int $retryDeadline = null,
    ): AddThreadReplyJob|PublishThreadReplyJob {
        $reply = $root->threadReplies()[$position - 1] ?? new ThreadReply;
        $parentId = trim((string) $parent->platformPostId);

        if (! $reply->hasMedia()) {
            $job = new AddThreadReplyJob($platform, $parentId, $reply->text, $credentials, $root->metadata, $root, $parent, $key, $correlationId, $position, $rootPostId);
            $job->skipReplyValidation = $skipValidation;
            $job->retryDeadline = $retryDeadline;

            return $job;
        }

        if (! $driver instanceof SupportsThreadMedia) {
            throw new PermanentException(
                "Reply {$position} of the thread has media, and {$platform->value} takes none in thread replies.",
                $platform,
                FailureReason::InvalidContent,
                ['thread_media' => true],
            );
        }

        $options = $driver->threadReplyOptions(new PreparedPost($platform, $root, $credentials), $parent);

        return PublishThreadReplyJob::forReply(
            $platform,
            $reply->toPost($root->metadata, [$options]),
            $root,
            $credentials,
            $key,
            $correlationId,
            $position,
            $rootPostId,
            $parentId,
            $skipValidation,
            $parent,
            $retryDeadline,
        );
    }

    /** Run $job in this process (postNow() with inlineComment(), or a reply run inline). */
    public static function runInline(AddThreadReplyJob|PublishThreadReplyJob $job, SocialManager $platforms, Dispatcher $events): void
    {
        if ($job instanceof AddThreadReplyJob) {
            $job->handle($platforms, $events);

            return;
        }

        $job->handle($platforms, $events, Container::getInstance()->make(IdempotencyStore::class));
    }

    /**
     * Queue the reply after $position, answering $previous (reply $position
     * as recorded), or run it here when $inline. Nothing when the thread ends
     * there, or when the store already records that next reply (this is a
     * copy of a step the chain went past). A reply whose id is unknown cannot
     * be answered: ThreadReplySkipped (no_post_id). One that cannot be queued:
     * ThreadReplyFailed.
     *
     * The next reply goes straight to the queue, without the unique lock: its
     * own claim and record keep it single, and a lock a lost job left behind
     * cannot swallow the rest of the thread.
     */
    public static function next(
        Platform $platform,
        SocialPost $root,
        Credentials $credentials,
        PostResult $previous,
        ?string $key,
        ?string $correlationId,
        int $position,
        string $rootPostId,
        int $minDelay,
        bool $skipValidation,
        ?string $connection,
        ?string $queue,
        bool $inline,
        bool $delays,
        Dispatcher $events,
        ?int $retryDeadline = null,
    ): void {
        $total = count($root->thread);
        $next = $position + 1;

        if ($next > $total) {
            return;
        }

        $parentId = trim((string) $previous->platformPostId);

        if ($parentId === '') {
            self::announce($events, new ThreadReplySkipped($platform, $rootPostId, CommentSkipped::REASON_NO_POST_ID, $next, $total, $root->metadata));

            return;
        }

        try {
            if (self::recorded($key, $platform, $rootPostId, $next)) {
                return;
            }

            $platforms = Container::getInstance()->make(SocialManager::class);
            $driver = $platforms->driver($platform->value);

            if (! $driver instanceof SupportsThreads) {
                throw new PermanentException("The {$platform->value} driver has no threads.", $platform, FailureReason::Misconfigured);
            }

            $job = self::job($driver, $platform, $root, $credentials, $previous->withMetadata([]), $key, $correlationId, $next, $rootPostId, $skipValidation, $retryDeadline);
            $job->minDelay = $minDelay;
            $job->connection = $connection;
            $job->queue = $queue;

            if ($inline) {
                self::runInline($job, $platforms, $events);

                return;
            }

            $delay = max(AddThreadReplyJob::threadDelay(), $minDelay);
            $job->uniqueFor = max($job->uniqueFor, $delay + 3600);

            if ($delay > 0 && $delays) {
                $job->delay($delay);
            }

            $bus = Container::getInstance()->make(BusDispatcher::class);

            if ($bus instanceof QueueingDispatcher) {
                $bus->dispatchToQueue($job);
            } else {
                $bus->dispatch($job);
            }
        } catch (Throwable $e) {
            report($e);

            self::announce($events, new ThreadReplyFailed($platform, $rootPostId, $e instanceof SocialPosterException ? $e : new PermanentException(
                "Reply {$next} of the thread could not be queued: ".$e->getMessage(),
                $platform,
                FailureReason::Unknown,
                ['unexpected' => true, 'exception' => $e::class],
                $e,
            ), $next, $total, $root->metadata));
        }
    }

    /** Whether the store records reply $position; false when it cannot tell (the reply's job then checks itself). */
    private static function recorded(?string $key, Platform $platform, string $rootPostId, int $position): bool
    {
        try {
            return Container::getInstance()->make(IdempotencyStore::class)->completed(self::replyKey($key, $platform, $rootPostId, $position)) !== null;
        } catch (Throwable) {
            return false;
        }
    }

    private static function announce(Dispatcher $events, object $event): void
    {
        try {
            $events->dispatch($event);
        } catch (Throwable $e) {
            report($e);
        }
    }
}
