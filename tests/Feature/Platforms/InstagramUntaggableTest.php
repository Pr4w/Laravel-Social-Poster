<?php

/*
 * Accounts Instagram cannot tag (2207018: a private profile or a wrong
 * username, in collaborators or user_tags), the opt-in publish without them
 * (api.instagram.drop_untaggable), and what a live post went out without
 * (PostResult::issues(): the accounts removed, media_publish config_issue).
 */

namespace SocialPoster\Tests\Feature\Platforms\InstagramUntaggable;

use const SocialPoster\Tests\Fixtures\Instagram\IG_MEDIA;
use const SocialPoster\Tests\Fixtures\Instagram\IG_PUBLISH;

use ArrayObject;
use Closure;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use SocialPoster\Enums\FailureReason;
use SocialPoster\Enums\Platform;
use SocialPoster\Events\CredentialsRejected;
use SocialPoster\Events\PostFailed;
use SocialPoster\Events\PostPublished;
use SocialPoster\Exceptions\PermanentException;
use SocialPoster\Jobs\PublishToConnectionJob;
use SocialPoster\Platforms\Instagram\InstagramOptions;
use SocialPoster\ValueObjects\Credentials;
use SocialPoster\ValueObjects\Media;
use SocialPoster\ValueObjects\Pending;
use SocialPoster\ValueObjects\PostResult;
use SocialPoster\ValueObjects\Published;
use SocialPoster\ValueObjects\SocialPost;

use function SocialPoster\Tests\Fixtures\Instagram\igCatch;
use function SocialPoster\Tests\Fixtures\Instagram\igCreds;
use function SocialPoster\Tests\Fixtures\Instagram\igDriver;
use function SocialPoster\Tests\Fixtures\Instagram\igErrorResponse;
use function SocialPoster\Tests\Fixtures\Instagram\igFake;
use function SocialPoster\Tests\Fixtures\Instagram\igPost;
use function SocialPoster\Tests\Fixtures\Instagram\igRes;
use function SocialPoster\Tests\Fixtures\Instagram\igSent;
use function SocialPoster\Tests\Fixtures\Instagram\igSeq;
use function SocialPoster\Tests\Fixtures\Instagram\igStatus;

require_once __DIR__.'/../../Fixtures/instagram/helpers.php';

beforeEach(function () {
    config(['social.api.instagram.graph_version' => 'v25.0']);
    Sleep::fake();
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
        'fbtrace_id' => 'X1',
    ]], 400);
}

/**
 * Answers a create with a 2207018 for the first refused account it still tags,
 * or with a container id.
 *
 * @param  list<string>  $refused
 */
function refusing(array $refused, string $id = 'c1'): Closure
{
    return static function (Request $request) use ($refused, $id) {
        $data = $request->data();
        $tagged = array_merge(
            array_map('strtolower', (array) ($data['collaborators'] ?? [])),
            array_map(static fn ($tag) => strtolower((string) ($tag['username'] ?? '')), (array) ($data['user_tags'] ?? [])),
        );

        foreach ($refused as $name) {
            if (in_array($name, $tagged, true)) {
                return refused($name)();
            }
        }

        return Http::response(['id' => $id]);
    };
}

/** A Graph error response to hand to classifyError(). */
function errorResponse(array $error): Response
{
    return new Response(new PsrResponse(400, ['Content-Type' => 'application/json'], (string) json_encode(['error' => $error])));
}

function dropOn(): void
{
    config(['social.api.instagram.drop_untaggable' => true]);
}

// --- 2207018 ---------------------------------------------------------------------------

it('reads 2207018 as content the user must fix, naming the refused accounts', function () {
    $e = igDriver()->call('classifyError', igErrorResponse('untaggable'), igPost());

    expect($e)->toBeInstanceOf(PermanentException::class)
        ->and($e->reason)->toBe(FailureReason::InvalidContent)
        ->and($e->getMessage())->toBe('Instagram cannot tag @private.account (a private profile or a wrong username).')
        ->and($e->context['untaggable'])->toBe(['private.account'])
        ->and($e->context['subcode'])->toBe(2207018)
        ->and($e->needsReconnect())->toBeFalse()
        ->and($e->errorSummary()['category'])->toBe('user_fix');
});

