<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\Tests\Version;
use Stripe\Exception\InvalidRequestException;
use Stripe\Invoice;
use Stripe\Subscription;
use Stripe\SubscriptionSchedule;
use Stripe\Tax\Calculation;

const AUTOMATIC = ['automatic_tax' => ['enabled' => true]];
const IN_LEEDS = ['line1' => '1 High Street', 'city' => 'Leeds', 'postal_code' => 'LS1 1AA', 'country' => 'GB'];
const IN_BERLIN = ['line1' => 'Hauptstr. 1', 'city' => 'Berlin', 'postal_code' => '10115', 'country' => 'DE'];

// What comes to which amount was checked in Stripe test mode on 2026-12-29.
beforeEach(function () {
    $this->fake = StripeFake::install();
    $this->fake->chargesTax(20, country: 'GB');
});

/** The ID of a customer with a card who lives there. */
function livingAt(?array $address = IN_LEEDS, array $more = []): string
{
    return stripe()->customers->update(member(), $more + ($address === null ? ['name' => 'Sam'] : ['address' => $address]))->id;
}

/** The ID of a price that says whether tax is in it. */
function taxedPrice(int $amount = 1000, ?string $behaviour = 'exclusive', bool $isPlan = true, array $product = []): string
{
    return stripe()->prices->create([
        'currency' => 'gbp', 'unit_amount' => $amount, 'product_data' => ['name' => 'Mug'] + $product,
        ...($behaviour === null ? [] : ['tax_behavior' => $behaviour]),
        ...($isPlan ? ['recurring' => ['interval' => 'month']] : []),
    ])->id;
}

/** @param  list<int>  $amounts */
function taxedInvoice(string $customer, array $amounts, string $behaviour = 'exclusive', array $more = []): Invoice
{
    $invoice = stripe()->invoices->create($more + AUTOMATIC + ['customer' => $customer]);
    foreach ($amounts as $amount) {
        stripe()->invoiceItems->create(['customer' => $customer, 'invoice' => $invoice->id, 'currency' => 'gbp', 'amount' => $amount, 'tax_behavior' => $behaviour]);
    }

    return stripe()->invoices->retrieve($invoice->id);
}

/** @return list<array{int, int, string}> What each tax comes to, on what and why. */
function taxesOf(object $on): array
{
    $isOlder = Version::isBefore('2025-03-31.basil');
    $taxes = $isOlder ? $on->total_tax_amounts ?? $on->tax_amounts : $on->total_taxes ?? $on->taxes;

    return array_map(fn (object $tax): array => [$tax->amount, $tax->taxable_amount, $tax->taxability_reason], $taxes);
}

/** @param  array<string, mixed>  $params */
function previewWithTax(array $params): Invoice
{
    return stripe()->invoices->createPreview($params + AUTOMATIC + ['subscription_details' => ['items' => [['price' => taxedPrice()]]]]);
}

/** @param  array<string, mixed>  $extra */
function subscribeWithTax(string $customer, array $extra = []): Subscription
{
    return stripe()->subscriptions->create($extra + AUTOMATIC + ['customer' => $customer, 'items' => [['price' => taxedPrice()]]]);
}

// https://docs.stripe.com/tax/invoicing
it('adds the tax to an invoice', function () {
    $invoice = stripe()->invoices->finalizeInvoice(taxedInvoice(livingAt(), [1000])->id);

    expect($invoice->total)->toBe(1200)
        ->and($invoice->total_excluding_tax)->toBe(1000)
        ->and($invoice->automatic_tax->enabled)->toBeTrue()
        ->and($invoice->automatic_tax->status)->toBe('complete')
        ->and(taxesOf($invoice))->toBe([[200, 1000, 'standard_rated']])
        ->and(taxesOf($invoice->lines->data[0]))->toBe([[200, 1000, 'standard_rated']])
        ->and(stripe()->invoices->pay($invoice->id)->amount_paid)->toBe(1200);
});

it('finds the tax that is in a price', function () {
    $invoice = taxedInvoice(livingAt(), [999], 'inclusive');

    expect($invoice->total)->toBe(999)->and($invoice->subtotal)->toBe(999)
        ->and($invoice->total_excluding_tax)->toBe(832)
        ->and(taxesOf($invoice))->toBe([[167, 833, 'standard_rated']]);
});

