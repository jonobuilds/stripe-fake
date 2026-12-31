<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\Tests\Version;
use Stripe\Exception\InvalidRequestException;

beforeEach(function () {
    $this->fake = StripeFake::install();
    $this->customer = stripe()->customers->create(['payment_method' => 'pm_card_visa', 'invoice_settings' => ['default_payment_method' => 'pm_card_visa']])->id;
    $this->price = fn (int $amount, array $more = ['recurring' => ['interval' => 'month']]): string => stripe()->prices->create(['currency' => 'gbp', 'unit_amount' => $amount, 'product_data' => ['name' => 'Plan']] + $more)->id;
    $this->subscribe = fn (array $item, array $more = []): string => stripe()->subscriptions->create(['customer' => $this->customer, 'items' => [$item]] + $more)->id;
    $this->paid = fn (): array => array_column(stripe()->invoices->all(['customer' => $this->customer])->data, 'total');
});

it('gives an item another price until its trial offer ends', function () {
    $offer = stripe()->productCatalog->trialOffers->create([
        'price' => ($this->price)(100), 'duration' => ['type' => 'relative', 'relative' => ['iterations' => 2]], 'end_behavior' => ['transition' => ['price' => ($this->price)(1000)]],
    ]);
    $subscription = ($this->subscribe)(['current_trial' => ['trial_offer' => $offer->id]]);

    expect(stripe()->subscriptions->retrieve($subscription)->status)->toBe('active');
    $this->fake->subscription($subscription)->renews();
    expect(($this->paid)())->toBe([100, 100]);
    $this->fake->subscription($subscription)->renews();
    expect(($this->paid)())->toBe([1000, 100, 100]);
})->skip(fn () => Version::isBefore('2026-09-30.endive'), 'This API version has no trial offers.');

it('bills several months at once', function () {
    $subscription = ($this->subscribe)(['price' => ($this->price)(1000)], ['billing_schedules' => [['bill_until' => ['type' => 'duration', 'duration' => ['interval' => 'month', 'interval_count' => 2]]]]]);

    expect(($this->paid)())->toBe([2000]);
    $this->fake->subscription($subscription)->renews();
    expect(($this->paid)())->toBe([2000]);
    $this->fake->subscription($subscription)->renews();
    expect(($this->paid)())->toBe([1000, 2000]);
})->skip(fn () => Version::isBefore('2026-05-27.dahlia'), 'This API version bills nothing ahead.');

it('takes a reason of your own for cancelling', function () {
    $reason = stripe()->billing->feedbackOptions->create(['description' => 'Moved to another country']);
    $subscription = ($this->subscribe)(['price' => ($this->price)(1000)]);

    expect(stripe()->subscriptions->cancel($subscription, ['cancellation_details' => ['feedback_option' => $reason->id]])->cancellation_details->feedback_option)->toBe($reason->id);
    stripe()->billing->feedbackOptions->deactivate($reason->id);
    expect(stripe()->billing->feedbackOptions->retrieve($reason->id)->status)->toBe('inactive');
})->skip(fn () => Version::isBefore('2026-08-26.dahlia'), 'This API version has no reasons of your own.');

it('bills something once with an update', function (string $mode, array $paid) {
    $once = ($this->price)(300, []);
    $subscription = ($this->subscribe)(['price' => ($this->price)(1000)], Version::isBefore('2025-06-30.basil') ? [] : ['billing_mode' => ['type' => $mode]]);
    stripe()->subscriptions->update($subscription, ['add_invoice_items' => [['price' => $once]], 'proration_behavior' => 'always_invoice']);
    expect(($this->paid)())->toBe($paid);

    $this->fake->subscription($subscription)->renews();
    expect(array_sum(($this->paid)()))->toBe(2300);
})->with(fn () => ['classic' => ['classic', [300, 1000]]] + (Version::isBefore('2025-06-30.basil') ? [] : ['flexible' => ['flexible', [1000]]]));

it('bills usage once it costs enough', function () {
    $meter = stripe()->billing->meters->create(['display_name' => 'Calls', 'event_name' => 'calls', 'default_aggregation' => ['formula' => 'sum']]);
    $subscription = ($this->subscribe)(['price' => ($this->price)(10, ['recurring' => ['interval' => 'month', 'usage_type' => 'metered', 'meter' => $meter->id]])], ['billing_thresholds' => ['amount_gte' => 2000]]);
    $use = fn (string $calls) => stripe()->billing->meterEvents->create(['event_name' => 'calls', 'payload' => ['stripe_customer_id' => $this->customer, 'value' => $calls]]);

    $use('150');
    $this->fake->subscription($subscription)->daysPass(1);
    expect(($this->paid)())->not->toContain(1500);
    $use('100');
    $this->fake->subscription($subscription)->daysPass(1);
    expect(($this->paid)())->toContain(2500);
    $this->fake->subscription($subscription)->renews();
    expect(($this->paid)()[0])->toBe(0);
})->skip(fn () => Version::isBefore('2024-06-20') || (! Version::isBefore('2025-03-31.basil') && Version::isBefore('2025-05-28.basil')), 'This API version has no meters or no thresholds.');

it('puts what a customer wants on each invoice', function () {
    stripe()->customers->update($this->customer, ['invoice_prefix' => 'ACME', 'invoice_settings' => ['footer' => 'Thank you.', 'custom_fields' => [['name' => 'PO number', 'value' => '1234']]]]);
    $invoice = stripe()->invoices->create(['customer' => $this->customer, 'currency' => 'gbp']);
    stripe()->invoiceItems->create(['customer' => $this->customer, 'invoice' => $invoice->id, 'amount' => 1000, 'currency' => 'gbp']);
    $final = stripe()->invoices->finalizeInvoice($invoice->id);

    expect($final->footer)->toBe('Thank you.')
        ->and($final->custom_fields[0]->value)->toBe('1234')
        ->and($final->number)->toStartWith('ACME-');

    $revision = stripe()->invoices->create(['from_invoice' => ['invoice' => $invoice->id, 'action' => 'revision']]);
    expect(stripe()->invoices->retrieve($invoice->id)->status)->toBe('open');
    stripe()->invoices->finalizeInvoice($revision->id);
    expect(stripe()->invoices->retrieve($invoice->id)->status)->toBe('void');
});

it('credits what sending the goods cost', function () {
    $rate = stripe()->shippingRates->create(['display_name' => 'Courier', 'type' => 'fixed_amount', 'fixed_amount' => ['amount' => 400, 'currency' => 'gbp']])->id;
    $invoice = stripe()->invoices->create(['customer' => $this->customer, 'currency' => 'gbp', 'shipping_cost' => ['shipping_rate' => $rate]])->id;
    stripe()->invoiceItems->create(['customer' => $this->customer, 'invoice' => $invoice, 'amount' => 1000, 'currency' => 'gbp']);
    stripe()->invoices->finalizeInvoice($invoice, ['auto_advance' => false]);

    expect(stripe()->creditNotes->create(['invoice' => $invoice, 'shipping_cost' => ['shipping_rate' => $rate]])->total)->toBe(400)
        ->and(stripe()->invoices->retrieve($invoice)->amount_remaining)->toBe(1000)
        ->and(fn () => stripe()->creditNotes->create(['invoice' => $invoice, 'shipping_cost' => ['shipping_rate' => $rate]]))->toThrow(InvalidRequestException::class);
});