it('reads the refused accounts however Meta lists them', function (string $message, array $accounts) {
    $e = igDriver()->call('classifyError', errorResponse(['message' => 'Invalid user id', 'code' => 110, 'error_subcode' => 2207018, 'error_user_msg' => $message]), igPost());

    expect($e->context['untaggable'])->toBe($accounts);
})->with([
    'comma list' => ['The following user(s) cannot be accessed: alice, bob.smith', ['alice', 'bob.smith']],
    'and' => ['The following user(s) cannot be accessed: Alice and @bob', ['alice', 'bob']],
    'repeated' => ['The following user(s) cannot be accessed: alice, ALICE', ['alice']],
    'or' => ['The following user(s) cannot be accessed: alice or bob', ['alice', 'bob']],
    'quoted' => ['The following user(s) cannot be accessed: "alice", “bob”', ['alice', 'bob']],
    'a sentence after the list' => ['The following user(s) cannot be accessed: alice. Please check the usernames and try again.', ['alice']],
    'a dotted name ending the sentence' => ['The following user(s) cannot be accessed: bob.smith.', ['bob.smith']],
    'a remark in parentheses' => ['The following user(s) cannot be accessed: alice (private)', ['alice']],
    'a line after the list' => ["The following user(s) cannot be accessed: alice\nLearn more", ['alice']],
    'no list' => ['Cannot load user with a private profile or invalid username', []],
]);

it('keeps a generic message when Meta names no account', function () {
    $e = igDriver()->call('classifyError', errorResponse(['message' => 'Invalid user id', 'code' => 110, 'error_subcode' => 2207018]), igPost());

    expect($e->getMessage())->toBe('Instagram cannot tag one of the accounts (a private profile or a wrong username).')
        ->and($e->context['untaggable'])->toBe([]);
});

it('labels 2207035 to 2207037 as product tags only', function () {
    $e = igDriver()->call('classifyError', igErrorResponse('product_tags'), igPost());

    expect($e->getMessage())->toStartWith('Product tags on a video cannot have positions.')
        ->and($e->getMessage())->not->toContain('user tags');
});

// --- Off (the default): the refusal fails the post ---------------------------------------

it('fails the post on a refused account by default, after a single create', function () {
    igFake([IG_MEDIA => refusing(['bad'])]);

    $post = igPost(options: new InstagramOptions(collaborators: ['good', 'bad']));
    $e = igCatch(fn () => igDriver()->publish($post));

    expect($e)->toBeInstanceOf(PermanentException::class)
        ->and($e->context['untaggable'])->toBe(['bad'])
        ->and(igSent(IG_MEDIA))->toHaveCount(1)
        ->and(igSent(IG_PUBLISH))->toBe([]);
});

// --- On: publish without the refused accounts ----------------------------------------------

it('creates again without the refused account, in collaborators and user tags, and reports it', function () {
    dropOn();
    igFake([
        IG_MEDIA => refusing(['bad']),
        IG_PUBLISH => igRes(['id' => 'm1']),
        'GET /m1' => igRes(['permalink' => 'https://www.instagram.com/p/M1/']),
    ]);

    $post = igPost(options: new InstagramOptions(
        extra: ['user_tags' => [['username' => 'Bad', 'x' => 0.1, 'y' => 0.2], ['username' => 'friend', 'x' => 0.5, 'y' => 0.5]]],
        collaborators: ['good', '@bad'],
    ));
    $driver = igDriver();
    $pending = $driver->publish($post);

    $creates = igSent(IG_MEDIA);

    expect($pending)->toBeInstanceOf(Pending::class)
        ->and($pending->state['untaggable'])->toBe(['bad'])
        ->and($creates)->toHaveCount(2)
        ->and($creates[1]->data()['collaborators'])->toBe(['good'])
        ->and($creates[1]->data()['user_tags'])->toBe([['username' => 'friend', 'x' => 0.5, 'y' => 0.5]]);

    $published = $driver->resume($post, $pending->state);

    expect($published)->toBeInstanceOf(Published::class)
        ->and($published->result->issues())->toBe([[
            'code' => PostResult::ISSUE_ACCOUNTS_REMOVED,
            'accounts' => ['bad'],
            'message' => 'Published without @bad: Instagram refused to tag them (a private profile, a wrong username, or an account it cannot tag on this media).',
        ]])
        ->and($published->result->hasIssues())->toBeTrue();
});

