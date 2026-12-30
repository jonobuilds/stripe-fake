<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\Tests\Version;
use Stripe\Exception\InvalidRequestException;
use Stripe\Invoice;
use Stripe\Subscription;
use Stripe\SubscriptionSchedule;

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

it('refuses another account to be liable, by name', function () {
    saysUnsupported('automatic_tax[liability]', fn () => stripe()->invoices->create(['customer' => customer(), 'automatic_tax' => ['enabled' => true, 'liability' => ['type' => 'account', 'account' => 'acct_1']]]));
});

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
