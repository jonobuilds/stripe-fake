<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\Tests\Version;
use Stripe\Tax\Calculation;

beforeEach(function () {
    $this->fake = StripeFake::install();
});

function calculate(array $more = []): Calculation
{
    return stripe()->tax->calculations->create($more + [
        'currency' => 'gbp',
        'line_items' => [['amount' => 1000, 'reference' => 'mug'], ['amount' => 500, 'reference' => 'spoon', 'tax_behavior' => 'inclusive']],
        'customer_details' => ['address' => ['country' => 'GB', 'postal_code' => 'SW1A 1AA'], 'address_source' => 'shipping'],
    ]);
}

// https://docs.stripe.com/tax/custom
it('calculates the tax that a test chooses', function () {
    $this->fake->chargesTax(20);
    $calculation = calculate(['expand' => ['line_items']]);

    expect($calculation->tax_amount_exclusive)->toBe(200)
        ->and($calculation->tax_amount_inclusive)->toBe(83)
        ->and($calculation->amount_total)->toBe(1700)
        ->and($calculation->line_items->data)->toHaveCount(2)
        ->and(stripe()->tax->calculations->allLineItems($calculation->id)->data[0]->amount_tax)->toBe(200);
});

it('records a tax transaction, and takes it back', function () {
    $this->fake->chargesTax(20);
    $sale = stripe()->tax->transactions->createFromCalculation(['calculation' => calculate()->id, 'reference' => 'order_1']);
    $back = stripe()->tax->transactions->createReversal(['mode' => 'full', 'original_transaction' => $sale->id, 'reference' => 'refund_1']);

    expect($sale->type)->toBe('transaction')
        ->and($back->type)->toBe('reversal')
        ->and($back->reversal->original_transaction)->toBe($sale->id)
        ->and(stripe()->tax->transactions->allLineItems($back->id)->data[0]->amount)->toBeLessThan(0)
        ->and(thrownBy(fn () => stripe()->tax->transactions->createFromCalculation(['calculation' => calculate()->id, 'reference' => 'order_1']))->getStripeParam())->toBe('reference');
});

it('stops the test when nobody said what the tax is', function () {
    expect(fn () => calculate())->toThrow(StripeFakeException::class, 'chargesTax')
        ->and(fn () => $this->fake->chargesTax(120))->toThrow(StripeFakeException::class);
    StripeFake::finish();
});

it('keeps tax settings and registrations', function () {
    $registration = stripe()->tax->registrations->create(['country' => 'GB', 'active_from' => 'now', 'country_options' => ['gb' => ['type' => 'standard']]]);
    $settings = stripe()->tax->settings->update(['defaults' => ['tax_behavior' => 'exclusive'], 'head_office' => ['address' => ['country' => 'GB']]]);

    expect($registration->status)->toBe('active')
        ->and(stripe()->tax->registrations->all(['status' => 'active'])->data)->toHaveCount(1)
        ->and($settings->defaults->tax_behavior)->toBe('exclusive')
        ->and(stripe()->tax->settings->retrieve()->head_office->address->country)->toBe('GB');
})->skip(! Version::has('Tax\Registration'), 'They are newer than this version.');

// https://docs.stripe.com/tax/tax-codes Checked in Stripe test mode on 2026-12-28.
it('knows tax codes', function () {
    $product = stripe()->products->create(['name' => 'Mug', 'tax_code' => 'txcd_99999999']);

    expect($product->tax_code)->toBe('txcd_99999999')
        ->and(stripe()->taxCodes->retrieve('txcd_99999999')->name)->toBe('General - Tangible Goods')
        ->and(stripe()->taxCodes->all(['limit' => 3])->has_more)->toBeTrue()
        ->and(thrownBy(fn () => stripe()->products->create(['name' => 'Mug', 'tax_code' => 'txcd_1']))->getStripeParam())->toBe('tax_code');
});

/** @return array<string, mixed> */
function takeBack(string $sale, array $how): array
{
    return $how + ['original_transaction' => $sale, 'reference' => 'back_'.bin2hex(random_bytes(4)), 'expand' => ['line_items']];
}