it('removes a field left empty, and keeps a JSON-string user_tags a JSON string', function () {
    dropOn();
    igFake([IG_MEDIA => igSeq(refused('bad'), igRes(['id' => 'c1']))]);

    $post = igPost(options: new InstagramOptions(
        extra: ['user_tags' => json_encode([['username' => 'bad', 'x' => 0.5, 'y' => 0.5], ['username' => 'ok', 'x' => 0.1, 'y' => 0.1]])],
        collaborators: ['bad'],
    ));

    igDriver()->publish($post);

    $retry = igSent(IG_MEDIA)[1]->data();

    expect($retry)->not->toHaveKey('collaborators')
        ->and($retry['user_tags'])->toBe('[{"username":"ok","x":0.1,"y":0.1}]');
});

it('drops accounts named one after another', function () {
    dropOn();
    igFake([IG_MEDIA => refusing(['a', 'b'])]);

    $post = igPost(options: new InstagramOptions(collaborators: ['a', 'b', 'c']));
    $pending = igDriver()->publish($post);
    $creates = igSent(IG_MEDIA);

    expect($pending->state['untaggable'])->toBe(['a', 'b'])
        ->and($creates)->toHaveCount(3)
        ->and($creates[2]->data()['collaborators'])->toBe(['c']);
});

it('stops dropping at the round cap', function () {
    dropOn();
    // Six refused accounts named one per create: the fifth create's refusal stands.
    igFake([IG_MEDIA => refusing(['t1', 't2', 't3', 't4', 't5', 't6'])]);

    $tags = array_map(static fn ($n) => ['username' => "t{$n}", 'x' => 0.5, 'y' => 0.5], range(1, 6));
    $e = igCatch(fn () => igDriver()->publish(igPost(options: new InstagramOptions(extra: ['user_tags' => $tags]))));

    expect($e)->toBeInstanceOf(PermanentException::class)
        ->and($e->context['untaggable'])->toBe(['t5'])
        ->and(igSent(IG_MEDIA))->toHaveCount(5);
});

it('keeps the refusal when Meta names an account the request does not tag', function () {
    dropOn();
    igFake([IG_MEDIA => refused('stranger')]);

    $e = igCatch(fn () => igDriver()->publish(igPost(options: new InstagramOptions(collaborators: ['good']))));

    expect($e)->toBeInstanceOf(PermanentException::class)
        ->and($e->context['untaggable'])->toBe(['stranger'])
        ->and(igSent(IG_MEDIA))->toHaveCount(1);
});

it('keeps the refusal when Meta names no account', function () {
    dropOn();
    igFake([IG_MEDIA => igRes(['error' => ['message' => 'Invalid user id', 'code' => 110, 'error_subcode' => 2207018]], 400)]);

    $e = igCatch(fn () => igDriver()->publish(igPost(options: new InstagramOptions(collaborators: ['good']))));

    expect($e)->toBeInstanceOf(PermanentException::class)
        ->and(igSent(IG_MEDIA))->toHaveCount(1);
});

it('starts every new publish with nothing dropped, on the same driver', function () {
    dropOn();
    igFake([IG_MEDIA => refusing(['bad'])]);

    $driver = igDriver();
    $first = $driver->publish(igPost(options: new InstagramOptions(collaborators: ['bad', 'ok'])));
    $second = $driver->publish(igPost(options: new InstagramOptions(collaborators: ['other'])));

    expect($first->state['untaggable'])->toBe(['bad'])
        ->and($second->state)->not->toHaveKey('untaggable');
});

it('keeps the dropped accounts through a reel wait and a re-created container', function () {
    dropOn();
    igFake([
        IG_MEDIA => refusing(['bad'], 'c1'),
        'GET /c1' => igSeq(igStatus('IN_PROGRESS'), igStatus('EXPIRED'), igStatus('FINISHED')),
        IG_PUBLISH => igRes(['id' => 'm1']),
        'GET /m1' => igRes(['permalink' => 'https://www.instagram.com/reel/M1/']),
    ]);

    $post = igPost([Media::video('https://cdn.example.com/clip.mp4')], options: new InstagramOptions(collaborators: ['bad', 'ok']));
    $driver = igDriver();

    $state = $driver->publish($post)->state;
    $state = $driver->resume($post, $state)->state; // IN_PROGRESS
    $state = $driver->resume($post, $state)->state; // EXPIRED: a new container

    $creates = igSent(IG_MEDIA);

    // The restart creates once, without the account dropped by the first publish.
    expect($creates)->toHaveCount(3)
        ->and($creates[2]->data()['collaborators'])->toBe(['ok'])
        ->and($state['untaggable'])->toBe(['bad'])
        ->and($state['restarts'])->toBe(1);

    $state = $driver->resume($post, $state)->state; // FINISHED
    $published = $driver->resume($post, $state);

    expect($published->result->issues()[0]['accounts'])->toBe(['bad']);
});