// Stripe Tax rounds the invoice as a whole, unlike tax rates of your own.
it('rounds the tax on the whole invoice', function (array $amounts, string $behaviour, array $taxes) {
    $invoice = taxedInvoice(livingAt(), $amounts, $behaviour);

    // Which of the lines with the same tax takes the unit follows no rule that Stripe documents.
    $found = array_map(fn (object $line): int => taxesOf($line)[0][0], $invoice->lines->data);
    sort($found);
    sort($taxes);
    expect($found)->toBe($taxes)->and(taxesOf($invoice)[0][0])->toBe(array_sum($taxes));
})->with([
    'on top' => [[332, 332, 332], 'exclusive', [66, 66, 67]],
    'a half that goes up' => [[1500, 999, 700, 999], 'inclusive', [249, 167, 117, 167]],
    'a half that goes down' => [[1500, 999, 700], 'inclusive', [250, 166, 117]],
    'halves in two lines' => [[6000, 9, 15, 20], 'inclusive', [1001, 1, 2, 3]],
    'with something given back' => [[1000, -332, 333], 'exclusive', [200, -66, 67]],
]);

it('takes the discount off before the tax', function () {
    $coupon = stripe()->coupons->create(['percent_off' => 25, 'duration' => 'once'])->id;

    expect(taxedInvoice(livingAt(), [1000], more: ['discounts' => [['coupon' => $coupon]]])->total)->toBe(900);
});

// https://docs.stripe.com/tax/zero-tax
it('charges no tax, and says why', function (string $reason, array $address, array $customer) {
    $invoice = taxedInvoice(livingAt($address, $customer), [1000]);

    expect($invoice->total)->toBe(1000)->and(taxesOf($invoice))->toBe([[0, 0, $reason]]);
})->with([
    'elsewhere' => ['not_collecting', IN_BERLIN, []],
    'exempt' => ['customer_exempt', IN_LEEDS, ['tax_exempt' => 'exempt']],
    'reverse' => ['reverse_charge', IN_LEEDS, ['tax_exempt' => 'reverse']],
]);

it('charges no tax on a product that is not taxable', function () {
    $customer = livingAt();
    $price = taxedPrice(isPlan: false, product: ['tax_code' => 'txcd_00000000']);
    $invoice = stripe()->invoices->create(AUTOMATIC + ['customer' => $customer]);
    stripe()->invoiceItems->create(['customer' => $customer, 'invoice' => $invoice->id, ...(Version::isBefore('2025-03-31.basil') ? ['price' => $price] : ['pricing' => ['price' => $price]])]);

    expect(taxesOf(stripe()->invoices->retrieve($invoice->id)))->toBe([[0, 0, 'not_collecting']]);
});

// https://docs.stripe.com/tax/customer-locations
it('uses where things are sent before the billing address', function () {
    $customer = livingAt(IN_BERLIN, ['shipping' => ['name' => 'Sam', 'address' => IN_LEEDS]]);

    expect(taxedInvoice($customer, [1000])->total)->toBe(1200);
});

it('keeps an invoice a draft while nobody knows where the customer is', function () {
    $invoice = taxedInvoice($customer = livingAt(null), [1000]);
    expect($invoice->automatic_tax->status)->toBe('requires_location_inputs')->and($invoice->total)->toBe(1000);

    $sent = listenTo(function () use ($invoice) {
        expect(thrownBy(fn () => stripe()->invoices->finalizeInvoice($invoice->id))->getStripeCode())->toBe('customer_tax_location_invalid');
    });
    $draft = stripe()->invoices->retrieve($invoice->id);
    expect($sent)->toBe(['invoice.updated', 'invoice.finalization_failed'])
        ->and($draft->status)->toBe('draft')
        ->and($draft->last_finalization_error->code)->toBe('customer_tax_location_invalid');

    stripe()->customers->update($customer, ['address' => IN_LEEDS]);
    expect(stripe()->invoices->retrieve($invoice->id)->total)->toBe(1000);
    $final = stripe()->invoices->finalizeInvoice($invoice->id);
    expect($final->total)->toBe(1200)->and($final->last_finalization_error)->toBeNull();
});

it('switches automatic tax on and off for a draft only', function () {
    $invoice = taxedInvoice(livingAt(), [1000]);
    expect(stripe()->invoices->update($invoice->id, ['automatic_tax' => ['enabled' => false]])->total)->toBe(1000)
        ->and(stripe()->invoices->update($invoice->id, AUTOMATIC)->total)->toBe(1200);
    stripe()->invoices->finalizeInvoice($invoice->id);

    expect(thrownBy(fn () => stripe()->invoices->update($invoice->id, ['automatic_tax' => ['enabled' => false]]))->getStripeParam())->toBe('automatic_tax[enabled]');
});

