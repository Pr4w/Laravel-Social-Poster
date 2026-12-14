<?php

namespace SocialPoster\Gateways;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;
use SocialPoster\Contracts\MediaGateway;
use SocialPoster\Exceptions\TemporaryException;
use SocialPoster\ValueObjects\Media;
use SocialPoster\ValueObjects\SocialPost;
use SocialPoster\ValueObjects\ThreadReply;
use Throwable;

/**
 * One copy of each remote media of a publish, made at its fresh step and
 * kept for as long as the publish can still be retried (social.retry_for,
 * ->retryUntil()). A signed URL that expires within the hour (a Notion or S3
 * link) is then fetched once: every later try, restart and continuation of
 * that publish, and its thread replies, use the copy.
 *
 * pin() makes the copies and returns a map (source => copy) that the job
 * carries from step to step; apply() rebuilds the post from it without any
 * I/O, so a status poll never needs the disk. A media that cannot be copied
 * (a download that times out, a disk that refuses the write) keeps its
 * source, as without a window: copying never fails a publish.
 *
 * Copies go to social.media.pin_disk, by default the rehost disk of
 * FilesystemMediaGateway, which serves them by URL to the platforms that
 * fetch media. A media is copied only where the disk gives an absolute URL
 * the gateway can hand out; FilesystemMediaGateway with rehost 'never' and
 * other gateways without social.media.pin_disk copy nothing. They live under
 * '{rehost_prefix}/pinned/{sha1 of the idempotency key}/p-{sha1 of the
 * source}.{ext}', written under a temporary name and moved into place once
 * complete. The directory's 'expires' file holds the window's end plus
 * MARGIN; `social-poster:prune-temp` deletes the directory once it has
 * passed, never before. Thumbnails and covers set in platform options are
 * not copied.
 */
final class MediaPins
{
    public const DIRECTORY = 'pinned';

    public const MANIFEST = 'expires';

    /** Kept this long past the last possible try: a platform may fetch a URL after the publish returned, and reconcile() may resume it. */
    public const MARGIN = 86400;

    /** A directory without a readable manifest is kept this long after its newest copy. */
    public const FALLBACK_TTL = 604800;

    public function __construct(
        private readonly MediaGateway $gateway,
        public readonly string $disk,
        public readonly string $prefix,
    ) {}

    /**
     * The pins for $gateway, or null when remote media are not copied:
     * social.media.pin is false, FilesystemMediaGateway is told never to
     * re-host, or another gateway has no social.media.pin_disk.
     */
    public static function forGateway(MediaGateway $gateway): ?self
    {
        if (config('social.media.pin', true) === false) {
            return null;
        }

        $disk = config('social.media.pin_disk');
        $disk = is_string($disk) && $disk !== '' ? $disk : null;

        if ($gateway instanceof FilesystemMediaGateway) {
            try {
                if ($gateway->policy() === FilesystemMediaGateway::REHOST_NEVER) {
                    return null;
                }
            } catch (Throwable) {
                return null;
            }

            $disk ??= $gateway->rehostDisk();
        }

        return $disk === null ? null : new self($gateway, $disk, self::configuredPrefix($gateway));
    }

    /** The directory of the copies of the publish under $key. */
    public function directory(string $key): string
    {
        return self::root($this->prefix).'/'.sha1($key);
    }

    /**
     * Copy each remote media of $post and of its thread replies (and a
     * video's remote thumbnail), unless a complete copy exists, and return
     * the map apply() takes. A media that cannot be copied is left out of it.
     *
     * @return array<string, array{disk?: string, path?: string, url?: string}>
     */
    public function pin(SocialPost $post, string $key, int $until): array
    {
        $items = $post->media;

        foreach ($post->threadReplies() as $reply) {
            array_push($items, ...$reply->media);
        }

        $remote = array_filter($items, fn (Media $item) => $item->isRemote() || self::isUrl($item->thumbnail));

        if ($remote === []) {
            return [];
        }

        try {
            $filesystem = Storage::disk($this->disk);
            $directory = $this->directory($key);
            $this->keepUntil($filesystem, $directory, $until + self::MARGIN);
        } catch (Throwable $e) {
            report($e);

            return [];
        }

        $map = [];

        foreach ($remote as $item) {
            if ($item->isRemote() && ! isset($map[$item->source]['path'])) {
                $path = $this->copied($filesystem, $directory, $item);

                if ($path !== null) {
                    $map[$item->source] = ($map[$item->source] ?? []) + ['disk' => $this->disk, 'path' => $path];
                }
            }

            $thumbnail = $item->thumbnail;

            if ($thumbnail !== null && self::isUrl($thumbnail) && ! isset($map[$thumbnail]['url'])) {
                $url = $this->copiedThumbnail($filesystem, $directory, $thumbnail);

                if ($url !== null) {
                    $map[$thumbnail] = ($map[$thumbnail] ?? []) + ['url' => $url];
                }
            }
        }

        return $map;
    }

