<?php

/*
 * checkTaggable(): whether Instagram can tag accounts, checked before
 * publishing with test containers that are never published.
 */

namespace SocialPoster\Tests\Feature\Platforms\InstagramTaggableCheck;

use const SocialPoster\Tests\Fixtures\Instagram\IG_MEDIA;
use const SocialPoster\Tests\Fixtures\Instagram\IG_PUBLISH;

use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use PHPUnit\Framework\AssertionFailedError;
use SocialPoster\Contracts\CredentialsResolver;
use SocialPoster\Contracts\MediaGateway;
use SocialPoster\Enums\FailureReason;
use SocialPoster\Enums\Platform;
use SocialPoster\Exceptions\PermanentException;
use SocialPoster\Exceptions\TemporaryException;
use SocialPoster\Facades\SocialPoster;
use SocialPoster\Gateways\LocalMediaGateway;
use SocialPoster\Platforms\Instagram\InstagramDriver;
use SocialPoster\Platforms\Instagram\InstagramOptions;
use SocialPoster\SocialManager;
use SocialPoster\ValueObjects\Credentials;
use SocialPoster\ValueObjects\Media;
use SocialPoster\ValueObjects\PreparedPost;
use SocialPoster\ValueObjects\TaggableCheck;

use function SocialPoster\Tests\Fixtures\Instagram\igCreds;
use function SocialPoster\Tests\Fixtures\Instagram\igErr;
use function SocialPoster\Tests\Fixtures\Instagram\igFake;
use function SocialPoster\Tests\Fixtures\Instagram\igPost;
use function SocialPoster\Tests\Fixtures\Instagram\igRes;
use function SocialPoster\Tests\Fixtures\Instagram\igSent;
use function SocialPoster\Tests\Fixtures\Instagram\igSeq;

require_once __DIR__.'/../../Fixtures/instagram/helpers.php';

const CHECK_IMAGE = 'https://cdn.example.com/check.jpg';

beforeEach(function () {
    config(['social.api.instagram.graph_version' => 'v25.0']);
});

/** A 2207018 refusal naming these accounts, as Meta words it. */
function refused(string ...$accounts): Closure
{
    return igRes(['error' => [
        'message' => 'Invalid user id',
        'type' => 'OAuthException',
        'code' => 110,
        'error_subcode' => 2207018,
        'is_transient' => false,
        'error_user_title' => 'Cannot load user with a private profile or invalid username',
        'error_user_msg' => 'The following user(s) cannot be accessed: '.implode(', ', $accounts),
    ]], 400);
}

/** The usernames a create sends, in user_tags and collaborators. */
function sent(Request $request): array
{
    $data = $request->data();

    return array_merge(array_column((array) ($data['user_tags'] ?? []), 'username'), (array) ($data['collaborators'] ?? []));
}

/**
 * Refuses a create naming the refused accounts it still sends: all at once,
 * or the first one only.
 *
 * @param  list<string>  $refused
 */
function refusing(array $refused, bool $oneAtATime = false): Closure
{
    $count = 0;

    return static function (Request $request) use ($refused, $oneAtATime, &$count) {
        $named = array_values(array_intersect($refused, sent($request)));

        if ($named !== []) {
            return refused(...($oneAtATime ? [$named[0]] : $named))();
        }

        return Http::response(['id' => 'check-'.(++$count)]);
    };
}

function check(array $userTags = [], array $collaborators = [], Media|string|null $image = CHECK_IMAGE): TaggableCheck
{
    return SocialPoster::on('instagram')->using(igCreds())->checkTaggable($userTags, $collaborators, $image);
}

// --- Results -------------------------------------------------------------------------------

it('creates one test container with every account, never publishes it, and calls them all taggable', function () {
    igFake([IG_MEDIA => igRes(['id' => 'check-1'])]);

    $check = check(['@Alice', 'bob', 'alice'], ['partner']);

    $create = igSent(IG_MEDIA);

    expect($check->conclusive)->toBeTrue()
        ->and($check->taggable)->toBe(['alice', 'bob', 'partner'])
        ->and($check->untaggable)->toBe([])
        ->and($check->unknown)->toBe([])
        ->and($check->reason)->toBeNull()
        ->and($check->containers)->toBe(1)
        ->and($create)->toHaveCount(1)
        ->and($create[0]->data())->toBe([
            'image_url' => CHECK_IMAGE,
            'user_tags' => [['username' => 'alice', 'x' => 0.5, 'y' => 0.5], ['username' => 'bob', 'x' => 0.5, 'y' => 0.5]],
            'collaborators' => ['partner'],
        ])
        ->and($create[0]->hasHeader('Authorization', 'Bearer EAAGtoken123'))->toBeTrue()
        ->and(igSent(IG_PUBLISH))->toBe([]);
});

