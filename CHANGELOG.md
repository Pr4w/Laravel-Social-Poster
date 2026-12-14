# Changelog

All notable changes to `pr4w/laravel-social-poster` are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this project
adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html). Upgrade steps are in
[UPGRADE.md](UPGRADE.md).

## [1.7.2] - 2026-12-14

### Changed

- Instagram: story videos go up to 3840 px wide too (was 1920). A 2160x3840 story was published live.

## [1.7.1] - 2026-12-14

### Changed

- Video limits follow what the platforms took live in December 2026, not their documentation:
  - Instagram: reels and carousel videos go up to 3840 px wide (was 1920). Stories keep 1920 px.
  - Threads: `max_video_width` defaults to 3840 (was 1920), and the codec is no longer checked (was H.264
    or HEVC; VP9 and AV1 publish).
  - TikTok: `video_codecs` defaults to `[]`, which no longer checks the codec (was H.264, HEVC, VP8, VP9;
    AV1 publishes). Listing codecs there still restricts them.
- An app that published `config/social.php` before this release keeps the old Threads `max_video_width`
  and TikTok `video_codecs` values: change or remove them there to get the new limits.

## [1.7.0] - 2026-12-14

### Fixed

- Instagram 2207066 (code 210, "User not visible": an account that cannot be tagged on this media,
  seen for collaborators) was read as a missing permission. That gave category `reconnect` and
  fired `CredentialsRejected`. It is now `InvalidContent` with the account in context `untaggable`.
- With `drop_untaggable`, a 2207066 collaborator leaves the collaborators only, and its user tag
  stays. `PostResult::issues()` lists it as `collaborators_removed`.
- `checkTaggable()` takes 2207066 as a refusal, in the role it was for. Before, the account was left
  unknown and the check stopped.

### Added

- Per-role answers in `TaggableCheck`: `userTags` and `collaborators` map each account to `true`,
  `false` or `null`. Read them with `asUserTag()` and `asCollaborator()`, or build a check with
  `TaggableCheck::fromRoles()`. `untaggable` means refused in at least one role asked for.
  `toArray()` and the JSON gain `user_tags` and `collaborators` (JSON objects).
- `SocialPosterFake::refuseCollaborating()`: refused as collaborators only.

### Changed

- `conclusive` is false while any role answer is open, even for an account refused in its other
  role. The reason is kept, and a refreshable token is re-resolved for the answers left.
- A driver that returns only the lists (1.6.0) still works: the builder reads the lists for the
  accounts missing from its maps.
- The `accounts_removed` issue message no longer claims a private profile or a wrong username, since
  a 2207066 user tag lands there too.

## [1.6.0] - 2026-12-14

### Added

- `PostBuilder::checkTaggable(userTags:, collaborators:, image:)` returns a `TaggableCheck`: whether
  Instagram can tag the accounts, checked before publishing.
  - It creates test containers with the accounts and never publishes them. The refused accounts are
    taken out until a container is created, and accounts are checked one by one when Meta names
    none.
  - The result has `taggable`, `untaggable`, `unknown`, `conclusive`, `reason`, `message`,
    `containers`, `error` and `isTaggable()`. A refusal never throws; any other failure leaves the
    accounts it kept from being checked in `unknown`.
  - Credentials go through the `CredentialsResolver`. A rejected token that may be refreshed is
    re-resolved once.
  - The image defaults to `api.instagram.taggable_check_image`.
  - Drivers opt in with `SupportsTaggableCheck`.
  - Under `SocialPoster::fake()`: `refuseTagging()`, `taggableChecks()`, `assertCheckedTaggable()`.

## [1.5.0] - 2026-12-14

### Added

- Instagram accounts that cannot be tagged (2207018: a private profile or a wrong username, in
  `collaborators` or `user_tags`) are named in the failure: `FailureReason::InvalidContent` and
  context `untaggable`. Before, the failure was `Unknown` with Meta's raw message.
- `api.instagram.drop_untaggable` (off by default): publish without those accounts. They are taken
  out of the collaborators and user tags, and the container is created again.
- `PostResult::issues()` and `hasIssues()`: what a live post went out without. This covers the
  accounts removed and what Instagram's `media_publish` reports in `config_issue` (user tags or
  caption dropped) and `caption_add_on_attachment_status` (poll or prompt dropped). Before, such a
  post looked fully published.

### Fixed

- Instagram 2207035 to 2207037 are worded as product tag errors. They no longer mention user tags.

## [1.4.0] - 2026-12-14

### Added

- A retry window: `social.retry_for` (seconds, off by default) and `->retryUntil(DateTimeInterface)`
  per post. A temporary failure of the `retry` category (rate limits, 5xx, timeouts, network errors)
  is retried on `social.backoff`'s schedule until the window ends, instead of `social.tries` times.
  - Each wait is the longer of the platform's `Retry-After` (beyond `MAX_RETRY_DELAY` too) and the
    schedule. The chain keeps its claim on the key over the wait, and the wait is not charged to the
    processing deadline.
  - A step that retried through the window then fails with the platform's reason, with context
    `retry_window_passed` and `retry_until`. A step whose failures start after the window keeps
    `social.tries`.
  - These keep `social.tries`, counted apart from the window's retries: other categories, a failure
    that may have published, and the repeat of a create whose answer was lost. That repeat is never
    delayed by more than `RECOVERY_RETRY_DELAY` (900 s).
  - Each window retry is a continuation that carries the window. Waits longer than
    `social.max_recheck_after` are chained, which is how SQS's 15-minute limit is met.
  - A reply with media gets the post's window.
