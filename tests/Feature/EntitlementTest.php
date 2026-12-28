<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\Tests\Version;

beforeEach(function () {
    $this->fake = StripeFake::install();
})->skip(! Version::has('Entitlements\Feature'), 'Entitlements are newer than this version.');

/** @return list<string> The keys of the features that a customer may use. */
function features(string $customer): array
{
    return array_column(stripe()->entitlements->activeEntitlements->all(['customer' => $customer])->data, 'lookup_key');
}

// https://docs.stripe.com/billing/entitlements Checked in Stripe test mode on 2026-12-28.
it('gives a customer the features of what they pay for', function () {
    $feature = stripe()->entitlements->features->create(['lookup_key' => 'export', 'name' => 'Export']);
    $price = stripe()->prices->retrieve(monthly());
    stripe()->products->createFeature($price->product, ['entitlement_feature' => $feature->id]);
    $customer = member();

    expect(features($customer))->toBe([]);

    $subscription = stripe()->subscriptions->create(['customer' => $customer, 'items' => [['price' => $price->id]]]);
    $event = $this->fake->lastEvent('entitlements.active_entitlement_summary.updated');

    expect(features($customer))->toBe(['export'])
        ->and(json_decode($event->payload, true)['data']['object']['customer'])->toBe($customer);

    stripe()->subscriptions->cancel($subscription->id);

    expect(features($customer))->toBe([]);
});

// Checked in Stripe test mode on 2026-12-28.
it('refuses a key or a feature that is there already', function () {
    $feature = stripe()->entitlements->features->create(['lookup_key' => 'export', 'name' => 'Export']);
    $product = stripe()->products->create(['name' => 'Pro'])->id;
    $attached = stripe()->products->createFeature($product, ['entitlement_feature' => $feature->id]);

    expect(thrownBy(fn () => stripe()->entitlements->features->create(['lookup_key' => 'export', 'name' => 'x']))->getHttpStatus())->toBe(400)
        ->and(thrownBy(fn () => stripe()->products->createFeature($product, ['entitlement_feature' => $feature->id]))->getStripeParam())->toBe('entitlement_feature')
        ->and(stripe()->products->allFeatures($product)->data)->toHaveCount(1);

    stripe()->products->deleteFeature($product, $attached->id);

    expect(stripe()->products->allFeatures($product)->data)->toBe([]);
});
