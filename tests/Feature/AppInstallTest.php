<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use JonoBuilds\StripeFake\StripeFake;
use Stripe\Exception\ApiErrorException;
use Stripe\Exception\InvalidRequestException;
use Stripe\Service\Apps\InstallService;
use Stripe\StripeClient;
use Stripe\WebhookSignature;

// https://docs.stripe.com/api/apps/installs The errors about IDs were checked in Stripe test mode on 2026-12-30. The rest follows the documentation.

const NEEDS = ['permissions' => ['customer_read'], 'contentSecurityPolicy' => ['connect_src' => ['https://api.example.com/']], 'endpoints' => ['https://example.com/hook']];

beforeEach(function () {
    onlySince('2026-09-30.endive');
    $this->fake = StripeFake::install();
    $this->fake->connectAccount('acct_seller');
    $this->on = ['stripe_account' => 'acct_seller'];
});

/** @return list<string> The types of the events about apps, with the account that they belong to. */
function toldOf(StripeFake $fake): array
{
    $told = [];
    $fake->deliverWebhooks(function ($signed) use (&$told): void {
        $event = json_decode($signed->payload);
        if (str_contains($event->type, 'install')) {
            $told[] = $event->type.' '.($event->account ?? 'own');
        }
    }, connect: null);

    return $told;
}

it('installs your app on a connected account', function () {
    $this->fake->hasApp('app_shop', ...NEEDS);
    $install = stripe()->apps->installs->create(['app' => 'app_shop'], $this->on);

    expect($install->id)->toStartWith('appinst_test_')
        ->and($install->toArray())->toEqual([
            'id' => $install->id, 'object' => 'apps.install', 'account' => 'acct_seller', 'app' => 'app_shop', 'approval_required' => false, 'auth_code' => null, 'channel' => 'public',
            'content_security_policy_granted' => ['connect_src' => ['https://api.example.com/'], 'image_src' => []], 'content_security_policy_pending' => ['connect_src' => [], 'image_src' => []],
            'created' => $install->created, 'created_by' => null, 'endpoints_granted' => ['https://example.com/hook'], 'endpoints_pending' => [], 'livemode' => false,
            'permissions_granted' => ['customer_read'], 'permissions_pending' => [], 'status' => 'installing',
        ])
        ->and(stripe()->apps->installs->retrieve($install->id)->status)->toBe('installed')
        ->and(stripe()->apps->installs->retrieve($install->id, [], $this->on)->status)->toBe('installed')
        ->and($this->fake->lastEvent('apps.install.created')->decoded()->data->object->status)->toBe('installed')
        ->and($this->fake->lastEvent('account.application.authorized')->decoded()->data->object->id)->toBe($this->fake->app('app_shop')->clientId);
});

it('uninstalls', function () {
    $app = $this->fake->hasApp();
    $id = $app->isInstalledBy('acct_seller');

    expect(stripe()->apps->installs->uninstall($id, [], $this->on)->status)->toBe('uninstalling')
        ->and((array) $this->fake->lastEvent('apps.install.deleted')->decoded()->data->object)->toBe(['id' => $id, 'object' => 'apps.install', 'deleted' => true])
        ->and($this->fake->lastEvent('account.application.deauthorized')->account)->toBe('acct_seller')
        ->and(fn () => stripe()->apps->installs->retrieve($id))->toThrow(InvalidRequestException::class, "No such install: {$id}")
        ->and(stripe()->accounts->retrieve('acct_seller')->id)->toBe('acct_seller');
});

it('tells the account and the developer', function () {
    $app = $this->fake->hasApp();
    $app->isInstalledBy('acct_seller');
    $app->hasNewVersion(['event_read']);
    $app->isUninstalledBy('acct_seller');

    expect(toldOf($this->fake))->toBe([
        'apps.install.created acct_seller', 'apps.install.created own', 'apps.install.updated acct_seller', 'apps.install.updated own', 'apps.install.deleted acct_seller', 'apps.install.deleted own',
    ]);
});

it('asks again for what a new version wants', function () {
    $app = $this->fake->hasApp(permissions: ['customer_read']);
    $id = $app->isInstalledBy('acct_seller');
    $app->hasNewVersion(['customer_read', 'event_read']);
    $get = fn () => stripe()->apps->installs->retrieve($id);

    expect([$get()->approval_required, $get()->permissions_granted, $get()->permissions_pending])->toBe([true, ['customer_read'], ['event_read']])
        ->and(fn () => stripe()->apps->installs->update($id, [], $this->on))->toThrow(InvalidRequestException::class, 'owner')
        ->and(stripe()->apps->installs->all(['app' => $app->id, 'approval_required' => true])->data)->toHaveCount(1);

    $app->isApprovedBy('acct_seller');
    expect([$get()->approval_required, $get()->permissions_granted, $get()->permissions_pending])->toBe([false, ['customer_read', 'event_read'], []])
        ->and($this->fake->lastEvent('apps.install.updated')->decoded()->data->previous_attributes->approval_required)->toBeTrue()
        ->and(stripe()->apps->installs->update($id, [], $this->on)->status)->toBe('installing');
});

