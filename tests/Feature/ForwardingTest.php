<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\Tests\Version;

beforeEach(function () {
    onlySince('2023-10-16');
    $this->fake = StripeFake::install();
    $this->forward = fn (array $more = []) => stripe()->request('post', '/v1/forwarding/requests', $more + [
        'payment_method' => 'pm_card_visa',
        'url' => 'https://pay.test/charge',
        'request' => ['headers' => [['name' => 'Authorization', 'value' => 'Bearer secret'], ['name' => 'X-Order', 'value' => '7']], 'body' => '{"number":""}'],
        'replacements' => ['card_number'],
    ] + (Version::isBefore('2024-04-10') ? ['config' => 'fwdcfg_1'] : []), []);
});

afterEach(function () {
    expect(StripeFake::finish())->toBe([]);
});

// https://docs.stripe.com/payments/forwarding
it('forwards a card to another processor', function () {
    $this->fake->forwardsRequests('https://pay.test/charge', '{"id":"ch_7"}', 201, ['X-Trace' => 'abc']);

    $metadata = Version::isBefore('2024-10-28.acacia') ? [] : ['order' => '7'];
    $sent = ($this->forward)(array_filter(['metadata' => $metadata]));

    expect($sent->object)->toBe('forwarding.request')
        ->and($sent->response_details->toArray())->toBe(['body' => '{"id":"ch_7"}', 'headers' => [['name' => 'X-Trace', 'value' => 'abc']], 'status' => 201])
        ->and($sent->request_details->headers[0]->value)->toBe('[REDACTED]')
        ->and($sent->request_details->headers[1]->value)->toBe('7')
        ->and(stripe()->request('get', "/v1/forwarding/requests/{$sent->id}", [], [])->toArray()['metadata'] ?? [])->toBe($metadata)
        ->and(stripe()->request('get', '/v1/forwarding/requests', [], [])->data)->toHaveCount(1);
});

// Checked in Stripe test mode on 2026-12-31, in an account without access.
it('refuses it until Stripe has opened it for the account', function () {
    expect(refusal($this->forward)[1])->toBe('forwarding_api_inactive');
});

it('stops the test when it does not know what the other side answers', function () {
    $this->fake->forwardsRequests('https://other.test');

    expect($this->forward)->toThrow(StripeFakeException::class, 'forwardsRequests');
    StripeFake::finish();
});
