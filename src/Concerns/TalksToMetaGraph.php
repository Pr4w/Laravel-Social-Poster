<?php

namespace SocialPoster\Concerns;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Log;
use SocialPoster\Enums\FailureReason;
use SocialPoster\Enums\Platform;
use SocialPoster\Exceptions\PermanentException;
use SocialPoster\Exceptions\TemporaryException;
use SocialPoster\Support\RetryAfter;
use SocialPoster\ValueObjects\PostResult;
use SocialPoster\ValueObjects\PreparedPost;
use Throwable;

/**
 * Shared plumbing for the Meta Graph family (Facebook, Instagram, Threads).
 * These platforms address a node under a versioned Graph host, poll a container
 * for a processing status, read a public permalink off the published node and
 * report errors in the same {error: {code, error_subcode, message, ...}} shape:
 * the same calls, differing only in host/version and a field name or two.
 *
 * Implementers supply graphBase() (host + version, typically config-driven) and
 * may override:
 *
 * - graphBaseFor(): a per-post host (Instagram Login accounts live on
 *   graph.instagram.com, Facebook Login ones on graph.facebook.com);
 * - containerStatusField() / containerErrorFields() / permalinkField(): where
 *   their Graph flavour keeps those values.
 *
 * They inherit http()/ok()/mapError() from AbstractPlatform, and call
 * classifyMetaError() from their classifyError() (after their own subcodes,
 * before parent::classifyError()).
 */
trait TalksToMetaGraph
{
    /** Full Graph base URL including the API version, e.g. https://graph.facebook.com/v25.0 */
    abstract protected function graphBase(): string;

    /**
     * The Graph base URL for this post's account. Defaults to graphBase(); a
     * driver whose accounts live on different hosts (Instagram Login vs
     * Facebook Login) overrides it. Every edge, container and permalink call
     * goes through it.
     */
    protected function graphBaseFor(PreparedPost $post): string
    {
        return $this->graphBase();
    }

    /**
     * Graph field carrying a container's processing status (Instagram uses
     * status_code). A dotted path reads a nested value (e.g.
     * 'status.video_status'); only its first segment is requested.
     */
    protected function containerStatusField(): string
    {
        return 'status';
    }

    /**
     * Graph fields that may carry a container's failure description, in order.
     * Threads uses error_message; Instagram, whose status lives in status_code,
     * describes the failure in status.
     *
     * @return list<string>
     */
    protected function containerErrorFields(): array
    {
        return $this->containerStatusField() === 'status' ? ['error_message'] : ['status'];
    }

    /** Graph field carrying a node's public permalink (Facebook uses permalink_url). */
    protected function permalinkField(): string
    {
        return 'permalink';
    }

    /** Seconds allowed for a Meta create/publish call (media_publish, threads_publish, /feed...). */
    protected function publishTimeout(): int
    {
        return (int) $this->apiConfig('publish_timeout', config('social.publish_timeout', 120));
    }

    /**
     * Build an edge URL under the account node: {base}/{account_id}{path}.
     *
     * @throws PermanentException When account_id is missing (Misconfigured), instead of
     *                            calling '{base}//feed' and getting a confusing Graph error.
     */
    protected function edge(PreparedPost $post, string $path): string
    {
        $account = $post->credentials->get('account_id');

        if (! is_scalar($account) || trim((string) $account) === '') {
            throw new PermanentException(
                "The {$this->platform()->value} credentials have no account_id.",
                $this->platform(),
                FailureReason::Misconfigured,
                ['missing_credentials' => ['account_id']],
            );
        }

        return rtrim($this->graphBaseFor($post), '/').'/'.trim((string) $account).$path;
    }

