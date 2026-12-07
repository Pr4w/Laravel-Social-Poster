<?php

namespace SocialPoster\Events;

use SocialPoster\Enums\Platform;
use SocialPoster\Exceptions\SocialPosterException;

/**
 * A reply of a thread could not be added after its retries. The thread stops
 * there: the replies before it stay, the ones after it are not sent. Nothing
 * is posted again: a publish dispatched again with the same idempotency key
 * resumes the thread at this reply.
 */
class ThreadReplyFailed
{
    use SerializesForQueue;

    /**
     * @param  string  $postId  The published post the thread hangs under.
     * @param  int  $position  The reply that failed (1-based); later ones were not sent.
     * @param  array<string, mixed>  $metadata  Caller correlation data from ->withMetadata().
     * @param  int  $attempt  Attempt (1-based) of the reply job that gave up.
     */
    public function __construct(
        public readonly Platform $platform,
        public readonly string $postId,
        public readonly SocialPosterException $exception,
        public readonly int $position,
        public readonly int $total,
        public readonly array $metadata = [],
        public readonly int $attempt = 1,
    ) {}

    /**
     * A serialisable, JSON-safe summary of the failure (platform, reason,
     * category, message, class, context reduced to plain values).
     *
     * @return array{platform: ?string, reason: string, category: string, message: string, class: string, context: array<string, mixed>}
     */
    public function errorSummary(): array
    {
        return QueueSafe::summary($this->exception, $this->platform);
    }
}