it('takes out a refused account and creates again', function () {
    igFake([IG_MEDIA => refusing(['bad'])]);

    $check = check(['bad', 'ok'], ['partner']);
    $creates = igSent(IG_MEDIA);

    expect($check->conclusive)->toBeTrue()
        ->and($check->untaggable)->toBe(['bad'])
        ->and($check->taggable)->toBe(['ok', 'partner'])
        ->and($check->containers)->toBe(1)
        ->and($creates)->toHaveCount(2)
        ->and(sent($creates[1]))->toBe(['ok', 'partner']);
});

it('finds refused accounts named together, or one per create', function (bool $oneAtATime, int $creates) {
    igFake([IG_MEDIA => refusing(['a', 'b'], $oneAtATime)]);

    $check = check(['a', 'ok'], ['b']);

    expect($check->untaggable)->toBe(['a', 'b'])
        ->and($check->taggable)->toBe(['ok'])
        ->and($check->conclusive)->toBeTrue()
        ->and(igSent(IG_MEDIA))->toHaveCount($creates);
})->with([
    'together' => [false, 2],
    'one per create' => [true, 3],
]);

it('reports every account refused when none is left to create with', function () {
    igFake([IG_MEDIA => refusing(['a', 'b'])]);

    $check = check(['a'], ['b']);

    expect($check->untaggable)->toBe(['a', 'b'])
        ->and($check->taggable)->toBe([])
        ->and($check->conclusive)->toBeTrue()
        ->and($check->containers)->toBe(0)
        ->and(igSent(IG_MEDIA))->toHaveCount(1);
});

it('checks each account on its own when Meta names none of them', function () {
    igFake([IG_MEDIA => static function (Request $request) {
        $names = sent($request);

        if (in_array('bad', $names, true)) {
            // A wording the parser cannot read.
            return igRes(['error' => ['message' => 'Invalid user id', 'code' => 110, 'error_subcode' => 2207018, 'error_user_msg' => 'Some accounts are not available.']], 400)();
        }

        return Http::response(['id' => 'c-'.implode('-', $names)]);
    }]);

    $check = check(['bad', 'ok'], ['partner']);

    expect($check->untaggable)->toBe(['bad'])
        ->and($check->taggable)->toBe(['ok', 'partner'])
        ->and($check->conclusive)->toBeTrue()
        ->and(igSent(IG_MEDIA))->toHaveCount(4);
});

it('splits the accounts into containers of 20 user tags and 3 collaborators', function () {
    igFake([IG_MEDIA => refusing([])]);

    $tags = array_map(static fn (int $n) => "tag{$n}", range(1, 25));
    $collabs = ['c1', 'c2', 'c3', 'c4'];
    $check = check($tags, $collabs);
    $creates = igSent(IG_MEDIA);

    expect($creates)->toHaveCount(2)
        ->and($creates[0]->data()['user_tags'])->toHaveCount(20)
        ->and($creates[0]->data()['collaborators'])->toBe(['c1', 'c2', 'c3'])
        ->and($creates[1]->data()['user_tags'])->toHaveCount(5)
        ->and($creates[1]->data()['collaborators'])->toBe(['c4'])
        ->and($check->taggable)->toHaveCount(29)
        ->and($check->containers)->toBe(2);
});

it('refuses a string that cannot be a username without a call', function () {
    Http::fake();

    $check = check(['not a name!', '', '@'], []);

    expect($check->untaggable)->toBe(['not a name!'])
        ->and($check->conclusive)->toBeTrue();

    Http::assertNothingSent();
});

