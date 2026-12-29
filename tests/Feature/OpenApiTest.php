<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\ApiVersion;
use JonoBuilds\StripeFake\Specification;
use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\Tests\OpenApi;
use JonoBuilds\StripeFake\Tests\Version;
use Stripe\Exception\ApiErrorException;

/** @return array<string, array{string, callable(): mixed}> */
function responses(): array
{
    $new = fn (array $extra = []) => stripe()->paymentIntents->create($extra + ['amount' => 10000, 'currency' => 'gbp']);
    $setup = ['confirm' => true, 'payment_method' => 'pm_card_visa', 'return_url' => 'https://shop.test'];

    return [
        'created' => ['payment_intent', fn () => $new(['description' => 'Mug', 'metadata' => ['order' => '7'], 'transfer_group' => 'g', 'receipt_email' => 'a@b.test'])],
        'needs confirming' => ['payment_intent', fn () => $new(['payment_method' => 'pm_card_visa'])],
        'paid' => ['payment_intent', fn () => $new(confirmed())],
        'authorised' => ['payment_intent', fn () => $new(confirmed(extra: ['capture_method' => 'manual']))],
        'needs authentication, with redirect' => ['payment_intent', fn () => $new(confirmed('pm_card_authenticationRequired', ['return_url' => 'https://shop.test']))],
        'needs authentication, without redirect' => ['payment_intent', fn () => $new(confirmed('pm_card_authenticationRequired'))],
        'declined' => ['error', fn () => $new(confirmed('pm_card_visa_chargeDeclined'))],
        'looked up after a decline' => ['payment_intent', function () use ($new) {
            $error = thrownBy(fn () => $new(confirmed('pm_card_visa_chargeDeclined')));

            return stripe()->paymentIntents->retrieve($error->getError()->payment_intent->id);
        }],
        'captured in part' => ['payment_intent', fn () => stripe()->paymentIntents->capture(authorised(), ['amount_to_capture' => 100])],
        'captured too much' => ['error', fn () => stripe()->paymentIntents->capture(authorised(), ['amount_to_capture' => 10001])],
        'capture refused' => ['error', function () {
            test()->fake->nextCapture()->isRejected();

            return stripe()->paymentIntents->capture(authorised());
        }],
        'updated' => ['payment_intent', fn () => stripe()->paymentIntents->update($new()->id, ['amount' => 500, 'receipt_email' => ''])],
        'canceled' => ['payment_intent', fn () => stripe()->paymentIntents->cancel($new()->id, ['cancellation_reason' => 'duplicate'])],
        'processing' => ['payment_intent', function () use ($new) {
            test()->fake->nextConfirmation()->staysProcessing();

            return $new(confirmed());
        }],
        'failed to settle' => ['payment_intent', function () use ($new) {
            test()->fake->nextConfirmation()->staysProcessing();
            $id = $new(confirmed())->id;
            test()->fake->lastPayment()->failsToSettle();

            return stripe()->paymentIntents->retrieve($id);
        }],
        'failed authentication' => ['payment_intent', function () use ($new) {
            $id = $new()->id;
            test()->fake->browser($id)->leaves();
            test()->fake->browser($id)->failsAuthentication();

            return stripe()->paymentIntents->retrieve($id);
        }],
        'refund' => ['refund', fn () => stripe()->refunds->create(['payment_intent' => paid(), 'reason' => 'duplicate', 'metadata' => ['a' => 'b']])],
        'pending refund' => ['refund', fn () => stripe()->refunds->create(['payment_intent' => paid('pm_card_pendingRefund')])],
        'failed refund' => ['refund', function () {
            $id = stripe()->refunds->create(['payment_intent' => paid()])->id;
            test()->fake->lastRefund()->fails();

            return stripe()->refunds->retrieve($id);
        }],
        'refunded too much' => ['error', fn () => stripe()->refunds->create(['payment_intent' => paid(), 'amount' => 10001])],
        'customer' => ['customer', fn () => stripe()->customers->create(['email' => 'a@b.test', 'address' => ['city' => 'Leeds'], 'metadata' => ['a' => 'b'], 'payment_method' => 'pm_card_visa'])],
        'deleted customer' => ['deleted_customer', fn () => stripe()->customers->delete(customer())],
        'attached card' => ['payment_method', fn () => stripe()->paymentMethods->attach('pm_card_amex', ['customer' => customer()])],
        'detached card' => ['payment_method', fn () => stripe()->paymentMethods->detach(savedCard(customer()))],
        'card that cannot be attached' => ['error', fn () => stripe()->paymentMethods->attach('pm_card_visa_chargeDeclined', ['customer' => customer()])],
        'card of another customer' => ['error', fn () => $new(confirmed(savedCard(customer()), ['customer' => customer()]))],
        'payment with a customer' => ['payment_intent', fn () => $new(confirmed(extra: ['customer' => customer(), 'setup_future_usage' => 'off_session']))],
        'setup' => ['setup_intent', fn () => stripe()->setupIntents->create(['customer' => customer(), 'description' => 'Card'])],
        'finished setup' => ['setup_intent', fn () => stripe()->setupIntents->create($setup)],
        'setup needs authentication' => ['setup_intent', fn () => stripe()->setupIntents->create(['payment_method' => 'pm_card_authenticationRequired'] + $setup)],
        'declined setup' => ['error', fn () => stripe()->setupIntents->create(['payment_method' => 'pm_card_visa_chargeDeclined'] + $setup)],
        'failed setup' => ['setup_intent', function () {
            $id = stripe()->setupIntents->create()->id;
            test()->fake->browserSetup($id)->leaves();
            test()->fake->browserSetup($id)->failsAuthentication();

            return stripe()->setupIntents->retrieve($id);
        }],
        'canceled setup' => ['setup_intent', fn () => stripe()->setupIntents->cancel(stripe()->setupIntents->create()->id, ['cancellation_reason' => 'abandoned'])],
        'updated setup' => ['setup_intent', fn () => stripe()->setupIntents->update(stripe()->setupIntents->create()->id, ['payment_method' => 'pm_card_visa', 'description' => 'Card'])],
        'new card' => ['payment_method', fn () => stripe()->paymentMethods->create(['type' => 'card', 'card' => ['token' => 'tok_visa'], 'billing_details' => ['name' => 'Sam', 'address' => ['line1' => 'x']], 'metadata' => ['a' => 'b']])],
        'updated card' => ['payment_method', fn () => stripe()->paymentMethods->update(savedCard(customer()), ['card' => ['exp_month' => 5, 'exp_year' => 2031]])],
        'wrong expiry' => ['error', fn () => stripe()->paymentMethods->update(savedCard(customer()), ['card' => ['exp_month' => 13]])],
        'product' => ['product', fn () => stripe()->products->create(['name' => 'Mug'])],
        'full product' => ['product', fn () => stripe()->products->create([
            'name' => 'Mug', 'description' => 'Blue', 'images' => ['https://shop.test/a.png'], 'metadata' => ['a' => 'b'], 'shippable' => true,
            'statement_descriptor' => 'MUG', 'unit_label' => 'mug', 'url' => 'https://shop.test', 'default_price_data' => ['currency' => 'gbp', 'unit_amount' => 1],
        ])],
        'deleted product' => ['deleted_product', fn () => stripe()->products->delete(stripe()->products->create(['name' => 'Mug'])->id)],
        'price' => ['price', fn () => stripe()->prices->create(['currency' => 'gbp', 'unit_amount' => 1, 'product_data' => ['name' => 'Mug']])],
        'recurring price' => ['price', fn () => stripe()->prices->create(['currency' => 'gbp', 'unit_amount_decimal' => '0.5', 'recurring' => ['interval' => 'month'], 'product_data' => ['name' => 'Mug'], 'lookup_key' => 'a', 'nickname' => 'b', 'metadata' => ['a' => 'b']])],
        'subscription' => ['subscription', fn () => subscribe(extra: ['description' => 'Plan', 'metadata' => ['a' => 'b'], 'payment_settings' => ['save_default_payment_method' => 'on_subscription', 'payment_method_types' => ['card']]])],
        'incomplete subscription' => ['subscription', fn () => subscribe('pm_card_chargeCustomerFail')],
        'trial' => ['subscription', fn () => subscribe(null, ['trial_period_days' => 14, 'trial_settings' => ['end_behavior' => ['missing_payment_method' => 'pause']]])],
        'ending subscription' => ['subscription', fn () => stripe()->subscriptions->update(subscribe()->id, ['cancel_at_period_end' => true, 'cancellation_details' => ['comment' => 'x', 'feedback' => 'other']])],
        'canceled subscription' => ['subscription', fn () => stripe()->subscriptions->cancel(subscribe()->id)],
        'paid invoice' => ['invoice', fn () => invoiceOf(subscribe())],
        'open invoice' => ['invoice', fn () => invoiceOf(subscribe(null, ['payment_behavior' => 'default_incomplete']))],
        'void invoice' => ['invoice', fn () => invoiceOf(stripe()->subscriptions->cancel(subscribe(null, ['payment_behavior' => 'default_incomplete'])->id))],
        'paused subscription' => ['subscription', function () {
            $id = subscribe(null, ['trial_period_days' => 14, 'trial_settings' => ['end_behavior' => ['missing_payment_method' => 'pause']]])->id;
            test()->fake->subscription($id)->trialEnds();

            return stripe()->subscriptions->retrieve($id);
        }],
        'renewal that is due' => ['invoice', function () {
            $subscription = subscribe();
            test()->fake->subscription($subscription->id)->failsToRenew();

            return invoiceOf(stripe()->subscriptions->retrieve($subscription->id));
        }],
        'draft invoice' => ['invoice', function () {
            $subscription = subscribe();
            test()->fake->subscription($subscription->id)->failsToRenew();
            test()->fake->subscription($subscription->id)->stopsRetrying('unpaid');
            test()->fake->subscription($subscription->id)->renews();

            return invoiceOf(stripe()->subscriptions->retrieve($subscription->id));
        }],
        'invoice of a trial' => ['invoice', fn () => invoiceOf(subscribe(extra: ['trial_period_days' => 14]))],
        'delinquent customer' => ['customer', function () {
            $subscription = subscribe(null, ['payment_behavior' => 'default_incomplete']);
            thrownBy(fn () => stripe()->paymentIntents->confirm(paymentOf($subscription)->id, ['payment_method' => 'pm_card_visa_chargeDeclined']));

            return stripe()->customers->retrieve($subscription->customer);
        }],
        'subscription payment that failed' => ['error', fn () => subscribe('pm_card_authenticationRequired', ['payment_behavior' => 'error_if_incomplete'])],
        'unknown expansion' => ['error', fn () => $new(['expand' => ['nonsense']])],
        'missing parameter' => ['error', fn () => stripe()->paymentIntents->create(['amount' => 1])],
        'not found' => ['error', fn () => stripe()->paymentIntents->retrieve('pi_nope')],
    ];
}