    /**
     * $post with each media in $map (pin()) replaced by its copy, its thread
     * replies' media too. No I/O.
     *
     * @param  array<string, mixed>  $map
     */
    public static function apply(SocialPost $post, array $map): SocialPost
    {
        if ($map === []) {
            return $post;
        }

        $thread = array_map(static function (string|ThreadReply $reply) use ($map): string|ThreadReply {
            return $reply instanceof ThreadReply && $reply->hasMedia()
                ? new ThreadReply($reply->text, self::replaced($reply->media, $map))
                : $reply;
        }, $post->thread);

        return new SocialPost(
            self::replaced($post->media, $map),
            $post->caption,
            $post->title,
            $post->options,
            $post->metadata,
            $post->comment,
            $post->platformOptions(),
            $thread,
        );
    }

    /**
     * Delete the copies whose time has passed, on $disk under $prefix.
     *
     * @param  (\Closure(string): void)|null  $deleted  Called with each directory deleted (or that would be).
     */
    public static function prune(string $disk, string $prefix, int $now, bool $dryRun = false, ?\Closure $deleted = null): int
    {
        $filesystem = Storage::disk($disk);
        $count = 0;

        foreach ($filesystem->directories(self::root($prefix)) as $directory) {
            if (preg_match('/^[0-9a-f]{40}$/', basename($directory)) !== 1) {
                continue;
            }

            try {
                $expires = self::expiry($filesystem, $directory);

                if ($expires !== null && $expires > $now) {
                    continue;
                }

                $files = count($filesystem->allFiles($directory));

                if ($dryRun || $filesystem->deleteDirectory($directory)) {
                    $count += $files;

                    if ($deleted !== null) {
                        $deleted($directory);
                    }
                }
            } catch (Throwable) {
                // Keep going: one unreadable directory must not stop the prune.
            }
        }

        return $count;
    }

    /** The prefix copies go under: the gateway's rehost prefix, else social.media.rehost_prefix. */
    public static function configuredPrefix(?MediaGateway $gateway = null): string
    {
        if ($gateway instanceof FilesystemMediaGateway) {
            return $gateway->rehostPrefix();
        }

        $prefix = config('social.media.rehost_prefix', 'social-poster');

        return trim(is_string($prefix) ? $prefix : 'social-poster', '/');
    }

    /**
     * @param  list<Media>  $media
     * @param  array<string, mixed>  $map
     * @return list<Media>
     */
    private static function replaced(array $media, array $map): array
    {
        return array_map(static function (Media $item) use ($map): Media {
            $copy = $map[$item->source] ?? null;
            $thumbnail = $item->thumbnail !== null && is_string($map[$item->thumbnail]['url'] ?? null) ? $map[$item->thumbnail]['url'] : $item->thumbnail;

            if (is_array($copy) && is_string($copy['disk'] ?? null) && is_string($copy['path'] ?? null)) {
                $pinned = Media::fromDisk($copy['disk'], $copy['path'], $item->type, $item->meta, $item->altText);

                return new Media($pinned->source, $pinned->type, $thumbnail, $pinned->altText, $pinned->meta);
            }

            return $thumbnail === $item->thumbnail ? $item : new Media($item->source, $item->type, $thumbnail, $item->altText, $item->meta);
        }, array_values($media));
    }

    private static function root(string $prefix): string
    {
        return ($prefix !== '' ? $prefix.'/' : '').self::DIRECTORY;
    }

    /** The manifest's end, else the newest copy plus FALLBACK_TTL; null for an empty directory. */
    private static function expiry(Filesystem $filesystem, string $directory): ?int
    {
        $manifest = $directory.'/'.self::MANIFEST;

        if ($filesystem->exists($manifest)) {
            $value = trim((string) $filesystem->get($manifest));

            if (ctype_digit($value)) {
                return (int) $value;
            }
        }

        $newest = null;

        foreach ($filesystem->allFiles($directory) as $file) {
            $newest = max($newest ?? 0, $filesystem->lastModified($file));
        }

        return $newest === null ? null : $newest + self::FALLBACK_TTL;
    }