it('makes no call when there is nothing to check', function () {
    Http::fake();

    $check = check();

    expect($check->conclusive)->toBeTrue()
        ->and($check->toArray()['taggable'])->toBe([]);

    Http::assertNothingSent();
});

// --- Not conclusive --------------------------------------------------------------------------

it('leaves the accounts unknown when Instagram refuses for another reason', function (Closure $answer, FailureReason $reason) {
    igFake([IG_MEDIA => $answer]);

    $check = check(['alice'], ['partner']);

    expect($check->conclusive)->toBeFalse()
        ->and($check->unknown)->toBe(['alice', 'partner'])
        ->and($check->taggable)->toBe([])
        ->and($check->untaggable)->toBe([])
        ->and($check->reason)->toBe($reason)
        ->and($check->message)->not->toBeEmpty()
        ->and($check->isTaggable('alice'))->toBeNull();
})->with([
    'image refused' => [igErr('media_fetch_failed'), FailureReason::MediaRejected],
    'expired token' => [igErr('token_expired'), FailureReason::InvalidToken],
    'server error' => [igErr('server_error'), FailureReason::ServerError],
    'throttled' => [igErr('user_throttle'), FailureReason::RateLimited],
]);

it('leaves the accounts unknown on a network failure', function () {
    Http::fake(fn () => throw new ConnectionException('cURL error 6: Could not resolve host'));

    $check = check(['alice']);

    expect($check->conclusive)->toBeFalse()
        ->and($check->unknown)->toBe(['alice'])
        ->and($check->reason)->toBe(FailureReason::Network);
});

it('keeps what an earlier container settled when a later one fails', function () {
    igFake([IG_MEDIA => igSeq(refused('tag1'), igRes(['id' => 'check-1']), igErr('server_error'))]);

    $tags = array_map(static fn (int $n) => "tag{$n}", range(1, 22));
    $check = check($tags);

    expect($check->untaggable)->toBe(['tag1'])
        ->and($check->taggable)->toHaveCount(19)
        ->and($check->unknown)->toBe(['tag21', 'tag22'])
        ->and($check->conclusive)->toBeFalse()
        ->and($check->reason)->toBe(FailureReason::ServerError)
        ->and($check->containers)->toBe(1);
});

it('reports missing credentials as not conclusive', function () {
    Http::fake();

    $check = SocialPoster::on('instagram')->checkTaggable(['alice'], [], CHECK_IMAGE);

    expect($check->conclusive)->toBeFalse()
        ->and($check->unknown)->toBe(['alice'])
        ->and($check->reason)->toBe(FailureReason::Misconfigured);

    Http::assertNothingSent();
});

// --- The builder ---------------------------------------------------------------------------

it('uses the configured image when the call passes none', function () {
    config(['social.api.instagram.taggable_check_image' => 'https://cdn.example.com/configured.jpg']);
    igFake([IG_MEDIA => igRes(['id' => 'check-1'])]);

    SocialPoster::on('instagram')->using(igCreds())->checkTaggable(['alice']);

    expect(igSent(IG_MEDIA)[0]->data()['image_url'])->toBe('https://cdn.example.com/configured.jpg');
});

it('refuses what it cannot check', function (Closure $call, string $message) {
    expect($call)->toThrow(InvalidArgumentException::class, $message);
})->with([
    'no image' => [fn () => check(['alice'], [], null), 'needs an image'],
    'a video' => [fn () => check(['alice'], [], Media::video('https://cdn.example.com/v.mp4')), 'needs an image'],
    'two platforms' => [fn () => SocialPoster::on('instagram', 'facebook')->checkTaggable(['alice'], [], CHECK_IMAGE), 'one platform at a time'],
    'a platform that cannot check' => [fn () => SocialPoster::on('x')->checkTaggable(['alice'], [], CHECK_IMAGE), 'x cannot check'],
]);

it('checks with the credentials the resolver returns', function () {
    app()->instance(CredentialsResolver::class, new class implements CredentialsResolver
    {
        public function resolve(Platform $platform, Credentials $dispatched, array $metadata): Credentials
        {
            return Credentials::make(igCreds(['access_token' => 'EAAGfresh']));
        }
    });
    igFake([IG_MEDIA => igRes(['id' => 'check-1'])]);

    check(['alice']);

    expect(igSent(IG_MEDIA)[0]->hasHeader('Authorization', 'Bearer EAAGfresh'))->toBeTrue();
});