- `PostRetrying::$retryUntil`, the end of the window.
- Remote media kept for the window (`MediaPins`). With a window, each remote media of the publish is
  copied once at its fresh step to `social.media.pin_disk`, by default FilesystemMediaGateway's
  rehost disk. That includes a video's remote thumbnail and the media of its thread replies.
  - Copies are written under a temporary name and moved into place once their size matches. The job
    carries the map of copies, so later steps rebuild the post without touching the disk.
  - Every later try, restart, continuation and reply uses the copy: a signed URL that expires within
    the hour is fetched once.
  - A media that cannot be copied keeps its source, as without a window. That covers a failed download
    or write, a disk without absolute URLs, `rehost = never`, and a gateway that cannot serve disk
    media.
  - `social-poster:prune-temp` deletes the copies a day after the window ends (`--skip-pinned` to
    leave them). `social.media.pin = false` turns it off.
- Boot warnings when `retry_for` is not shorter than `idempotency_ttl`, and when copies cannot be
  made for the bound gateway. `FilesystemMediaGateway::mediaExtensions()`.

### Changed

- Without `retry_for` or `->retryUntil()`, nothing changes: retries are counted by `social.tries` and
  `release()`d as before.

## [1.3.1] - 2026-12-07

### Fixed

- On PHP 8.2 and 8.3, every queued thread reply (`AddThreadReplyJob` since 1.2.0, `PublishThreadReplyJob`
  since 1.3.0) failed before it ran: unserializing it threw "Cannot initialize readonly property ...
  from scope ...", so the thread stopped after the post and the job ended in `failed_jobs`.
  Laravel's `SerializesModels` sets each property through the payload's class, and before PHP 8.4 only
  the class that declares a readonly property may initialize it. The jobs now set each property through
  its declaring class (`RestoresJobProperties`). PHP 8.4 and later were not affected, nor were replies
  run in-process (`postNow()->inlineComment()`).

## [1.3.0] - 2026-12-07

### Added

- Thread replies with media: `->withThread(['1/3 Text', ThreadReply::make('2/3 Chart', 'chart.png')])`.
  A reply with media is published like a post, as a reply to the one before it
  (`PublishThreadReplyJob`, through the driver's `publish()` / `resume()`: uploads, processing, the
  recovery of a lost create), and recorded under the same `{key}:reply:{position}` as a text reply,
  so it is retried alone and a new dispatch resumes the thread the same way. Its events stay the
  thread's (`ThreadReplyPublished` / `ThreadReplyFailed`); `PostProcessing`, `PostRetrying` and
  `PostDeduplicated` are not sent for it. `validate()` checks it as the post that publishes it
  (`thread.{index}`, `thread.{index}.media.{n}`); the comment rules still skip it where they skip a
  text reply (a missing scope). One left with an unknown outcome is reopened by the next dispatch with
  the same key, as `reconcile()` reopens a post: the driver looks for it before creating it again.
  Drivers opt in with `SupportsThreadMedia`
  (`threadReplyOptions()`): X, Bluesky and Threads. `SocialPost::threadReplies()`,
  `PreparedPost::threadReplies()`; `SocialPosterFake::assertThreaded()` takes `ThreadReply` objects.

### Changed

- Threads: with `api.threads.check_quota`, a post published as a reply (`ThreadsOptions::$replyToId`)
  is checked against the reply quota instead of the posts quota.
- A thread reply job no longer queues the next reply when the store already records it (a copy of a
  step the thread went past), so a redelivered job does not start a second chain.

## [1.2.0] - 2026-12-07

### Added

- Threads of chained replies: `->withThread(['1/3 ...', '2/3 ...', '3/3 ...'])` posts the replies under
  the post on X, Bluesky and Threads (drivers implementing the new `SupportsThreads`), each answering
  the one before it. Each reply is its own job (`AddThreadReplyJob`), validated, retried, recovered
  and recorded alone (`{key}:reply:{position}`): a reply that fails is retried alone and, when it gives
  up, stops the thread there without touching the replies before it, and a publish dispatched again
  with the same idempotency key resumes at the first reply not recorded. Events `ThreadReplyPublished`,
  `ThreadReplyFailed` and `ThreadReplySkipped`. On those platforms the thread replaces the first
  comment (`CommentSkipped::REASON_THREAD`); elsewhere it is skipped (`unsupported`). `validate()`
  checks every reply (`thread.{index}`) and their number (`social.thread_max_replies`, 25) and warns
  about both cases; `social.thread_delay` (0 s) spaces the replies. `SocialPosterFake::assertThreaded()`.
- X: in a recovery, a thread reply (or any reply with `api.x.verify_reads`) is looked up among the
  account's posts of the last six hours before it is sent again, so the thread keeps its id. Threads:
  a reply verified live without its id is looked up among the account's replies.

### Changed

- A Bluesky first comment's payload carries `reply_root` (the thread root), so a reply to it keeps the
  post as root.

## [1.1.10] - 2026-12-05

### Added

- `CommentSkipped::REASON_POST_DELETED` (`post_deleted`) and `SocialPosterException::parentDeleted()`
  (context `parent_deleted = true`), for a first comment whose post was deleted before it went out.

### Fixed