it('refuses tax rates and prices that do not say whether tax is in them', function () {
    $customer = livingAt();
    $rate = stripe()->taxRates->create(['display_name' => 'VAT', 'percentage' => 20, 'inclusive' => false])->id;

    foreach ([
        fn () => subscribeWithTax($customer, ['default_tax_rates' => [$rate]]),
        fn () => subscribeWithTax($customer, ['items' => [['price' => taxedPrice(), 'tax_rates' => [$rate]]]]),
        fn () => subscribeWithTax($customer, ['items' => [['price' => taxedPrice(behaviour: null)]]]),
        fn () => stripe()->invoices->create(AUTOMATIC + ['customer' => $customer, 'default_tax_rates' => [$rate]]),
    ] as $refused) {
        expect(thrownBy($refused)->getError()->type)->toBe('invalid_request_error');
    }
});

it('uses the default of the tax settings for a price that does not say', function () {
    stripe()->tax->settings->update(['defaults' => ['tax_behavior' => 'inclusive']]);
    $subscription = subscribeWithTax(livingAt(), ['items' => [['price' => taxedPrice(behaviour: null)]]]);

    expect(invoiceOf($subscription)->total)->toBe(1000)->and(taxesOf(invoiceOf($subscription)))->toBe([[167, 833, 'standard_rated']]);
});

it('does not list the tax rates that Stripe makes', function () {
    taxedInvoice(livingAt(), [1000]);

    expect(stripe()->taxRates->all()->data)->toBe([])->and(stripe()->taxRates->all(['active' => false])->data)->toBe([]);
});

// https://docs.stripe.com/tax/subscriptions
it('taxes every invoice of a subscription', function () {
    $subscription = subscribeWithTax(livingAt());
    expect($subscription->automatic_tax->enabled)->toBeTrue()->and(invoiceOf($subscription)->total)->toBe(1200);

    $this->fake->subscription($subscription->id)->renews();
    $renewed = again($subscription);
    expect(invoiceOf($renewed)->total)->toBe(1200)->and(invoiceOf($renewed)->automatic_tax->status)->toBe('complete');
});

it('taxes the change of a plan', function () {
    $subscription = subscribeWithTax(livingAt());
    $changed = stripe()->subscriptions->update($subscription->id, ['items' => [['id' => $subscription->items->data[0]->id, 'price' => taxedPrice(3000)]], 'proration_behavior' => 'always_invoice']);

    expect(invoiceOf($changed)->total)->toBe(2400);
});

it('needs to know where a subscriber is', function () {
    $nowhere = livingAt(null);
    $without = subscribe(extra: ['items' => [['price' => taxedPrice()]]]);
    foreach ([
        fn () => subscribeWithTax($nowhere),
        fn () => stripe()->subscriptions->update($without->id, AUTOMATIC),
    ] as $refused) {
        expect(thrownBy($refused)->getStripeCode())->toBe('customer_tax_location_invalid');
    }
    expect(again($without)->automatic_tax->enabled)->toBeFalse();
});

// https://docs.stripe.com/tax/customer-locations#finalizing-invoices-with-finalization-failures
it('renews without tax when the address is gone', function () {
    $subscription = subscribeWithTax($customer = livingAt());
    expect(thrownBy(fn () => stripe()->customers->update($customer, ['address' => '']))->getStripeCode())->toBe('customer_tax_location_invalid');
    stripe()->customers->update($customer, ['address' => '', 'tax' => ['validate_location' => 'deferred']]);

    $sent = listenTo(fn () => $this->fake->subscription($subscription->id)->renews());
    $renewed = again($subscription);
    expect(invoiceOf($renewed)->total)->toBe(1000)
        ->and(invoiceOf($renewed)->status)->toBe('paid')
        ->and($renewed->automatic_tax->enabled)->toBeFalse()
        ->and(end($sent))->toBe('customer.subscription.updated');
    if (! Version::isBefore('2025-03-31.basil')) {
        expect($renewed->automatic_tax->disabled_reason)->toBe('requires_location_inputs')
            ->and(invoiceOf($renewed)->automatic_tax->disabled_reason)->toBe('finalization_requires_location_inputs');
    }
});

// https://docs.stripe.com/api/customers/object#customer_object-tax
it('says whether it knows where a customer is', function (string $status, ?array $address) {
    $customer = stripe()->customers->retrieve(livingAt($address), ['expand' => ['tax']]);

    expect($customer->tax->automatic_tax)->toBe($status)
        ->and($customer->tax->location?->source)->toBe($address === null || $status === 'unrecognized_location' ? null : 'billing_address');
})->with([
    'collecting' => ['supported', IN_LEEDS],
    'elsewhere' => ['not_collecting', IN_BERLIN],
    'nowhere' => ['unrecognized_location', null],
    'too little' => ['unrecognized_location', ['country' => 'US']],
]);

it('refuses to guess where an IP address is', function () {
    $customer = livingAt(null, ['tax' => ['ip_address' => '203.0.113.7']]);

    expect(fn () => taxedInvoice($customer, [1000]))->toThrow(StripeFakeException::class, '203.0.113.7');
    StripeFake::finish();
});

