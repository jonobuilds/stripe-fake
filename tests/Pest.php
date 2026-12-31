<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\Exceptions\UnsupportedRequest;
use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\Tests\Version;
use JonoBuilds\StripeFake\WebhookEvent;
use Stripe\ApiRequestor;
use Stripe\Billing\Meter;
use Stripe\Checkout\Session;
use Stripe\Event;
use Stripe\Exception\ApiErrorException;
use Stripe\Invoice;
use Stripe\PaymentIntent;
use Stripe\PromotionCode;
use Stripe\StripeClient;
use Stripe\StripeObject;
use Stripe\Subscription;
use Stripe\Util\ApiVersion;

require_once __DIR__.'/Time.php';

// Pest fits its output to the width of the terminal. Without a terminal, as in CI, it starts a process to ask for it for almost every line.
if (getenv('COLUMNS') === false && ! stream_isatty(STDIN)) {
    putenv('COLUMNS=80');
}

/** A client like the one in the application under test. It knows nothing about the fake. */
function stripe(string $key = 'sk_test_'.'4eC39HqLyjWDarjtT1zdp7dc'): StripeClient
{
    return new StripeClient($key);
}

/**
 * Runs code and returns what it threw, so a test can inspect the exception.
 *
 * @param  callable(): mixed  $code
 */
function thrownBy(callable $code): Throwable
{
    try {
        $code();
    } catch (Throwable $e) {
        return $e;
    }

    throw new LogicException('Expected an exception, but none was thrown.');
}

function installedClient(string $property = '_httpClient'): mixed
{
    return (new ReflectionProperty(ApiRequestor::class, $property))->getValue();
}

/** Parameters for a server confirmation. Without a return_url, Stripe wants redirects turned off. */
function confirmed(string $paymentMethod = 'pm_card_visa', array $extra = []): array
{
    return $extra + [
        'amount' => 10000,
        'currency' => 'gbp',
        'confirm' => true,
        'payment_method' => $paymentMethod,
    ] + (isset($extra['return_url']) ? [] : ['automatic_payment_methods' => ['enabled' => true, 'allow_redirects' => 'never']]);
}

/** The ID of a payment that is authorised and waiting to be captured. */
function authorised(int $amount = 10000, string $currency = 'gbp'): string
{
    return stripe()->paymentIntents->create(confirmed(extra: ['amount' => $amount, 'currency' => $currency, 'capture_method' => 'manual']))->id;
}

/** The ID of a payment that has taken 100.00 GBP. */
function paid(string $paymentMethod = 'pm_card_visa'): string
{
    return stripe()->paymentIntents->create(confirmed($paymentMethod))->id;
}

function customer(): string
{
    return stripe()->customers->create(['email' => 'sam@shop.test'])->id;
}

function cardOfDeletedCustomer(): string
{
    $card = savedCard($customer = customer());
    stripe()->customers->delete($customer);

    return $card;
}

/** The ID of a card that is attached to a customer. */
function savedCard(string $customer, string $card = 'pm_card_visa'): string
{
    return stripe()->paymentMethods->attach($card, ['customer' => $customer])->id;
}

/** The ID of a price that is due every month. */
function monthly(int $amount = 1000, string $currency = 'gbp'): string
{
    return stripe()->prices->create(['currency' => $currency, 'unit_amount' => $amount, 'recurring' => ['interval' => 'month'], 'product_data' => ['name' => 'Plan']])->id;
}

/** The ID of a customer whose default card is the one given. Without one, they have no card. */
function member(?string $card = 'pm_card_visa'): string
{
    $customer = customer();
    if ($card !== null) {
        stripe()->customers->update($customer, ['invoice_settings' => ['default_payment_method' => savedCard($customer, $card)]]);
    }

    return $customer;
}

/** @param  array<string, mixed>  $extra */
function subscribe(?string $card = 'pm_card_visa', array $extra = []): Subscription
{
    return stripe()->subscriptions->create($extra + ['customer' => member($card), 'items' => [['price' => monthly()]]]);
}

function invoiceOf(Subscription $subscription): Invoice
{
    return stripe()->invoices->retrieve($subscription->latest_invoice);
}

/** @return array{int, int} When the current period starts and ends. */
function periodOf(Subscription $subscription): array
{
    $holder = Version::isBefore('2025-03-31.basil') ? $subscription : $subscription->items->data[0];

    return [$holder->current_period_start, $holder->current_period_end];
}

/** The payment of the latest invoice. Newer API versions name it in a list. */
function paymentOf(Subscription $subscription): PaymentIntent
{
    $invoice = stripe()->invoices->retrieve($subscription->latest_invoice, ['expand' => [Version::isBefore('2025-03-31.basil') ? 'payment_intent' : 'payments']]);

    return Version::isBefore('2025-03-31.basil') ? $invoice->payment_intent : stripe()->paymentIntents->retrieve($invoice->payments->data[0]->payment->payment_intent);
}

/** @return list<string> The types of the events since a request, in order. */
function sentAfter(int $events): array
{
    return array_map(fn (WebhookEvent $event): string => $event->type, array_slice(test()->fake->events(), $events));
}