    /** The path of a complete copy of $item, made now when there is none; null when it cannot be served or made. */
    private function copied(Filesystem $filesystem, string $directory, Media $item): ?string
    {
        $path = $directory.'/p-'.sha1($item->source).$this->suffix($item->extension());

        try {
            if (! $this->servable($filesystem, $path, $item)) {
                return null;
            }

            if (! $filesystem->exists($path)) {
                $this->copy($filesystem, $item, $path);
            }

            return $path;
        } catch (Throwable $e) {
            // The source is used as without a window; the next fresh step tries again.
            report($e);

            return null;
        }
    }

    /** The copied thumbnail's absolute URL, or null when it cannot be served or made (the source is kept). */
    private function copiedThumbnail(Filesystem $filesystem, string $directory, string $source): ?string
    {
        $image = Media::image($source);
        $path = $directory.'/p-'.sha1($source).$this->suffix($image->extension());

        try {
            $url = (string) $filesystem->url($path);

            if (! self::isUrl($url)) {
                return null;
            }

            if (! $filesystem->exists($path)) {
                $this->copy($filesystem, $image, $path);
            }

            return $url;
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }

    /** Whether the copy would reach every platform: an absolute URL on the disk, which the gateway hands out. */
    private function servable(Filesystem $filesystem, string $path, Media $item): bool
    {
        if (! self::isUrl((string) $filesystem->url($path))) {
            return false;
        }

        return $this->gateway->canProvideUrl(Media::fromDisk($this->disk, $path, $item->type, $item->meta, $item->altText));
    }

    /**
     * Download $item through the gateway (its SSRF, size and timeout guards)
     * and write it under a temporary name, moved to $path once its size
     * matches: a write cut short never becomes the copy.
     */
    private function copy(Filesystem $filesystem, Media $item, string $path): void
    {
        $local = $this->gateway->path($item);
        $partial = $path.'.part-'.bin2hex(random_bytes(6));

        try {
            $stream = @fopen($local, 'rb');

            if ($stream === false) {
                throw new TemporaryException("Cannot read the downloaded copy of '{$item->source}'.");
            }

            try {
                $written = $filesystem->writeStream($partial, $stream, $this->writeOptions());
            } finally {
                if (is_resource($stream)) {
                    fclose($stream);
                }
            }

            $size = @filesize($local);

            if ($written === false || $size === false || $filesystem->size($partial) !== $size) {
                throw new TemporaryException("The copy of '{$item->source}' on the '{$this->disk}' disk is incomplete.");
            }

            if (! $filesystem->move($partial, $path)) {
                throw new TemporaryException("Could not move the copy of '{$item->source}' into place on the '{$this->disk}' disk.");
            }
        } catch (Throwable $e) {
            try {
                $filesystem->delete($partial);
            } catch (Throwable) {
                // The prune removes the directory later.
            }

            throw $e;
        } finally {
            if ($local !== $item->source) {
                @unlink($local);
            }
        }
    }

    /** Write the manifest, unless it already says $expires or later. */
    private function keepUntil(Filesystem $filesystem, string $directory, int $expires): void
    {
        $manifest = $directory.'/'.self::MANIFEST;
        $current = $filesystem->exists($manifest) ? trim((string) $filesystem->get($manifest)) : '';

        if (ctype_digit($current) && (int) $current >= $expires) {
            return;
        }

        $filesystem->put($manifest, (string) $expires, $this->writeOptions());
    }

    /** A media extension, else .bin (the copies may be served from the app's origin), else none. */
    private function suffix(string $extension): string
    {
        $extension = preg_replace('/[^a-z0-9]/', '', strtolower($extension)) ?? '';

        if ($extension === '') {
            return '';
        }

        return '.'.(in_array($extension, FilesystemMediaGateway::mediaExtensions(), true) ? $extension : 'bin');
    }

    /** @return array<string, string> */
    private function writeOptions(): array
    {
        $visibility = config('social.media.rehost_visibility');

        return is_string($visibility) && $visibility !== '' ? ['visibility' => $visibility] : [];
    }

    private static function isUrl(?string $source): bool
    {
        return $source !== null && preg_match('~^https?://~i', $source) === 1;
    }
}
