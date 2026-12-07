<?php

namespace SocialPoster\Events;

use SocialPoster\Enums\Platform;

/**
 * One reply of a thread (->withThread()) was added. $position is 1-based; the
 * thread is complete when $position equals $total.
 */
class ThreadReplyPublished
{
    use SerializesForQueue;

    /**
     * @param  string  $postId  The published post the thread hangs under.
     * @param  ?string  $replyId  The reply's id, null when the platform did not return one (the thread then stops: ThreadReplySkipped no_post_id).
     * @param  string  $parentId  What this reply answers: the post for the first reply, the previous reply after that.
     * @param  array<string, mixed>  $metadata  Caller correlation data from ->withMetadata().
     * @param  array<string, mixed>  $payload  Extra platform data (e.g. the Bluesky uri, cid and thread root).
     */
    public function __construct(
        public readonly Platform $platform,
        public readonly string $postId,
        public readonly ?string $replyId,
        public readonly int $position,
        public readonly int $total,
        public readonly string $parentId,
        public readonly array $metadata = [],
        public readonly ?string $url = null,
        public readonly array $payload = [],
    ) {}

    /** Whether this was the thread's last reply. */
    public function isLast(): bool
    {
        return $this->position >= $this->total;
    }
}
