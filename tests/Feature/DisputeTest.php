<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use JonoBuilds\StripeFake\StripeFake;
use Stripe\Dispute;

beforeEach(function () {
    $this->fake = StripeFake::install();
});

/** The dispute of a payment with one of Stripe's test cards. */
function disputed(string $card = 'pm_card_createDispute'): Dispute
{
    return stripe()->disputes->all(['payment_intent' => paid($card)])->data[0];
}

// https://docs.stripe.com/testing#disputes Checked in Stripe test mode on 2026-12-28.
it('disputes a payment with a test card of Stripe', function (string $card, string $reason, string $status, int $money) {
    $dispute = disputed($card);

    expect($dispute->reason)->toBe($reason)
        ->and($dispute->status)->toBe($status)
        ->and($dispute->amount)->toBe(10000)
        ->and($dispute->balance_transactions)->toHaveCount($money)
        ->and(stripe()->charges->retrieve($dispute->charge)->disputed)->toBeTrue()
        ->and(contentOf('charge.dispute.created')->id)->toBe($dispute->id);
})->with([
    'fraud' => ['pm_card_createDispute', 'fraudulent', 'needs_response', 1],
    'not received' => ['pm_card_createDisputeProductNotReceived', 'product_not_received', 'needs_response', 1],
    'a question of the bank' => ['pm_card_createDisputeInquiry', 'fraudulent', 'warning_needs_response', 0],
]);

// https://docs.stripe.com/testing#disputes-evidence Checked in Stripe test mode on 2026-12-28.
it('decides by the evidence that Stripe has for tests', function (string $evidence, string $status, int $money) {
    $dispute = disputed();
    $sent = stripe()->disputes->update($dispute->id, ['evidence' => ['uncategorized_text' => $evidence]]);
    $now = stripe()->disputes->retrieve($dispute->id);

    expect($sent->status)->toBe('under_review')
        ->and($now->status)->toBe($status)
        ->and($now->balance_transactions)->toHaveCount($money)
        ->and(contentOf('charge.dispute.closed')->status)->toBe($status);
})->with(['won' => ['winning_evidence', 'won', 2], 'lost' => ['losing_evidence', 'lost', 1]]);

it('disputes any payment, and lets a test decide', function () {
    $payment = paid();
    $before = stripe()->balance->retrieve()->pending[0]->amount;
    $dispute = $this->fake->disputePayment($payment, 'product_not_received');

    expect(stripe()->disputes->retrieve($dispute->id)->reason)->toBe('product_not_received')
        ->and(stripe()->balance->retrieve()->pending[0]->amount)->toBe($before - 10000);

    $dispute->isWon();

    expect(stripe()->disputes->retrieve($dispute->id)->status)->toBe('won')
        ->and(stripe()->balance->retrieve()->pending[0]->amount)->toBe($before)
        ->and(eventTypes())->toContain('charge.dispute.closed', 'charge.dispute.funds_reinstated')
        ->and(fn () => $this->fake->dispute($dispute->id)->isLost())->toThrow(StripeFakeException::class);
});

it('accepts a dispute', function () {
    $dispute = disputed();

    expect(stripe()->disputes->close($dispute->id)->status)->toBe('lost')
        ->and(thrownBy(fn () => stripe()->disputes->close($dispute->id))->getHttpStatus())->toBe(400);
});

// Checked in Stripe test mode on 2026-12-28.
it('refuses to refund a payment that is disputed', function () {
    $dispute = disputed();

    expect(thrownBy(fn () => stripe()->refunds->create(['charge' => $dispute->charge]))->getStripeCode())->toBe('charge_disputed');
});

// Checked in Stripe test mode on 2026-12-28.
it('ends the question of a bank with a full refund', function () {
    $dispute = disputed('pm_card_createDisputeInquiry');
    stripe()->refunds->create(['charge' => $dispute->charge]);

    expect(stripe()->disputes->retrieve($dispute->id)->status)->toBe('warning_closed');
});

// https://docs.stripe.com/disputes/prevention/fraud-indicators#early-fraud-warnings
it('warns of fraud', function () {
    $payment = paid();
    $event = $this->fake->warnOfFraud($payment);
    $warning = stripe()->radar->earlyFraudWarnings->all(['payment_intent' => $payment])->data[0];

    expect($event->type)->toBe('radar.early_fraud_warning.created')
        ->and($warning->actionable)->toBeTrue();

    stripe()->refunds->create(['payment_intent' => $payment]);

    expect(stripe()->radar->earlyFraudWarnings->retrieve($warning->id)->actionable)->toBeFalse();
});

// https://docs.stripe.com/api/radar/reviews
it('has somebody look at a payment', function () {
    $payment = paid();
    $this->fake->openReview($payment);
    $review = stripe()->reviews->all()->data[0];

    expect($review->open)->toBeTrue()
        ->and(stripe()->paymentIntents->retrieve($payment)->review)->toBe($review->id)
        ->and(stripe()->reviews->approve($review->id)->reason)->toBe('approved')
        ->and(stripe()->reviews->all()->data)->toBe([])
        ->and(contentOf('review.closed')->id)->toBe($review->id);
});

it('says so when a payment that a test names does not exist', function () {
    expect(fn () => $this->fake->disputePayment('pi_nope'))->toThrow(StripeFakeException::class, 'pi_nope');
});