it('fires no event and logs only a failure that is not a refusal', function (bool $refusal) {
    config(['social.error_logging' => true]);
    Event::fake();
    $log = Log::spy();
    $log->shouldReceive('channel')->andReturn($log);

    igFake([IG_MEDIA => $refusal ? refusing(['bad']) : igErr('token_expired')]);
    check(['bad', 'ok']);

    Event::assertNothingDispatched();

    if ($refusal) {
        Log::shouldNotHaveReceived('error');
    } else {
        Log::shouldHaveReceived('error')->once();
    }
})->with(['refusal' => [true], 'expired token' => [false]]);

it('leaves the dropped accounts of a publish on the same driver untouched', function () {
    config(['social.api.instagram.drop_untaggable' => true]);
    igFake([IG_MEDIA => refusing(['bad'])]);

    check(['bad', 'ok']);

    $driver = app(SocialManager::class)->driver('instagram');
    $pending = $driver->publish(igPost(options: new InstagramOptions(collaborators: ['ok'])));

    expect($pending->state)->not->toHaveKey('untaggable');
});

// --- TaggableCheck and the fake --------------------------------------------------------------

it('answers per account and per role, and serialises', function () {
    $check = TaggableCheck::fromRoles(
        Platform::Instagram,
        ['ok' => true, 'bad' => false, 'later' => null, 'both' => true],
        ['both' => false, 'partner' => true],
        1,
        new TemporaryException('Throttled', Platform::Instagram, FailureReason::RateLimited),
    );

    expect($check->isTaggable('@OK'))->toBeTrue()
        ->and($check->isTaggable('bad'))->toBeFalse()
        ->and($check->isTaggable('later'))->toBeNull()
        ->and($check->isTaggable('stranger'))->toBeNull()
        ->and($check->isTaggable('both'))->toBeFalse()
        ->and($check->asUserTag('both'))->toBeTrue()
        ->and($check->asCollaborator('both'))->toBeFalse()
        ->and($check->asCollaborator('ok'))->toBeNull()
        ->and($check->conclusive)->toBeFalse()
        ->and(json_decode((string) json_encode($check), true))->toBe([
            'platform' => 'instagram',
            'conclusive' => false,
            'taggable' => ['ok', 'partner'],
            'untaggable' => ['bad', 'both'],
            'unknown' => ['later'],
            'user_tags' => ['ok' => true, 'bad' => false, 'later' => null, 'both' => true],
            'collaborators' => ['both' => false, 'partner' => true],
            'reason' => 'rate_limited',
            'message' => 'Throttled',
            'containers' => 1,
        ]);

    // Settled: the error is dropped.
    $settled = TaggableCheck::fromRoles(Platform::Instagram, ['ok' => true], [], 1, new TemporaryException('x', Platform::Instagram, FailureReason::ServerError));

    expect($settled->conclusive)->toBeTrue()
        ->and($settled->reason)->toBeNull()
        ->and($settled->error)->toBeNull();
});

it('is faked without a call: taggable unless refused', function () {
    Http::fake();
    $fake = SocialPoster::fake()->refuseTagging('@Bad');

    $check = SocialPoster::on('instagram')->checkTaggable(['bad', 'ok', 'not a name!'], ['partner'], CHECK_IMAGE);

    expect($check->untaggable)->toBe(['bad', 'not a name!'])
        ->and($check->taggable)->toBe(['ok', 'partner'])
        ->and($check->conclusive)->toBeTrue()
        ->and($fake->taggableChecks())->toHaveCount(1);

    $fake->assertCheckedTaggable(fn (array $tags, array $collaborators) => $tags === ['bad', 'ok', 'not a name!'] && $collaborators === ['partner']);
    Http::assertNothingSent();

    expect(fn () => $fake->assertCheckedTaggable(fn (array $tags) => $tags === ['other']))->toThrow(AssertionFailedError::class);
});

it('checks the platform and the image under the fake as for real', function (Closure $call, string $message) {
    SocialPoster::fake();

    expect($call)->toThrow(InvalidArgumentException::class, $message);
})->with([
    'a platform that cannot check' => [fn () => SocialPoster::on('x')->checkTaggable(['alice'], [], CHECK_IMAGE), 'x cannot check'],
    'no image' => [fn () => SocialPoster::on('instagram')->checkTaggable(['alice']), 'needs an image'],
]);