/** @return list<string> */
function eventTypes(): array
{
    return array_map(fn (WebhookEvent $event): string => $event->type, test()->fake->events());
}

const HOUR = 3600;
const DAY = 24 * HOUR;
const BROKEN = 'pm_card_chargeCustomerFail';

function again(Subscription $subscription): Subscription
{
    return stripe()->subscriptions->retrieve($subscription->id);
}

/** The ID of a price that is due every week. */
function weekly(int $amount = 1000): string
{
    return stripe()->prices->create(['currency' => 'gbp', 'unit_amount' => $amount, 'recurring' => ['interval' => 'week'], 'product_data' => ['name' => 'Plan']])->id;
}

/** From now on the customer pays with this card. */
function changeCard(Subscription $subscription, string $card): void
{
    stripe()->customers->update($subscription->customer, ['invoice_settings' => ['default_payment_method' => savedCard($subscription->customer, $card)]]);
}

/** Whether the fake says that it does not support a request, and names what it does not know. */
function saysUnsupported(string $named, Closure ...$calls): void
{
    $errors = array_map(thrownBy(...), $calls);
    StripeFake::finish();
    foreach ($errors as $error) {
        expect($error)->toBeInstanceOf(UnsupportedRequest::class)->and($error->getMessage())->toContain($named);
    }
}

/** What happens, and which events that sends. */
function listenTo(callable $call): array
{
    $before = count(test()->fake->events());
    $call();

    return sentAfter($before);
}

/** The object in the last event of a type. */
function contentOf(string $type): StripeObject
{
    return Event::constructFrom(json_decode(test()->fake->lastEvent($type)->payload, true))->data->object;
}

/** What an application looks at to see how collecting an invoice goes. */
function progress(Invoice $invoice): array
{
    return [$invoice->status, $invoice->attempted, $invoice->attempt_count, $invoice->auto_advance, $invoice->next_payment_attempt !== null];
}

/**
 * A draft invoice with an item for each amount.
 *
 * @param  list<int>  $amounts
 */
function invoiced(array $amounts, array $extra = [], array $ofItems = []): Invoice
{
    $customer = customer();
    foreach ($amounts as $amount) {
        stripe()->invoiceItems->create(['customer' => $customer, 'amount' => $amount, 'currency' => 'gbp'] + $ofItems);
    }

    return stripe()->invoices->create(['customer' => $customer, 'pending_invoice_items_behavior' => 'include'] + $extra);
}

/** @param  array<string, mixed>  $extra */
function session(array $extra = []): Session
{
    return stripe()->checkout->sessions->create(array_filter($extra + [
        'mode' => 'payment',
        'success_url' => 'https://shop.test/thanks',
        'line_items' => [['price_data' => ['currency' => 'gbp', 'unit_amount' => 1500, 'product_data' => ['name' => 'Mug']], 'quantity' => 2]],
    ], fn (mixed $value): bool => $value !== null));
}

/** @return array<string, mixed> */
function forPlan(): array
{
    $price = stripe()->prices->create(['currency' => 'gbp', 'unit_amount' => 1200, 'recurring' => ['interval' => 'month'], 'product_data' => ['name' => 'Pro']]);

    return ['mode' => 'subscription', 'line_items' => [['price' => $price->id, 'quantity' => 1]]];
}

/** @return array{string, string} A subscription that is paid by use, and its item. Older API versions take usage records. */
function metered(array $recurring = [], array $price = []): array
{
    $id = stripe()->prices->create($price + ['currency' => 'gbp', 'unit_amount' => 10, 'recurring' => ['interval' => 'month', 'usage_type' => 'metered', ...$recurring], 'product_data' => ['name' => 'Calls']])->id;
    $subscription = stripe()->subscriptions->create(['customer' => member(), 'items' => [['price' => $id]]]);

    return [$subscription->id, $subscription->items->data[0]->id];
}

function meter(string $formula = 'sum'): Meter
{
    return stripe()->billing->meters->create(['display_name' => 'Calls', 'event_name' => 'calls', 'default_aggregation' => ['formula' => $formula]]);
}

function used(string $customer, int $value, array $more = []): void
{
    stripe()->billing->meterEvents->create(['event_name' => 'calls', 'payload' => ['stripe_customer_id' => $customer, 'value' => (string) $value], ...$more]);
}

/** @return array{string|null, string} Code and message. */
function refusedBelowV2(Closure $call): array
{
    $error = thrownBy($call);
    expect($error)->toBeInstanceOf(ApiErrorException::class)->and($error->getHttpStatus())->toBe(400);

    return [$error->getJsonBody()['error']['code'], $error->getJsonBody()['error']['message']];
}

/** @return array<array-key, mixed> */
function belowV2(string $method, string $path, ?array $params = null, array $options = []): array
{
    return json_decode(stripe()->rawRequest($method, $path, $params, $options)->body, true);
}

/** Older releases require an object_id in their documentation, but Stripe does not. */
function thinEvents(string $query = ''): array
{
    return belowV2('get', "/v2/core/events{$query}");
}

