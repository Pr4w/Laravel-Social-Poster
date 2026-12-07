<?php

namespace SocialPoster\Contracts;

use SocialPoster\Exceptions\SocialPosterException;
use SocialPoster\ValueObjects\PostResult;
use SocialPoster\ValueObjects\PreparedPost;

/**
 * Drivers whose thread replies may carry media (a ThreadReply with media):
 * X, Bluesky and Threads. Such a reply is published like a post, through
 * publish() / resume(), as a reply: the post is the reply's text and media,
 * with the options threadReplyOptions() returns. Its PostResult is what the
 * next reply answers, so it must carry what the driver reads back from a
 * parent (Bluesky: uri, cid and reply_root). A driver with SupportsThreads
 * only takes text replies: validate() refuses a reply with media.
 */
interface SupportsThreadMedia extends SupportsThreads
{
    /**
     * The options that make a post answer $parent within the thread of the
     * post $context describes: the published post for the first reply, the
     * reply before it (as recorded) after that.
     *
     * @throws SocialPosterException When $parent cannot be answered.
     */
    public function threadReplyOptions(PreparedPost $context, PostResult $parent): PlatformOptions;
}
