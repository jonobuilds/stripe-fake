<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\Tests\Version;

beforeEach(function () {
    $this->fake = StripeFake::install();
});

afterEach(function () {
    expect(StripeFake::finish())->toBe([]);
});

// Checked in Stripe test mode on 2026-12-31.
it('shows ten of a longer list, and says that there are more', function () {
    $invoice = invoiced(range(100, 1200, 100));

    expect($invoice->lines->data)->toHaveCount(10)
        ->and($invoice->lines->has_more)->toBeTrue()
        ->and(iterator_to_array($invoice->lines->autoPagingIterator(), false))->toHaveCount(12)
        ->and($invoice->total)->toBe(7800);
});

it('expands the tax IDs of an invoice, also a deleted one', function () {
    onlySince('2023-10-16');
    $ids = array_map(fn (string $value): string => stripe()->taxIds->create(['type' => 'eu_vat', 'value' => $value])->id, ['DE123456789', 'DE987654321']);
    $invoice = stripe()->invoices->create(['customer' => customer(), 'account_tax_ids' => $ids])->id;
    stripe()->taxIds->delete($ids[1]);

    $shown = stripe()->invoices->retrieve($invoice, ['expand' => ['account_tax_ids']])->account_tax_ids;

    expect($shown[0]->value)->toBe('DE123456789')
        ->and($shown[1]->toArray())->toBe(['id' => $ids[1], 'object' => 'tax_id', 'deleted' => true]);
});

it('expands the card of an error', function () {
    $payment = stripe()->paymentIntents->create(['amount' => 1000, 'currency' => 'gbp'])->id;
    thrownBy(fn () => stripe()->paymentIntents->confirm($payment, ['payment_method' => 'pm_card_chargeDeclined', 'return_url' => 'https://shop.test']));

    expect(stripe()->paymentIntents->retrieve($payment, ['expand' => ['last_payment_error.payment_method']])->last_payment_error->payment_method->object)->toBe('payment_method')
        ->and(refusal(fn () => stripe()->paymentIntents->retrieve($payment, ['expand' => ['last_payment_error.charge']]))[0])->toBe(400);
});

it('leaves out what is not there instead of failing', function () {
    $payment = paid();

    expect(stripe()->paymentIntents->retrieve($payment, ['expand' => ['application', 'review', 'transfer_data.destination', 'latest_charge.application_fee']])->id)->toBe($payment);
});

it('expands a transfer from both accounts', function () {
    $seller = $this->fake->connectAccount(country: 'US')->id;
    $this->fake->topUp(stripe()->topups->create(['amount' => 5000, 'currency' => 'usd', 'description' => 'x', 'statement_descriptor' => 'x'])->id)->succeeds();
    $transfer = stripe()->transfers->create(['amount' => 1000, 'currency' => 'usd', 'destination' => $seller])->id;
    $reversal = stripe()->transfers->createReversal($transfer, ['amount' => 400, 'expand' => ['destination_payment_refund.source_transfer_reversal']]);

    $shown = stripe()->transfers->retrieve($transfer, ['expand' => ['destination_payment.balance_transaction', 'reversals.data.destination_payment_refund.charge']]);
    expect($reversal->destination_payment_refund->source_transfer_reversal->id)->toBe($reversal->id)
        ->and($shown->destination_payment->balance_transaction->amount)->toBe(1000)
        ->and($shown->reversals->data[0]->destination_payment_refund->charge->id)->toBe($shown->destination_payment->id);
});

it('does not expand the subscription of an invoice in a list', function () {
    onlySince('2025-03-31.basil');
    $subscription = subscribe();
    $name = 'parent.subscription_details.subscription';

    expect(stripe()->invoices->retrieve(invoiceOf($subscription)->id, ['expand' => [$name]])->parent->subscription_details->subscription->id)->toBe($subscription->id)
        ->and(refusal(fn () => stripe()->invoices->all(['expand' => ["data.{$name}"]]))[0])->toBe(400);
});

it('expands the balance transactions of a dispute and the lines of a credit note', function () {
    paid('pm_card_createDispute');
    $dispute = stripe()->disputes->all()->data[0]->id;
    $invoice = stripe()->invoices->finalizeInvoice(invoiced([1000])->id);
    $note = stripe()->creditNotes->create(['invoice' => $invoice->id, 'lines' => [['type' => 'invoice_line_item', 'invoice_line_item' => $invoice->lines->data[0]->id, 'amount' => 100]]])->id;

    expect(stripe()->disputes->retrieve($dispute, ['expand' => ['balance_transactions.source']])->balance_transactions[0]->source->object)->toBe('dispute')
        ->and(stripe()->creditNotes->retrieve($note, ['expand' => ['lines.data']])->lines->data)->not->toBeEmpty();
});

it('expands what only a preview has', function () {
    $isOlder = Version::isBefore('2025-03-31.basil');
    $new = fn (string $name) => stripe()->invoices->createPreview(['customer' => customer(), 'subscription_details' => ['items' => [['price' => monthly()]]], 'expand' => [$name]]);
    $item = fn () => stripe()->invoices->createPreview(['customer' => customer(), 'currency' => 'gbp', 'invoice_items' => [['amount' => 500, 'currency' => 'gbp']], 'expand' => ['lines.data.invoice_item']])->lines->data[0]->invoice_item;

    $subscription = $isOlder ? $new('subscription')->subscription : $new('parent.subscription_details.subscription')->parent->subscription_details->subscription;
    expect($subscription->object)->toBe('subscription');
    if ($isOlder) {
        expect($new('lines.data.subscription_item')->lines->data[0]->subscription_item->object)->toBe('subscription_item')
            ->and($item()->object)->toBe('invoiceitem');
    }
})->skip(fn () => Version::isBefore('2024-06-20'), 'This API version has no create_preview.');

it('expands the item of a subscription as long as the subscription has it', function () {
    $subscription = subscribe(extra: ['items' => [['price' => monthly()], ['price' => monthly(300)]]]);
    $read = fn () => array_map(fn ($line) => $line->subscription_item, stripe()->invoices->retrieve(invoiceOf($subscription)->id, ['expand' => ['lines.data.subscription_item']])->lines->data);

    expect($read())->each->toBeObject();
    stripe()->subscriptionItems->delete($subscription->items->data[1]->id, ['proration_behavior' => 'none']);
    expect(array_filter($read(), is_string(...)))->toHaveCount(1);
})->skip(fn () => ! Version::isBefore('2025-03-31.basil'), 'Lines have no subscription_item any more.');
