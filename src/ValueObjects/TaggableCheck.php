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
 * Per role, $userTags and $collaborators map each account asked about to
 * true (accepted), false (refused) or null (not settled). An account can be
 * accepted as a user tag and refused as a collaborator (Instagram 2207066).
 *
 * Over both roles:
 * - $taggable: accepted in every role it was asked for.
 * - $untaggable: refused in at least one. On Instagram: a private profile or
 *   a wrong username, an account that cannot be tagged on this media (often
 *   as a collaborator), or a string that cannot be a username.
 * - $unknown: neither, because a call failed for another reason ($reason
 *   and $message: a token, a limit, the network, the test image...; $error
 *   is the exception, for its context).
 * - $conclusive: every answer is settled, in every role. An account refused
 *   in one role whose other role could not be checked is untaggable, yet the
 *   check is not conclusive and keeps the reason.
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
     * @param  array<array-key, ?bool>  $userTags
     * @param  array<array-key, ?bool>  $collaborators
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
        public readonly array $userTags = [],
        public readonly array $collaborators = [],
    ) {
        $this->conclusive = $unknown === [] && ! in_array(null, $userTags, true) && ! in_array(null, $collaborators, true);
    }

    /**
     * The check from its per-role answers: the lists over both roles are
     * derived, and $error is kept only while an answer is not settled.
     *
     * @param  array<array-key, ?bool>  $userTags
     * @param  array<array-key, ?bool>  $collaborators
     */
    public static function fromRoles(Platform $platform, array $userTags, array $collaborators, int $containers = 0, ?SocialPosterException $error = null): self
    {
        $taggable = [];
        $untaggable = [];
        $unknown = [];

        foreach (array_unique(array_merge(array_keys($userTags), array_keys($collaborators))) as $name) {
            $name = (string) $name;
            $answers = array_merge(
                array_key_exists($name, $userTags) ? [$userTags[$name]] : [],
                array_key_exists($name, $collaborators) ? [$collaborators[$name]] : [],
            );

            if (in_array(false, $answers, true)) {
                $untaggable[] = $name;
            } elseif (! in_array(null, $answers, true)) {
                $taggable[] = $name;
            } else {
                $unknown[] = $name;
            }
        }

        $open = $unknown !== [] || in_array(null, $userTags, true) || in_array(null, $collaborators, true);
        $error = $open ? $error : null;

        return new self($platform, $taggable, $untaggable, $unknown, $error?->reason, $error?->getMessage(), $containers, $error, $userTags, $collaborators);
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

        return array_map('strval', array_values($usernames));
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

    /** Over both roles: true or false once settled, null when not (unknown, or not asked about). */
    public function isTaggable(string $username): ?bool
    {
        $name = $this->normalise($username);

        return match (true) {
            in_array($name, $this->untaggable, true) => false,
            in_array($name, $this->taggable, true) => true,
            default => null,
        };
    }

    /** As a user tag: true, false, or null when not settled or not asked about. */
    public function asUserTag(string $username): ?bool
    {
        return $this->userTags[$this->normalise($username)] ?? null;
    }

    /** As a collaborator: true, false, or null when not settled or not asked about. */
    public function asCollaborator(string $username): ?bool
    {
        return $this->collaborators[$this->normalise($username)] ?? null;
    }

    /**
     * @return array{platform: string, conclusive: bool, taggable: list<string>, untaggable: list<string>, unknown: list<string>, user_tags: array<array-key, ?bool>, collaborators: array<array-key, ?bool>, reason: ?string, message: ?string, containers: int}
     */
    public function toArray(): array
    {
        return [
            'platform' => $this->platform->value,
            'conclusive' => $this->conclusive,
            'taggable' => $this->taggable,
            'untaggable' => $this->untaggable,
            'unknown' => $this->unknown,
            'user_tags' => $this->userTags,
            'collaborators' => $this->collaborators,
            'reason' => $this->reason?->value,
            'message' => $this->message,
            'containers' => $this->containers,
        ];
    }

    /**
     * toArray(), with the per-role maps as JSON objects even when empty or
     * keyed by numeric usernames.
     *
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return array_replace($this->toArray(), [
            'user_tags' => (object) $this->userTags,
            'collaborators' => (object) $this->collaborators,
        ]);
    }

    private function normalise(string $username): string
    {
        return strtolower(ltrim(trim($username), '@'));
    }
}