/** @param  callable(array<string, mixed>): bool  $isIt */
function firstThinEvent(callable $isIt): array
{
    return array_values(array_filter(thinEvents('?limit=100')['data'], $isIt))[0];
}

/** @return array{int, string|null, string} */
function errorBelowV2(Closure $call): array
{
    $error = thrownBy($call);
    expect($error)->toBeInstanceOf(ApiErrorException::class);
    $body = $error->getJsonBody()['error'];

    return [$error->getHttpStatus(), $body['code'] ?? null, $body['message']];
}

function neededBelowV2(array $account): array
{
    return array_column($account['requirements']['entries'], 'description');
}

const ALL_OF_ACCOUNT = ['configuration.customer', 'configuration.merchant', 'configuration.recipient', 'defaults', 'future_requirements', 'identity', 'requirements'];

/** What a business in Great Britain that takes card payments and gets transfers sends. */
function businessBelowV2(array $more = []): array
{
    return array_replace_recursive([
        'contact_email' => 'sam@example.com', 'display_name' => 'Books', 'dashboard' => 'none', 'identity' => ['country' => 'gb'],
        'defaults' => ['responsibilities' => ['fees_collector' => 'application', 'losses_collector' => 'stripe']],
        'configuration' => [
            'merchant' => ['capabilities' => ['card_payments' => ['requested' => true]]],
            'recipient' => ['capabilities' => ['stripe_balance' => ['stripe_transfers' => ['requested' => true]]]],
        ],
    ], $more);
}

function accountBelowV2(array $more = [], array $include = ALL_OF_ACCOUNT): array
{
    return belowV2('post', '/v2/core/accounts', [...businessBelowV2($more), 'include' => $include]);
}

/** Skips a test on the versions of Stripe before this one. */
function onlySince(string $version): void
{
    if ($version > ApiVersion::CURRENT) {
        test()->markTestSkipped("Stripe has this since {$version}.");
    }
}

/** The parameter that names what a payment can be made with. */
function methodTypes(string ...$types): array
{
    return [Version::isBefore('2026-09-30.endive') ? 'payment_method_types' : 'allowed_payment_method_types' => $types];
}

/** A payment of 20.00 USD from a bank account. */
function byBankAccount(string $account = 'pm_usBankAccount_failMicrodeposits', array $extra = []): PaymentIntent
{
    return stripe()->paymentIntents->create($extra + ['amount' => 2000, 'currency' => 'usd', 'confirm' => true, 'payment_method' => $account] + methodTypes('us_bank_account'));
}

/** @return array{int|null, string|null, string|null} */
function refusal(Closure $call): array
{
    $error = thrownBy($call);

    return $error instanceof ApiErrorException ? [$error->getHttpStatus(), $error->getStripeCode(), $error->getStripeParam()] : throw $error;
}

// The events about an invoice whose payment succeeded. The first one is there since 2025-05-28.basil.
define('PAID', [...(Version::isBefore('2025-05-28.basil') ? [] : ['invoice_payment.paid']), 'invoice.paid', 'invoice.payment_succeeded']);

const DETAILS = ['name' => 'Sam', 'email' => 'sam@example.com', 'phone' => '+351911111111', 'address' => ['line1' => '1 High St', 'city' => 'Leeds', 'country' => 'GB', 'postal_code' => 'LS1 1AA']];

/** @return array<string, mixed> The parameters of a payment of 200.00, or of 20000 in a currency without decimals. */
function payingBy(string $type, string $currency, array $extra = []): array
{
    return $extra + [
        'amount' => 20000, 'currency' => $currency, 'confirm' => true, 'return_url' => 'https://example.com/back',
        'payment_method_data' => ['type' => $type, 'billing_details' => DETAILS + ($type === 'pix' ? ['tax_id' => '000.000.000-00'] : [])] + match ($type) {
            'boleto' => ['boleto' => ['tax_id' => '000.000.000-00']],
            'fpx' => ['fpx' => ['bank' => 'maybank2u']],
            'payto' => ['payto' => ['pay_id' => 'sam+succeed@example.com']],
            default => [],
        },
        ...match ($type) {
            'blik' => ['payment_method_options' => ['blik' => ['code' => '123456']]],
            'wechat_pay' => ['payment_method_options' => ['wechat_pay' => ['client' => 'web']]],
            default => [],
        },
    ] + methodTypes($type);
}

function madeBy(string $type, string $currency, array $extra = []): PaymentIntent
{
    return stripe()->paymentIntents->create(array_filter(payingBy($type, $currency, $extra), fn (mixed $value): bool => $value !== null));
}

require_once __DIR__.'/pages.php';

/**
 * @param  array<string, mixed>  $extra
 * @param  array<string, mixed>  $coupon
 */
function promotionCode(array $extra = [], array $coupon = ['percent_off' => 25]): PromotionCode
{
    $id = stripe()->coupons->create($coupon + ['duration' => 'forever'])->id;

    return stripe()->promotionCodes->create($extra + (Version::isBefore('2025-09-30.clover') ? ['coupon' => $id] : ['promotion' => ['type' => 'coupon', 'coupon' => $id]]));
}
