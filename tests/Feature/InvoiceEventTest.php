<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\Tests\Version;

beforeEach(function () {
    $this->fake = StripeFake::install();
    $this->customer = stripe()->customers->create(['payment_method' => 'pm_card_visa', 'invoice_settings' => ['default_payment_method' => 'pm_card_visa']])->id;
    $this->invoice = function (array $params = []): string {
        $invoice = stripe()->invoices->create(['customer' => $this->customer] + $params)->id;
        stripe()->invoiceItems->create(['customer' => $this->customer, 'invoice' => $invoice, 'amount' => 1000, 'currency' => 'gbp']);

        return stripe()->invoices->finalizeInvoice($invoice, ['auto_advance' => false])->id;
    };
});

it('tells that an invoice is due, and then overdue', function () {
    $invoice = ($this->invoice)(['collection_method' => 'send_invoice', 'days_until_due' => 14]);

    expect($this->fake->invoice($invoice)->willBeDue()->type)->toBe('invoice.will_be_due')
        ->and($this->fake->invoice($invoice)->becomesOverdue()->decoded()->data->object->id)->toBe($invoice);

    stripe()->invoices->pay($invoice, ['paid_out_of_band' => true]);
    expect(fn () => $this->fake->invoice($invoice)->becomesOverdue())->toThrow(StripeFakeException::class, 'is paid');
});

it('does not tell that about an invoice without a due date', function () {
    expect(fn () => $this->fake->invoice(($this->invoice)())->willBeDue())->toThrow(StripeFakeException::class, 'has no due date')
        ->and(fn () => $this->fake->invoice('in_nope'))->toThrow(StripeFakeException::class, "no invoice 'in_nope'");
});

it('gives what was overpaid to the customer', function () {
    $invoice = ($this->invoice)();
    expect(fn () => $this->fake->invoice($invoice)->isOverpaid(250))->toThrow(StripeFakeException::class, 'Pay it first');
    stripe()->invoices->pay($invoice);

    $event = $this->fake->invoice($invoice)->isOverpaid(250);

    expect($event->type)->toBe('invoice.overpaid')
        ->and(stripe()->customers->retrieve($this->customer)->balance)->toBe(-250)
        ->and(stripe()->customers->allBalanceTransactions($this->customer)->data[0]->type)->toBe('invoice_overpaid')
        ->and(fn () => $this->fake->invoice($invoice)->isOverpaid(0))->toThrow(StripeFakeException::class, 'at least 1');
    if (! Version::isBefore('2025-03-31.basil')) {
        expect(stripe()->invoices->retrieve($invoice)->amount_overpaid)->toBe(250);
    }
});

it('tells once that a customer has used enough', function () {
    $meter = stripe()->billing->meters->create(['display_name' => 'Calls', 'event_name' => 'calls', 'default_aggregation' => ['formula' => 'sum']])->id;
    $use = fn (string $customer, int $value) => stripe()->billing->meterEvents->create(['event_name' => 'calls', 'payload' => ['stripe_customer_id' => $customer, 'value' => (string) $value]]);
    $use($this->customer, 60);
    $threshold = ['gte' => 100, 'meter' => $meter, 'recurrence' => 'one_time'];
    $alert = stripe()->billing->alerts->create(['title' => 'Many calls', 'alert_type' => 'usage_threshold', Version::isBefore('2024-09-30.acacia') ? 'usage_threshold_config' : 'usage_threshold' => $threshold])->id;
    $told = fn (): array => array_values(array_filter($this->fake->events(), fn ($event) => $event->type === 'billing.alert.triggered'));
    expect($told())->toBe([]);

    $use($this->customer, 50);
    $use($this->customer, 50);
    $use(stripe()->customers->create()->id, 99);

    expect($told())->toHaveCount(1)
        ->and($told()[0]->decoded()->data->object->value)->toBe(110)
        ->and($told()[0]->decoded()->data->object->alert->id)->toBe($alert)
        ->and($told()[0]->decoded()->data->object->customer)->toBe($this->customer);
})->skip(fn () => Version::isBefore('2024-06-20'), 'Alerts are there since 2024-06-20.');