// --- Failures that never throw ---------------------------------------------------------------

it('keeps what it settled when a later create throws, instead of throwing', function () {
    $calls = 0;
    Http::fake(function () use (&$calls) {
        if (++$calls > 1) {
            throw new \RuntimeException('signing key service unreachable');
        }

        return Http::response(['id' => 'check-1']);
    });

    $tags = array_map(static fn (int $n) => "tag{$n}", range(1, 21));
    $check = check($tags);

    expect($check->taggable)->toHaveCount(20)
        ->and($check->unknown)->toBe(['tag21'])
        ->and($check->reason)->toBe(FailureReason::Unknown)
        ->and($check->message)->toContain('signing key service unreachable')
        ->and($check->containers)->toBe(1);
});

it('reports a request authorizer that cannot be built as not conclusive', function () {
    config(['social.authorizers.instagram' => 'App\\Missing\\Authorizer']);
    Http::fake();

    $check = check(['alice']);

    expect($check->unknown)->toBe(['alice'])
        ->and($check->reason)->toBe(FailureReason::Misconfigured);

    Http::assertNothingSent();
});

it('reports a resolver that throws as not conclusive', function () {
    app()->instance(CredentialsResolver::class, new class implements CredentialsResolver
    {
        public function resolve(Platform $platform, Credentials $dispatched, array $metadata): Credentials
        {
            throw new \RuntimeException('token store down');
        }
    });
    Http::fake();

    $check = check(['alice', 'not a name!']);

    expect($check->unknown)->toBe(['alice'])
        ->and($check->untaggable)->toBe(['not a name!'])
        ->and($check->reason)->toBe(FailureReason::Unknown)
        ->and($check->message)->toContain('token store down');
});

it('re-resolves a rejected token once and checks the accounts left again', function (bool $freshWorks) {
    $resolved = 0;
    app()->instance(CredentialsResolver::class, new class($resolved) implements CredentialsResolver
    {
        public function __construct(public int &$resolved) {}

        public function resolve(Platform $platform, Credentials $dispatched, array $metadata): Credentials
        {
            return Credentials::make(igCreds(['access_token' => ++$this->resolved === 1 ? 'EAAGstale' : 'EAAGfresh']));
        }
    });
    igFake([IG_MEDIA => static fn (Request $request) => $freshWorks && $request->hasHeader('Authorization', 'Bearer EAAGfresh')
        ? Http::response(['id' => 'check-1'])
        : igErr('token_invalid')()]);

    $check = check(['alice'], ['partner']);

    expect($resolved)->toBe(2)
        ->and(igSent(IG_MEDIA))->toHaveCount(2);

    if ($freshWorks) {
        expect($check->conclusive)->toBeTrue()
            ->and($check->taggable)->toBe(['alice', 'partner'])
            ->and($check->reason)->toBeNull();
    } else {
        expect($check->conclusive)->toBeFalse()
            ->and($check->unknown)->toBe(['alice', 'partner'])
            ->and($check->reason)->toBe(FailureReason::InvalidToken)
            ->and($check->error)->toBeInstanceOf(PermanentException::class);
    }
})->with(['fresh token works' => [true], 'rejected again' => [false]]);

it('does not count a create answered without an id', function () {
    igFake([IG_MEDIA => igRes([])]);

    $check = check(['alice']);

    expect($check->unknown)->toBe(['alice'])
        ->and($check->reason)->toBe(FailureReason::ServerError)
        ->and($check->containers)->toBe(0);
});

it('calls an account in both roles taggable only once both were accepted', function () {
    // tag in the first container, collaborator in the second, which fails.
    igFake([IG_MEDIA => igSeq(igRes(['id' => 'check-1']), igErr('server_error'))]);

    $check = check(['shared'], ['c1', 'c2', 'c3', 'shared']);

    expect($check->taggable)->toBe(['c1', 'c2', 'c3'])
        ->and($check->unknown)->toBe(['shared'])
        ->and($check->conclusive)->toBeFalse()
        ->and($check->reason)->toBe(FailureReason::ServerError);
});