it('credits the tax of a line', function () {
    $subscription = subscribeWithTax(livingAt());
    $line = invoiceOf($subscription)->lines->data[0]->id;
    $note = stripe()->creditNotes->create(['invoice' => $subscription->latest_invoice, 'lines' => [['type' => 'invoice_line_item', 'invoice_line_item' => $line, 'amount' => 500]], 'refund_amount' => 600]);

    expect($note->total)->toBe(600)->and($note->subtotal)->toBe(500);
});

// https://docs.stripe.com/tax/tax-for-platforms The refusals were checked in Stripe test mode on 2026-12-30. No connected account was ready there to owe a tax.
it('lets a connected account owe the tax', function () {
    $account = 'acct_shop';
    $this->fake->connectAccount($account, 'GB');
    $owed = fn (array $liability): array => ['automatic_tax' => ['enabled' => true, 'liability' => $liability]];
    $invoice = taxedInvoice(livingAt(), [1000], more: $owed(['type' => 'account', 'account' => $account]));

    expect($invoice->automatic_tax->liability->toArray())->toBe(['account' => $account, 'type' => 'account'])->and($invoice->total)->toBe(1200);

    $subscription = subscribeWithTax(livingAt(), $owed(['type' => 'account', 'account' => $account]));
    expect($subscription->automatic_tax->liability->account)->toBe($account)
        ->and(invoiceOf($subscription)->automatic_tax->liability->account)->toBe($account);

    $schedule = stripe()->subscriptionSchedules->create(['from_subscription' => $subscription->id]);
    expect($schedule->phases[0]->automatic_tax?->liability->account ?? $schedule->default_settings->automatic_tax->liability->account)->toBe($account);

    foreach ([['type' => 'account', 'account' => 'acct_none'], ['type' => 'account'], ['type' => 'self', 'account' => $account]] as $wrong) {
        expect(thrownBy(fn () => stripe()->invoices->create($owed($wrong) + ['customer' => customer()]))->getError()->param)->toBe('automatic_tax[liability][account]');
    }
})->skip(Version::isBefore('2024-04-10'), 'Not in this API version.');

// https://docs.stripe.com/tax/customer-locations Checked in Stripe test mode on 2026-12-30.
it('taxes a customer by their IP address', function () {
    $this->fake->locatesIpAddress('81.2.69.142', 'GB');
    $customer = livingAt(null, ['tax' => ['ip_address' => '81.2.69.142']]);
    $tax = stripe()->customers->retrieve($customer, ['expand' => ['tax']])->tax;

    expect(taxedInvoice($customer, [1000])->total)->toBe(1200)
        ->and($tax->automatic_tax)->toBe('supported')
        ->and($tax->location->toArray())->toEqual(['country' => 'GB', 'source' => 'ip_address', 'state' => null]);
});

it('finds nobody by an IP address that says nothing', function (string $address) {
    $this->fake->locatesIpAddress('203.0.113.9', null);
    $customer = livingAt(null, ['tax' => ['ip_address' => $address]]);
    $invoice = taxedInvoice($customer, [1000]);

    expect($invoice->automatic_tax->status)->toBe('requires_location_inputs')
        ->and($invoice->total)->toBe(1000)
        ->and(thrownBy(fn () => stripe()->customers->update($customer, ['tax' => ['ip_address' => $address, 'validate_location' => 'immediately']]))->getStripeCode())->toBe('customer_tax_location_invalid');
})->with(['127.0.0.1', '203.0.113.9']);

// https://docs.stripe.com/tax/tax-codes A tax code without tax was checked in Stripe test mode on 2026-12-30, and a lower one follows the documentation.
it('taxes a product by its tax code', function () {
    $this->fake->chargesTax(0, country: 'GB', taxCode: 'txcd_35010000');
    $this->fake->chargesTax(5, country: 'GB', taxCode: 'txcd_37060001');
    $of = fn (string $code): array => taxesOf(invoiceOf(subscribeWithTax(livingAt(), ['items' => [['price' => taxedPrice(product: ['tax_code' => $code])]]])));

    expect($of('txcd_99999999'))->toBe([[200, 1000, 'standard_rated']])
        ->and($of('txcd_35010000'))->toBe([[0, 1000, 'zero_rated']])
        ->and($of('txcd_37060001'))->toBe([[50, 1000, 'reduced_rated']]);
});