    /**
     * Read a container's (or video node's) processing state.
     *
     * 'status' is the raw value of containerStatusField(), or null when Graph
     * did not return one: null means UNKNOWN, never "still in progress", so
     * callers decide (poll again with a budget, or verify). 'error_message' is
     * the first non-empty containerErrorFields() value. 'raw' is the decoded body.
     *
     * @param  list<string>|null  $fields  Fields to request; defaults to the status field plus the error fields.
     * @return array{status: ?string, error_message: ?string, raw: array<string, mixed>}
     */
    protected function containerState(PreparedPost $post, string $id, ?array $fields = null): array
    {
        $statusField = $this->containerStatusField();
        $fields ??= [explode('.', $statusField)[0], ...$this->containerErrorFields()];
        $fields = array_values(array_unique(array_filter($fields, static fn ($field) => is_string($field) && $field !== '')));

        $response = $this->http($post)->get(rtrim($this->graphBaseFor($post), '/').'/'.$id, ['fields' => implode(',', $fields)]);

        if (! $this->ok($response)) {
            throw $this->mapError($response);
        }

        $raw = $response->json();
        $raw = is_array($raw) ? $raw : [];

        $status = data_get($raw, $statusField);
        $errorMessage = null;

        foreach ($this->containerErrorFields() as $field) {
            $value = data_get($raw, $field);

            if (is_string($value) && trim($value) !== '') {
                $errorMessage = trim($value);
                break;
            }
        }

        return [
            'status' => is_string($status) && trim($status) !== '' ? trim($status) : null,
            'error_message' => $errorMessage,
            'raw' => $raw,
        ];
    }

    /**
     * Poll a container's processing status. Requests only the status field (as
     * in 1.0). Returns null when Graph did not report one: treat it as unknown,
     * not IN_PROGRESS.
     */
    protected function containerStatus(PreparedPost $post, string $containerId): ?string
    {
        return $this->containerState($post, $containerId, [explode('.', $this->containerStatusField())[0]])['status'];
    }

