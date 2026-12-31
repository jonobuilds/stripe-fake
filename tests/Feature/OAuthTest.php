<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use JonoBuilds\StripeFake\Server\Answer;
use JonoBuilds\StripeFake\Server\Request;
use JonoBuilds\StripeFake\Server\Server;
use JonoBuilds\StripeFake\StripeFake;
use Stripe\Exception\OAuth\InvalidClientException;
use Stripe\Exception\OAuth\InvalidGrantException;
use Stripe\Exception\OAuth\InvalidRequestException as InvalidOAuthRequest;
use Stripe\Exception\OAuth\UnsupportedGrantTypeException;
use Stripe\Exception\PermissionException;
use Stripe\StripeClient;

beforeEach(function () {
    $this->fake = StripeFake::install();
});

function linkToConnect(array $more = []): string
{
    return stripe()->oauth->authorizeUrl($more + ['client_id' => 'ca_shop', 'scope' => 'read_write', 'state' => 'x1', 'redirect_uri' => 'https://shop.example/connected?from=stripe']);
}

/** What the application reads from the address that the browser comes back to. */
function broughtBack(string $url): array
{
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

    return $query;
}

function exchanged(string $url): mixed
{
    return stripe()->oauth->token(['grant_type' => 'authorization_code', 'code' => broughtBack($url)['code']]);
}

it('knows a connected account below v2 too', function () {
    onlySince('2026-03-25');
    exchanged($this->fake->agreeToConnect(linkToConnect(['stripe_user' => ['email' => 'jenny@example.com']]), 'acct_jenny'));

    expect(stripe()->v2->core->accounts->retrieve('acct_jenny')->contact_email)->toBe('jenny@example.com');

    stripe()->oauth->deauthorize(['client_id' => 'ca_shop', 'stripe_user_id' => 'acct_jenny']);

    expect(thrownBy(fn () => stripe()->v2->core->accounts->retrieve('acct_jenny'))->getHttpStatus())->toBe(403);
});

it('connects an account that exists already', function () {
    $url = $this->fake->agreeToConnect(linkToConnect(['stripe_user' => ['email' => 'jenny@example.com', 'country' => 'GB']]), 'acct_jenny');

    expect($url)->toStartWith('https://shop.example/connected?from=stripe&')
        ->and(broughtBack($url))->toMatchArray(['scope' => 'read_write', 'state' => 'x1']);

    $tokens = exchanged($url);

    expect($tokens->toArray())->toMatchArray(['livemode' => false, 'scope' => 'read_write', 'stripe_user_id' => 'acct_jenny', 'token_type' => 'bearer'])
        ->and($tokens->access_token)->toStartWith('sk_test_')
        ->and($tokens->stripe_publishable_key)->toStartWith('pk_test_')
        ->and($tokens->refresh_token)->toStartWith('rt_');

    $account = stripe()->accounts->retrieve('acct_jenny');
    expect([$account->type, $account->country, $account->email, $account->charges_enabled])->toBe(['standard', 'GB', 'jenny@example.com', true]);

    $event = $this->fake->lastEvent('account.application.authorized');
    expect($event->account)->toBe('acct_jenny')
        ->and((array) $event->decoded()->data->object)->toBe(['id' => 'ca_shop', 'object' => 'application', 'name' => null]);
});

it('takes the access token as the key of the account', function () {
    $tokens = exchanged($this->fake->agreeToConnect(linkToConnect(), 'acct_jenny'));

    $payment = (new StripeClient($tokens->access_token))->paymentIntents->create(confirmed());

    expect(stripe()->paymentIntents->retrieve($payment->id, [], ['stripe_account' => 'acct_jenny'])->status)->toBe('succeeded')
        ->and($this->fake->captured('gbp', 'acct_jenny'))->toBe(10000);
});

it('gives a new access token for the refresh token', function () {
    $tokens = exchanged($this->fake->agreeToConnect(linkToConnect(), 'acct_jenny'));

    $new = stripe()->oauth->token(['grant_type' => 'refresh_token', 'refresh_token' => $tokens->refresh_token, 'scope' => 'read_only']);

    expect($new->access_token)->not->toBe($tokens->access_token)
        ->and([$new->scope, $new->refresh_token, $new->stripe_user_id])->toBe(['read_only', $tokens->refresh_token, 'acct_jenny']);
});

it('tells the application that the owner said no', function () {
    expect(broughtBack($this->fake->refuseToConnect(linkToConnect())))->toMatchArray(['error' => 'access_denied', 'error_description' => 'The user denied your request', 'state' => 'x1']);
});

it('goes to the address in the settings of the platform without redirect_uri', function () {
    $link = 'https://connect.stripe.com/oauth/authorize?response_type=code&client_id=ca_shop';

    expect($this->fake->agreeToConnect($link, returnUrl: 'https://shop.example/back#top'))->toMatch('#^https://shop\.example/back\?scope=read_only&code=ac_\w+\#top$#')
        ->and(fn () => $this->fake->agreeToConnect($link))->toThrow(StripeFakeException::class, 'returnUrl');
});

it('refuses a link that Stripe would refuse', function (string $link, string $problem) {
    expect(fn () => $this->fake->agreeToConnect($link))->toThrow(StripeFakeException::class, $problem);
})->with([
    ['https://connect.stripe.com/setup/c/x', 'no link that connects'],
    ['https://connect.stripe.com/oauth/authorize?response_type=code', 'client_id'],
    ['https://connect.stripe.com/oauth/authorize?response_type=token&client_id=ca_1', 'response_type=code'],
]);

