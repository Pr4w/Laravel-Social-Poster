<?php

namespace SocialPoster\ValueObjects;

use Illuminate\Contracts\Support\Arrayable;
use JsonSerializable;
use SocialPoster\Enums\FailureReason;
use SocialPoster\Enums\Platform;
use SocialPoster\Exceptions\SocialPosterException;

/**
 * Whether a platform can tag some accounts, checked before publishing
 * (PostBuilder::checkTaggable()). Usernames are lowercased, without "@".
 *
 * - $taggable: accepted by the platform.
 * - $untaggable: refused. On Instagram: a private profile or a wrong username
 *   (Meta does not say which), or a string that cannot be a username.
 * - $unknown: not checked, because a call failed for another reason ($reason
 *   and $message: a token, a limit, the network, the test image...; $error
 *   is the exception, for its context).
 * - $conclusive: nothing is unknown.
 * - $containers: test containers created. They are never published; on
 *   Instagram each expires after 24 hours and counts against the 400 an
 *   account may create a day.
 *
 * @implements Arrayable<string, mixed>
 */
final class TaggableCheck implements Arrayable, JsonSerializable
{
    public readonly bool $conclusive;

    /**
     * @param  list<string>  $taggable
     * @param  list<string>  $untaggable
     * @param  list<string>  $unknown
     */
    public function __construct(
        public readonly Platform $platform,
        public readonly array $taggable = [],
        public readonly array $untaggable = [],
        public readonly array $unknown = [],
        public readonly ?FailureReason $reason = null,
        public readonly ?string $message = null,
        public readonly int $containers = 0,
        public readonly ?SocialPosterException $error = null,
    ) {
        $this->conclusive = $unknown === [];
    }

    /**
     * Usernames as a check reports them: lowercased, without "@", once each
     * (an integer counts as its digits; other values are skipped).
     *
     * @param  array<int|string, mixed>  $names
     * @return list<string>
     */
    public static function usernames(array $names): array
    {
        $usernames = [];

        foreach ($names as $name) {
            $name = is_string($name) || is_int($name) ? strtolower(ltrim(trim((string) $name), '@')) : '';

            if ($name !== '') {
                $usernames[$name] = $name;
            }
        }

        return array_values($usernames);
    }

    /**
     * usernames(), split into those that can be an Instagram username
     * (letters, digits, "." and "_", 30 at most) and those that cannot.
     *
     * @param  array<int|string, mixed>  $names
     * @return array{0: list<string>, 1: list<string>}
     */
    public static function split(array $names): array
    {
        $valid = [];
        $invalid = [];

        foreach (self::usernames($names) as $name) {
            if (preg_match('/^[a-z0-9._]{1,30}$/', $name)) {
                $valid[] = $name;
            } else {
                $invalid[] = $name;
            }
        }

        return [$valid, $invalid];
    }

    /** True or false once checked, null when the account was not (unknown, or not asked about). */
    public function isTaggable(string $username): ?bool
    {
        $name = strtolower(ltrim(trim($username), '@'));

        return match (true) {
            in_array($name, $this->untaggable, true) => false,
            in_array($name, $this->taggable, true) => true,
            default => null,
        };
    }

    /**
     * @return array{platform: string, conclusive: bool, taggable: list<string>, untaggable: list<string>, unknown: list<string>, reason: ?string, message: ?string, containers: int}
     */
    public function toArray(): array
    {
        return [
            'platform' => $this->platform->value,
            'conclusive' => $this->conclusive,
            'taggable' => $this->taggable,
            'untaggable' => $this->untaggable,
            'unknown' => $this->unknown,
            'reason' => $this->reason?->value,
            'message' => $this->message,
            'containers' => $this->containers,
        ];
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