it('reads the dropped accounts back from the state in a new process', function () {
    dropOn();
    igFake([
        IG_MEDIA => refusing(['bad'], 'c1'),
        'GET /c1' => igSeq(igStatus('EXPIRED'), igStatus('FINISHED')),
        IG_PUBLISH => igRes(['id' => 'm1']),
        'GET /m1' => igRes(['permalink' => 'https://www.instagram.com/reel/M1/']),
    ]);

    $post = igPost([Media::video('https://cdn.example.com/clip.mp4')], options: new InstagramOptions(collaborators: ['bad', 'ok']));

    // Each hop on a driver of its own, as each queued job runs.
    $state = igDriver()->publish($post)->state;
    $state = igDriver()->resume($post, $state)->state; // EXPIRED: a new container
    $state = igDriver()->resume($post, $state)->state; // FINISHED
    $published = igDriver()->resume($post, $state);

    $creates = igSent(IG_MEDIA);

    expect($creates)->toHaveCount(3)
        ->and($creates[2]->data()['collaborators'])->toBe(['ok'])
        ->and($published->result->issues()[0]['accounts'])->toBe(['bad']);
});

it('creates a refused carousel item again on its own, and leaves the account out of the parent', function (bool $pooled) {
    dropOn();
    config(['social.api.instagram.pool_children' => $pooled]);

    $ids = ['k1', 'k2'];
    igFake([
        IG_MEDIA => static function (Request $request) use (&$ids) {
            $data = $request->data();

            if (($data['media_type'] ?? null) === 'CAROUSEL') {
                return in_array('bad', (array) ($data['collaborators'] ?? []), true) ? refused('bad')() : Http::response(['id' => 'parent']);
            }

            $tags = array_column((array) ($data['user_tags'] ?? []), 'username');

            return in_array('bad', $tags, true) ? refused('bad')() : Http::response(['id' => array_shift($ids) ?? 'k9']);
        },
        'GET /parent' => igStatus('FINISHED'),
    ]);

    $post = igPost([
        Media::image('https://cdn.example.com/a.jpg', meta: ['instagram' => ['user_tags' => [['username' => 'bad', 'x' => 0.5, 'y' => 0.5], ['username' => 'ok', 'x' => 0.2, 'y' => 0.2]]]]),
        Media::image('https://cdn.example.com/b.jpg'),
    ], options: new InstagramOptions(collaborators: ['bad', 'partner']));

    $driver = igDriver();
    $pending = $driver->publish($post);

    expect($pending->state['untaggable'])->toBe(['bad'])
        ->and($pending->state['children'])->toHaveCount(2);

    $pending = $driver->resume($post, $pending->state); // children ready: the parent

    $parent = array_values(array_filter(igSent(IG_MEDIA), fn (Request $r) => ($r->data()['media_type'] ?? null) === 'CAROUSEL'));

    expect($parent)->toHaveCount(1)
        ->and($parent[0]->data()['collaborators'])->toBe(['partner'])
        ->and($pending->state['untaggable'])->toBe(['bad']);

    $items = array_values(array_filter(igSent(IG_MEDIA), fn (Request $r) => ! empty($r->data()['is_carousel_item'])));
    $retried = array_values(array_filter($items, fn (Request $r) => isset($r->data()['user_tags']) && $r->data()['user_tags'] === [['username' => 'ok', 'x' => 0.2, 'y' => 0.2]]));

    expect($retried)->toHaveCount(1);
})->with(['pooled' => [true], 'sequential' => [false]]);

