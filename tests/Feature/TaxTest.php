<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\StripeFake;
use Stripe\Invoice;

beforeEach(function () {
    $this->fake = StripeFake::install();
});

function taxRate(float $percentage, bool $isInclusive = false): string
{
    return stripe()->taxRates->create(['display_name' => 'VAT', 'percentage' => $percentage, 'inclusive' => $isInclusive])->id;
}

/** @return list<int> */
function taxed(Invoice $invoice, int $rate = 0): array
{
    return array_map(fn ($line) => ($line->taxes ?? $line->tax_amounts)[$rate]->amount, $invoice->lines->data);
}

// https://docs.stripe.com/billing/taxes/tax-rates. The amounts come from Stripe test mode, checked on 2026-12-28.
it('adds a tax to a subscription, or takes it out of the price', function (bool $isInclusive, int $total, int $withoutTax) {
    $invoice = invoiceOf(subscribe(extra: ['default_tax_rates' => [taxRate(20, $isInclusive)]]));

    expect([$invoice->subtotal, $invoice->total, $invoice->total_excluding_tax])->toBe([1000, $total, $withoutTax])
        ->and($invoice->default_tax_rates[0]->percentage)->toEqual(20)
        ->and($invoice->amount_paid)->toBe($total);
})->with(['added' => [false, 1200, 1000], 'inside' => [true, 1000, 833]]);

// Rounded for every line and for the invoice. One line takes the difference.
it('rounds a tax as Stripe does', function (array $amounts, array $rate, array $taxes) {
    $lines = taxed(invoiced($amounts, ['default_tax_rates' => [taxRate(...$rate)]]));

    expect($lines)->toBe($taxes);
})->with([
    'half goes up' => [[50], [5], [3]],
    'less than its lines' => [[10, 10, 10, 10, 10, 10], [7.25], [-1, 1, 1, 1, 1, 1]],
    'more than its lines' => [[8, 8, 8], [17.5], [2, 1, 1]],
    'the largest line' => [[1000, 2000, 333], [20, true], [56, 332, 167]],
    'with a credit' => [[10, 10, -7, 100], [5], [4, 0, 1, 1]],
    'inside' => [[10, 10, 10], [20, true], [1, 2, 2]],
]);

it('taxes what is left after a discount', function () {
    $invoice = invoiced([1000, 2000, 333], ['default_tax_rates' => [taxRate(20, true), taxRate(7.25)], 'discounts' => [['coupon' => stripe()->coupons->create(['percent_off' => 33.3])->id]]]);

    expect(taxed($invoice))->toBe([37, 222, 111])
        ->and(taxed($invoice, 1))->toBe([13, 81, 40])
        ->and($invoice->total)->toBe(2357);
});

it('lets an item have its own tax', function () {
    $invoice = invoiced([1000], ['default_tax_rates' => [taxRate(20)]], ['tax_rates' => [taxRate(5)]]);

    expect([taxed($invoice), $invoice->total])->toBe([[50], 1050]);
});

it('refuses a tax rate that is unknown or no longer active', function () {
    $stopped = taxRate(20);
    stripe()->taxRates->update($stopped, ['active' => false]);
    $unknown = thrownBy(fn () => subscribe(extra: ['default_tax_rates' => ['txr_nope']]));

    expect([$unknown->getHttpStatus(), $unknown->getStripeCode(), $unknown->getError()->param])->toBe([400, 'resource_missing', 'default_tax_rates[0]'])
        ->and(thrownBy(fn () => subscribe(extra: ['default_tax_rates' => [$stopped]]))->getHttpStatus())->toBe(400);
});
