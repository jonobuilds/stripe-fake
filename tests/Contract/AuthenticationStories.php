<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Tests\Contract;

use Closure;
use Stripe\PaymentIntent;
use Stripe\SetupIntent;

/** Stories about customers whose bank asks who they are, on the page of the bank. */
final class AuthenticationStories
{
    private const CARD = 'pm_card_threeDSecure2Required';

    /** @return array<string, Closure(Story): void> */
    public static function all(): array
    {
        return [
            'what a refused authentication says about the card' => function (Story $story): void {
                $payment = self::pay($story, 'payment');
                $story->authenticates($payment, false);
                $error = $story->stripe->paymentIntents->retrieve($payment->id)->last_payment_error;
                $story->tell('its card', fn () => $error->payment_method);
                $story->tell('its type', fn () => $error->payment_method_type);
                $setup = self::setUp($story, 'setup');
                $story->authenticates($setup, false);
                $error = $story->stripe->setupIntents->retrieve($setup->id)->last_setup_error;
                $story->tell('card of the setup', fn () => $error->payment_method);
            },
            'authenticate a payment' => function (Story $story): void {
                $story->followCharges();
                $payment = self::pay($story, 'waits', ['capture_method' => 'automatic']);
                $story->authenticates($payment);
                self::look($story, 'paid', $payment->id);
            },
            'fail to authenticate a payment' => function (Story $story): void {
                $story->followCharges();
                $payment = self::pay($story, 'waits', ['capture_method' => 'automatic']);
                $story->authenticates($payment, false);
                self::look($story, 'refused', $payment->id);
                $story->tell('same card', fn () => $story->stripe->paymentIntents->confirm($payment->id, ['payment_method' => $payment->payment_method, 'return_url' => 'https://example.com']));
                $story->tell('another card', fn () => $story->stripe->paymentIntents->confirm($payment->id, ['payment_method' => 'pm_card_visa', 'return_url' => 'https://example.com']));
            },
            'authenticate a payment that is on hold' => function (Story $story): void {
                $payment = self::pay($story, 'waits', ['capture_method' => 'manual']);
                $story->authenticates($payment);
                self::look($story, 'on hold', $payment->id);
                $story->tell('captured', fn () => $story->stripe->paymentIntents->capture($payment->id));
            },
            'authenticate a payment that the server confirms again' => function (Story $story): void {
                $payment = self::pay($story, 'waits', ['confirmation_method' => 'manual', 'automatic_payment_methods' => null]);
                $story->authenticates($payment);
                self::look($story, 'back', $payment->id);
                $story->tell('confirmed', fn () => $story->stripe->paymentIntents->confirm($payment->id));
            },
            'authenticate a payment that saves the card' => function (Story $story): void {
                $customer = $story->customer(null);
                $payment = self::pay($story, 'waits', ['capture_method' => 'automatic', 'customer' => $customer, 'setup_future_usage' => 'off_session']);
                $story->authenticates($payment);
                self::look($story, 'paid', $payment->id);
                $story->tell('saved', fn () => $story->stripe->paymentMethods->retrieve((string) $payment->payment_method));
            },
            'authenticate a card that is saved' => function (Story $story): void {
                $setup = self::setUp($story, 'waits');
                $story->authenticates($setup);
                self::lookAtSetup($story, 'saved', $setup->id);
                $story->tell('card', fn () => $story->stripe->paymentMethods->retrieve((string) $setup->payment_method));
            },
            'fail to authenticate a card that is saved' => function (Story $story): void {
                $setup = self::setUp($story, 'waits');
                $story->authenticates($setup, false);
                self::lookAtSetup($story, 'refused', $setup->id);
                $story->tell('same card', fn () => $story->stripe->setupIntents->confirm($setup->id, ['payment_method' => $setup->payment_method, 'return_url' => 'https://example.com']));
                $story->tell('another card', fn () => $story->stripe->setupIntents->confirm($setup->id, ['payment_method' => 'pm_card_visa', 'return_url' => 'https://example.com']));
            },
            'pay with a card that was set up' => function (Story $story): void {
                self::payAfterSetup($story, 'pm_card_authenticationRequiredOnSetup');
            },
            'pay with a card that asks unless it was set up' => function (Story $story): void {
                self::payAfterSetup($story, 'pm_card_authenticationRequiredSetupForOffSession');
            },
            'pay with a card that was saved with a payment' => function (Story $story): void {
                $customer = $story->customer(null);
                foreach (['on_session', 'off_session'] as $usage) {
                    $payment = self::pay($story, "{$usage}: waits", ['payment_method' => 'pm_card_authenticationRequiredOnSetup', 'customer' => $customer, 'setup_future_usage' => $usage]);
                    $story->authenticates($payment);
                    self::payLater($story, $usage, $customer, (string) $payment->payment_method);
                }
            },
            'confirm a setup again with another address' => function (Story $story): void {
                $setup = self::setUp($story, 'waits');
                $story->tell('again', fn () => $story->stripe->setupIntents->confirm($setup->id, ['return_url' => 'https://example.com/other']));
                self::lookAtSetup($story, 'after that', $setup->id);
            },
            'confirm a payment again with another address' => function (Story $story): void {
                $payment = self::pay($story, 'waits');
                $story->tell('again', fn () => $story->stripe->paymentIntents->confirm($payment->id, ['return_url' => 'https://example.com/other']));
            },
            'authenticate the first payment of a subscription' => function (Story $story): void {
                [$subscription, $payment] = self::subscribe($story);
                $story->authenticates($payment);
                $story->tell('active', fn () => $story->stripe->subscriptions->retrieve($subscription));
            },
            'fail to authenticate the first payment of a subscription' => function (Story $story): void {
                [$subscription, $payment] = self::subscribe($story);
                $story->authenticates($payment, false);
                $story->tell('refused', fn () => $story->stripe->paymentIntents->retrieve($payment->id));
                $story->tell('incomplete', fn () => $story->stripe->subscriptions->retrieve($subscription));
            },
        ];
    }

