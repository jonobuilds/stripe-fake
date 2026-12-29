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