it('refuses the bad strings without resolving credentials, and merges keyed lists', function () {
    app()->instance(CredentialsResolver::class, new class implements CredentialsResolver
    {
        public function resolve(Platform $platform, Credentials $dispatched, array $metadata): Credentials
        {
            throw new \RuntimeException('must not be called');
        }
    });

    $check = SocialPoster::on('instagram')->checkTaggable(['not a name!'], [], CHECK_IMAGE);

    expect($check->untaggable)->toBe(['not a name!'])
        ->and($check->conclusive)->toBeTrue()
        ->and($check->reason)->toBeNull();

    app()->forgetInstance(CredentialsResolver::class);
    igFake([IG_MEDIA => igRes(['id' => 'check-1'])]);

    $keyed = check(['a' => 'alice', 12345], ['a' => 'bob']);

    expect($keyed->taggable)->toBe(['alice', '12345', 'bob']);
});

it('refuses a video given as a URL', function () {
    expect(fn () => check(['alice'], [], 'https://cdn.example.com/clip.mp4'))
        ->toThrow(InvalidArgumentException::class, 'needs an image');
});

it('cleans up the temporary media of the check', function () {
    $gateway = new class implements MediaGateway
    {
        public int $cleanups = 0;

        public function canProvideUrl(Media $media): bool
        {
            return true;
        }

        public function url(Media $media): string
        {
            return $media->source;
        }

        public function path(Media $media): string
        {
            return $media->source;
        }

        public function cleanup(): void
        {
            $this->cleanups++;
        }
    };
    app()->instance(MediaGateway::class, $gateway);
    igFake([IG_MEDIA => igRes(['id' => 'check-1'])]);

    check(['alice']);

    expect($gateway->cleanups)->toBe(1);
});

it('ignores an account Meta names that the request does not contain', function () {
    igFake([IG_MEDIA => igSeq(refused('bad', 'stranger'), igRes(['id' => 'check-1']))]);

    $check = check(['bad', 'ok']);

    expect($check->untaggable)->toBe(['bad'])
        ->and($check->taggable)->toBe(['ok'])
        ->and($check->isTaggable('stranger'))->toBeNull();
});

// --- 2207066: cannot be tagged on this media -------------------------------------------------

/** A 2207066 refusal for this account, as Meta words it. */
function notOnMedia(?string $account): Closure
{
    return igRes(['error' => [
        'message' => 'User not visible',
        'type' => 'OAuthException',
        'code' => 210,
        'error_subcode' => 2207066,
        'is_transient' => false,
        'error_user_msg' => $account === null ? 'This user cannot be tagged.' : "The user {$account} cannot be tagged on this media.",
        'error_user_title' => 'Cannot Tag User on Media',
    ]], 400);
}

/**
 * Answers like Meta did live: collaborators first (private or missing ones
 * named together, then one that cannot collaborate), then user tags, then
 * the container.
 *
 * @param  list<string>  $missing  private or nonexistent
 * @param  list<string>  $noCollab  taggable, but not as a collaborator
 */
function likeMeta(array $missing, array $noCollab): Closure
{
    $count = 0;

    return static function (Request $request) use ($missing, $noCollab, &$count) {
        $data = $request->data();
        $collabs = (array) ($data['collaborators'] ?? []);
        $tags = array_column((array) ($data['user_tags'] ?? []), 'username');

        if (($named = array_values(array_intersect($collabs, $missing))) !== []) {
            return refused(...$named)();
        }

        if (($named = array_values(array_intersect($collabs, $noCollab))) !== []) {
            return notOnMedia($named[0])();
        }

        if (($named = array_values(array_intersect($tags, $missing))) !== []) {
            return refused(...$named)();
        }

        return Http::response(['id' => 'check-'.(++$count)]);
    };
}