function rawBody(callable $call): string
{
    try {
        return $call()->getLastResponse()->body;
    } catch (ApiErrorException $e) {
        return (string) $e->getHttpBody();
    }
}

it('answers in the shape that the OpenAPI specification gives', function (string $name) {
    $this->fake = StripeFake::install();
    [$schema, $call] = responses()[$name];

    expect(OpenApi::differences(rawBody($call), $schema))->toBe([]);
})->with(fn () => array_keys(responses()));

it('describes a charge in the shape that the OpenAPI specification gives', function (callable $pay) {
    $this->fake = StripeFake::install();
    $body = json_decode(rawBody(fn () => stripe()->paymentIntents->retrieve($pay(), ['expand' => ['latest_charge']])), true);

    expect($body['latest_charge']['object'])->toBe('charge')
        ->and(OpenApi::differences(json_encode($body['latest_charge']), 'charge'))->toBe([]);
    foreach (['payment_method_details_card' => $body['latest_charge']['payment_method_details']['card'], 'charge_outcome' => $body['latest_charge']['outcome']] as $schema => $part) {
        expect(OpenApi::differences(json_encode($part), $schema))->toBe([]);
    }
})->with([
    'paid' => [fn () => paid()],
    'authorised' => [fn () => authorised()],
    'refunded' => [fn () => stripe()->refunds->create(['payment_intent' => paid()])->payment_intent],
    'declined' => [fn () => thrownBy(fn () => stripe()->paymentIntents->create(confirmed('pm_card_visa_chargeDeclined')))->getError()->payment_intent->id],
]);

