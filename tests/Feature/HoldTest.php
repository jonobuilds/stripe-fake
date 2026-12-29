<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\Tests\Version;

beforeEach(function () {
    $this->fake = StripeFake::install();
});

/** @return list<list<mixed>> The amount and the status of the refunds of a payment, newest first. */
function refundsOf(string $payment): array
{
    return array_map(fn ($refund) => [$refund->amount, $refund->status], stripe()->refunds->all(['payment_intent' => $payment])->data);
}

// https://docs.stripe.com/changelog/basil/2025-03-31/remove-refund-from-partial-capture-and-payment-cancellation-flow
it('makes a refund for a hold that is canceled, in the older API versions only', function () {
    $id = authorised();
    stripe()->paymentIntents->cancel($id);
    $charge = stripe()->paymentIntents->retrieve($id, ['expand' => ['latest_charge.refunds']])->latest_charge;

    if (! Version::isBefore('2025-03-31.basil')) {
        expect(refundsOf($id))->toBe([])->and($charge->refunded)->toBeFalse()->and($charge->refunds->data)->toBe([]);

        return;
    }
    expect(refundsOf($id))->toBe([[10000, 'succeeded']])
        ->and([$charge->amount_refunded, $charge->refunded, $charge->captured])->toBe([10000, true, false])
        ->and($charge->refunds->data[0]->id)->toBe(stripe()->refunds->all(['charge' => $charge->id])->data[0]->id)
        ->and($charge->refunds->data[0]->balance_transaction)->toBeNull()
        ->and($charge->refunds->data[0]->reason)->toBeNull()
        ->and(stripe()->refunds->retrieve($charge->refunds->data[0]->id)->payment_intent)->toBe($id)
        ->and(stripe()->balanceTransactions->all()->data)->toBe([]);
});

it('makes a refund for the rest of a hold, in the older API versions only', function () {
    $id = authorised();
    stripe()->paymentIntents->capture($id, ['amount_to_capture' => 4000]);
    $moved = fn () => array_map(fn ($entry) => [$entry->amount, $entry->reporting_category], stripe()->balanceTransactions->all()->data);

    if (! Version::isBefore('2025-03-31.basil')) {
        expect(refundsOf($id))->toBe([])->and($moved())->toBe([[4000, 'charge']]);

        return;
    }
    expect(refundsOf($id))->toBe([[6000, 'succeeded']])
        ->and($moved())->toBe([[-6000, 'partial_capture_reversal'], [10000, 'charge']])
        ->and(eventTypes())->not->toContain('charge.refunded')->not->toContain('refund.created');

    stripe()->refunds->create(['payment_intent' => $id, 'amount' => 1000]);
    expect(refundsOf($id))->toBe([[1000, 'succeeded'], [6000, 'succeeded']])
        ->and(stripe()->charges->all()->data[0]->amount_refunded)->toBe(7000);
});

it('counts only the refunds that the application made', function () {
    $id = authorised();
    stripe()->paymentIntents->capture($id, ['amount_to_capture' => 4000]);
    stripe()->paymentIntents->cancel(authorised());

    expect($this->fake->refunds())->toBe([])
        ->and(fn () => $this->fake->lastRefund()->fails())->toThrow('No refund has been made in this test.');

    stripe()->refunds->create(['payment_intent' => $id]);
    expect($this->fake->refunds())->toHaveCount(1)->and($this->fake->refunds()[0]->amount)->toBe(4000);
});