it('settles an account taggable as a user tag but refused as a collaborator', function () {
    igFake([IG_MEDIA => likeMeta([], ['public.person'])]);

    $check = check(['public.person'], ['public.person']);
    $creates = igSent(IG_MEDIA);

    expect($check->asUserTag('public.person'))->toBeTrue()
        ->and($check->asCollaborator('public.person'))->toBeFalse()
        ->and($check->untaggable)->toBe(['public.person'])
        ->and($check->conclusive)->toBeTrue()
        ->and($check->reason)->toBeNull()
        ->and($check->containers)->toBe(1)
        ->and($creates)->toHaveCount(2)
        ->and($creates[1]->data())->not->toHaveKey('collaborators')
        ->and(sent($creates[1]))->toBe(['public.person']);
});

it('settles every account of the live mixed request', function () {
    igFake([IG_MEDIA => likeMeta(['private.account', 'missing.one'], ['public.person'])]);

    $check = check(['instagram', 'private.account', 'public.person'], ['missing.one', 'public.person']);

    expect($check->conclusive)->toBeTrue()
        ->and($check->taggable)->toBe(['instagram'])
        ->and($check->untaggable)->toBe(['private.account', 'public.person', 'missing.one'])
        ->and($check->userTags)->toBe(['instagram' => true, 'private.account' => false, 'public.person' => true])
        ->and($check->collaborators)->toBe(['missing.one' => false, 'public.person' => false])
        ->and($check->containers)->toBe(1)
        ->and(igSent(IG_MEDIA))->toHaveCount(4);
});

it('checks each account in each role when a 2207066 names nobody', function () {
    igFake([IG_MEDIA => static function (Request $request) {
        $collabs = (array) ($request->data()['collaborators'] ?? []);

        return in_array('solo', $collabs, true) ? notOnMedia(null)() : Http::response(['id' => 'c1']);
    }]);

    $check = check(['tagged'], ['solo', 'partner']);

    expect($check->asCollaborator('solo'))->toBeFalse()
        ->and($check->asCollaborator('partner'))->toBeTrue()
        ->and($check->asUserTag('tagged'))->toBeTrue()
        ->and($check->conclusive)->toBeTrue()
        // The refused request, then one per account and role.
        ->and(igSent(IG_MEDIA))->toHaveCount(4);
});

it('keeps the per-role answers across a re-resolved token', function () {
    $resolved = 0;
    app()->instance(CredentialsResolver::class, new class($resolved) implements CredentialsResolver
    {
        public function __construct(public int &$resolved) {}

        public function resolve(Platform $platform, Credentials $dispatched, array $metadata): Credentials
        {
            return Credentials::make(igCreds(['access_token' => ++$this->resolved === 1 ? 'EAAGstale' : 'EAAGfresh']));
        }
    });
    $meta = likeMeta([], ['public.person']);
    igFake([IG_MEDIA => static function (Request $request) use ($meta) {
        // The stale token is refused once the collaborator was settled.
        if ($request->hasHeader('Authorization', 'Bearer EAAGstale') && ! isset($request->data()['collaborators'])) {
            return igErr('token_invalid')();
        }

        return $meta($request);
    }]);

    $check = check(['public.person', 'ok'], ['public.person']);

    expect($check->conclusive)->toBeTrue()
        ->and($check->asCollaborator('public.person'))->toBeFalse()
        ->and($check->asUserTag('public.person'))->toBeTrue()
        ->and($check->asUserTag('ok'))->toBeTrue()
        ->and($check->containers)->toBe(1);
});

it('answers per role under the fake', function () {
    SocialPoster::fake()->refuseTagging('bad');

    $check = SocialPoster::on('instagram')->checkTaggable(['bad', 'ok'], ['ok'], CHECK_IMAGE);

    expect($check->userTags)->toBe(['bad' => false, 'ok' => true])
        ->and($check->collaborators)->toBe(['ok' => true]);
});

// --- Open role answers and 1.6.0 drivers -----------------------------------------------------

it('is not conclusive while one role of a refused account is open, and keeps the reason', function () {
    igFake([IG_MEDIA => igSeq(notOnMedia('public.person'), igErr('server_error'))]);

    $check = check(['public.person'], ['public.person']);

    expect($check->untaggable)->toBe(['public.person'])
        ->and($check->asCollaborator('public.person'))->toBeFalse()
        ->and($check->asUserTag('public.person'))->toBeNull()
        ->and($check->conclusive)->toBeFalse()
        ->and($check->reason)->toBe(FailureReason::ServerError)
        ->and($check->error)->not->toBeNull();
});

