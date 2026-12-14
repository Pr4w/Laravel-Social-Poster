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
     * result, never an exception: any other failure leaves the accounts it
     * kept from being checked in TaggableCheck::$unknown, with its reason.
     *
     * @param  list<string>  $userTags
     * @param  list<string>  $collaborators
     */
    public function checkTaggable(PreparedPost $context, array $userTags, array $collaborators): TaggableCheck;
}