it('drops an account several pooled carousel items tag, before creating any of them again', function () {
    dropOn();
    $next = 0;
    igFake([
        IG_MEDIA => static function (Request $request) use (&$next) {
            $tags = array_column((array) ($request->data()['user_tags'] ?? []), 'username');

            return in_array('bad', $tags, true) ? refused('bad')() : Http::response(['id' => 'k'.(++$next)]);
        },
    ]);

    $tagged = fn (string $url) => Media::image($url, meta: ['instagram' => ['user_tags' => [['username' => 'bad', 'x' => 0.5, 'y' => 0.5]]]]);
    $post = igPost([$tagged('https://cdn.example.com/a.jpg'), $tagged('https://cdn.example.com/b.jpg'), Media::image('https://cdn.example.com/c.jpg')]);

    $pending = igDriver()->publish($post);

    // Two refused pooled creates, the untagged item (k1), then one create per refused item, in item order.
    expect(igSent(IG_MEDIA))->toHaveCount(5)
        ->and($pending->state['children'])->toBe(['k2', 'k3', 'k1'])
        ->and($pending->state['untaggable'])->toBe(['bad']);
});

it('counts the pooled create in the 5 creates of a carousel item', function () {
    dropOn();
    igFake([IG_MEDIA => refusing(['t1', 't2', 't3', 't4', 't5', 't6'])]);

    $tags = array_map(static fn ($n) => ['username' => "t{$n}", 'x' => 0.5, 'y' => 0.5], range(1, 6));
    $post = igPost([
        Media::image('https://cdn.example.com/a.jpg', meta: ['instagram' => ['user_tags' => $tags]]),
        Media::image('https://cdn.example.com/b.jpg'),
    ]);

    $e = igCatch(fn () => igDriver()->publish($post));
    $itemA = array_filter(igSent(IG_MEDIA), fn (Request $r) => $r->data()['image_url'] === 'https://cdn.example.com/a.jpg');

    expect($e)->toBeInstanceOf(PermanentException::class)
        ->and($itemA)->toHaveCount(5);
});

it('logs a refusal only when it stands, not the ones that dropped accounts', function (bool $stands) {
    dropOn();
    config(['social.error_logging' => true]);
    $log = Log::spy();
    $log->shouldReceive('channel')->andReturn($log);

    igFake([IG_MEDIA => $stands ? refused('stranger') : igSeq(refused('bad'), igRes(['id' => 'c1']))]);

    $post = igPost(options: new InstagramOptions(collaborators: ['bad', 'ok']));

    if ($stands) {
        igCatch(fn () => igDriver()->publish($post));
        Log::shouldHaveReceived('error')->once();
    } else {
        igDriver()->publish($post);
        Log::shouldNotHaveReceived('error');
    }
})->with(['dropped' => [false], 'stands' => [true]]);

// --- config_issue: published, without a part ------------------------------------------------

it('reports what media_publish says the post went out without', function (array $response, array $codes) {
    igFake([
        IG_MEDIA => igRes(['id' => 'c1']),
        IG_PUBLISH => igRes(['id' => 'm1'] + $response),
        'GET /m1' => igRes(['permalink' => 'https://www.instagram.com/p/M1/']),
    ]);

    $driver = igDriver();
    $post = igPost();
    $published = $driver->resume($post, $driver->publish($post)->state);

    expect($published)->toBeInstanceOf(Published::class)
        ->and($published->result->platformPostId)->toBe('m1')
        ->and(array_column($published->result->issues(), 'code'))->toBe($codes)
        ->and($published->result->hasIssues())->toBe($codes !== []);
})->with([
    'user tags' => [['config_issue' => 'USER_TAGGING_FAILURE'], [PostResult::ISSUE_USER_TAGS_DROPPED]],
    'caption' => [['config_issue' => 'CAPTION_NOT_ATTACHED'], [PostResult::ISSUE_CAPTION_DROPPED]],
    'poll' => [['caption_add_on_attachment_status' => 'POLL_CREATION_FAILURE'], [PostResult::ISSUE_ADD_ON_DROPPED]],
    'unknown value' => [['config_issue' => 'SOMETHING_NEW'], [PostResult::ISSUE_PARTIAL]],
    'both' => [['config_issue' => 'CAPTION_NOT_ATTACHED', 'caption_add_on_attachment_status' => 'PROMPT_CREATION_FAILURE'], [PostResult::ISSUE_CAPTION_DROPPED, PostResult::ISSUE_ADD_ON_DROPPED]],
    'an add-on status that is not a failure' => [['caption_add_on_attachment_status' => 'SUCCESS'], []],
    'nothing' => [[], []],
]);