// https://docs.stripe.com/tax/calculating#tax-breakdowns
it('taxes a state and its city as one', function () {
    $this->fake->chargesTax(6.5, 'sales_tax', 'US', 'WA');
    $this->fake->chargesTax(10.35, 'sales_tax', 'US', 'WA', 'Seattle');
    $total = fn (array $address): int => taxedInvoice(livingAt($address + ['country' => 'US']), [10_000])->total;
    $seattle = ['city' => 'seattle', 'state' => 'WA', 'postal_code' => '98101'];
    $calculation = stripe()->tax->calculations->create(['currency' => 'usd', 'line_items' => [['amount' => 10_000, 'reference' => 'mug']], 'customer_details' => ['address' => $seattle + ['country' => 'US'], 'address_source' => 'billing']]);

    expect($total($seattle))->toBe(11_035)
        ->and($total(['city' => 'Spokane', 'state' => 'WA', 'postal_code' => '99201']))->toBe(10_650)
        ->and($total(['city' => 'Portland', 'state' => 'OR', 'postal_code' => '97201']))->toBe(10_000)
        ->and($calculation->tax_amount_exclusive)->toBe(1035);
});

/** @param  list<array<string, mixed>>  $lines */
function calculateIn(string $city, array $lines, array $more = [], string $state = 'NY'): Calculation
{
    return stripe()->tax->calculations->create($more + [
        'currency' => 'usd', 'line_items' => array_map(fn (array $line, int $number): array => $line + ['reference' => "line {$number}"], $lines, array_keys($lines)),
        'customer_details' => ['address' => ['city' => $city, 'state' => $state, 'postal_code' => '11530', 'country' => 'US'], 'address_source' => 'shipping'],
        'expand' => ['line_items.data.tax_breakdown'],
    ]);
}

/** @return list<array{string, string, int, string|null, string}> */
function placesOf(array $breakdown): array
{
    return array_map(fn (object $tax): array => [$tax->jurisdiction->level, $tax->jurisdiction->display_name, $tax->amount, $tax->tax_rate_details?->percentage_decimal, $tax->taxability_reason], $breakdown);
}

// The answers of Stripe are in SandboxStories. https://docs.stripe.com/tax/calculating#tax-breakdowns
it('shows the taxes of a state, a county, a city and districts one by one', function () {
    $this->fake->chargesSalesTax('NY', 4, county: ['New York' => 0], city: ['New York (New York)' => 4.5], districts: ['MCTD' => 0.375], in: 'New York');
    $made = calculateIn('New York', [['amount' => 1234]]);

    expect($made->tax_amount_exclusive)->toBe(110)
        ->and($made->tax_breakdown)->toHaveCount(1)
        ->and($made->tax_breakdown[0]->tax_rate_details->percentage_decimal)->toBe('8.875')
        ->and(placesOf($made->line_items->data[0]->tax_breakdown))->toBe([
            ['state', 'New York', 50, '4.0', 'standard_rated'],
            ['county', 'New York', 0, null, 'not_subject_to_tax'],
            ['city', 'New York (New York)', 55, '4.5', 'standard_rated'],
            ['district', 'MCTD', 5, '0.375', 'standard_rated'],
        ]);
});

// The shares are those of Stripe test mode on 2026-12-30.
it('shares a rounded tax like Stripe', function (int $amount, int $total, array $shares) {
    $this->fake->chargesSalesTax('CA', 6, county: ['San Mateo' => 1.25], districts: ['A' => 0.5, 'B' => 0.5, 'C' => 0.5, 'D' => 0.5, 'E' => 0.5, 'F' => 0.125]);
    $line = calculateIn('South San Francisco', [['amount' => $amount]], state: 'CA')->line_items->data[0];

    expect($line->amount_tax)->toBe($total)
        ->and(array_column(placesOf($line->tax_breakdown), 2))->toBe($shares);
})->with([
    [1, 0, [0, 0, 0, 0, 0, 0, 0, 0]],
    [55, 5, [4, 1, 0, 0, 0, 0, 0, 0]],
    [333, 33, [19, 4, 2, 2, 2, 2, 2, 0]],
    [999, 99, [60, 13, 5, 5, 5, 5, 5, 1]],
    [1234, 122, [75, 15, 6, 6, 6, 6, 6, 2]],
    [3333, 329, [199, 41, 17, 17, 17, 17, 17, 4]],
    [4567, 451, [273, 57, 23, 23, 23, 23, 23, 6]],
    [12345, 1219, [740, 154, 62, 62, 62, 62, 62, 15]],
]);