it('re-resolves a token for an open role of a refused account', function () {
    $resolved = 0;
    app()->instance(CredentialsResolver::class, new class($resolved) implements CredentialsResolver
    {
        public function __construct(public int &$resolved) {}

        public function resolve(Platform $platform, Credentials $dispatched, array $metadata): Credentials
        {
            return Credentials::make(igCreds(['access_token' => ++$this->resolved === 1 ? 'EAAGstale' : 'EAAGfresh']));
        }
    });
    $meta = likeMeta([], ['public.person']);
    igFake([IG_MEDIA => static fn (Request $request) => $request->hasHeader('Authorization', 'Bearer EAAGstale') && ! isset($request->data()['collaborators'])
        ? igErr('token_invalid')()
        : $meta($request)]);

    $check = check(['public.person'], ['public.person']);

    expect($resolved)->toBe(2)
        ->and($check->asUserTag('public.person'))->toBeTrue()
        ->and($check->asCollaborator('public.person'))->toBeFalse()
        ->and($check->conclusive)->toBeTrue();
});

it('reads a driver that returns only the lists, as in 1.6.0', function () {
    app(SocialManager::class)->extend('instagram', fn () => new class(null, new LocalMediaGateway) extends InstagramDriver
    {
        public function checkTaggable(PreparedPost $context, array $userTags, array $collaborators): TaggableCheck
        {
            return new TaggableCheck(Platform::Instagram, ['alice'], ['bob'], [], null, null, 1);
        }
    });

    $check = check(['alice', 'bob'], ['carol']);

    expect($check->taggable)->toBe(['alice'])
        ->and($check->untaggable)->toBe(['bob'])
        ->and($check->unknown)->toBe(['carol'])
        ->and($check->asUserTag('alice'))->toBeTrue()
        ->and($check->asCollaborator('carol'))->toBeNull()
        ->and($check->conclusive)->toBeFalse();
});

it('serialises the per-role maps as JSON objects', function () {
    $empty = json_encode(TaggableCheck::fromRoles(Platform::Instagram, [], []));
    $numeric = json_encode(TaggableCheck::fromRoles(Platform::Instagram, ['0' => true, '1' => false], []));

    expect($empty)->toContain('"user_tags":{}')->toContain('"collaborators":{}')
        ->and($numeric)->toContain('"user_tags":{"0":true,"1":false}');
});

it('checks an account once, in its roles together, after an unnamed 2207018', function () {
    igFake([IG_MEDIA => static function (Request $request) {
        return in_array('priv', sent($request), true)
            ? igRes(['error' => ['message' => 'Invalid user id', 'code' => 110, 'error_subcode' => 2207018, 'error_user_msg' => 'Some accounts are not available.']], 400)()
            : Http::response(['id' => 'c1']);
    }]);

    $check = check(['priv', 'ok'], ['priv']);

    expect($check->untaggable)->toBe(['priv'])
        ->and($check->userTags)->toBe(['priv' => false, 'ok' => true])
        ->and($check->collaborators)->toBe(['priv' => false])
        ->and(igSent(IG_MEDIA))->toHaveCount(3);
});

it('does not ask again in another container about an account a 2207018 refused', function () {
    igFake([IG_MEDIA => refusing(['x'])]);

    $tags = array_merge(array_map(static fn (int $n) => "tag{$n}", range(1, 20)), ['x']);
    $check = check($tags, ['x']);

    expect($check->asUserTag('x'))->toBeFalse()
        ->and($check->asCollaborator('x'))->toBeFalse()
        ->and($check->conclusive)->toBeTrue()
        // Refused, then the first container; the second would only hold x.
        ->and(igSent(IG_MEDIA))->toHaveCount(2);
});

it('refuses collaborators only under the fake', function () {
    SocialPoster::fake()->refuseCollaborating('public.person');

    $check = SocialPoster::on('instagram')->checkTaggable(['public.person'], ['public.person', 'partner'], CHECK_IMAGE);

    expect($check->asUserTag('public.person'))->toBeTrue()
        ->and($check->asCollaborator('public.person'))->toBeFalse()
        ->and($check->asCollaborator('partner'))->toBeTrue()
        ->and($check->untaggable)->toBe(['public.person']);
});