// Checked in Stripe test mode on 2026-12-30.
it('takes a tax transaction back bit by bit', function () {
    $this->fake->chargesTax(20);
    $transactions = stripe()->tax->transactions;
    $sale = $transactions->createFromCalculation(['calculation' => calculate()->id, 'reference' => 'order_2'])->id;
    $lines = $transactions->createReversal(takeBack($sale, ['mode' => 'partial', 'flat_amount' => -850]))->line_items->data;

    expect(array_sum(array_map(fn ($line): int => $line->amount + ($line->tax_behavior === 'exclusive' ? $line->amount_tax : 0), $lines)))->toBe(-850)
        ->and(thrownBy(fn () => $transactions->createReversal(takeBack($sale, ['mode' => 'partial', 'flat_amount' => -851])))->getStripeParam())->toBe('flat_amount')
        ->and(thrownBy(fn () => $transactions->createReversal(takeBack($sale, ['mode' => 'full'])))->getStripeParam())->toBe('original_transaction');
    $transactions->createReversal(takeBack($sale, ['mode' => 'partial', 'flat_amount' => -850]));
    expect(thrownBy(fn () => $transactions->createReversal(takeBack($sale, ['mode' => 'partial', 'flat_amount' => -1])))->getStripeParam())->toBe('flat_amount');
});

it('checks what a calculation is about', function (array $more, string $param) {
    $this->fake->chargesTax(20);

    expect(thrownBy(fn () => calculate($more))->getStripeParam())->toBe($param);
})->with([
    'the same reference twice' => [['line_items' => [['amount' => 1, 'reference' => 'mug'], ['amount' => 2, 'reference' => 'mug']]], 'line_items[1][reference]'],
    'less than nothing' => [['line_items' => [['amount' => -1, 'reference' => 'mug']]], 'line_items[0][amount]'],
    'no source of the address' => [['customer_details' => ['address' => ['country' => 'GB']]], 'customer_details[address_source]'],
    'no postal code in the US' => [['customer_details' => ['address' => ['country' => 'US', 'state' => 'CA'], 'address_source' => 'billing']], 'customer_details[address][postal_code]'],
    'no such country' => [['customer_details' => ['address' => ['country' => 'QQ'], 'address_source' => 'billing']], 'customer_details[address][country]'],
]);

it('records a calculation once', function () {
    $this->fake->chargesTax(20);
    $id = calculate()->id;
    $record = fn (string $reference) => stripe()->tax->transactions->createFromCalculation(['calculation' => $id, 'reference' => $reference]);
    $record('order_3');

    expect(thrownBy(fn () => $record('order_4'))->getStripeParam())->toBe('calculation');
});

it('refuses registrations that cannot be', function (array $registration, string $param) {
    onlySince('2024-06-20');

    expect(thrownBy(fn () => stripe()->tax->registrations->create($registration + ['active_from' => 'now']))->getStripeParam())->toBe($param);
})->with([
    'a state without a sales tax' => [['country' => 'US', 'country_options' => ['us' => ['state' => 'OR', 'type' => 'state_sales_tax']]], 'country_options[us][state]'],
    'no state' => [['country' => 'US', 'country_options' => ['us' => ['state' => 'QQ', 'type' => 'state_sales_tax']]], 'country_options[us][state]'],
    'another country' => [['country' => 'US', 'country_options' => ['gb' => ['type' => 'standard']]], 'country_options[gb]'],
]);

it('leaves a registration that ended alone', function () {
    onlySince('2024-06-20');
    $registration = stripe()->tax->registrations->create(['country' => 'US', 'country_options' => ['us' => ['state' => 'CA', 'type' => 'state_sales_tax']], 'active_from' => 'now']);
    $end = fn () => stripe()->tax->registrations->update($registration->id, ['expires_at' => 'now']);

    expect($end()->status)->toBe('expired')
        ->and(thrownBy($end)->getHttpStatus())->toBe(400);
});
