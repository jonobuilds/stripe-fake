<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\StripeFake;

beforeEach(function () {
    $this->fake = StripeFake::install();
    $this->ofRate = ['display_name' => 'VAT', 'percentage' => 20, 'inclusive' => false];
});

afterEach(function () {
    expect(StripeFake::finish())->toBe([]);
});

// Checked in Stripe test mode on 2026-12-31.
describe('lines of an invoice', function () {
    beforeEach(fn () => onlySince('2024-06-20'));

    it('takes taxes that you counted yourself', function () {
        $invoice = invoiced([1000]);
        $line = $invoice->lines->data[0]->id;

        $taxed = stripe()->invoices->updateLines($invoice->id, ['lines' => [['id' => $line, 'tax_amounts' => [['amount' => 123, 'taxable_amount' => 1000, 'tax_rate_data' => $this->ofRate]]]]]);

        expect([$taxed->total, $taxed->total_excluding_tax])->toBe([1123, 1000])
            ->and(refusal(fn () => stripe()->invoices->updateLines($invoice->id, ['lines' => [['id' => $line, 'tax_rates' => [stripe()->taxRates->create($this->ofRate)->id], 'tax_amounts' => [['amount' => 1, 'taxable_amount' => 1, 'tax_rate_data' => $this->ofRate]]]]])))
            ->toBe([400, null, 'lines[0][tax_amounts]']);
    });

    it('changes all of the lines or none', function () {
        $invoice = invoiced([1000, 500]);
        [$one, $two] = array_column($invoice->lines->toArray()['data'], 'id');

        expect(refusal(fn () => stripe()->invoices->updateLines($invoice->id, ['lines' => [['id' => $one, 'amount' => 700], ['id' => 'il_nope', 'amount' => 1]]]))[1])->toBe('resource_missing')
            ->and(refusal(fn () => stripe()->invoices->updateLines($invoice->id, ['lines' => [['id' => $one, 'amount' => 700], ['id' => $one, 'amount' => 1]]]))[0])->toBe(400)
            ->and(stripe()->invoices->retrieve($invoice->id)->total)->toBe(1500)
            ->and(stripe()->invoices->updateLines($invoice->id, ['lines' => [['id' => $one, 'amount' => 700], ['id' => $two, 'amount' => 1]]])->total)->toBe(701);
    });

    it('describes a product that is archived from the start', function () {
        $invoice = invoiced([1000]);

        $lines = stripe()->invoices->addLines($invoice->id, ['lines' => [['price_data' => ['currency' => 'gbp', 'unit_amount' => 250, 'product_data' => ['name' => 'Mug']], 'quantity' => 2]]])->lines->data;

        $products = stripe()->products->all(['active' => false])->data;
        expect(array_column($invoice->toArray()['lines']['data'], 'amount'))->toBe([1000])
            ->and(array_sum(array_map(fn ($line) => $line->amount, $lines)))->toBe(1500)
            ->and($products[0]->name)->toBe('Mug');
    });

    it('taxes, reduces and describes the line of a subscription, and changes nothing else about it', function () {
        $subscription = stripe()->subscriptions->create(['customer' => customer(), 'items' => [['price' => monthly()]], 'collection_method' => 'send_invoice', 'days_until_due' => 7]);
        $invoice = invoiceOf($subscription);
        $change = fn (array $line) => stripe()->invoices->updateLines($invoice->id, ['lines' => [['id' => $invoice->lines->data[0]->id] + $line]]);
        $coupon = stripe()->coupons->create(['percent_off' => 10, 'duration' => 'once'])->id;

        expect($invoice->status)->toBe('draft')
            ->and($change(['discounts' => [['coupon' => $coupon]], 'tax_rates' => [stripe()->taxRates->create($this->ofRate)->id], 'metadata' => ['order' => '7']])->total)->toBe(1080)
            ->and(refusal(fn () => $change(['amount' => 5]))[0])->toBe(400)
            ->and(refusal(fn () => stripe()->invoices->removeLines($invoice->id, ['lines' => [['id' => $invoice->lines->data[0]->id, 'behavior' => 'delete']]]))[0])->toBe(400)
            ->and(again($subscription)->items->data[0]->tax_rates)->toBe([]);
    });

    it('credits taxes that you counted yourself', function () {
        $invoice = invoiced([1000]);
        stripe()->invoices->updateLines($invoice->id, ['lines' => [['id' => $invoice->lines->data[0]->id, 'tax_amounts' => [['amount' => 200, 'taxable_amount' => 1000, 'tax_rate_data' => $this->ofRate]]]]]);
        $line = stripe()->invoices->finalizeInvoice($invoice->id)->lines->data[0];
        $credit = ['type' => 'invoice_line_item', 'invoice_line_item' => $line->id, 'amount' => 500];
        $note = fn (array $more) => stripe()->creditNotes->create(['invoice' => $invoice->id, 'lines' => [$more + $credit]]);

        expect(refusal(fn () => $note([])))->toBe([400, null, 'tax_amounts'])
            ->and(refusal(fn () => $note(['tax_rates' => [stripe()->taxRates->create($this->ofRate)->id]])))->toBe([400, null, 'lines[0][invoice_line_item]']);
    });
});