it('takes a code once, and ends the connection when it comes again', function () {
    $url = $this->fake->agreeToConnect(linkToConnect(), 'acct_jenny');
    $tokens = exchanged($url);

    expect(fn () => exchanged($url))->toThrow(InvalidGrantException::class, 'already been used')
        ->and(fn () => stripe()->accounts->retrieve('acct_jenny'))->toThrow(PermissionException::class)
        ->and(fn () => (new StripeClient($tokens->access_token))->balance->retrieve())->toThrow(PermissionException::class);
});

it('takes a code for five minutes', function () {
    $url = $this->fake->agreeToConnect(linkToConnect());
    $this->fake->timePasses('5 minutes');

    expect(fn () => exchanged($url))->toThrow(InvalidGrantException::class, 'expired');
});

// Checked in Stripe test mode on 2026-12-30.
it('answers wrong requests for tokens as Stripe does', function (array $params, string $exception, ?string $message) {
    $error = thrownBy(fn () => stripe()->oauth->token($params));

    expect($error)->toBeInstanceOf($exception)
        ->and($error->getError()?->error_description)->toBe($message);
})->with([
    [[], InvalidOAuthRequest::class, 'No grant type specified'],
    [['grant_type' => 'password'], UnsupportedGrantTypeException::class, null],
    [['grant_type' => 'authorization_code'], InvalidOAuthRequest::class, 'No authorization code provided'],
    [['grant_type' => 'authorization_code', 'code' => 'ac_nope'], InvalidGrantException::class, 'Authorization code does not exist: ac_nope'],
    [['grant_type' => 'refresh_token'], InvalidOAuthRequest::class, 'No refresh token provided'],
    [['grant_type' => 'refresh_token', 'refresh_token' => 'rt_nope'], InvalidGrantException::class, 'Refresh token does not exist: rt_nope'],
]);

it('disconnects an account', function () {
    $tokens = exchanged($this->fake->agreeToConnect(linkToConnect(), 'acct_jenny'));

    expect(stripe()->oauth->deauthorize(['client_id' => 'ca_shop', 'stripe_user_id' => 'acct_jenny'])->stripe_user_id)->toBe('acct_jenny')
        ->and($this->fake->lastEvent('account.application.deauthorized')->decoded()->data->object->id)->toBe('ca_shop')
        ->and(fn () => stripe()->accounts->retrieve('acct_jenny'))->toThrow(PermissionException::class)
        ->and(fn () => stripe()->oauth->token(['grant_type' => 'refresh_token', 'refresh_token' => $tokens->refresh_token]))->toThrow(InvalidGrantException::class);
});

// Checked in Stripe test mode on 2026-12-30.
it('answers wrong requests to disconnect as Stripe does', function (array $params, string $exception, string $message) {
    $this->fake->connectAccount('acct_express');

    expect(fn () => stripe()->oauth->deauthorize($params))->toThrow($exception, $message);
})->with([
    [['client_id' => 'ca_shop', 'stripe_user_id' => ''], InvalidOAuthRequest::class, 'stripe_user_id failed validation: Required field'],
    [['client_id' => 'x', 'stripe_user_id' => 'acct_express'], InvalidClientException::class, "No such application: 'x'"],
    [['client_id' => 'ca_shop', 'stripe_user_id' => 'acct_nope'], InvalidClientException::class, "No such user: 'acct_nope'"],
    [['client_id' => 'ca_shop', 'stripe_user_id' => 'acct_express'], InvalidClientException::class, "You cannot call deauthorize on acct_express because you're responsible for negative balances on this account."],
]);

// Checked in Stripe test mode on 2026-12-30.
it('says of every account that a platform makes that it may use it', function (string $type) {
    $id = stripe()->accounts->create(['type' => $type, 'country' => 'US', 'capabilities' => ['card_payments' => ['requested' => true], 'transfers' => ['requested' => true]]])->id;

    expect($this->fake->lastEvent('account.application.authorized')->account)->toBe($id);
})->with(['standard', 'express', 'custom']);

it('has a page on the local server', function () {
    $server = new Server;
    $ask = fn (string $method, string $target, array $form = [], string $key = 'sk_test_shop'): ?Answer => $server->answer(new Request($method, $target, ['authorization' => "Bearer {$key}", 'content-type' => 'application/x-www-form-urlencoded'], http_build_query($form)));
    $link = '/oauth/authorize?'.http_build_query(['response_type' => 'code', 'client_id' => 'ca_shop', 'redirect_uri' => 'http://localhost:3000/back', 'state' => 'x1']);

    expect($ask('GET', $link)->body)->toContain('Connect my Stripe account')
        ->and($ask('GET', '/oauth/authorize')->status)->toBe(400)
        ->and($ask('POST', $link, ['do' => 'cancel'])->headers['Location'])->toContain('error=access_denied');

    $back = $ask('POST', $link, ['do' => 'connect'])->headers['Location'];
    $tokens = json_decode($ask('POST', '/oauth/token', ['grant_type' => 'authorization_code', 'code' => broughtBack($back)['code']])->body, true);

    expect($tokens['stripe_user_id'])->toStartWith('acct_')
        ->and(json_decode($ask('GET', '/v1/account', key: $tokens['access_token'])->body, true)['id'])->toBe($tokens['stripe_user_id'])
        ->and($ask('GET', "/v1/accounts/{$tokens['stripe_user_id']}")->status)->toBe(200)
        ->and($ask('GET', '/v1/account', key: 'sk_test_other')->status)->toBe(200);
});