it('changes the tax of one place for a tax code', function () {
    $this->fake->chargesSalesTax('NY', 4, county: ['Nassau' => 4.25], districts: ['MCTD' => 0.375]);
    $this->fake->chargesSalesTax('NY', 0, taxCode: 'txcd_30011000');
    $this->fake->chargesSalesTax('NY', 1, taxCode: 'txcd_40060003');
    $this->fake->chargesTax(0, 'sales_tax', 'US', 'NY', taxCode: 'txcd_35010000');
    $places = fn (string $code): array => array_column(placesOf(calculateIn('Garden City', [['amount' => 10_000, 'tax_code' => $code]])->line_items->data[0]->tax_breakdown), 4, 1);

    expect($places('txcd_30011000'))->toBe(['New York' => 'product_exempt', 'Nassau' => 'standard_rated', 'MCTD' => 'standard_rated'])
        ->and($places('txcd_40060003'))->toBe(['New York' => 'reduced_rated', 'Nassau' => 'standard_rated', 'MCTD' => 'standard_rated'])
        ->and($places('txcd_35010000'))->toBe(['New York' => 'product_exempt', 'Nassau' => 'product_exempt', 'MCTD' => 'product_exempt']);

    // Two taxes with a different reason are both in the price.
    $reduced = calculateIn('Garden City', [['amount' => 10_000, 'tax_code' => 'txcd_40060003', 'tax_behavior' => 'inclusive']]);
    expect(array_map(fn ($tax): array => [$tax->amount, $tax->taxable_amount, $tax->taxability_reason], $reduced->tax_breakdown))->toBe([[95, 9467, 'reduced_rated'], [438, 9467, 'standard_rated']])
        ->and($reduced->tax_amount_inclusive)->toBe(533);
});

it('rounds the tax of a calculation over all lines', function () {
    $this->fake->chargesTax(8.875, 'sales_tax', 'US', 'NY');
    $made = stripe()->tax->calculations->create(['currency' => 'usd', 'line_items' => array_map(fn (int $amount): array => ['amount' => $amount, 'reference' => "for {$amount}"], [55, 155, 255, 355]), 'customer_details' => ['address' => ['state' => 'NY', 'postal_code' => '10118', 'country' => 'US'], 'address_source' => 'shipping'], 'expand' => ['line_items']]);

    expect($made->tax_amount_exclusive)->toBe(73)
        ->and(array_column($made->line_items->toArray()['data'], 'amount_tax', 'amount'))->toEqual([55 => 5, 155 => 14, 255 => 23, 355 => 31]);
});

it('says whose place decides a tax', function (string $office, string $state, array $expected) {
    stripe()->tax->settings->update(['head_office' => ['address' => ['line1' => '1 Main St', 'city' => 'Springfield', 'state' => $office, 'postal_code' => '90001', 'country' => 'US']]]);
    $this->fake->chargesSalesTax($state, 6, county: ['County' => 1], districts: ['District' => 1]);
    $lines = calculateIn('Springfield', [['amount' => 1000]], state: $state)->line_items->data;

    expect(array_map(fn (object $tax): string => $tax->sourcing, $lines[0]->tax_breakdown))->toBe($expected);
})->with([
    ['CA', 'CA', ['origin', 'origin', 'destination']],
    ['NY', 'CA', ['destination', 'destination', 'destination']],
    ['TX', 'TX', ['origin', 'origin', 'origin']],
    ['NY', 'NY', ['destination', 'destination', 'destination']],
]);

it('stops when a test asks for places that it did not name', function () {
    $this->fake->chargesTax(8.875, 'sales_tax', 'US', 'NY');

    expect(fn () => calculateIn('New York', [['amount' => 1234]]))->toThrow(StripeFakeException::class, 'chargesSalesTax()');
    StripeFake::finish();
});

it('refuses a sales tax that cannot be', function (Closure $says, string $message) {
    expect(fn () => $says($this->fake))->toThrow(StripeFakeException::class, $message);
})->with([
    [fn (StripeFake $fake) => $fake->chargesSalesTax('XX', 4), "'XX' is not a state"],
    [fn (StripeFake $fake) => $fake->chargesSalesTax('NY', 4, county: [4.25]), 'with its name'],
    [fn (StripeFake $fake) => $fake->chargesSalesTax('NY', 4, city: ['New York' => -1]), 'A tax of -1% for New York'],
    [fn (StripeFake $fake) => $fake->chargesSalesTax('NY', 90, city: ['New York' => 20]), '110%'],
]);

