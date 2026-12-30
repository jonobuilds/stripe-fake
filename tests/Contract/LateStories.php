<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Tests\Contract;

use Closure;
use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\Tests\Version;
use Stripe\ErrorObject;
use Stripe\Exception\ApiErrorException;
use Stripe\Exception\CardException;
use Stripe\PaymentIntent;
use Stripe\StripeObject;

/** Stories about payments that go on after the first answer: what can still change, what a card can do next, and refunds that fail later. */
final class LateStories
{
    private const CARDS_ONLY = ['automatic_payment_methods' => ['enabled' => true, 'allow_redirects' => 'never']];

    private const WITH_PAGE = ['automatic_payment_methods' => ['enabled' => true], 'return_url' => 'https://example.com'];

    /** @return array<string, Closure(Story): void> */
    public static function all(): array
    {
        $stories = [
            'refund that fails later' => function (Story $story): void {
                $stripe = $story->stripe;
                $story->followCharges();
                $payment = $story->tell('paid', fn () => self::pay($story, 'pm_card_refundFail', ['capture_method' => 'automatic']));
                $refund = $story->tell('refund', fn () => $stripe->refunds->create(['payment_intent' => $payment->id]));
                self::waitUntilItFails($story, $refund->id);
                $refund = $story->tell('failed', fn () => $stripe->refunds->retrieve($refund->id));
                $story->tell('charge', fn () => $stripe->charges->retrieve((string) $payment->latest_charge, ['expand' => ['refunds']]));
                $story->tell('payment', fn () => $stripe->paymentIntents->retrieve($payment->id, ['expand' => ['latest_charge']]));
                $story->tell('money that came back', fn () => $stripe->balanceTransactions->retrieve((string) $refund->failure_balance_transaction));
                $story->tell('money', fn () => $stripe->balanceTransactions->all(['source' => $refund->id]));
                $story->tell('part again', fn () => $stripe->refunds->create(['payment_intent' => $payment->id, 'amount' => 500]));
                $story->tell('too much', fn () => $stripe->refunds->create(['payment_intent' => $payment->id, 'amount' => 1600]));
                $story->tell('the rest again', fn () => $stripe->refunds->create(['payment_intent' => $payment->id]));
                $story->tell('charge at the end', fn () => $stripe->charges->retrieve((string) $payment->latest_charge, ['expand' => ['refunds']]));
            },
            'refund of a part that fails later' => function (Story $story): void {
                $payment = $story->tell('paid', fn () => self::pay($story, 'pm_card_refundFail', ['capture_method' => 'automatic']));
                $refund = $story->tell('refund', fn () => $story->stripe->refunds->create(['payment_intent' => $payment->id, 'amount' => 500]));
                self::waitUntilItFails($story, $refund->id);
                $story->tell('another part', fn () => $story->stripe->refunds->create(['payment_intent' => $payment->id, 'amount' => 100]));
                $story->tell('charge', fn () => $story->stripe->charges->retrieve((string) $payment->latest_charge, ['expand' => ['refunds']]));
            },
            'use a card again while a payment waits' => function (Story $story): void {
                $stripe = $story->stripe;
                $card = $stripe->paymentMethods->create(['type' => 'card', 'card' => ['token' => 'tok_threeDSecure2Required']])->id;
                $payment = $story->tell('waits', fn () => self::pay($story, $card, self::WITH_PAGE));
                $story->tell('another payment', fn () => self::pay($story, $card, self::WITH_PAGE));
                $story->tell('setup', fn () => $stripe->setupIntents->create(['payment_method' => $card, 'confirm' => true] + self::WITH_PAGE));
                $customer = $story->customer(null);
                $story->tell('attached', fn () => $stripe->paymentMethods->attach($card, ['customer' => $customer]));
                $story->tell('canceled', fn () => $stripe->paymentIntents->cancel($payment->id));
                $story->tell('payment after that', fn () => self::pay($story, $card, self::WITH_PAGE));
            },
            'use a card that another payment names' => function (Story $story): void {
                $stripe = $story->stripe;
                $card = $stripe->paymentMethods->create(['type' => 'card', 'card' => ['token' => 'tok_visa']])->id;
                $first = $story->tell('named', fn () => $stripe->paymentIntents->create(['amount' => 1000, 'currency' => 'gbp', 'payment_method' => $card] + self::CARDS_ONLY));
                $story->tell('named twice', fn () => $stripe->paymentIntents->create(['amount' => 1000, 'currency' => 'gbp', 'payment_method' => $card] + self::CARDS_ONLY));
                $story->tell('paid', fn () => self::pay($story, $card));
                $story->tell('paid with the first', fn () => $stripe->paymentIntents->confirm($first->id));
            },
            'attach a card that a payment names' => function (Story $story): void {
                $stripe = $story->stripe;
                $customer = $story->customer(null);
                $card = $stripe->paymentMethods->create(['type' => 'card', 'card' => ['token' => 'tok_visa']])->id;
                $payment = $story->tell('named', fn () => $stripe->paymentIntents->create(['amount' => 1000, 'currency' => 'gbp', 'payment_method' => $card] + self::CARDS_ONLY));
                $story->tell('attached', fn () => $stripe->paymentMethods->attach($card, ['customer' => $customer]));
                $story->tell('paid', fn () => $stripe->paymentIntents->confirm($payment->id));
            },
            'what an error says about the payment method' => function (Story $story): void {
                $stripe = $story->stripe;
                $customer = $story->customer(null);
                $payment = $stripe->paymentIntents->create(['amount' => 2000, 'currency' => 'gbp', 'customer' => $customer] + self::CARDS_ONLY)->id;
                foreach (['new' => 'pm_card_visa_chargeDeclined', 'saved' => $stripe->paymentMethods->attach('pm_card_chargeCustomerFail', ['customer' => $customer])->id] as $step => $card) {
                    self::tellRefused($story, "{$step} card", fn () => $stripe->paymentIntents->confirm($payment, ['payment_method' => $card]), fn () => $stripe->paymentIntents->retrieve($payment)->last_payment_error);
                }
                self::tellRefused($story, 'off session', fn () => $stripe->paymentIntents->create(['amount' => 2000, 'currency' => 'gbp', 'customer' => $customer, 'payment_method' => $stripe->paymentMethods->attach('pm_card_authenticationRequired', ['customer' => $customer])->id, 'confirm' => true, 'off_session' => true] + self::CARDS_ONLY));
                $setup = $stripe->setupIntents->create(['customer' => $customer] + self::CARDS_ONLY)->id;
                self::tellRefused($story, 'setup', fn () => $stripe->setupIntents->confirm($setup, ['payment_method' => 'pm_card_visa_chargeDeclined']), fn () => $stripe->setupIntents->retrieve($setup)->last_setup_error);
                self::tellError($story, 'attempt', $stripe->setupIntents->retrieve($setup, ['expand' => ['latest_attempt']])->latest_attempt->setup_error);
            },
        ];
        foreach (['declined', 'waiting', 'held', 'paid', 'canceled'] as $status) {
            $stories["change a {$status} payment"] = fn (Story $story) => self::change($story, $status);
        }

        return $stories + (Version::has('ConfirmationToken') ? self::withTokens() : []);
    }