it('describes the parts of an invoice and a subscription in the shape that the OpenAPI specification gives', function () {
    StripeFake::install();
    $id = subscribe(extra: ['metadata' => ['a' => 'b']])->id;
    $subscription = json_decode(rawBody(fn () => stripe()->subscriptions->retrieve($id, ['expand' => ['latest_invoice']])), true);

    expect(OpenApi::differences(json_encode($subscription['items']['data'][0]), 'subscription_item'))->toBe([])
        ->and(OpenApi::differences(json_encode($subscription['latest_invoice']['lines']['data'][0]), 'line_item'))->toBe([]);
    if (! Version::isBefore('2025-03-31.basil')) {
        $payments = json_decode(rawBody(fn () => stripe()->invoices->retrieve($subscription['latest_invoice']['id'], ['expand' => ['payments']])), true)['payments'];
        expect(OpenApi::differences(json_encode($payments['data'][0]), 'invoice_payment'))->toBe([]);
    }
});

it('expands objects in the shape that the OpenAPI specification gives', function (string $schema, int $expanded, callable $call) {
    StripeFake::install();
    $links = OpenApi::expandable(Stripe\Util\ApiVersion::CURRENT);
    $objects = 0;
    // The specification in this repository has only the ID of a linked object, so each one is checked on its own.
    $check = function (array $object, string $schema) use (&$check, &$objects, $links): string {
        foreach (array_filter($links[$schema], is_string(...)) as $field => $linked) {
            if (is_array($object[$field] ?? null)) {
                $objects++;
                $object[$field] = $check($object[$field], $linked);
            }
        }
        expect(OpenApi::differences(json_encode($object), $schema))->toBe([]);

        return $object['id'];
    };
    $check(json_decode(rawBody($call), true), $schema);

    expect($objects)->toBe($expanded);
})->with([
    'payment' => ['payment_intent', 4, fn () => stripe()->paymentIntents->create(confirmed(extra: ['customer' => customer(), 'expand' => ['customer', 'payment_method', 'latest_charge.payment_intent']]))],
    'refund' => ['refund', 3, fn () => stripe()->refunds->create(['payment_intent' => paid(), 'expand' => ['charge.payment_intent', 'payment_intent']])],
    'price' => ['price', 2, fn () => stripe()->prices->create(['currency' => 'gbp', 'unit_amount' => 1, 'product_data' => ['name' => 'Mug'], 'expand' => ['product.default_price']])],
]);

