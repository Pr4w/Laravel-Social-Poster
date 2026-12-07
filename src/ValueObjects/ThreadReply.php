<?php

namespace SocialPoster\ValueObjects;

use InvalidArgumentException;
use SocialPoster\Contracts\PlatformOptions;

/**
 * One reply of a thread (->withThread()) that carries media, or text only:
 *
 *   ->withThread([
 *       '1/3 Text only',
 *       ThreadReply::make('2/3 With a picture', 'storage/app/public/chart.png'),
 *       ThreadReply::make('3/3 With two', Media::fromDisk('public', 'a.jpg'), Media::fromDisk('public', 'b.jpg')),
 *   ])
 *
 * A plain string is a reply without media. A reply with media is published
 * like a post (the platform's media rules, uploads and processing), as a
 * reply to the one before it; one without media goes out as a comment does.
 */
final class ThreadReply
{
    /**
     * @param  list<Media>  $media
     *
     * @throws InvalidArgumentException When $media holds anything but Media, or is not a list.
     */
    public function __construct(
        public readonly string $text = '',
        public readonly array $media = [],
    ) {
        if (! array_is_list($media)) {
            throw new InvalidArgumentException('ThreadReply media must be a list, in order.');
        }

        foreach ($media as $item) {
            if (! $item instanceof Media) {
                throw new InvalidArgumentException('ThreadReply media must be '.Media::class.' objects, got '.get_debug_type($item).'.');
            }
        }
    }

    /** A reply with its text and media; a path or URL is typed as ->media() does (Media::guess()). */
    public static function make(string $text = '', string|Media ...$media): self
    {
        return new self($text, array_map(
            static fn (string|Media $item): Media => $item instanceof Media ? $item : Media::guess($item),
            array_values($media),
        ));
    }

    /** A thread entry as a ThreadReply: a string is a reply without media. */
    public static function from(string|self $reply): self
    {
        return $reply instanceof self ? $reply : new self($reply);
    }

    /** @return array{text: string, media: list<Media>} */
    public function __serialize(): array
    {
        return ['text' => $this->text, 'media' => $this->media];
    }

    /**
     * Defaults for what a payload lacks, so a reply queued by an older
     * version still unserializes when this class grows.
     *
     * @param  array<string, mixed>  $data
     */
    public function __unserialize(array $data): void
    {
        $this->text = is_string($data['text'] ?? null) ? $data['text'] : '';
        $this->media = is_array($data['media'] ?? null)
            ? array_values(array_filter($data['media'], static fn ($item) => $item instanceof Media))
            : [];
    }

    public function hasMedia(): bool
    {
        return $this->media !== [];
    }

    /**
     * The post that publishes this reply: its text as the caption (none when
     * blank) and its media.
     *
     * @param  array<string, mixed>  $metadata
     * @param  list<PlatformOptions>  $platformOptions
     */
    public function toPost(array $metadata = [], array $platformOptions = []): SocialPost
    {
        return new SocialPost(
            $this->media,
            trim($this->text) !== '' ? $this->text : null,
            null,
            null,
            $metadata,
            null,
            $platformOptions,
        );
    }
}