    /** @return array<string, Closure(Story): void> */
    private static function withTokens(): array
    {
        return [
            'save a card with a confirmation token' => function (Story $story): void {
                $customer = $story->customer(null);
                self::saveWithToken($story, $customer, 'pm_card_visa', []);
            },
            'save a card with a confirmation token for another use' => function (Story $story): void {
                $stripe = $story->stripe;
                $customer = $story->customer(null);
                foreach ([['on_session', 'on_session'], ['on_session', 'off_session'], ['off_session', 'on_session']] as [$given, $wanted]) {
                    $token = $stripe->testHelpers->confirmationTokens->create(['payment_method' => 'pm_card_visa', 'return_url' => 'https://example.com', 'setup_future_usage' => $given])->id;
                    $story->tell("{$given} for {$wanted}", fn () => $stripe->setupIntents->create(['customer' => $customer, 'confirm' => true, 'confirmation_token' => $token, 'usage' => $wanted]));
                    $setup = $stripe->setupIntents->create(['customer' => $customer, 'usage' => $wanted])->id;
                    $token = $stripe->testHelpers->confirmationTokens->create(['payment_method' => 'pm_card_visa', 'return_url' => 'https://example.com', 'setup_future_usage' => $given])->id;
                    $story->tell("{$given} for {$wanted} later", fn () => $stripe->setupIntents->confirm($setup, ['confirmation_token' => $token]));
                }
            },
            'save a card with a confirmation token for later' => function (Story $story): void {
                $customer = $story->customer(null);
                foreach (['pm_card_visa', 'pm_card_visa_chargeDeclined', 'pm_card_authenticationRequired'] as $card) {
                    self::saveWithToken($story, $customer, $card, ['setup_future_usage' => 'off_session']);
                }
            },
        ];
    }