- A first comment on an Instagram, Facebook or Threads post deleted before the comment went out was
  reported as a missing permission: `CommentFailed` with `InsufficientPermissions`, plus
  `CredentialsRejected`, and two `API error` lines at error level (on Threads, the reply's "Media Not
  Found" was retried five times instead). Graph answers a deleted post and a post the token may not
  read the same way: code 100 with subcode 33, code 24 with subcode 4279009 on a Threads reply. When a
  comment or its lookup gets that answer (or a permanent `NotFound`), the driver now reads the post and
  the account's 25 newest posts, each read capped at 15 s. Only when the post read gets the same answer
  while the account's posts are listed, without the post among them, is the post taken as deleted: the
  comment is not sent, the comment job dispatches `CommentSkipped` with `post_deleted` and nothing
  else, and one line is logged at info level. Any other answer keeps the refusal as before, and a
  parent still processing (a Facebook Reel) is never checked. When the re-resolved credentials name
  another account than the dispatched ones, the job reports the refusal itself, as before.

## [1.1.9] - 2026-11-26

### Added

- `retries` and `restarts` on `PostRetrying`, `PostPublished` and `PostFailed`. `attempt` is the
  attempt of the current step and starts again at 1 on every step (and after a restart), so it cannot
  tell how many tries a publish took. `retries` counts the retries of the whole publish, across its
  steps and restarts (on `PostRetrying`, this one included), plus its runs the queue delivered again;
  a publish that ends with `retries = 2` ended on its third attempt. `restarts` counts the times it
  started over from scratch. Both are carried by the job through its continuations and restarts, kept
  with the store's copy of the step so a dispatch that takes over (a same-key re-dispatch,
  `reconcile()`) continues them, and counted the same way by `postNow()`. They come last with a
  default of 0, so events queued by an older release still unserialise.

### Changed

- `postNow()` matches the queued job on the events it fires:
  - it announces a restart with `PostRetrying`;
  - `PostProcessing` also fires for a create step's waits and for the wait it hands to the queue, with
    `reason` and `identifiers` (1.1.4 and 1.1.7 had only changed the job);
  - after a restart, `poll` and `elapsedSeconds` count from the restart;
  - `PostFailed` names the platform's ids in `context['identifiers']`.
