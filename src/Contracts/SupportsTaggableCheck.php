<?php

namespace SocialPoster\Contracts;

use SocialPoster\ValueObjects\PreparedPost;
use SocialPoster\ValueObjects\TaggableCheck;

/**
 * Drivers that can check, before publishing, whether accounts can be tagged
 * (PostBuilder::checkTaggable()). Nothing is published and no event fires.
 */
interface SupportsTaggableCheck
{
    /**
     * Check $userTags (people tagged on the media) and $collaborators. The
     * context's first media is an image the platform can download, used for
     * the test; its credentials are already resolved. A refused account is a
     * result, never an exception: any other failure leaves the answers it
     * kept from being settled null, with its reason.
     *
     * Return per-role answers (TaggableCheck::fromRoles(), or the $userTags
     * and $collaborators maps). An account missing from them is read from
     * the $taggable, $untaggable and $unknown lists, as 1.6.0 drivers return.
     *
     * @param  list<string>  $userTags
     * @param  list<string>  $collaborators
     */
    public function checkTaggable(PreparedPost $context, array $userTags, array $collaborators): TaggableCheck;
}
