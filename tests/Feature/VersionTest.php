<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\Exceptions\UnsupportedRequest;
use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\Tests\Version;
use Stripe\Exception\InvalidRequestException;

// What depends on the API version, or on the billing mode that comes with it.

beforeEach(function () {
    $this->fake = StripeFake::install();
});

/** Whether the fake says that it does not support a request, and names what it does not know. */
function saysUnsupported(string $named, Closure ...$calls): void
{
    $errors = array_map(thrownBy(...), $calls);
    StripeFake::finish();
    foreach ($errors as $error) {
        expect($error)->toBeInstanceOf(UnsupportedRequest::class)->and($error->getMessage())->toContain($named);
    }
}

// Checked in Stripe test mode with eight API versions on 2026-12-29.
it('lets a proration get another price only with the classic billing mode', function () {
    $subscription = subscribe();
    stripe()->subscriptions->update($subscription->id, ['items' => [['id' => $subscription->items->data[0]->id, 'price' => monthly(3000)]]]);
    $item = stripe()->invoiceItems->all(['customer' => $subscription->customer, 'pending' => true])->data[0];
    $change = fn (array $params) => fn () => stripe()->invoiceItems->update($item->id, $params);

    if (Version::isBefore('2025-09-30.clover')) {
        expect($change(['amount' => 7])()->amount)->toBe(7);
    } else {
        expect(thrownBy($change(['amount' => 7])))->toBeInstanceOf(InvalidRequestException::class)
            ->and(thrownBy($change(['quantity' => 2])))->toBeInstanceOf(InvalidRequestException::class);
    }
    expect($change(['description' => 'Tea'])()->description)->toBe('Tea');
});

it('does not take another billing mode than that of the API version', function (Closure $create) {
    $other = Version::isBefore('2025-09-30.clover') ? 'flexible' : 'classic';

    saysUnsupported('billing_mode', fn () => $create(['type' => $other]));
})->with([
    'a subscription' => fn (array $mode) => subscribe(extra: ['billing_mode' => $mode]),
    'a schedule' => fn (array $mode) => stripe()->subscriptionSchedules->create(['customer' => customer(), 'start_date' => 'now', 'billing_mode' => $mode, 'phases' => [['items' => [['price' => monthly()]], 'end_date' => time() + 86400 * 31]]]),
    'a quote' => fn (array $mode) => stripe()->quotes->create(['customer' => customer(), 'line_items' => [['price' => monthly()]], 'subscription_data' => ['billing_mode' => $mode]]),
])->skip(fn () => Version::isBefore('2025-06-30.basil'), 'This API version has no billing modes.');

it('does not take itemised proration discounts', function () {
    $mode = ['type' => 'flexible', 'flexible' => ['proration_discounts' => 'itemized']];

    saysUnsupported('billing_mode', fn () => stripe()->quotes->create(['customer' => customer(), 'line_items' => [['price' => monthly()]], 'subscription_data' => ['billing_mode' => $mode]]),
        fn () => stripe()->subscriptionSchedules->create(['customer' => customer(), 'start_date' => 'now', 'billing_mode' => $mode, 'phases' => [['items' => [['price' => monthly()]], 'end_date' => time() + 86400 * 31]]]));
})->skip(fn () => Version::isBefore('2025-09-30.clover'), 'This API version has no such setting.');

it('does not take a coupon and a list of discounts for one phase', function () {
    [$one, $two] = array_map(fn () => stripe()->coupons->create(['percent_off' => 10, 'duration' => 'forever'])->id, [1, 2]);
    $phase = ['items' => [['price' => monthly()]], 'iterations' => 1, 'coupon' => $one, 'discounts' => [['coupon' => $two]]];

    saysUnsupported('discounts', fn () => stripe()->subscriptionSchedules->create(['customer' => customer(), 'start_date' => 'now', 'phases' => [$phase]]));
})->skip(fn () => Version::isBefore('2023-10-16') || ! Version::isBefore('2025-03-31.basil'), 'This API version does not have both.');

// https://docs.stripe.com/changelog/basil/2025-07-30/cancel-at-enums
it('does not take a period as the end of a subscription', function () {
    $subscription = subscribe();

    saysUnsupported('cancel_at=min_period_end', fn () => stripe()->subscriptions->update($subscription->id, ['cancel_at' => 'min_period_end']));
})->skip(fn () => Version::isBefore('2025-07-30.basil'), 'This API version only takes a time.');

it('expands what an invoice has only in an API version that has it', function (string $field, string $since) {
    $invoice = subscribe()->latest_invoice;
    $found = fn () => stripe()->invoices->retrieve($invoice, ['expand' => [$field]]);

    Version::isBefore($since)
        ? expect(thrownBy($found))->not->toBeNull()
        : expect(array_key_exists($field, $found()->toArray()))->toBeTrue();
})->with([['payments', '2025-03-31.basil'], ['confirmation_secret', '2025-03-31.basil'], ['amount_paid_off_stripe', '2026-05-27.dahlia']]);

// https://docs.stripe.com/changelog/dahlia/2026-07-29/reject-connected-accounts-with-non-zero-balances
it('rejects an account that has a balance only since 2026-07-29', function () {
    $account = $this->fake->connectAccount()->id;
    stripe()->paymentIntents->create(confirmed(), ['stripe_account' => $account]);
    $reject = fn () => stripe()->accounts->reject($account, ['reason' => Version::isBefore('2026-09-30.endive') ? 'fraud' : 'fraud_other']);

    Version::isBefore('2026-07-29.dahlia')
        ? saysUnsupported('has a balance', $reject)
        : expect($reject()->requirements->disabled_reason)->toStartWith('rejected.');
});