- Instagram: the hop that re-creates containers (failed on Meta's side, or expired), and the wait after
  a re-created container or carousel child, report `PostProcessing::$reason = retrying` instead of
  `processing`.

## [1.1.8] - 2026-11-20

### Fixed

- Pinterest: the create's refusal of a carousel whose images differ in shape ("Images must have the
  same width/height ratios.") is now `PermanentException(MediaRejected)` with context
  `carousel_ratio_mismatch`, a `user_fix`, instead of an unmapped `Unknown`.

### Added

- Pinterest: `validate()` refuses such a carousel before anything is sent when the images'
  dimensions are known (inspector or `Media::$meta`), under `media.{index}`, naming both sizes. Ratios
  within 1% of the first known image pass (`PinterestDriver::CAROUSEL_RATIO_TOLERANCE`).

## [1.1.7] - 2026-11-20

### Added

- `PostProcessing::$identifiers`: the ids the platform already gave for a publish still in progress,
  so an app can match the platform's webhooks to it before `PostPublished`. TikTok fills it with the
  `publish_id` from the first wait after the init. A `PostFailed` after the init carries the same array
  in `exception->context['identifiers']`, including when the worker gives up on a run. Drivers provide
  them with `AbstractPlatform::identifiersOf()` (default: none). The property comes last with an empty
  default, so a `PostProcessing` queued by an older release still unserialises. No tokens or upload
  URLs are included.

## [1.1.6] - 2026-11-19

### Fixed

- YouTube, remote videos: the Range probe that measures the source (`YouTubeDriver::probeRange()`)
  no longer uses Guzzle's `stream` option. With private networks blocked (the production default),
  the request also carries the cURL address pin, and Guzzle 8's stream handler refuses that pin
  (`InvalidArgumentException`), so every remote YouTube upload failed before it started. Guzzle 7
  silently dropped the pin instead, which left that one request without the DNS-rebinding
  protection. The probe now runs on the cURL handler and aborts the transfer itself when the host
  does not answer with a small 206 (another 2xx, a large announced body, or more than 64 KiB
  received), so a host that ignores `Range` still never sends the whole video.

## [1.1.5] - 2026-11-19

### Changed

- `guzzlehttp/guzzle` is now `^7.8|^8.0`, so apps on Guzzle 8 can install the package. Verified with
  Guzzle 8.5.2 (`guzzlehttp/psr7` 3.5, `guzzlehttp/promises` 3.1) on Laravel 13: full suite and
  PHPStan pass. Laravel 12 still resolves Guzzle 7.

### Fixed

- README, queue requirements: a YouTube upload run killed by its timeout is redelivered (since
  1.1.3); the section still said every killed publish run fails.

## [1.1.4] - 2026-11-19

### Changed

- `PostProcessing` now fires during the waits of a create step too (Instagram media not ready, a
  publish being verified after a lost answer, a temporary refusal being retried), not only during
  processing polls. It is still not fired for the immediate hop into a create. It carries a new
  `reason`: `processing`, `not_ready`, `verifying`, `retrying`, or null when the driver does not say.
  Drivers set it with `Pending::withReason()`.

## [1.1.3] - 2026-11-19

### Changed

- YouTube: an upload run killed by the job timeout runs again after the queue's `retry_after`
  instead of failing as a plain `Timeout`. The run asks the upload session first, so a video whose
  last chunk arrived is published once. If the queue gives up on it, it is reported as
  `OutcomeUnknown` with `possiblyPublished = true`, and the idempotency key is kept. Drivers opt in
  with `AbstractPlatform::retriesKilledRun()`.
- LinkedIn and Threads: a first-comment recovery skips the comment read, with no request and no
  error log line, when the credentials list their `scopes` and none of them can read comments
  (`threads_read_replies`; `r_organization_social_feed` / `r_organization_social`,
  `r_member_social_feed` / `r_member_social`). The outcome stays `OutcomeUnknown`, with
  `lookup_skipped = true` and `missing_scopes`.

## [1.1.2] - 2026-11-19

### Removed

- Laravel 11 support. `composer.json` now requires `laravel/framework` ^12|^13 (and
  `orchestra/testbench` ^10|^11 for development), and CI no longer runs Laravel 11. PHP 8.2 stays the
  minimum (8.3 for Laravel 13). Laravel 11 apps keep resolving to 1.1.0.

## [1.1.0] - 2026-11-19

### Added

**New platforms**

- Bluesky (`BlueskyDriver`, `BlueskyOptions`, `DefaultBlueskyAuthorizer`): text with link, hashtag and
  mention facets, link cards, 1 to 4 images, video with captions, quotes, replies and threads,
  threadgates and postgates written atomically with the post, and a first comment as a reply. Auth by
  OAuth DPoP (`access_token` + `dpop_private_key`), a bearer session (`access_jwt`), or app passwords
  (`identifier` + `app_password`, opt-in with `api.bluesky.app_password_mode`).
- Pinterest (`PinterestDriver`, `PinterestOptions`, `PinterestImageTransfer`): image, carousel (2 to 5)
  and video Pins, sections, the Sandbox host for Trial access, and a board lookup before any create
  that may repeat an earlier one.

**Platform features**

- First comments on Threads (a reply), X (a self-reply), YouTube (a comment thread) and Bluesky (a
  reply), alongside Facebook, Instagram and LinkedIn.
- Facebook: Reels and video stories (with local file upload), photo stories, scheduled posts, videos
  and Reels (`FacebookOptions::$scheduledAt`), link cards (`$link`), `$asReel`, `extra['photo']` for the
  `/photos` uploads, and alt text.
- Instagram: Instagram Login accounts on graph.instagram.com (the `login` credential or the token
  prefix; `InstagramDriver::loginFor()`), `InstagramOptions::$shareToFeed`, `$thumbOffsetMs` and
  `$collaborators`, alt text, per-item carousel params from `Media::$meta['instagram']`, the
  `Media::video()` thumbnail as reel cover fallback (left out when known to exceed
  `cover_max_bytes`), and the `check_quota` pre-flight.
- Threads: `ThreadsOptions` (reply control, topic tag, link attachment, poll, quote, reply, location,
  country allow-list, AI label, spoiler), `ThreadsPoll`, `ThreadsReplyControl`,
  `ThreadsDriver::publishingQuota()` and the `check_quota` pre-flight.
- X: `XOptions`, `XPoll`, `XReplySettings`; GIFs, alt text, polls, replies and quotes; deep-merged
  `extra` (`media.tagged_user_ids`, `reply.exclude_reply_user_ids`); `api.x.verify_reads` recovery
  lookups; `api.x.allow_quote_posts`.
- LinkedIn: `LinkedInOptions::$visibility`, `$disableReshare`, `$feedDistribution`, `$targetEntities`,
  `$reshareOf`, `$poll`, `$article`, `$autoLinkCard`, `$autoMentionUrls`; `LinkedInPoll`,
  `LinkedInArticle` and `LinkedInMentionResolver`; alt text and video thumbnails; `api.linkedin.verify_reads`.
- TikTok: photo posts and carousels (direct or draft), chunked `FILE_UPLOAD` of local or downloaded
  video (`TikTokTransfer`), `TikTokOptions::$brandContent`, `$brandOrganic`, `$isAigc` and
  `$privacyFallbacks`, the creator's maximum video duration check, waiting for the public video id,
  `TikTokDriver::permalink()`, `TikTokFailReason`, and webhook helpers (`TikTokWebhook::verify()`,
  `sign()`, `parse()`, `TikTokWebhookEvent`).
- YouTube: resumable upload staged across job runs with session recovery, an optional finalize stage
  (processing, thumbnail, playlists), `YouTubeOptions::$publishAt`, `$notifySubscribers`,
  `$containsSyntheticMedia`, `$embeddable`, `$license`, `$defaultLanguage`, `$defaultAudioLanguage`,
  `$playlistIds` and `$waitForProcessing`, a Shorts guess (`likely_short`, `shorts_url`), and Range
  reads of remote sources.

**Builder and poster**

- Per-platform credentials and options: `using($credentials, $for)`, a map keyed by platform, and a
  variadic `withOptions(...$options)`.
- `bestEffort()`, `afterCommit()`, `notAfter()`, `inlineComment()` and `fromPost()`.
- `post()` returns a `QueuedPost` (correlation id, queued, deduplicated and failed platforms, store key
  per platform).
- `outcome()`, `status()` and `reconcile()` on the builder and on `SocialPoster`, with
  `Poster::RECONCILE_*` results; `SocialPoster::requiredScopes()`.
- `SocialPoster::fake()` with `Testing\SocialPosterFake` and `Testing\FakePostBuilder`: scripted outcomes
  and `assert*` methods.
- `ValidationResult::warnings()` / `hasWarnings()` (non-blocking, and in `toArray()` under an optional
  `warnings` key, absent when empty so the v1.0 shape is kept), with an `idempotency` warning when an
  explicit key cannot keep accounts apart; `ValidationResult::withError()`.
- With `->idempotencyKey()` and credentials that name no account (X without `user_id`, TikTok without
  `open_id`, YouTube without `channel_id`...), two accounts sharing the key share one record, and the
  second replays the first. The package logs a one-time warning per platform and process and adds the
  `idempotency` validation warning; add the identity credential or a generic `account` credential.

**Duplicate safety and recovery**

- `CacheIdempotencyStore`, a zero-migration store on the cache.
- `AtomicIdempotencyStore` contract (claim and release a lease, `committing`, `failed`, account
  binding, status), implemented by every first-party store, plus `record()` on the cache and database
  stores. `KeyCollisionException` for a key reused by another account.
- Migration `2026_11_20_000000_add_claim_columns_to_social_idempotency_table` (additive) for
  `DatabaseIdempotencyStore`.
- The commit protocol: `PublishOutcome::commit()`, `AbstractPlatform::commit()`, `Pending::$commits`,
  `$committed`, `$deadline` and `$possiblySent`, and the reserved `_` state keys (`Pending::RECOVERING`,
  `COMMITTING_SINCE`, `STARTED_AT`, `ATTEMPT`, `RESTARTS`). A step that may have created the post runs
  again with `_recovering` set, and every first-party driver verifies on the platform before creating.
- Commands `social-poster:reconcile`, `social-poster:prune-idempotency` and `social-poster:prune-temp`.

**Credentials**

- `CredentialsResolver` contract (`social.credentials_resolver`, default `IdentityCredentialsResolver`),
  called at the start of every job run and by `postNow()`, with one re-resolve retry of a rejected
  token when a custom resolver is bound.
- `Credentials::ref()` (keeps tokens out of queue payloads), `with()`, `filled()`, `expiresAt()`,
  `expiresWithin()`, `scopes()`, `missingScopes()`, `redacted()`, `isReference()`, `reference()`.
- `AuthorizesRequests` contract and `social.authorizers` for per-platform request signing.
- The `Feature` enum and scope checks: `requiredScopes()`, `scopesFor()`, `missingScopes()`.

**First comments**

- `SupportsFirstComment` contract with `CommentRules` (length, counter, minimum delay, scopes,
  unknown-scope policy) and `CommentResult` (id, url, payload).
- The comment job carries the full post and the parent result, records the comment under
  `{key}:comment`, retries with backoff, and passes `_recovering` in the parent payload after an
  attempt whose answer was lost (the contract is on `SupportsFirstComment::addFirstComment()`).
  Every first-party driver honours it: Facebook, Instagram, LinkedIn and YouTube look for the
  account's own comment with the same text, Threads for its own reply to the post, Bluesky reuses its
  record key, X reads a duplicate refusal as the earlier reply; when the comments cannot be read, the
  recovery fails as `OutcomeUnknown` with `possiblyPublished` instead of commenting twice.

**Events**

- `PostRetrying`, `PostProcessing`, `PostDeduplicated`, `CommentSkipped` and `CredentialsRejected`.
- New trailing properties: `PostPublished::$correlationId`, `$idempotencyKey`, `$attempt`, `$replayed`;
  `PostFailed::$correlationId`, `$idempotencyKey`, `$attempt`, `$willRetry`, `$possiblyPublished` and
  `errorSummary()`; `PostQueued::$correlationId`, `$idempotencyKey`; `CommentPublished::$url`,
  `$payload`; `CommentFailed::$attempt` and `errorSummary()`.
- Events serialise safely for queued listeners, and payloads from older releases unserialise.

**Results and errors**

- `PostResult::$state` (`published`, `draft`, `scheduled`, `private`, `processing`) and `$idKind`,
  `isPublished()`, `isScheduled()`, `isDraft()`, `isProcessing()`, `toArray()` and `fromArray()`.
- `FailureReason` cases `InvalidContent`, `Validation`, `OutcomeUnknown`, `ProcessingTimeout`,
  `Network`, `NotFound`, `QuotaExceeded`, `Expired` and `Misconfigured`, with `requiresReconnect()` and
  `category()` (`retry`, `verify`, `reconnect`, `user_fix`, `operator`, `not_found`).
- `SocialPosterException::addContext()`, `withFlags()`, `possiblyPublished()`, `isTerminal()`,
  `needsReconnect()` and `errorSummary()`; `TemporaryException::connection()` and `requestNeverSent()`;
  `UnsupportedPlatformException`.

**Media**

- `Media::fromDisk()`, a trailing `$meta` on every factory (known width, height, duration, size, frame
  rate...), `hasForeignScheme()`, `disk()`, `diskPath()`, `isOnDisk()`, `knownMetadata()`.
- `FilesystemMediaGateway`: re-hosts local, disk or (optionally) remote media on a Laravel disk for
  pull-only platforms.
- `MediaTransformer` contract (`social.transformer`), `NullMediaTransformer` and
  `ImageConvertingTransformer` (GD or Imagick).
- Caption counters in `Support\Text`: `CaptionCounter`, `MbStrlenCounter`, `Utf16Counter`,
  `GraphemeCounter`, `XWeightedCounter`, `ThreadsCounter`, and `Urls`. `CaptionRules` takes a counter
  and `maxBytes`.
- `MediaMetadata::$frameRate` and `$rotation`; `ImageRules` gains `maxPixels`, `maxWidth`, `maxHeight`,
  `minSizeBytes`, `convert`, `minWidth`, `minHeight`; `VideoRules` gains `minFrameRate`, `maxFrameRate`,
  `minSizeBytes`.
- `Support\PublicUrl`: the URL policy used by every download and page fetch.

**Driver authoring**

- `AbstractPlatform` helpers: `requireId()`, `stream()`, `clampDelay()`, `requiredCredentials()`,
  `assertCredentials()`, `assertTokenFresh()`, `identityKeys()` (read with the public
  `identityCredentialKeys()`), `accountKey()`, `requiredScopes()`, `transformMedia()`;
  `Concerns\UploadsInChunks` for staged uploads; `Support\RetryAfter`.

**Configuration and operations**

- Every per-platform setting is documented in `config/social.php` with its default; the `api`,
  `async`, `sync` and `media` blocks are deep-merged with the package defaults at boot.
- New keys: `connection`, `after_commit`, `encrypt_jobs`, `tries`, `backoff`, `job_timeout`,
  `max_restarts`, `lock_store`, `async.*`, `sync.*`, `max_recheck_after`, `comment_processing_delay`,
  `comment_tries`, `comment_backoff`, `comment_fail_jobs`, `comment_timeout` (`SOCIAL_COMMENT_TIMEOUT`),
  `http_timeout`, `publish_timeout`, `download_timeout`, `idempotency_connection`, `idempotency_ttl`,
  `idempotency_cache_store`, `credentials_resolver`, `authorizers`, `inspector_timeout`, `ffprobe_path`,
  `inspect_remote`, `inspector_range_bytes`, `inspector_video_range_bytes`, `temp_dir`, `transformer`
  and the `media` block.
- Boot warnings (`SocialPosterServiceProvider::configurationWarnings()`) for a queue `retry_after` not
  longer than the job timeout (the longest publish step or first-comment run), a
  `NullIdempotencyStore`, an `array` or `null` cache store holding `social.lock_store`,
  `social.idempotency_cache_store` or their `cache.default` fallback on an asynchronous queue (it
  disables cross-worker duplicate protection), a Graph version below v25.0, and driver names that are
  not `Platform` cases.
- A derived publish job timeout (`PublishToConnectionJob::configuredTimeout()`), and a derived comment
  job timeout (`AddFirstCommentJob::configuredTimeout()`).
- `tests/Live`: opt-in checks against real accounts, and a `Database` test suite for concurrency.
- CI on PHP 8.2 to 8.5 and Laravel 11 to 13, plus MySQL, MariaDB, PostgreSQL, redis and memcached.

### Changed

- The default idempotency store is `CacheIdempotencyStore` (v1.0: `NullIdempotencyStore`, no
  protection).
- `social.comment_delay` defaults to 60 s (v1.0: 10 s). A driver can require more (LinkedIn and
  YouTube: 60 s).
- Jobs are dispatched after the open database transaction commits (`social.after_commit`, true), and
  their payloads are encrypted when the app has a key (`social.encrypt_jobs`, true).
- The publish job has a timeout (660 s by default, 960 s for Pinterest), fails a run killed by it
  (`failOnTimeout`), and retries up to `social.tries` (5) per step with `social.backoff`. The comment job
  makes `social.comment_tries` (5) attempts with a derived timeout of about 390 s (v1.0: 3 attempts and
  no job timeout; a comment job queued by v1.0 runs with 120 s).
- First-party drivers are registered in code; `config('social.drivers')` holds overrides only, and
  `null` disables a driver.
- `postNow()` retries temporary errors in-process (`social.sync.retries`), hands a long publish to the
  queue after `social.sync.max_wait` (result state `processing`), uses the idempotency store, queues the
  first comment instead of adding it inline (`inlineComment()` restores that), and never stops a fan-out
  half way. It renews its idempotency lease before every step and records each step, so a same-key
  `post()` or `postNow()` during a long synchronous upload steps aside (`PostDeduplicated`), and a
  dispatch that takes over a crashed or stalled run resumes it.
- `post()` returns `QueuedPost` instead of `void`; `withOptions()` is variadic and `using()` takes a
  trailing `$for`.
- An unknown platform throws `UnsupportedPlatformException` (v1.0: `ValueError`).
- Missing credentials fail as `Misconfigured` (v1.0: `InvalidToken`), before any request.
- Connection failures become `TemporaryException` with reason `Network` and context `request_sent`
  (v1.0: `Timeout`).
- Daily quotas (YouTube, TikTok, Instagram 2207042, Bluesky, LinkedIn day throttles, X 24-hour limits)
  fail at once as `PermanentException(RateLimited)` with `retry_at` and `retry_after_hint` instead of
  waiting in the queue.
- `FailureReason::category()` has a `verify` bucket: `OutcomeUnknown` moved there from `retry`, and
  `errorSummary()` reports `verify` for any failure flagged `possibly_published`.
- A refusal that a reconnect cannot fix (TikTok privacy refusals, YouTube `forbiddenPrivacySetting` /
  `forbiddenLicenseSetting`) keeps `InsufficientPermissions` with `reconnect = false`: no
  `CredentialsRejected`, category `user_fix`.
- The first comment is validated with the post: an over-long comment fails validation instead of
  failing after the post is live.
- The account identity in idempotency keys comes from the driver's identity key (`account_id`,
  `user_id`, `author`, `open_id`, `channel_id`, `did`, `board_id`), a generic `account` credential, or a
  `Credentials::ref()`. The token is never used; without an identity, keys are scoped as in v1.0.