    /**
     * Best-effort fetch of a node's public permalink. The post is already live, so
     * a failure here must not fail it; the result then carries the id with a null
     * url.
     */
    protected function fetchPermalink(PreparedPost $post, string $id): ?string
    {
        if (trim($id) === '') {
            return null;
        }

        $field = $this->permalinkField();

        try {
            $response = $this->http($post)->get(rtrim($this->graphBaseFor($post), '/').'/'.$id, ['fields' => $field]);

            if (! $this->ok($response)) {
                return null;
            }

            $permalink = $response->json($field);

            return is_string($permalink) && $permalink !== '' ? $permalink : null;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * The parts of a Graph error body every classifier needs:
     *
     * - code / subcode: error.code and error.error_subcode (0 when absent);
     * - raw: the technical error.message. Match strings against this, never
     *   against the user message, which Meta localises;
     * - message: what the exception should say (error_user_msg, else raw, else a
     *   generic line with the HTTP status);
     * - error: the whole error object; json: whether the body was JSON at all;
     * - context: diagnostics for the exception (code, subcode, type,
     *   is_transient, error_user_title, error_user_msg, fbtrace_id, raw_message,
     *   error, status, http_status).
     *
     * @return array{code: int, subcode: int, raw: string, message: string, error: array<string, mixed>, json: bool, context: array<string, mixed>}
     */
    protected function metaErrorParts($response): array
    {
        $body = null;

        try {
            $body = $response->json();
        } catch (Throwable) {
            // Non-JSON body (an HTML 502 from a proxy).
        }

        $error = is_array($body) && is_array($body['error'] ?? null) ? $body['error'] : [];
        $status = (int) $response->status();
        $code = is_numeric($error['code'] ?? null) ? (int) $error['code'] : 0;
        $subcode = is_numeric($error['error_subcode'] ?? null) ? (int) $error['error_subcode'] : 0;
        $raw = is_string($error['message'] ?? null) ? trim($error['message']) : '';
        $userMessage = is_string($error['error_user_msg'] ?? null) ? trim($error['error_user_msg']) : '';

        $message = $userMessage !== '' ? $userMessage : $raw;

        if ($message === '') {
            $message = "{$this->platform()->value} request failed with HTTP {$status}.";
        }

        $context = array_filter([
            'status' => $status,
            'http_status' => $status,
            'code' => $code !== 0 ? $code : null,
            'subcode' => $subcode !== 0 ? $subcode : null,
            'type' => $error['type'] ?? null,
            'is_transient' => $error['is_transient'] ?? null,
            'error_user_title' => $error['error_user_title'] ?? null,
            'error_user_msg' => $userMessage !== '' ? $userMessage : null,
            'fbtrace_id' => $error['fbtrace_id'] ?? null,
            'raw_message' => $raw !== '' ? $raw : null,
            'error' => $error !== [] ? $error : null,
        ], static fn ($value) => $value !== null && $value !== '');

        return [
            'code' => $code,
            'subcode' => $subcode,
            'raw' => $raw,
            'message' => $message,
            'error' => $error,
            'json' => is_array($body),
            'context' => $context,
        ];
    }

    /**
     * The Graph-wide error table shared by Facebook, Instagram and Threads.
     * Returns the classified exception, or null when the error is not one of
     * Meta's generic codes, so the driver continues with its own rules and then
     * parent::classifyError().
     *
     * Drivers must classify their own subcodes BEFORE calling this: several
     * product subcodes ride on generic codes (Instagram 2207051 comes with code
     * 4, 2207057 with code 1) and must not be retried as throttling.
     *
     * Rows, in order:
     * - token: codes 102/190, subcodes 458/459/460/463/464/467/492, or the raw
     *   message 'Error validating access token' / 'has not authorized
     *   application' => InvalidToken (terminal for 458/460/463/467/492);
     *   459/464 => AccountRestricted (log in on facebook.com); 492 =>
     *   InsufficientPermissions (lost the Page role); 460 => password changed;
     * - throttling: codes 4/17/32/341/613 and the Business Use Case codes
     *   80000-80014, HTTP 429 or 'rate limit' => Temporary RateLimited, waiting
     *   the estimated_time_to_regain_access from X-Business-Use-Case-Usage /
     *   X-App-Usage, else Retry-After, else 900s (4/17/613/800xx) or 300s;
     * - transient: is_transient, codes 1/2/-1/-2, any 5xx (JSON or not) =>
     *   Temporary ServerError, 60s;
     * - permissions: codes 3/10/200-299, or 100 with subcode 33 =>
     *   InsufficientPermissions;
     * - 368 => AccountRestricted (temporarily blocked; context retry_later);
     * - 506 => DuplicateContent.
     */
    protected function classifyMetaError($response): TemporaryException|PermanentException|null
    {
        [
            'code' => $code,
            'subcode' => $subcode,
            'raw' => $raw,
            'message' => $message,
            'error' => $error,
            'context' => $context,
        ] = $this->metaErrorParts($response);

        $platform = $this->platform();
        $status = (int) $response->status();
        $lower = strtolower($raw);

        // Token rejected.
        if (in_array($code, [102, 190], true)
            || in_array($subcode, [458, 459, 460, 463, 464, 467, 492], true)
            || str_contains($lower, 'error validating access token')
            || str_contains($lower, 'has not authorized application')) {
            $terminal = in_array($subcode, [458, 460, 463, 467, 492], true);
            $context['terminal'] = $terminal;

            return match (true) {
                in_array($subcode, [459, 464], true) => new PermanentException(
                    "The account owner must log in on facebook.com and clear a security checkpoint before posting again. ({$message})",
                    $platform,
                    FailureReason::AccountRestricted,
                    $context,
                ),
                $subcode === 492 => new PermanentException(
                    "The token's user no longer has a role on this Page; restore the role or reconnect with a Page admin. ({$message})",
                    $platform,
                    FailureReason::InsufficientPermissions,
                    $context,
                ),
                $subcode === 460 => new PermanentException(
                    "The access token was invalidated because the user changed their password; reconnect the account. ({$message})",
                    $platform,
                    FailureReason::InvalidToken,
                    $context,
                ),
                default => new PermanentException(
                    $message,
                    $platform,
                    FailureReason::InvalidToken,
                    $context + ['reresolvable' => ! $terminal],
                ),
            };
        }

        // Throttling.
        if (in_array($code, [4, 17, 32, 341, 613], true)
            || ($code >= 80000 && $code <= 80014)
            || $status === 429
            || str_contains($lower, 'rate limit')) {
            $long = in_array($code, [4, 17, 613], true) || ($code >= 80000 && $code <= 80014);
            $retryAfter = $this->metaRegainAccessSeconds($response)
                ?? RetryAfter::fromResponse($response)
                ?? ($long ? 900 : 300);

            return new TemporaryException($message, $platform, FailureReason::RateLimited, $retryAfter, $context);
        }

        // Transient outage.
        if (! empty($error['is_transient']) || in_array($code, [1, 2, -1, -2], true) || $status >= 500) {
            return new TemporaryException($message, $platform, FailureReason::ServerError, 60, $context);
        }

        // Missing permission or lost access to the object.
        if (in_array($code, [3, 10], true) || ($code >= 200 && $code <= 299) || ($code === 100 && $subcode === 33)) {
            return new PermanentException($message, $platform, FailureReason::InsufficientPermissions, $context);
        }

        if ($code === 368) {
            return new PermanentException(
                $message,
                $platform,
                FailureReason::AccountRestricted,
                $context + ['retry_later' => true],
            );
        }

        if ($code === 506) {
            return new PermanentException($message, $platform, FailureReason::DuplicateContent, $context);
        }

        return null;
    }

    /**
     * Seconds until Meta lifts a throttle, from the largest
     * estimated_time_to_regain_access (minutes) in the X-Business-Use-Case-Usage
     * or X-App-Usage headers. Null when neither carries a positive estimate.
     */
    protected function metaRegainAccessSeconds($response): ?int
    {
        $minutes = [];

        foreach (['X-Business-Use-Case-Usage', 'X-App-Usage'] as $header) {
            try {
                $value = (string) $response->header($header);
            } catch (Throwable) {
                continue;
            }

            $decoded = $value !== '' ? json_decode($value, true) : null;

            if (is_array($decoded)) {
                array_walk_recursive($decoded, static function ($item, $key) use (&$minutes) {
                    if ($key === 'estimated_time_to_regain_access' && is_numeric($item)) {
                        $minutes[] = (float) $item;
                    }
                });
            }
        }

        $max = $minutes === [] ? 0.0 : max($minutes);

        return $max > 0 ? (int) ceil($max * 60) : null;
    }

    // --- First comment under a deleted post ------------------------------------------

    /** Seconds each read of postWasDeleted() may take: the comment job's timeout budgets three calls. */
    protected const DELETED_CHECK_TIMEOUT = 15;

    /** How many of the account's newest posts postWasDeleted() reads to see whether the post is among them. */
    protected const DELETED_CHECK_LISTING = 25;

    /**
     * The exception for a refused first-comment call (the comment itself, or
     * the lookup before it) under $parent: parentDeletedError() when the post
     * was deleted in the meantime (postWasDeleted()), else the refusal, logged
     * as mapError() logs it. A deleted post is not an error: it is logged at
     * info level only, and the comment job reports it as CommentSkipped
     * (post_deleted) instead of CommentFailed and CredentialsRejected.
     *
     * @param  mixed  $response  The refused answer.
     * @param  mixed  ...$args  Forwarded to classifyError(), as mapError() does.
     */
    protected function commentRefusal(PreparedPost $post, PostResult $parent, $response, ...$args): TemporaryException|PermanentException
    {
        $error = $this->unloggedError($response, ...$args);

        if ($this->postWasDeleted($post, $parent, $response, $error)) {
            return $this->parentDeletedError(trim((string) $parent->platformPostId), $error);
        }

        $this->reportError($response, $error);

        return $error;
    }

    /**
     * Whether the post a first comment goes under was deleted, once the
     * comment (or its lookup) was refused the way Graph refuses a node that
     * does not exist (graphCannotLoad(): code 100 subcode 33, Threads' code 24
     * subcode 4279009, a Graph 404), or with a permanent NotFound.
     *
     * Graph gives that same answer for a deleted post and for a post the token
     * may not read, so the refusal alone does not tell. Two reads settle it:
     * the post (GET /{id}?fields=id) and the account's newest posts
     * (GET /{account_id}/{ownPostsEdge()}?fields=id&limit=25). The post is gone
     * only when the post read is refused the same way while the same token
     * lists the account's posts, and the post is not among them. Anything else
     * keeps the refusal as it is: the post loads or is listed, the list is
     * refused, a throttle or outage on either read, a network error, no
     * account_id.
     *
     * Not checked at all, so the refusal stays as it was: a parent still
     * processing when the publish returned (a Facebook Reel may not load
     * until it is ready), and any other refusal (token, throttle, outage,
     * content, an explicit permission error such as codes 10 and 200), which
     * costs no extra call. Each read is capped at DELETED_CHECK_TIMEOUT
     * seconds and neither is logged.
     *
     * @param  mixed  $response  The refused answer.
     */
    protected function postWasDeleted(PreparedPost $post, PostResult $parent, $response, TemporaryException|PermanentException $refusal): bool
    {
        $parentId = trim((string) $parent->platformPostId);
        $account = $post->credentials->get('account_id');

        if ($parentId === '' || $parent->isProcessing() || ! is_scalar($account) || trim((string) $account) === '') {
            return false;
        }

        $mayMeanDeleted = $this->graphCannotLoad($response)
            || ($refusal instanceof PermanentException && $refusal->reason === FailureReason::NotFound);

        if (! $mayMeanDeleted) {
            return false;
        }

        try {
            $base = rtrim($this->graphBaseFor($post), '/');
            $read = $this->http($post)->timeout(static::DELETED_CHECK_TIMEOUT)->get($base.'/'.rawurlencode($parentId), ['fields' => 'id']);

            if (! $this->graphCannotLoad($read)) {
                return false;
            }

            $listing = $this->http($post)->timeout(static::DELETED_CHECK_TIMEOUT)->get(
                $base.'/'.rawurlencode(trim((string) $account)).'/'.$this->ownPostsEdge(),
                ['fields' => 'id', 'limit' => static::DELETED_CHECK_LISTING],
            );
        } catch (ConnectionException) {
            return false;
        }

        if (! $this->ok($listing)) {
            return false;
        }

        $items = $listing->json('data');

        foreach (is_array($items) ? $items : [] as $item) {
            $id = is_array($item) ? ($item['id'] ?? null) : null;

            if ((is_string($id) || is_int($id)) && trim((string) $id) === $parentId) {
                return false;
            }
        }

        return true;
    }

    /** The edge listing the account's own posts: Instagram media, Facebook Page posts, Threads threads. */
    protected function ownPostsEdge(): string
    {
        return match ($this->platform()) {
            Platform::Facebook => 'posts',
            Platform::Threads => 'threads',
            default => 'media',
        };
    }

    /**
     * Whether Graph answered that the node does not exist: code 100 with
     * subcode 33 ("does not exist, cannot be loaded due to missing
     * permissions, or does not support this operation"), Threads' code 24
     * with subcode 4279009 ("The requested resource does not exist"), or a
     * 404 with a Graph error body. Any other code 100 (an invalid parameter,
     * "an unexpected error has occurred") is not that answer.
     *
     * @param  mixed  $response
     */
    protected function graphCannotLoad($response): bool
    {
        if ($this->ok($response)) {
            return false;
        }

        ['code' => $code, 'subcode' => $subcode, 'error' => $error] = $this->metaErrorParts($response);

        return ($code === 100 && $subcode === 33)
            || ($code === 24 && $subcode === 4279009)
            || ((int) $response->status() === 404 && $error !== []);
    }

    /**
     * NotFound with context parent_deleted = true (SocialPosterException::
     * parentDeleted()): the comment job reports it as CommentSkipped with
     * reason post_deleted. The platform's refusal is kept as the previous
     * exception, and logged at info level.
     */
    protected function parentDeletedError(string $parentId, TemporaryException|PermanentException $refusal): PermanentException
    {
        $platform = $this->platform();
        $context = array_intersect_key($refusal->context, array_flip(['http_status', 'code', 'subcode', 'fbtrace_id', 'trace_id']));

        $this->logParentDeleted($parentId, $context);

        return new PermanentException(
            'The '.ucfirst($platform->value)." post {$parentId} no longer exists (it was deleted before its first comment went out), so the comment was not added.",
            $platform,
            FailureReason::NotFound,
            ['parent_deleted' => true, 'post_id' => $parentId, 'operation' => 'comment'] + $context,
            $refusal,
        );
    }

    /** @param array<string, mixed> $context */
    protected function logParentDeleted(string $parentId, array $context): void
    {
        if (! (bool) config('social.error_logging', true)) {
            return;
        }

        try {
            $channel = config('social.error_log_channel');

            Log::channel(is_string($channel) && $channel !== '' ? $channel : null)->info(
                '[SocialPoster] '.$this->platform()->value.': the post was deleted before its first comment went out; the comment is skipped.',
                ['platform' => $this->platform()->value, 'post_id' => $parentId] + $context,
            );
        } catch (Throwable) {
            // Logging never masks the outcome.
        }
    }
}