it('words each media_publish issue', function () {
    igFake([
        IG_MEDIA => igRes(['id' => 'c1']),
        IG_PUBLISH => igRes(['id' => 'm1', 'config_issue' => 'USER_TAGGING_FAILURE', 'caption_add_on_attachment_status' => 'POLL_CREATION_FAILURE']),
        'GET /m1' => igRes(['permalink' => 'https://www.instagram.com/p/M1/']),
    ]);

    $driver = igDriver();
    $post = igPost();
    $issues = $driver->resume($post, $driver->publish($post)->state)->result->issues();

    expect($issues)->toBe([
        ['code' => 'user_tags_dropped', 'platform_code' => 'USER_TAGGING_FAILURE', 'message' => 'Instagram published the post without its user tags.'],
        ['code' => 'add_on_dropped', 'platform_code' => 'POLL_CREATION_FAILURE', 'message' => 'Instagram published the post without its poll.'],
    ]);
});

it('keeps the issues through toArray() and fromArray()', function () {
    $result = PostResult::success(Platform::Instagram, 'm1', null, ['issues' => [['code' => 'caption_dropped', 'message' => 'x']]]);

    expect(PostResult::fromArray($result->toArray())->issues())->toBe([['code' => 'caption_dropped', 'message' => 'x']])
        ->and(PostResult::success(Platform::Instagram, 'm1', null, ['issues' => 'junk'])->issues())->toBe([])
        ->and(PostResult::success(Platform::Instagram, 'm1', null, ['issues' => [['message' => 'no code'], 'junk']])->issues())->toBe([]);
});

// --- Through the job -----------------------------------------------------------------------

it('hands the removed accounts to PostPublished, and fails the post with them when off', function (bool $drop) {
    config(['social.api.instagram.drop_untaggable' => $drop]);

    $log = new ArrayObject;
    Event::listen(PostPublished::class, fn ($event) => $log->append($event));
    Event::listen(PostFailed::class, fn ($event) => $log->append($event));

    igFake([
        IG_MEDIA => refusing(['bad']),
        IG_PUBLISH => igRes(['id' => 'm1']),
        'GET /m1' => igRes(['permalink' => 'https://www.instagram.com/p/M1/']),
    ]);

    dispatch(new PublishToConnectionJob(
        Platform::Instagram,
        new SocialPost(media: [Media::image('https://cdn.example.com/photo.jpg')], caption: 'Hello', options: new InstagramOptions(collaborators: ['bad', 'ok'])),
        Credentials::make(igCreds()),
        true,
        null,
        0,
        'corr-untaggable',
        'ig-untaggable-'.($drop ? 'on' : 'off'),
    ));

    expect($log)->toHaveCount(1);
    $event = $log[0];

    if ($drop) {
        expect($event)->toBeInstanceOf(PostPublished::class)
            ->and($event->result->issues()[0]['accounts'])->toBe(['bad'])
            ->and(igSent(IG_PUBLISH))->toHaveCount(1);
    } else {
        expect($event)->toBeInstanceOf(PostFailed::class)
            ->and($event->exception->errorSummary()['category'])->toBe('user_fix')
            ->and($event->exception->context['untaggable'])->toBe(['bad'])
            ->and(igSent(IG_PUBLISH))->toBe([]);
    }
})->with(['on' => [true], 'off' => [false]]);

// --- 2207066 when publishing -------------------------------------------------------------------

/** A 2207066 refusal for this account, as Meta words it. */
function notOnMedia(string $account): Closure
{
    return igRes(['error' => [
        'message' => 'User not visible',
        'type' => 'OAuthException',
        'code' => 210,
        'error_subcode' => 2207066,
        'is_transient' => false,
        'error_user_msg' => "The user {$account} cannot be tagged on this media.",
        'error_user_title' => 'Cannot Tag User on Media',
    ]], 400);
}

it('reads 2207066 as content to fix, not a lost permission', function () {
    igFake([IG_MEDIA => notOnMedia('public.person')]);

    $e = igCatch(fn () => igDriver()->publish(igPost(options: new InstagramOptions(collaborators: ['public.person']))));

    expect($e)->toBeInstanceOf(PermanentException::class)
        ->and($e->reason)->toBe(FailureReason::InvalidContent)
        ->and($e->getMessage())->toBe('Instagram cannot tag @public.person on this media.')
        ->and($e->context['untaggable'])->toBe(['public.person'])
        ->and($e->context['subcode'])->toBe(2207066)
        ->and($e->needsReconnect())->toBeFalse()
        ->and($e->errorSummary()['category'])->toBe('user_fix');
});