it('describes the product of a price in full', function () {
    $price = stripe()->prices->create(['currency' => 'gbp', 'unit_amount' => 500, 'expand' => ['product'], 'product_data' => ['name' => 'Mug', 'statement_descriptor' => 'MUGS', 'tax_code' => 'txcd_99999999', 'metadata' => ['size' => 'L']]]);

    expect([$price->product->statement_descriptor, $price->product->tax_code, $price->product->metadata->size])->toBe(['MUGS', 'txcd_99999999', 'L'])
        ->and(refusal(fn () => stripe()->prices->create(['currency' => 'gbp', 'unit_amount' => 500, 'product_data' => ['name' => 'Mug', 'statement_descriptor' => '123']]))[0])->toBe(400);
});

it('gives a new product the ID of one that was deleted', function () {
    stripe()->products->create(['id' => 'mug', 'name' => 'Mug']);
    expect(refusal(fn () => stripe()->products->create(['id' => 'mug', 'name' => 'Mug']))[1])->toBe('resource_already_exists');
    stripe()->products->delete('mug');

    expect(stripe()->products->create(['id' => 'mug', 'name' => 'New mug'])->name)->toBe('New mug')
        ->and(stripe()->products->retrieve('mug')->name)->toBe('New mug');
});

it('shows the tax of the shipping', function () {
    $this->fake->chargesTax(20, country: 'GB');
    $customer = stripe()->customers->create(['address' => ['country' => 'GB', 'postal_code' => 'LS1 1AA']])->id;
    $shipping = stripe()->shippingRates->create(['display_name' => 'Post', 'type' => 'fixed_amount', 'fixed_amount' => ['amount' => 500, 'currency' => 'gbp'], 'tax_behavior' => 'exclusive', 'tax_code' => 'txcd_92010001'])->id;
    $invoice = stripe()->invoices->create(['customer' => $customer, 'currency' => 'gbp', 'automatic_tax' => ['enabled' => true], 'shipping_cost' => ['shipping_rate' => $shipping]]);

    expect($invoice->shipping_cost->toArray())->toMatchArray(['amount_subtotal' => 500, 'amount_tax' => 100, 'amount_total' => 600]);
});

it('keeps the mandate that an invoice names', function () {
    $setup = stripe()->setupIntents->create(['customer' => $customer = customer(), 'confirm' => true, 'payment_method' => 'pm_usBankAccount_success', 'mandate_data' => ['customer_acceptance' => ['type' => 'offline']]] + methodTypes('us_bank_account'));
    $create = fn (string $mandate) => stripe()->invoices->create(['customer' => $customer, 'payment_settings' => ['default_mandate' => $mandate]]);

    expect($create($setup->mandate)->payment_settings->default_mandate)->toBe($setup->mandate)
        ->and(refusal(fn () => $create('mandate_nope')))->toBe([400, null, 'payment_settings[default_mandate]'])
        ->and(refusal(fn () => subscribe(extra: ['payment_settings' => ['default_mandate' => $setup->mandate]]))[1])->toBe('parameter_unknown');
});

it('takes the connected account of an invoice away', function () {
    onlySince('2024-06-20');
    $invoice = invoiced([1000], ['transfer_data' => ['destination' => $this->fake->connectAccount()->id]]);

    stripe()->invoices->update($invoice->id, ['transfer_data' => '']);
    stripe()->invoices->finalizeInvoice($invoice->id);
    stripe()->invoices->pay($invoice->id, ['payment_method' => savedCard($invoice->customer)]);

    expect(stripe()->transfers->all()->data)->toBe([]);
});
