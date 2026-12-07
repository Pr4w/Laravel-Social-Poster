<?php

namespace SocialPoster\Events;

use SocialPoster\Enums\Platform;

/**
 * A thread (->withThread()) stopped without an error, at $position (1-based):
 * that reply and the ones after it were not sent. $reason is one of the
 * CommentSkipped::REASON_* constants:
 *
 * - unsupported: the platform has no threads (position 1);
 * - story, scheduled, missing_scope, account_mismatch: as for a first comment
 *   (position 1);
 * - empty: this reply is blank;
 * - no_post_id: the post, or the reply before this one, has no known id to
 *   reply to (a reply recovered without its id, when the platform could not
 *   be searched for it);
 * - post_deleted: the post or the reply this one answers was deleted;
 * - already_done: the exception to "stopped": at dispatch, every reply was
 *   already added by an earlier run, and $position is the last one.
 */
class ThreadReplySkipped
{
    use SerializesForQueue;

    /**
     * @param  ?string  $postId  The published post the thread hangs under, null when there is none.
     * @param  array<string, mixed>  $metadata  Caller correlation data from ->withMetadata().
     */
    public function __construct(
        public readonly Platform $platform,
        public readonly ?string $postId,
        public readonly string $reason,
        public readonly int $position,
        public readonly int $total,
        public readonly array $metadata = [],
    ) {}
}