- `Credentials` implements `JsonSerializable` and serialises to its redacted copy.
- Remote media downloads go through the URL policy (private networks blocked outside the `local`
  environment and tests, redirects re-checked, size capped). A 4xx on a media URL is a permanent
  `MediaRejected` (v1.0: retried).
- Temporary files moved from the system temp directory to `storage/app/social-poster-tmp`
  (`social.temp_dir`).
- Facebook and Instagram default to Graph API v25.0 (v1.0: v23.0).
- Captions are counted with each platform's rule: X weighted characters, Threads emoji as UTF-8 bytes
  with at most 5 links, Bluesky graphemes and bytes, TikTok UTF-16 code units.
- YouTube: `publish()` returns a `Pending` after opening the upload session; the upload runs in job
  runs of about 45 s. Sources that are not read in ranges (cloud disks, hosts without Range,
  `range_reads = false`) are copied once per upload instead of once per run, so an expiring signed URL
  no longer fails an upload once it was read; `social-poster:prune-temp` sweeps the `sp_youtube_*`
  copies a chain the job ended leaves behind. A run that has already sent chunks leaves the last
  chunk to a fresh run when it may not finish inside the job timeout, so the queue does not kill the
  run while the video is being created. `YouTubeOptions::$privacyStatus` is nullable (null uploads as public unless
  scheduled) and `$categoryId` defaults to `null` (v1.0: `'22'`). `Media::video(thumbnail:)` is used as a
  fallback cover (v1.0 ignored it).