it('installs the newest version of a private app on your own account', function () {
    $app = $this->fake->hasApp(permissions: ['customer_read'], isPrivate: true);
    $create = fn () => stripe()->apps->installs->create(['app' => $app->id, 'channel' => 'private_test']);
    $first = $create();
    $again = $create();

    expect([$first->status, $first->channel, $again->id, $again->status])->toBe(['installing', 'private_test', $first->id, 'installed']);

    $app->hasNewVersion(['event_read']);
    expect(stripe()->apps->installs->retrieve($first->id)->toArray())->toMatchArray(['approval_required' => false, 'permissions_pending' => ['event_read']])
        ->and($create()->permissions_granted)->toBe(['event_read'])
        ->and(stripe()->apps->installs->all()->data)->toHaveCount(1);
});

it('lists the installs that you may see', function () {
    $this->fake->connectAccount('acct_other');
    $app = $this->fake->hasApp();
    $first = $app->isInstalledBy('acct_seller');
    $second = $app->isInstalledBy('acct_other');
    $ids = fn (array $params, array $options = []): array => array_column(stripe()->apps->installs->all($params, $options)->toArray()['data'], 'id');

    expect($ids(['app' => $app->id]))->toBe([$second, $first])
        ->and($ids(['app' => $app->id, 'account' => 'acct_seller']))->toBe([$first])
        ->and($ids(['app' => $app->id, 'status' => 'installing']))->toBe([])
        ->and($ids([], $this->on))->toBe([$first])
        ->and($ids([]))->toBe([])
        ->and(fn () => $ids(['account' => 'acct_seller']))->toThrow(InvalidRequestException::class, 'account filter')
        ->and(fn () => $ids(['app' => 'app_nope']))->toThrow(InvalidRequestException::class, "No such app: 'app_nope'");
});

it('installs the app of another developer for your platform', function () {
    $app = $this->fake->hasApp(isYours: false);
    $install = stripe()->apps->installs->create(['app' => $app->id], $this->on);

    expect($install->created_by)->toBe(stripe()->accounts->retrieve()->id)
        ->and(toldOf($this->fake))->toBe(['apps.install.created own']);
    $app->hasNewVersion(['event_read']);
    expect(stripe()->apps->installs->update($install->id, [], $this->on)->permissions_granted)->toBe(['event_read']);
});

it('fails to install', function () {
    $app = $this->fake->hasApp();
    $app->failsToInstall();
    $id = stripe()->apps->installs->create(['app' => $app->id], $this->on)->id;

    expect(stripe()->apps->installs->retrieve($id)->status)->toBe('install_failed')
        ->and(stripe()->apps->installs->create(['app' => $app->id], $this->on)->id)->toBe($id)
        ->and(stripe()->apps->installs->retrieve($id)->status)->toBe('installed');
});

it('gives an app with OAuth a code for its access token', function () {
    $app = $this->fake->hasApp(usesOAuth: true);
    $verifier = str_repeat('verifier-', 6);
    $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    $code = stripe()->apps->installs->create(['app' => $app->id, 'code_challenge' => $challenge, 'code_challenge_method' => 'S256'], $this->on)->auth_code;

    expect($code)->toStartWith('ac_')
        ->and(fn () => stripe()->oauth->token(['grant_type' => 'authorization_code', 'code' => $code, 'code_verifier' => 'wrong']))->toThrow(Exception::class, 'code_verifier');
    $token = stripe()->oauth->token(['grant_type' => 'authorization_code', 'code' => $code, 'code_verifier' => $verifier]);
    expect([$token->stripe_user_id, $token->scope])->toBe(['acct_seller', 'stripe_apps']);

    $app->isUninstalledBy('acct_seller');
    expect(fn () => stripe($token->access_token)->customers->create())->toThrow(ApiErrorException::class);
})->skip(fn (): bool => ! class_exists(InstallService::class));