// Checked in Stripe test mode on 2026-12-30, on 2026-12-16.endive.
it('names the state for all taxes of a place in the United States', function (string $state, string $exempt, array $expected) {
    $this->fake->chargesTax(9.875, 'sales_tax', 'US', 'CA');
    $this->fake->chargesTax(0, 'sales_tax', 'US', 'CA', taxCode: 'txcd_10103000');
    $customer = livingAt(['country' => 'US', 'state' => $state, 'city' => 'Springfield', 'postal_code' => '90001'], ['tax_exempt' => $exempt]);
    $subscription = stripe()->subscriptions->create(['customer' => $customer, 'items' => array_map(fn (string $code): array => ['price' => taxedPrice(10_000, product: ['tax_code' => $code])], ['txcd_99999999', 'txcd_10103000']), 'payment_behavior' => 'default_incomplete'] + AUTOMATIC);
    $taxes = stripe()->invoices->retrieve($subscription->latest_invoice)->total_taxes;
    $shown = array_map(function ($tax): array {
        $rate = stripe()->taxRates->retrieve($tax->tax_rate_details->tax_rate);

        return [$tax->amount, $tax->taxable_amount, $tax->taxability_reason, $rate->jurisdiction, $rate->jurisdiction_level, $rate->state, $rate->display_name, $rate->percentage, $rate->effective_percentage];
    }, $taxes);

    expect($shown)->toBe($expected);
})->with([
    'where you collect it' => ['CA', 'none', [[988, 10_000, 'standard_rated', 'California', 'multiple', 'CA', 'Sales Tax', 9.875, 9.875], [0, 0, 'product_exempt', 'California', 'multiple', 'CA', 'Sales Tax', 9.875, 0.0]]],
    'an exempt customer' => ['CA', 'exempt', [[0, 0, 'customer_exempt', 'California', 'multiple', 'CA', 'Sales Tax', 9.875, 0.0]]],
    'where you do not' => ['TX', 'none', [[0, 0, 'not_collecting', 'Texas', 'multiple', 'TX', 'Sales Tax', 0.0, 0.0]]],
])->skip(fn () => Version::isBefore('2025-03-31.basil'), 'This API version shows taxes in another way.');

it('stops when it cannot know a tax', function (Closure $says, array $address, string $message) {
    $says($this->fake);

    expect(fn () => taxedInvoice(livingAt($address), [1000]))->toThrow(StripeFakeException::class, $message);
    StripeFake::finish();
})->with([
    'no state' => [fn (StripeFake $fake) => $fake->chargesTax(6.5, 'sales_tax', 'US', 'WA'), ['country' => 'US', 'postal_code' => '98101'], 'Add the state, such as WA'],
    'another city' => [fn (StripeFake $fake) => $fake->chargesTax(10, 'sales_tax', 'US', 'WA', 'Seattle'), ['country' => 'US', 'state' => 'WA', 'city' => 'Spokane', 'postal_code' => '99201'], 'does not know the tax on something without a tax code in US, WA, Spokane'],
    'another tax code' => [fn (StripeFake $fake) => $fake->chargesTax(7, country: 'DE', taxCode: 'txcd_35010000'), IN_BERLIN, 'does not know the tax'],
]);

it('refuses a place that cannot be', function (Closure $says, string $message) {
    expect(fn () => $says($this->fake))->toThrow(StripeFakeException::class, $message);
})->with([
    [fn (StripeFake $fake) => $fake->chargesTax(5, state: 'WA'), 'needs its country'],
    [fn (StripeFake $fake) => $fake->chargesTax(5, country: 'US', city: 'Seattle'), 'needs its state'],
    [fn (StripeFake $fake) => $fake->chargesTax(5, country: 'US', state: 'Washington'), 'Use its code'],
    [fn (StripeFake $fake) => $fake->chargesTax(5, taxCode: 'books'), 'not a tax code'],
    [fn (StripeFake $fake) => $fake->locatesIpAddress('home', 'GB'), 'not an IP address'],
    [fn (StripeFake $fake) => $fake->locatesIpAddress('81.2.69.142', 'Britain'), 'two-letter country'],
]);

// https://docs.stripe.com/api/invoices/create_preview Checked in Stripe test mode on 2026-12-30.
it('previews with other tax IDs', function () {
    $customer = livingAt();
    stripe()->customers->createTaxId($customer, ['type' => 'gb_vat', 'value' => 'GB123456789']);
    $preview = fn (array $ids): Invoice => previewWithTax(['customer' => $customer, 'customer_details' => ['tax_ids' => $ids]]);
    $shown = $preview([['type' => 'eu_vat', 'value' => 'DE123456789']]);

    expect(array_map(fn ($id) => $id->value, $shown->customer_tax_ids))->toBe(['DE123456789'])
        ->and($shown->total)->toBe(1200)
        ->and(thrownBy(fn () => $preview([['type' => 'eu_vat', 'value' => 'nonsense']]))->getError()->param)->toBe('customer_details[tax_ids][0][value]')
        ->and(thrownBy(fn () => previewWithTax(['customer' => $customer, 'customer_details' => ['tax_ids' => '']]))->getStripeCode())->toBe('parameter_invalid_empty')
        ->and(array_map(fn ($id) => $id->value, previewWithTax(['customer' => $customer])->customer_tax_ids))->toBe(['GB123456789']);
})->skip(Version::isBefore('2024-04-10'), 'This API version has no such preview.');