- LinkedIn: text and image posts create the post in a separate commit step (one more continuation);
  documents wait for `AVAILABLE`; video limits follow LinkedIn's 75 KB to 500 MB (v1.0: up to 200 MB); a
  malformed `author` fails as `Misconfigured`; an orphan `{{mention:N}}` marker fails validation.
- X: video defaults follow X's post limits, 1200 s and 8 GB (v1.0: 140 s and 512 MB, the DM limits);
  `media.write` is part of the publish scopes.
- TikTok: the photo caption goes to `description` (4,000) and `->title()` to `title` (90); direct posts
  send the brand toggles as `false` unless set (`api.tiktok.send_brand_defaults`); a draft video sends no
  caption; `reached_active_user_cap` is permanent with `retry_at`.
- Threads: the video rule caps the width at 1920 px (v1.0: the height).
- `composer.json` requires `laravel/framework` ^11|^12|^13, `guzzlehttp/guzzle` ^7.8,
  `symfony/process` ^7|^8 and the `fileinfo`, `json`, `mbstring` and `openssl` extensions.

### Deprecated

- `SupportsComments::comment()` and the adapters on `FacebookDriver`, `InstagramDriver` and
  `LinkedInDriver`: implement `SupportsFirstComment`. Removed in 2.0.
- `ThreadsDriver::publishContainer()`: no longer called; override `publishNow()`.
- `AbstractPlatform::bytes()` for large files: use `stream()`.
- `LinkedInDriver::assetStatus()`, `uploadVideoChunks()` and `urnId()`; `XDriver::appendChunks()` and
  `mediaStatus()`; `TikTokDriver::utf16Length()`.
