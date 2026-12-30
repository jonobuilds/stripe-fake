<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\Tests\Version;
use Stripe\Exception\InvalidRequestException;

// https://docs.stripe.com/payments/customer-balance/refunding The errors were checked in Stripe test mode on 2026-12-30. Nothing else could be.

beforeEach(function () {
    $this->fake = StripeFake::install();
    $this->customer = stripe()->customers->create(['email' => 'mia@example.com'])->id;
    stripe()->testHelpers->customers->fundCashBalance($this->customer, ['amount' => 5000, 'currency' => 'gbp']);
});

function giveBack(array $more = []): mixed
{
    return stripe()->refunds->create($more + ['amount' => 2000, 'currency' => 'gbp', 'customer' => test()->customer, 'origin' => 'customer_balance']);
}

function leftOver(): int
{
    return stripe()->customers->retrieveCashBalance(test()->customer)->available->gbp;
}

/** @return list<array{string, int, int}> The newest first. */
function moved(): array
{
    return array_map(fn ($one): array => [$one->type, $one->net_amount, $one->ending_balance], stripe()->customers->allCashBalanceTransactions(test()->customer)->data);
}

it('asks the customer where the money should go', function () {
    $refund = giveBack(['metadata' => ['a' => 'b']]);

    expect($refund->id)->toStartWith('pyr_')
        ->and($refund->toArray())->toMatchArray([
            'object' => 'refund', 'amount' => 2000, 'currency' => 'gbp', 'status' => 'requires_action', ...(Version::isBefore('2026-07-29.dahlia') ? [] : ['customer' => $this->customer]), 'metadata' => ['a' => 'b'],
            'charge' => null, 'payment_intent' => null, 'balance_transaction' => null, 'instructions_email' => 'mia@example.com', 'reason' => null,
            'next_action' => ['type' => 'display_details', 'display_details' => ['email_sent' => ['email_sent_at' => $refund->created, 'email_sent_to' => 'mia@example.com'], 'expires_at' => $refund->created + 45 * 86400]],
        ])
        ->and(leftOver())->toBe(3000)
        ->and(moved())->toBe([['return_initiated', -2000, 3000], ['funded', 5000, 5000]])
        ->and(stripe()->refunds->all()->data[0]->id)->toBe($refund->id);
});

it('sends an event', function () {
    onlySince('2024-10-28.acacia');
    $id = giveBack()->id;

    expect($this->fake->lastEvent('refund.created')->decoded()->data->object->id)->toBe($id);
});

it('goes through once the customer answers', function () {
    $id = giveBack(['instructions_email' => 'other@example.com'])->id;

    expect($this->fake->lastRefund()->getsBankDetails()->type)->toBe(Version::isBefore('2024-10-28.acacia') ? 'charge.refund.updated' : 'refund.updated');
    $pending = stripe()->refunds->retrieve($id);
    expect([$pending->status, $pending->pending_reason ?? 'processing', isset($pending->next_action)])->toBe(['pending', 'processing', false])
        ->and($pending->instructions_email)->toBe('other@example.com');

    $this->fake->lastRefund()->succeeds();
    expect(stripe()->refunds->retrieve($id)->status)->toBe('succeeded')
        ->and(leftOver())->toBe(3000)
        ->and($this->fake)->toHaveRefunded(2000, 'gbp')
        ->and($this->fake->refunds()[0]->paymentIntent)->toBeNull();
});

it('gives the money back to the customer balance when it does not go through', function (Closure $end, string $status, string $event) {
    $id = giveBack()->id;
    $end($id, $this->fake);

    expect(stripe()->refunds->retrieve($id)->status)->toBe($status)
        ->and(leftOver())->toBe(5000)
        ->and(moved()[0])->toBe(['return_canceled', 2000, 5000])
        ->and($this->fake->lastEvent(Version::isBefore('2024-10-28.acacia') ? 'charge.refund.updated' : $event)->decoded()->data->object->status)->toBe($status);
})->with([
    'canceled' => [fn (string $id) => stripe()->refunds->cancel($id), 'canceled', 'refund.updated'],
    'expired' => [fn (string $id) => stripe()->testHelpers->refunds->expire($id), 'failed', 'refund.failed'],
    'refused by the bank' => [fn (string $id, StripeFake $fake) => $fake->lastRefund()->fails('declined'), 'failed', 'refund.failed'],
    '45 days without an answer' => [function (string $id, StripeFake $fake): void {
        $fake->timePasses('46 days');
    }, 'failed', 'refund.failed'],
]);

it('neither cancels nor expires a refund that is on its way', function () {
    $id = giveBack()->id;
    $this->fake->lastRefund()->getsBankDetails();

    expect(fn () => stripe()->refunds->cancel($id))->toThrow(InvalidRequestException::class, 'pending')
        ->and(fn () => stripe()->testHelpers->refunds->expire($id))->toThrow(InvalidRequestException::class, 'pending');
});

it('expires the refund of a payment too', function () {
    $payment = stripe()->paymentIntents->create([
        'amount' => 3000, 'currency' => 'gbp', 'customer' => $this->customer, 'confirm' => true, 'payment_method_data' => ['type' => 'customer_balance'],
        'payment_method_options' => ['customer_balance' => ['funding_type' => 'bank_transfer', 'bank_transfer' => ['type' => 'gb_bank_transfer']]],
    ] + methodTypes('customer_balance'));
    $id = stripe()->refunds->create(['payment_intent' => $payment->id, 'instructions_email' => 'other@example.com'])->id;

    expect(stripe()->refunds->retrieve($id)->next_action->display_details->email_sent->email_sent_to)->toBe('other@example.com')
        ->and(stripe()->testHelpers->refunds->expire($id)->status)->toBe('failed');
});

it('refuses', function (array $params, ?string $param, ?string $code) {
    try {
        giveBack($params);
    } catch (InvalidRequestException $e) {
        expect([$e->getStripeParam(), $e->getStripeCode()])->toBe([$param, $code])->and($e->getHttpStatus())->toBe(400);

        return;
    }
    $this->fail('It was not refused.');
})->with([
    'too much' => [['amount' => 5001], 'amount', null],
    'another currency' => [['currency' => 'eur'], 'amount', null],
    'nothing' => [['amount' => 0], 'amount', 'parameter_invalid_integer'],
    'an unknown customer' => [['customer' => 'cus_nope'], 'customer', 'resource_missing'],
    'a reason' => [['reason' => 'duplicate'], 'reason', 'parameter_unknown'],
]);

it('needs every part, and an email address', function () {
    $without = function (string $name): ?string {
        $params = ['amount' => 100, 'currency' => 'gbp', 'customer' => $this->customer, 'origin' => 'customer_balance'];
        unset($params[$name]);
        try {
            stripe()->refunds->create($params);
        } catch (InvalidRequestException $e) {
            return $e->getStripeParam();
        }

        return 'none';
    };
    expect(array_map($without, ['amount', 'currency', 'customer', 'origin']))->toBe(['amount', 'currency', 'customer', null]);

    stripe()->customers->update($this->customer, ['email' => '']);
    expect(fn () => giveBack())->toThrow(InvalidRequestException::class, 'email');
});