it('fires no CredentialsRejected for a 2207066 through the job', function () {
    $rejected = new ArrayObject;
    Event::listen(CredentialsRejected::class, fn ($event) => $rejected->append($event));
    igFake([IG_MEDIA => notOnMedia('public.person')]);

    dispatch(new PublishToConnectionJob(
        Platform::Instagram,
        new SocialPost(media: [Media::image('https://cdn.example.com/photo.jpg')], caption: 'Hello', options: new InstagramOptions(collaborators: ['public.person'])),
        Credentials::make(igCreds()),
        true,
        null,
        0,
        'corr-2207066',
        'ig-2207066',
    ));

    expect($rejected)->toHaveCount(0);
});

it('drops a 2207066 collaborator from the collaborators only, keeping its user tag', function () {
    dropOn();
    igFake([
        IG_MEDIA => static function (Request $request) {
            return in_array('public.person', (array) ($request->data()['collaborators'] ?? []), true)
                ? notOnMedia('public.person')()
                : Http::response(['id' => 'c1']);
        },
        IG_PUBLISH => igRes(['id' => 'm1']),
        'GET /m1' => igRes(['permalink' => 'https://www.instagram.com/p/M1/']),
    ]);

    $post = igPost(options: new InstagramOptions(
        extra: ['user_tags' => [['username' => 'public.person', 'x' => 0.5, 'y' => 0.5]]],
        collaborators: ['public.person', 'partner'],
    ));
    $driver = igDriver();
    $pending = $driver->publish($post);
    $creates = igSent(IG_MEDIA);

    expect($creates)->toHaveCount(2)
        ->and($creates[1]->data()['collaborators'])->toBe(['partner'])
        ->and($creates[1]->data()['user_tags'])->toBe([['username' => 'public.person', 'x' => 0.5, 'y' => 0.5]])
        ->and($pending->state['not_collaborators'])->toBe(['public.person'])
        ->and($pending->state)->not->toHaveKey('untaggable');

    $published = igDriver()->resume($post, $pending->state);

    expect($published->result->issues())->toBe([[
        'code' => PostResult::ISSUE_COLLABORATORS_REMOVED,
        'accounts' => ['public.person'],
        'message' => 'Published without @public.person as collaborators: Instagram cannot invite them on this media.',
    ]]);
});

it('drops a 2207066 account that is only a user tag from the user tags', function () {
    dropOn();
    igFake([IG_MEDIA => igSeq(notOnMedia('tagged.only'), igRes(['id' => 'c1']))]);

    $post = igPost(options: new InstagramOptions(extra: ['user_tags' => [['username' => 'tagged.only', 'x' => 0.5, 'y' => 0.5], ['username' => 'ok', 'x' => 0.1, 'y' => 0.1]]]));
    $pending = igDriver()->publish($post);

    expect(igSent(IG_MEDIA)[1]->data()['user_tags'])->toBe([['username' => 'ok', 'x' => 0.1, 'y' => 0.1]])
        ->and($pending->state['untaggable'])->toBe(['tagged.only']);
});

it('reports an account refused in both roles once, as removed', function () {
    dropOn();
    // 2207066 for the collaborator, then for the same account as a user tag.
    igFake([
        IG_MEDIA => igSeq(notOnMedia('x.account'), notOnMedia('x.account'), igRes(['id' => 'c1'])),
        IG_PUBLISH => igRes(['id' => 'm1']),
        'GET /m1' => igRes(['permalink' => 'https://www.instagram.com/p/M1/']),
    ]);

    $post = igPost(options: new InstagramOptions(
        extra: ['user_tags' => [['username' => 'x.account', 'x' => 0.5, 'y' => 0.5]]],
        collaborators: ['x.account', 'partner'],
    ));
    $pending = igDriver()->publish($post);

    expect($pending->state['untaggable'])->toBe(['x.account'])
        ->and($pending->state)->not->toHaveKey('not_collaborators');

    $issues = igDriver()->resume($post, $pending->state)->result->issues();

    expect(array_column($issues, 'code'))->toBe([PostResult::ISSUE_ACCOUNTS_REMOVED])
        ->and($issues[0]['accounts'])->toBe(['x.account']);
});