it('lists objects in the shape that the OpenAPI specification gives', function (string $schema, callable $list) {
    StripeFake::install();
    $body = json_decode(rawBody($list), true);

    expect(array_keys($body))->toBe(['object', 'data', 'has_more', 'url'])
        ->and([$body['object'], $body['has_more']])->toBe(['list', false])
        ->and($body['data'])->toHaveCount(1)
        ->and(OpenApi::differences(json_encode($body['data'][0]), $schema))->toBe([]);
})->with([
    'products' => ['product', function () {
        stripe()->products->create(['name' => 'Mug']);

        return stripe()->products->all();
    }],
    'prices' => ['price', function () {
        stripe()->prices->create(['currency' => 'gbp', 'unit_amount' => 1, 'product_data' => ['name' => 'Mug']]);

        return stripe()->prices->all();
    }],
    'subscriptions' => ['subscription', function () {
        subscribe();

        return stripe()->subscriptions->all();
    }],
    'invoices' => ['invoice', function () {
        subscribe();

        return stripe()->invoices->all();
    }],
    'cards' => ['payment_method', function () {
        savedCard($customer = customer());

        return stripe()->customers->allPaymentMethods($customer);
    }],
]);

it('would notice a response with the wrong shape', function (callable $damage, string $noticed) {
    StripeFake::install();
    $body = json_decode(rawBody(fn () => stripe()->paymentIntents->create(confirmed())), true);

    expect(OpenApi::differences(json_encode($damage($body)), 'payment_intent'))
        ->toHaveCount(1)->{0}->toContain($noticed);
})->with([
    'missing field' => [fn (array $body) => array_diff_key($body, ['status' => 1]), 'status'],
    'wrong type' => [fn (array $body) => ['created' => 'yesterday'] + $body, 'created'],
    'unknown status' => [fn (array $body) => ['status' => 'paid'] + $body, 'status'],
    'invented field' => [fn (array $body) => ['paid' => true] + $body, 'payment_intent.paid is not in the specification'],
]);

/** The API versions whose specification is in this repository, which are those that GitHub Actions tests. */
function describedVersions(): array
{
    return array_values(array_filter(ApiVersion::cases(), fn (ApiVersion $version): bool => is_file(dirname(__DIR__)."/Fixtures/openapi/{$version->value}.json")));
}

it('knows the parameters of every API version it supports', function (ApiVersion $version) {
    foreach (OpenApi::parameters($version->value) as $endpoint => $expected) {
        expect(Specification::names($endpoint, $version))->toBe($expected);
    }
})->with(describedVersions(...));

it('knows what every object of every API version can expand', function (ApiVersion $version) {
    foreach (OpenApi::expandable($version->value) as $object => $fields) {
        $known = Specification::links($object, $version) ?? [];
        foreach ($fields as $field => $linked) {
            expect($known)->toHaveKey($field)
                ->and($linked === null ? $known[$field] : explode('|', (string) $known[$field])[0])->toBe($linked);
        }
    }
})->with(describedVersions(...));

it('knows the API version of the stripe-php release in use', function () {
    expect(ApiVersion::tryFrom(Stripe\Util\ApiVersion::CURRENT))->not->toBeNull();
});
