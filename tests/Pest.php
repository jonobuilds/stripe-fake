<?php

declare(strict_types=1);

use Stripe\ApiRequestor;
use Stripe\StripeClient;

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

function onStripePhp12(): bool
{
    return version_compare(Stripe\Stripe::VERSION, '13.0.0', '<');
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