    /** @param  array<string, mixed>  $params */
    private static function saveWithToken(Story $story, string $customer, string $card, array $params): void
    {
        $stripe = $story->stripe;
        $token = $story->tell("{$card}: token", fn () => $stripe->testHelpers->confirmationTokens->create(['payment_method' => $card, 'return_url' => 'https://example.com'] + $params));
        $setup = $story->tell("{$card}: setup", fn () => $stripe->setupIntents->create(['customer' => $customer, 'confirm' => true, 'confirmation_token' => $token->id]));
        $story->tell("{$card}: used", fn () => $stripe->confirmationTokens->retrieve($token->id));
        $story->tell("{$card}: used twice", fn () => $stripe->setupIntents->create(['customer' => $customer, 'confirm' => true, 'confirmation_token' => $token->id]));
        if ($setup !== null) {
            $story->tell("{$card}: attempt", fn () => $stripe->setupIntents->retrieve($setup->id, ['expand' => ['latest_attempt']]));
        }
    }

    /**
     * @param  Closure(): mixed  $refused
     * @param  (Closure(): ?ErrorObject)|null  $look
     */
    private static function tellRefused(Story $story, string $step, Closure $refused, ?Closure $look = null): void
    {
        try {
            $refused();
        } catch (ApiErrorException $e) {
            $error = $e->getError();
            self::tellError($story, "{$step}: error", $error);
            self::tellError($story, "{$step}: its payment", ($error->payment_intent ?? $error->setup_intent)?->{isset($error->payment_intent) ? 'last_payment_error' : 'last_setup_error'});
        }
        $look === null || self::tellError($story, "{$step}: looked up", $look());
    }

    /** Other stories leave this out of every error. */
    private static function tellError(Story $story, string $step, ?StripeObject $error): void
    {
        $story->tell($step, fn () => $error?->payment_method);
        $story->tell("{$step}, type", fn () => $error->payment_method_type ?? null);
    }

    private static function waitUntilItFails(Story $story, string $refund): void
    {
        $story->inTheFake(fn (StripeFake $fake) => $fake->lastRefund()->fails('expired_or_canceled_card'));
        for ($tries = 0; $tries < 100 && $story->isReal() && $story->stripe->refunds->retrieve($refund)->status !== 'failed'; $tries++) {
            sleep(3); // It takes Stripe two minutes.
        }
    }

    private static function change(Story $story, string $status): void
    {
        $stripe = $story->stripe;
        $customer = $story->customer(null);
        $changes = [
            ['receipt_email' => 'sam@example.com'], ['shipping' => ['name' => 'Sam', 'address' => ['country' => 'GB', 'line1' => '1 High Street']]], ['statement_descriptor_suffix' => 'TEA'], ['transfer_group' => 'tea'],
            ['setup_future_usage' => 'off_session'], ['currency' => 'eur'], ['customer' => $customer], ['amount' => 2100], ['capture_method' => 'manual'], ['payment_method' => 'pm_card_mastercard'], ['payment_method' => ''],
            ['application_fee_amount' => 1], ['description' => 'Tea'], ['payment_method_options' => ['card' => ['request_multicapture' => 'never']]], ['receipt_email' => 'sam@example.com', 'amount' => 2100],
        ];
        foreach ($changes as $change) {
            $payment = match ($status) {
                'declined', 'canceled' => $stripe->paymentIntents->create(['amount' => 2000, 'currency' => 'gbp'] + self::CARDS_ONLY),
                'waiting' => self::pay($story, 'pm_card_threeDSecure2Required', self::WITH_PAGE),
                'held' => self::pay($story, 'pm_card_visa', ['capture_method' => 'manual']),
                default => self::pay($story, 'pm_card_visa'),
            };
            if ($status === 'declined') {
                try {
                    $stripe->paymentIntents->confirm($payment->id, ['payment_method' => 'pm_card_visa_chargeDeclined']);
                } catch (CardException) {
                    // As it should be.
                }
            }
            if ($status === 'canceled') {
                $stripe->paymentIntents->cancel($payment->id);
            }
            $step = implode(' and ', array_map(fn (string $name, mixed $value): string => $value === '' ? "no {$name}" : $name, array_keys($change), $change));
            $story->tell($step, fn () => $stripe->paymentIntents->update($payment->id, $change));
        }
    }

    /** @param  array<string, mixed>  $params */
    private static function pay(Story $story, string $card, array $params = []): PaymentIntent
    {
        return $story->stripe->paymentIntents->create($params + ['amount' => 2000, 'currency' => 'gbp', 'payment_method' => $card, 'confirm' => true] + self::CARDS_ONLY);
    }
}