it('stops the test when nobody said what automatic tax charges', function () {
    StripeFake::finish();
    $this->fake = StripeFake::install();

    expect(fn () => stripe()->invoices->create(AUTOMATIC + ['customer' => customer()]))->toThrow(StripeFakeException::class, 'chargesTax');
    StripeFake::finish();
});

// Checked with a test clock on 2026-12-30.
describe('in a schedule', function () {
    /** @param  list<array<string, mixed>>  $phases  One month each. */
    function scheduleWithTax(array $phases, array $more = [], ?string $customer = null): SubscriptionSchedule
    {
        $times = Version::isBefore('2025-07-30.basil') ? ['iterations' => 1] : ['duration' => ['interval' => 'month', 'interval_count' => 1]];

        return stripe()->subscriptionSchedules->create($more + ['customer' => $customer ?? livingAt(), 'start_date' => 'now', 'phases' => array_map(fn (array $phase): array => $phase + $times + ['items' => [['price' => taxedPrice()]]], $phases)]);
    }

    /** @return list<int> The newest first. */
    function totalsOf(SubscriptionSchedule $schedule): array
    {
        return array_column(stripe()->invoices->all(['customer' => $schedule->customer])->data, 'total');
    }

    it('switches automatic tax on and off with each phase', function () {
        $schedule = scheduleWithTax([[], ['automatic_tax' => ['enabled' => false]], AUTOMATIC], ['default_settings' => AUTOMATIC]);
        expect($schedule->default_settings->automatic_tax->enabled)->toBeTrue()->and(isset($schedule->phases[0]->automatic_tax))->toBeFalse();

        $this->fake->subscriptionSchedule($schedule->id)->phaseEnds();
        $this->fake->subscriptionSchedule($schedule->id)->phaseEnds();
        $this->fake->subscriptionSchedule($schedule->id)->phaseEnds();

        expect(totalsOf($schedule))->toBe([1200, 1200, 1000, 1200]);
    });

    it('counts the tax of the next phase in a preview', function (array $first, array $next, int $total) {
        $schedule = scheduleWithTax([$first, $next]);
        $preview = fn (array $of) => Version::isBefore('2024-06-20') ? stripe()->invoices->upcoming($of) : stripe()->invoices->createPreview($of);

        expect($preview(['schedule' => $schedule->id])->total)->toBe($total)
            ->and($preview(['subscription' => $schedule->subscription])->total)->toBe($total);

        $this->fake->subscriptionSchedule($schedule->id)->phaseEnds();

        expect(totalsOf($schedule)[0])->toBe($total);
    })->with([
        'when it starts' => [[], AUTOMATIC, 1200],
        'when it stops' => [AUTOMATIC, ['automatic_tax' => ['enabled' => false]], 1000],
    ]);

    it('takes over the tax of a subscription, and follows it', function () {
        $subscription = subscribeWithTax(livingAt());
        $id = stripe()->subscriptionSchedules->create(['from_subscription' => $subscription->id])->id;
        $enabled = function () use ($id): array {
            $schedule = stripe()->subscriptionSchedules->retrieve($id);

            return [$schedule->default_settings->automatic_tax->enabled, end($schedule->phases)->automatic_tax->enabled];
        };
        expect($enabled())->toBe([true, true]);

        stripe()->subscriptions->update($subscription->id, ['automatic_tax' => ['enabled' => false]]);

        expect($enabled())->toBe([false, false]);
    });

    it('refuses at once what cannot be taxed later', function (Closure $create) {
        $error = thrownBy($create);

        expect($error)->toBeInstanceOf(InvalidRequestException::class)->and($error->getHttpStatus())->toBe(400);
    })->with([
        'a price that does not say' => [fn () => scheduleWithTax([[], ['items' => [['price' => taxedPrice(behaviour: null)]]]], ['default_settings' => AUTOMATIC])],
        'a fee that does not say' => [fn () => scheduleWithTax([['add_invoice_items' => [['price' => taxedPrice(behaviour: null, isPlan: false)]]] + AUTOMATIC])],
        'nowhere' => [fn () => scheduleWithTax([[], AUTOMATIC], customer: livingAt(null))],
    ]);

    it('begins what a quote starts later', function () {
        $quote = stripe()->quotes->create(AUTOMATIC + ['customer' => livingAt(), 'line_items' => [['price' => taxedPrice()]], 'subscription_data' => ['effective_date' => time() + 5 * DAY]])->id;
        stripe()->quotes->finalizeQuote($quote);
        $schedule = stripe()->subscriptionSchedules->retrieve(stripe()->quotes->accept($quote)->subscription_schedule);
        $this->fake->subscriptionSchedule($schedule->id)->starts();

        expect(totalsOf($schedule))->toBe([1200]);
    });
});