- The permissive media defaults: `social.media.local_roots = null` (logs a deprecation notice) and
  `social.media.allow_http = true`. 2.0 requires `local_roots`, refuses plain http and blocks private
  networks by default.

### Removed

- The protected `TikTokDriver::initVideo()`, `initPhoto()`, `putChunks()` and `awaitPublish()`: the
  phased flow no longer calls them. Override `prepareVideo()`, `preparePhoto()`, `prepareFileUpload()`,
  `putChunk()` or `wait()`.

### Fixed

- A listener, store or queue error after a successful publish no longer re-publishes the post or
  reports it as failed.
- A timeout or lost connection on a create call (Facebook `/feed`, Instagram `media_publish`,
  `threads_publish`, X `POST /2/tweets`, LinkedIn `POST /rest/posts`, YouTube's final chunk, TikTok's
  init, Pinterest `POST /pins`) is no longer retried blind: the step is verified before anything is
  created again, or reported as possibly published.
- An idempotency key now includes the account, so a fan-out to two accounts of one platform no longer
  drops the second post or replays the first account's result.
- `DatabaseIdempotencyStore::forget()` no longer deletes published records, and `markPending()` never
  downgrades them.
- Unexpected exceptions and worker deaths are reported (`PostFailed`) instead of being lost silently.
- A post that is still processing when its poll budget ends is no longer reported as failed:
  continuations run against a wall-clock deadline.
- The 'sync' queue no longer drops temporary failures silently.
- First comments: a replay no longer posts the comment twice; LinkedIn's 404 before the post
  propagates is retried; comments are no longer attempted on stories or scheduled posts; a comment
  failure in `postNow()` no longer marks the live post as failed.
- Facebook: Reel and video-story ids are prefixed with the Page id (Graph refused the bare `post_id`
  for comments and permalinks); subcode 2207003 is retried; transient codes are `ServerError`, not
  `RateLimited`.
- Instagram: accounts connected with Instagram Login work (graph.instagram.com); `PUBLISHED`,
  `EXPIRED` and Meta-side `ERROR` containers are handled; token, throttle, permission and the
  documented 2207xxx codes are mapped.
- Threads: the carousel parent is polled before publishing (4279009 is retried), `PUBLISHED` and
  `EXPIRED` containers are handled, and token, throttle and link-limit errors are mapped.
- X: 1080p and vertical videos are accepted (v1.0 capped them at 1280x1280); a STATUS without
  `processing_info` counts as ready; duplicate, locked/suspended, credits and 429 answers are mapped.
