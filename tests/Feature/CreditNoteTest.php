<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\StripeFake;
use Stripe\Exception\InvalidRequestException;
use Stripe\Invoice;

/*
 * Credit notes, which take something off an invoice after it is final. Checked in Stripe test mode on 2026-12-28.
 *
 * https://docs.stripe.com/invoicing/integration/programmatic-credit-notes
 */

beforeEach(function () {
    $this->fake = StripeFake::install();
});

function finalOf(array $amounts, bool $isPaid = false): Invoice
{
    $customer = member();
    foreach ($amounts as $amount) {
        stripe()->invoiceItems->create(['customer' => $customer, 'amount' => $amount, 'currency' => 'gbp', 'description' => 'Mug']);
    }
    $invoice = stripe()->invoices->create(['customer' => $customer, 'pending_invoice_items_behavior' => 'include', 'auto_advance' => false]);
    $invoice = stripe()->invoices->finalizeInvoice($invoice->id);

    return $isPaid ? stripe()->invoices->pay($invoice->id) : $invoice;
}

it('lowers what is due on an open invoice', function () {
    $invoice = finalOf([1000, 500]);
    $note = null;
    $events = listenTo(function () use ($invoice, &$note) {
        $note = stripe()->creditNotes->create(['invoice' => $invoice->id, 'amount' => 300, 'reason' => 'duplicate', 'memo' => 'Sorry']);
    });

    $after = stripe()->invoices->retrieve($invoice->id);
    expect([$note->status, $note->type, $note->total, $note->memo])->toBe(['issued', 'pre_payment', 300, 'Sorry'])
        ->and([$after->amount_remaining, $after->pre_payment_credit_notes_amount])->toBe([1200, 300])
        ->and($events)->toContain('credit_note.created')->toContain('invoice.updated');

    stripe()->invoices->pay($invoice->id);
    expect($this->fake)->toHaveCaptured(1200, 'gbp');
});

it('settles an open invoice that is credited in full', function () {
    $invoice = finalOf([1000]);
    stripe()->creditNotes->create(['invoice' => $invoice->id, 'amount' => 1000]);

    expect(stripe()->invoices->retrieve($invoice->id)->status)->toBe('paid')
        ->and($this->fake)->not->toHaveCaptured(1000, 'gbp');
});

it('credits lines', function () {
    $invoice = finalOf([1000, 500]);
    $lines = [
        ['type' => 'invoice_line_item', 'invoice_line_item' => $invoice->lines->data[0]->id, 'amount' => 200],
        ['type' => 'custom_line_item', 'description' => 'Late', 'quantity' => 2, 'unit_amount' => 50],
    ];

    expect(stripe()->creditNotes->preview(['invoice' => $invoice->id, 'lines' => $lines])->total)->toBe(300)
        ->and(stripe()->creditNotes->all(['invoice' => $invoice->id])->data)->toBe([]);

    $note = stripe()->creditNotes->create(['invoice' => $invoice->id, 'lines' => $lines]);

    expect(array_column($note->lines->toArray()['data'], 'amount'))->toEqualCanonicalizing([200, 100])
        ->and(stripe()->creditNotes->allLines($note->id)->data)->toHaveCount(2);
});

it('gives money back for a paid invoice', function () {
    $invoice = finalOf([1000], isPaid: true);

    stripe()->creditNotes->create(['invoice' => $invoice->id, 'amount' => 400, 'refund_amount' => 400]);

    expect($this->fake)->toHaveRefunded(400, 'gbp')
        ->and(stripe()->invoices->retrieve($invoice->id)->post_payment_credit_notes_amount)->toBe(400);
});

it('puts credit on the balance of the customer', function () {
    $invoice = finalOf([1000], isPaid: true);
    $note = stripe()->creditNotes->create(['invoice' => $invoice->id, 'amount' => 400, 'credit_amount' => 400]);

    expect(stripe()->customers->retrieve($invoice->customer)->balance)->toBe(-400)
        ->and(stripe()->customers->retrieveBalanceTransaction($invoice->customer, $note->customer_balance_transaction)->type)->toBe('credit_note')
        ->and($this->fake)->not->toHaveRefunded(400, 'gbp');
});

it('takes a credit note back while the invoice is open', function () {
    $invoice = finalOf([1000]);
    $note = stripe()->creditNotes->create(['invoice' => $invoice->id, 'amount' => 300]);

    $events = listenTo(fn () => stripe()->creditNotes->voidCreditNote($note->id));

    expect(stripe()->creditNotes->retrieve($note->id)->status)->toBe('void')
        ->and(stripe()->invoices->retrieve($invoice->id)->amount_remaining)->toBe(1000)
        ->and($events)->toContain('credit_note.voided')
        ->and(thrownBy(fn () => stripe()->creditNotes->voidCreditNote($note->id)))->toBeInstanceOf(InvalidRequestException::class);
});

it('refuses a credit note that does not fit the invoice', function (bool $isPaid, array $params) {
    $invoice = finalOf([1000], $isPaid);

    $error = thrownBy(fn () => stripe()->creditNotes->create(['invoice' => $invoice->id] + $params));

    expect($error)->toBeInstanceOf(InvalidRequestException::class)
        ->and(stripe()->creditNotes->all(['invoice' => $invoice->id])->data)->toBe([]);
})->with([
    'more than the invoice' => [false, ['amount' => 1001]],
    'nothing' => [false, []],
    'a refund of what was never paid' => [false, ['amount' => 100, 'refund_amount' => 100]],
    'a paid invoice without saying where the money goes' => [true, ['amount' => 100]],
    'an unknown reason' => [false, ['amount' => 100, 'reason' => 'mood']],
]);