    /** @param  array<string, mixed>  $params */
    private static function pay(Story $story, string $step, array $params = []): PaymentIntent
    {
        return $story->tell($step, fn () => $story->stripe->paymentIntents->create(array_filter($params + [
            'amount' => 2000, 'currency' => 'gbp', 'payment_method' => self::CARD, 'confirm' => true, 'return_url' => 'https://example.com', 'automatic_payment_methods' => ['enabled' => true],
        ], fn (mixed $value): bool => $value !== null)));
    }

    private static function setUp(Story $story, string $step): SetupIntent
    {
        $customer = $story->customer(null);

        return $story->tell($step, fn () => $story->stripe->setupIntents->create([
            'customer' => $customer, 'payment_method' => self::CARD, 'confirm' => true, 'return_url' => 'https://example.com', 'automatic_payment_methods' => ['enabled' => true],
        ]));
    }

    private static function payAfterSetup(Story $story, string $card): void
    {
        $customer = $story->customer(null);
        $setup = $story->tell('waits', fn () => $story->stripe->setupIntents->create(['customer' => $customer, 'payment_method' => $card, 'confirm' => true, 'return_url' => 'https://example.com', 'automatic_payment_methods' => ['enabled' => true]]));
        $story->authenticates($setup);
        self::payLater($story, 'after that', $customer, (string) $setup->payment_method);
    }

    private static function payLater(Story $story, string $when, string $customer, string $card): void
    {
        foreach (['on session' => [], 'off session' => ['off_session' => true]] as $step => $params) {
            $story->tell("{$when}: {$step}", fn () => $story->stripe->paymentIntents->create($params + [
                'amount' => 2000, 'currency' => 'gbp', 'customer' => $customer, 'payment_method' => $card, 'confirm' => true, 'return_url' => 'https://example.com', 'automatic_payment_methods' => ['enabled' => true],
            ]));
        }
    }

    private static function look(Story $story, string $step, string $payment): void
    {
        $story->tell($step, fn () => $story->stripe->paymentIntents->retrieve($payment, ['expand' => ['latest_charge']]));
    }

    private static function lookAtSetup(Story $story, string $step, string $setup): void
    {
        $story->tell($step, fn () => $story->stripe->setupIntents->retrieve($setup, ['expand' => ['latest_attempt']]));
    }

    /** @return array{string, PaymentIntent} */
    private static function subscribe(Story $story): array
    {
        $stripe = $story->stripe;
        $customer = $story->customer('pm_card_authenticationRequired');
        $price = $stripe->prices->create(['currency' => 'gbp', 'unit_amount' => 1000, 'recurring' => ['interval' => 'month'], 'product_data' => ['name' => 'stripe-fake contract test']])->id;
        $subscription = $story->tell('subscribed', fn () => $stripe->subscriptions->create(['customer' => $customer, 'items' => [['price' => $price]], 'payment_behavior' => 'allow_incomplete']))->id;
        $payment = $stripe->paymentIntents->all(['customer' => $customer])->data[0]->id;

        return [$subscription, $story->tell('confirmed', fn () => $stripe->paymentIntents->confirm($payment, ['return_url' => 'https://example.com']))];
    }
}