it('follows an install link', function () {
    $app = $this->fake->hasApp('app_link');
    $back = $this->fake->agreeToConnect('https://marketplace.stripe.com/apps/install/link/app_link?redirect_uri=https%3A%2F%2Fexample.com%2Fdone&state=a%2Fb', 'acct_new');
    parse_str((string) parse_url($back, PHP_URL_QUERY), $sent);

    expect($back)->toStartWith('https://example.com/done?user_id=usr_')
        ->and([$sent['account_id'], $sent['state'], $sent['livemode']])->toBe(['acct_new', 'a/b', 'false'])
        ->and(WebhookSignature::verifyHeader(json_encode(['state' => 'a/b', 'user_id' => $sent['user_id'], 'account_id' => 'acct_new'], JSON_UNESCAPED_SLASHES), $sent['install_signature'], $app->signingSecret))->toBeTrue()
        ->and(stripe()->customers->create([], ['stripe_account' => 'acct_new'])->id)->toStartWith('cus_')
        ->and($this->fake->refuseToConnect('https://marketplace.stripe.com/apps/install/link/app_link?redirect_uri=https%3A%2F%2Fexample.com%2Fdone'))->toBe('https://example.com/done?error=access_denied&error_description=The+user+denied+your+request');

    $app->isUninstalledBy('acct_new');
    expect(fn () => stripe()->accounts->retrieve('acct_new'))->toThrow(ApiErrorException::class);
});

it('follows an install link with OAuth', function () {
    $app = $this->fake->hasApp(usesOAuth: true);
    $back = $this->fake->agreeToConnect("https://marketplace.stripe.com/oauth/v2/authorize?client_id={$app->clientId}&redirect_uri=https://example.com/done&state=x", 'acct_new');
    parse_str((string) parse_url($back, PHP_URL_QUERY), $sent);

    expect(array_keys($sent))->toBe(['code', 'state'])
        ->and(stripe()->oauth->token(['grant_type' => 'authorization_code', 'code' => $sent['code']])->stripe_user_id)->toBe('acct_new');
});

it('refuses', function (array $params, bool $isOnSeller, ?string $param) {
    $this->fake->hasApp('app_public');
    $this->fake->hasApp('app_private', isPrivate: true);
    try {
        stripe()->apps->installs->create($params, $isOnSeller ? $this->on : []);
    } catch (InvalidRequestException $e) {
        expect($e->getStripeParam())->toBe($param);

        return;
    }
    $this->fail('It was not refused.');
})->with([
    'no app' => [[], true, 'app'],
    'an unknown app' => [['app' => 'app_nope'], true, null],
    'a public app on your own account' => [['app' => 'app_public'], false, null],
    'a private app from the public channel' => [['app' => 'app_private'], false, 'channel'],
    'a private app on another account' => [['app' => 'app_private', 'channel' => 'private_test'], true, null],
    'live mode' => [['app' => 'app_private', 'channel' => 'private_live'], false, 'channel'],
    'a short code_challenge' => [['app' => 'app_public', 'code_challenge' => 'short', 'code_challenge_method' => 'S256'], true, 'code_challenge'],
    'another method' => [['app' => 'app_public', 'code_challenge' => str_repeat('a', 43), 'code_challenge_method' => 'plain'], true, 'code_challenge_method'],
]);

it('names the events as older versions do', function () {
    $old = new StripeClient(['api_key' => 'sk_test_x', 'stripe_version' => '2026-08-26.dahlia']);
    $app = $this->fake->hasApp();
    $old->customers->create();
    $app->isInstalledBy('acct_seller');

    $event = $this->fake->lastEvent('app.install.created')->decoded();
    expect([$event->type, $event->data->object->app])->toBe(['app.install.created', $app->id]);
})->skip(fn (): bool => ! class_exists(InstallService::class));

it('says what a test got wrong', function (Closure $wrong, string $message) {
    expect(fn () => $wrong($this->fake))->toThrow(StripeFakeException::class, $message);
})->with([
    'an ID' => [fn (StripeFake $fake) => $fake->hasApp('shop'), 'app_'],
    'twice' => [fn (StripeFake $fake) => [$fake->hasApp('app_a'), $fake->hasApp('app_a')], 'exists already'],
    'unknown' => [fn (StripeFake $fake) => $fake->app('app_a'), 'hasApp()'],
    'not installed' => [fn (StripeFake $fake) => $fake->hasApp()->isApprovedBy('acct_seller'), 'not installed'],
    'a policy' => [fn (StripeFake $fake) => $fake->hasApp(contentSecurityPolicy: ['font_src' => []]), 'font_src'],
    'your own account' => [fn (StripeFake $fake) => $fake->hasApp()->isInstalledBy(), 'private'],
]);