- LinkedIn: video status is read from the Videos API (v1.0 used the legacy Assets API); `|` and a `#`
  that does not start a hashtag are escaped; 401, 403, 408, 409 and 429 are classified.
- TikTok: `spam_risk_*` codes are permanent; `token_not_authorized_for_specified_publish_id` is
  `NotFound`, not an invalid token; restartable `FAILED` reasons publish again.
- YouTube: the upload resumes from the session instead of starting a new one (which could create a
  second video), and the description limit is 5,000 bytes.
- `composer.json` no longer conflicts with Laravel 11 and 12 (`symfony/process` ^7|^8) and declares the
  HTTP client it uses.

### Security

- Credentials are redacted in `var_dump()`, `print_r()` and `json_encode()`, marked
  `#[\SensitiveParameter]`, and kept out of queue payloads with `Credentials::ref()`. Job payloads are
  encrypted by default.
- Error logs redact tokens (including Bearer and DPoP values in raw bodies) and drop the
  `Authorization`, `Cookie` and `DPoP` headers; the request body a TikTok init error carries has its
  URL query strings redacted. Exceptions given to queued listeners are portable copies without
  requests, responses, credentials or frame arguments.
- Media URLs and link-card pages are fetched under one policy: private and reserved addresses blocked
  (outside the `local` environment and tests), the connection pinned to the checked address, every
  redirect checked again, optional host allow-list, download size caps that stop the transfer.
- Sources on schemes other than `http(s)://` and `file://` are refused before PHP opens them; disk
  paths that leave the disk root are refused; `social.media.local_roots` limits local files.
- `FilesystemMediaGateway` keeps an extension only for media formats (anything else is stored as
  `.bin`), so a re-hosted copy can never be served as HTML, SVG or PHP.
- `ImageConvertingTransformer` refuses images above `social.media.max_convert_pixels` before decoding
  them.
- ffprobe never fetches a remote URL itself while private networks are blocked: the first bytes are
  downloaded and probed locally.
- The YouTube upload session URL must be on a Google host, and a Pinterest `api_base` on
  `*.pinterest.com`, so the token is never sent elsewhere.

## [1.0.0] - 2026-09-03

### Added

- First release: a fluent builder (`SocialPoster::on(...)->using(...)->media(...)->caption(...)`) with
  `validate()`, `postNow()` and queued `post()`.
- Drivers for Facebook, Instagram, Threads, LinkedIn (with `LinkedInMention`), X, TikTok (drafts and
  direct posts) and YouTube.
- Asynchronous publishing through `Pending` states and a self-re-dispatching `PublishToConnectionJob`.
- First comments on Facebook, Instagram and LinkedIn (`SupportsComments`, `AddFirstCommentJob`).
- Optional duplicate protection with `DatabaseIdempotencyStore`.
- `TemporaryException`, `PermanentException`, `ValidationException` and `FailureReason`; error logging
  of every failed platform response.
- `PostQueued`, `PostPublished`, `PostFailed`, `CommentPublished` and `CommentFailed` events with
  correlation metadata.
- `LocalMediaGateway`, `FFProbeInspector`, typed platform options and the `extra` passthrough.

[1.7.2]: https://github.com/Pr4w/Laravel-Social-Poster/compare/v1.7.1...v1.7.2
[1.7.1]: https://github.com/Pr4w/Laravel-Social-Poster/compare/v1.7.0...v1.7.1
[1.7.0]: https://github.com/Pr4w/Laravel-Social-Poster/compare/v1.6.0...v1.7.0
[1.6.0]: https://github.com/Pr4w/Laravel-Social-Poster/compare/v1.5.0...v1.6.0
[1.5.0]: https://github.com/Pr4w/Laravel-Social-Poster/compare/v1.4.0...v1.5.0
[1.4.0]: https://github.com/Pr4w/Laravel-Social-Poster/compare/v1.3.1...v1.4.0
[1.3.1]: https://github.com/Pr4w/Laravel-Social-Poster/compare/v1.3.0...v1.3.1
[1.3.0]: https://github.com/Pr4w/Laravel-Social-Poster/compare/v1.2.0...v1.3.0
[1.2.0]: https://github.com/Pr4w/Laravel-Social-Poster/compare/v1.1.10...v1.2.0
[1.1.10]: https://github.com/Pr4w/Laravel-Social-Poster/compare/v1.1.9...v1.1.10
[1.1.9]: https://github.com/Pr4w/Laravel-Social-Poster/compare/v1.1.8...v1.1.9
[1.1.8]: https://github.com/Pr4w/Laravel-Social-Poster/compare/v1.1.7...v1.1.8
[1.1.7]: https://github.com/Pr4w/Laravel-Social-Poster/compare/v1.1.6...v1.1.7
[1.1.6]: https://github.com/Pr4w/Laravel-Social-Poster/compare/v1.1.5...v1.1.6
[1.1.5]: https://github.com/Pr4w/Laravel-Social-Poster/compare/v1.1.4...v1.1.5
[1.1.4]: https://github.com/Pr4w/Laravel-Social-Poster/compare/v1.1.3...v1.1.4
[1.1.3]: https://github.com/Pr4w/Laravel-Social-Poster/compare/v1.1.2...v1.1.3
[1.1.2]: https://github.com/Pr4w/Laravel-Social-Poster/compare/v1.1.0...v1.1.2
[1.1.0]: https://github.com/Pr4w/Laravel-Social-Poster/compare/v1.0.0...v1.1.0
[1.0.0]: https://github.com/Pr4w/Laravel-Social-Poster/releases/tag/v1.0.0
