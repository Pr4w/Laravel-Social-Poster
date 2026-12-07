<?php

namespace SocialPoster\Contracts;

/**
 * Drivers that can chain replies under a post they just published, as a
 * thread ("1/5", "2/5"...): X, Bluesky and Threads. ->withThread() takes
 * effect only on drivers implementing this; others report ThreadReplySkipped
 * (unsupported) and publish the post alone.
 *
 * Each reply goes through addFirstComment() under the CommentRules of
 * commentRules(), as a first comment does. The first reply's $parent is the
 * published post; every later reply's $parent is the reply before it, a
 * PostResult built from that reply's CommentResult (its id, url and payload).
 * A driver that needs more than the id to reply (Bluesky: the thread root)
 * puts it in the CommentResult payload, and reads it back from the parent.
 *
 * That is for replies without media; a driver that also takes replies with
 * media implements SupportsThreadMedia.
 */
interface SupportsThreads extends SupportsFirstComment {}
