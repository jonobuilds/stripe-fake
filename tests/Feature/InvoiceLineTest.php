<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\Tests\Version;

beforeEach(function () {
    $this->fake = StripeFake::install();
})->skip(! Version::has('Invoice', 'addLines'), 'These endpoints are newer than this version.');

/** The ID of a draft with a mug for 10.00 GBP and a spoon for 3.00 GBP. */
function draftWithLines(): string
{
    $id = stripe()->invoices->create(['customer' => member(), 'currency' => 'gbp'])->id;
    stripe()->invoices->addLines($id, ['lines' => [['description' => 'Mug', 'amount' => 1000], ['description' => 'Spoon', 'amount' => 300]], 'invoice_metadata' => ['order' => '7']]);

    return $id;
}

// https://docs.stripe.com/api/invoice-line-item/bulk Checked in Stripe test mode on 2026-12-28.
it('changes several lines of a draft at once', function () {
    $id = draftWithLines();
    $of = stripe()->invoices;
    [$mug, $spoon] = $of->allLines($id)->data;

    expect([$mug->description, $spoon->description])->toBe(['Mug', 'Spoon'])
        ->and($of->retrieve($id)->metadata->order)->toBe('7')
        ->and($of->updateLines($id, ['lines' => [['id' => $mug->id, 'amount' => 2000]]])->total)->toBe(2300)
        ->and($of->updateLine($id, $spoon->id, ['description' => 'Fork'])->description)->toBe('Fork')
        ->and($of->removeLines($id, ['lines' => [['id' => $mug->id, 'behavior' => 'delete']]])->total)->toBe(300);
});

it('sends one event for all lines', function () {
    $id = stripe()->invoices->create(['customer' => member(), 'currency' => 'gbp'])->id;
    $before = count($this->fake->events());
    stripe()->invoices->addLines($id, ['lines' => [['description' => 'Mug', 'amount' => 1000], ['description' => 'Spoon', 'amount' => 300]]]);

    expect(array_count_values(sentAfter($before)))->toBe(['invoiceitem.created' => 2, 'invoice.updated' => 1]);
});

it('gives a line back to the customer', function () {
    $id = draftWithLines();
    $line = stripe()->invoices->allLines($id)->data[0];
    stripe()->invoices->removeLines($id, ['lines' => [['id' => $line->id, 'behavior' => 'unassign']]]);
    $pending = stripe()->invoiceItems->all(['pending' => true])->data;

    expect($pending)->toHaveCount(1)
        ->and($pending[0]->invoice)->toBeNull()
        ->and(stripe()->invoices->addLines($id, ['lines' => [['invoice_item' => $pending[0]->id]]])->total)->toBe(1300);
});

it('refuses to change lines that do not exist, or are final', function () {
    $id = draftWithLines();

    expect(thrownBy(fn () => stripe()->invoices->updateLines($id, ['lines' => [['id' => 'il_nope', 'amount' => 1]]]))->getHttpStatus())->toBe(400);

    stripe()->invoices->finalizeInvoice($id);

    expect(thrownBy(fn () => stripe()->invoices->addLines($id, ['lines' => [['description' => 'Mug', 'amount' => 1]]]))->getStripeCode())->toBe('invoice_not_editable');
});

it('adds no line when one of them is refused', function () {
    $id = stripe()->invoices->create(['customer' => member(), 'currency' => 'gbp'])->id;
    $before = count($this->fake->events());

    expect(thrownBy(fn () => stripe()->invoices->addLines($id, ['lines' => [['pricing' => ['price' => 'price_nope']], ['description' => 'Spoon', 'amount' => 300]]]))->getHttpStatus())->toBe(400)
        ->and(stripe()->invoices->retrieve($id)->total)->toBe(0)
        ->and(sentAfter($before))->toBe([]);
});

// https://docs.stripe.com/api/invoices/attach_payment Checked in Stripe test mode on 2026-12-28.
it('pays an invoice with a payment that was made before', function () {
    $id = draftWithLines();
    $invoice = stripe()->invoices->finalizeInvoice($id, ['auto_advance' => false]);
    $payment = stripe()->paymentIntents->create(confirmed(extra: ['amount' => 1300, 'customer' => $invoice->customer]))->id;
    $paid = stripe()->invoices->attachPayment($id, ['payment_intent' => $payment]);

    expect($invoice->status)->toBe('open')
        ->and($paid->status)->toBe('paid')
        ->and(stripe()->invoicePayments->all(['invoice' => $id, 'status' => 'paid'])->data[0]->payment->payment_intent)->toBe($payment);
})->skip(! Version::has('Invoice', 'attachPayment'), 'This endpoint is newer than this version.');
