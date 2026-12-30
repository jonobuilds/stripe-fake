<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Tests\Contract;

use Closure;
use Stripe\PaymentIntent;
use Stripe\StripeObject;

/** Stories about cards that an application saves, and charges later when the customer is not there. */
final class SavedCardStories
{
    private const BACK = ['return_url' => 'https://example.com'];

    private const PAGE = ['automatic_payment_methods' => ['enabled' => true, 'allow_redirects' => 'never']];

    /** @return array<string, Closure(Story): void> */
    public static function all(): array
    {
        $plan = ['price_data' => ['currency' => 'usd', 'unit_amount' => 1000, 'recurring' => ['interval' => 'month'], 'product_data' => ['name' => 'Tea']], 'quantity' => 1];
        $mugs = ['price_data' => ['currency' => 'usd', 'unit_amount' => 1000, 'product_data' => ['name' => 'Mug']], 'quantity' => 2];
        $asks = ['payment_method_options' => ['card' => ['request_three_d_secure' => 'any']]];
        // The customer authenticates a card that asks for nothing by itself, or one that the bank declines after that.
        $page = fn (array $params, string $number, ?string $answer, array $expand): Closure => function (Story $story) use ($params, $number, $answer, $expand, $asks): void {
            $sessions = $story->stripe->checkout->sessions;
            $session = $sessions->create($params + $asks + ['customer' => $story->customer(null), 'success_url' => 'https://example.com/thanks']);
            $story->paysOnPage($session, [[$number, $answer === 'declined' ? ($story->isReal() ? 'fail' : null) : $answer]]); // Nobody asks about a card that is declined.
            $done = $story->tell('session', fn () => $sessions->retrieve($session->id, ['expand' => $expand]));
            $story->tell('options', fn () => self::optionsOf($done));
        };

        return [
            'charge a saved card once or again and again without the customer' => function (Story $story): void {
                $story->followCharges();
                $card = self::save($story);
                foreach (['one_off', 'recurring', 'true', 'false', '', 'maybe', '1'] as $kind) {
                    self::pay($story, "'{$kind}' at once", ['payment_method' => $card, 'off_session' => $kind]);
                }
                foreach (['one_off', 'recurring', 'maybe'] as $kind) {
                    $payment = self::pay($story, "before '{$kind}'", ['payment_method' => $card, 'confirm' => null]);
                    $story->tell("'{$kind}' later", fn () => $story->stripe->paymentIntents->confirm($payment->id, ['off_session' => $kind]));
                }
                self::pay($story, 'not confirmed', ['payment_method' => $card, 'confirm' => null, 'off_session' => 'one_off']);
                self::pay($story, 'saved again', ['payment_method' => $card, 'setup_future_usage' => 'off_session', 'off_session' => 'recurring']);
            },
            'charge a saved card that needs the customer or is declined' => function (Story $story): void {
                $story->customer(null);
                foreach (['pm_card_authenticationRequired', 'pm_card_chargeCustomerFail'] as $name) {
                    $card = $story->stripe->paymentMethods->attach($name, ['customer' => $story->customerId()])->id;
                    foreach (['one_off', 'recurring'] as $kind) {
                        self::pay($story, "{$name} {$kind}", ['payment_method' => $card, 'off_session' => $kind]);
                    }
                }
            },
            'ask for 3D Secure with a card whose bank does not' => function (Story $story): void {
                $card = self::save($story);
                foreach (['any', 'challenge', 'automatic'] as $kind) {
                    self::pay($story, "{$kind} with the customer", ['payment_method' => $card] + self::card(['request_three_d_secure' => $kind]));
                    self::pay($story, "{$kind} without the customer", ['payment_method' => $card, 'off_session' => 'true'] + self::card(['request_three_d_secure' => $kind]));
                }
                self::pay($story, 'does not know it', ['payment_method' => 'pm_card_amex_threeDSecureNotSupported'] + self::card(['request_three_d_secure' => 'any']));
                self::pay($story, 'other value', ['payment_method' => $card] + self::card(['request_three_d_secure' => 'always']));
                self::pay($story, 'at once or not at all', ['payment_method' => $card, 'error_on_requires_action' => 'true'] + self::card(['request_three_d_secure' => 'any']));
            },
            'stop asking for 3D Secure' => function (Story $story): void {
                $payments = $story->stripe->paymentIntents;
                $card = self::save($story);
                $asks = ['payment_method' => $card] + self::card(['request_three_d_secure' => 'any']);
                $payment = self::pay($story, 'waits', $asks);
                self::told($story, 'automatic', fn () => $payments->confirm($payment->id, self::BACK + self::card(['request_three_d_secure' => 'automatic'])));
                $payment = self::pay($story, 'waits again', $asks);
                self::told($story, 'changed', fn () => $payments->update($payment->id, self::card(['request_three_d_secure' => 'automatic'])));
                $payment = self::pay($story, 'waits once more', $asks);
                $story->tell('without the customer', fn () => $payments->confirm($payment->id, ['off_session' => 'true']));
            },
            'authenticate a payment because the application wants it' => function (Story $story): void {
                $story->followCharges();
                $story->customer(null);
                foreach (['paid' => 'pm_card_visa', 'declined' => 'pm_card_visa_chargeDeclined', 'without money' => 'pm_card_chargeCustomerFail', 'asked' => 'pm_card_threeDSecureOptional'] as $step => $card) {
                    $payment = self::pay($story, "{$step}: waits", ['payment_method' => $card] + self::BACK + ['capture_method' => 'automatic'] + self::card(['request_three_d_secure' => 'any']));
                    $story->authenticates($payment);
                    $story->tell($step, fn () => $story->stripe->paymentIntents->retrieve($payment->id, ['expand' => ['latest_charge']]));
                }
            },
            'authenticate a saved card because the application wants it' => function (Story $story): void {
                $story->customer(null);
                $setups = $story->stripe->setupIntents;
                foreach (['saved' => 'pm_card_visa', 'declined' => 'pm_card_visa_chargeDeclined', 'declined later' => 'pm_card_chargeCustomerFail', 'asked' => 'pm_card_threeDSecureOptional'] as $step => $card) {
                    $setup = $story->tell("{$step}: waits", fn () => $setups->create(self::BACK + self::PAGE + ['customer' => $story->customerId(), 'payment_method' => $card, 'confirm' => true] + self::card(['request_three_d_secure' => 'any'])));
                    $story->authenticates($setup);
                    $story->tell($step, fn () => $setups->retrieve($setup->id, ['expand' => ['latest_attempt', 'payment_method']]));
                }
            },
            'say for a card alone whether it is saved' => function (Story $story): void {
                $story->customer(null);
                $cards = $story->stripe->paymentMethods;
                foreach ([['off_session', null], ['on_session', null], ['on_session', 'off_session'], ['none', 'off_session'], ['none', null], ['maybe', null], ['', 'off_session']] as [$own, $usage]) {
                    $step = "'{$own}' instead of '{$usage}'";
                    $payment = self::pay($story, $step, ['payment_method' => $cards->create(['type' => 'card', 'card' => ['token' => 'tok_visa']])->id, 'setup_future_usage' => $usage] + self::card(['setup_future_usage' => $own]));
                    if ($payment !== null) {
                        $story->tell("card of {$step}", fn () => $cards->retrieve((string) $payment->payment_method));
                    }
                }
                $card = $story->chooseCard('pm_card_visa');
                foreach (['off_session', 'on_session', 'none'] as $own) {
                    self::pay($story, "{$own} without the customer", ['payment_method' => $card, 'setup_future_usage' => 'off_session', 'off_session' => 'true'] + self::card(['setup_future_usage' => $own]));
                    $payment = self::pay($story, "{$own} before", ['payment_method' => $card, 'confirm' => null] + self::card(['setup_future_usage' => $own]));
                    self::told($story, "{$own} later without the customer", fn () => $story->stripe->paymentIntents->confirm($payment->id, ['off_session' => 'true']));
                }
            },
            'say how a saved card is used' => function (Story $story): void {
                $card = self::save($story);
                foreach (['setup_credential_usage', 'stored_credential_usage'] as $name) {
                    foreach (['recurring', 'unscheduled', 'installment', 'other', ''] as $usage) {
                        self::pay($story, "{$name} '{$usage}'", ['payment_method' => $card, 'off_session' => 'true'] + self::card([$name => $usage]));
                    }
                    self::pay($story, "{$name} with the customer", ['payment_method' => $card] + self::card([$name => 'recurring']));
                    self::pay($story, "{$name} once", ['payment_method' => $card, 'off_session' => 'one_off'] + self::card([$name => 'unscheduled']));
                    self::pay($story, "{$name} not confirmed", ['payment_method' => $card, 'confirm' => null] + self::card([$name => 'recurring']));
                    self::told($story, "{$name} of a setup", fn () => $story->stripe->setupIntents->create(self::PAGE + ['customer' => $story->customerId(), 'payment_method' => $card] + self::card([$name => 'recurring'])));
                }
            },
            'choose the network of a card' => function (Story $story): void {
                $story->customer(null);
                foreach ([['pm_card_visa', 'visa'], ['pm_card_visa', 'mastercard'], ['pm_card_visa', 'other'], ['pm_card_visa', '']] as [$card, $network]) {
                    self::pay($story, "{$card} by '{$network}'", ['payment_method' => $card] + self::card(['network' => $network]));
                }
                foreach ([[], self::card(['network' => 'visa']), self::card(['network' => 'cartes_bancaires'])] as $place => $options) {
                    $payment = self::pay($story, "two networks {$place}", ['payment_method' => 'pm_card_visa_cartesBancaires', 'currency' => 'eur'] + $options);
                    $story->tell("network {$place}", fn () => $story->stripe->charges->retrieve((string) $payment?->latest_charge)->payment_method_details?->card?->network);
                }
                self::pay($story, 'not confirmed', ['payment_method' => 'pm_card_visa', 'confirm' => null] + self::card(['network' => 'visa']));
            },
            'subscribe and always ask for 3D Secure' => function (Story $story) use ($plan, $asks): void {
                $stripe = $story->stripe;
                $customer = $story->customer();
                $price = $stripe->prices->create($plan['price_data'])->id;
                foreach (['' => [], ' without the customer' => ['off_session' => true], ' or not at all' => ['payment_behavior' => 'error_if_incomplete'], ' after a trial' => ['trial_period_days' => 5]] as $step => $params) {
                    $subscription = $story->tell("subscribed{$step}", fn () => $stripe->subscriptions->create($params + ['customer' => $customer, 'items' => [['price' => $price]], 'payment_settings' => $asks, 'expand' => ['latest_invoice', 'pending_setup_intent']]));
                    if ($subscription !== null) {
                        $story->tell("card{$step}", fn () => [$subscription->payment_settings?->payment_method_options?->toArray()['card'], $subscription->latest_invoice->payment_settings->payment_method_options?->toArray()['card']]);
                    }
                }
                $story->tell('payments', fn () => $stripe->paymentIntents->all(['customer' => $customer]));
            },
            'renew a subscription that always asks for 3D Secure' => function (Story $story) use ($plan, $asks): void {
                $stripe = $story->stripe;
                $customer = $story->customer(hasClock: true);
                $price = $stripe->prices->create($plan['price_data'])->id;
                $subscription = $stripe->subscriptions->create(['customer' => $customer, 'items' => [['price' => $price]]])->id;
                $story->tell('changed', fn () => $stripe->subscriptions->update($subscription, ['payment_settings' => $asks]));
                $story->periodEnds($subscription, fn ($simulator) => $simulator->renews());
                $story->tell('renewed', fn () => $stripe->subscriptions->retrieve($subscription, ['expand' => ['latest_invoice']]));
                $story->tell('payments', fn () => $stripe->paymentIntents->all(['customer' => $customer]));
            },
            'Checkout that asks to pay with 3D Secure' => $page(['mode' => 'payment', 'line_items' => [$mugs], 'payment_intent_data' => ['capture_method' => 'automatic']], '4242424242424242', null, ['payment_intent.latest_charge']),
            'Checkout that asks to pay with 3D Secure by a card that knows it' => $page(['mode' => 'payment', 'line_items' => [$mugs], 'payment_intent_data' => ['capture_method' => 'automatic']], '4000000000003055', 'complete', ['payment_intent.latest_charge']),
            'Checkout that asks a declined card for 3D Secure' => $page(['mode' => 'payment', 'line_items' => [$mugs], 'payment_intent_data' => ['capture_method' => 'automatic']], '4000000000000002', 'declined', ['payment_intent']),
            'Checkout that asks to subscribe with 3D Secure' => $page(['mode' => 'subscription', 'line_items' => [$plan]], '4242424242424242', null, ['subscription.latest_invoice']),
            'Checkout that asks to save a card with 3D Secure' => $page(['mode' => 'setup', 'currency' => 'usd'], '4242424242424242', null, ['setup_intent.latest_attempt', 'setup_intent.payment_method']),
            'Checkout that saves only a card' => function (Story $story) use ($mugs): void {
                $stripe = $story->stripe;
                $customer = $story->customer(null);
                foreach (['off_session', 'on_session'] as $usage) {
                    $session = $stripe->checkout->sessions->create(['mode' => 'payment', 'customer' => $customer, 'line_items' => [$mugs], 'success_url' => 'https://example.com/thanks'] + self::card(['setup_future_usage' => $usage]));
                    $story->completes($session->id);
                    $payment = $stripe->checkout->sessions->retrieve($session->id, ['expand' => ['payment_intent']])->payment_intent;
                    $story->tell("payment {$usage}", fn () => $payment);
                    $story->tell("options {$usage}", fn () => self::optionsOf($payment));
                    $story->tell("card {$usage}", fn () => $stripe->paymentMethods->retrieve((string) $payment->payment_method));
                }
            },
            'options for a card that Checkout refuses' => function (Story $story) use ($mugs, $plan): void {
                foreach (['payment' => ['line_items' => [$mugs]], 'subscription' => ['line_items' => [$plan]], 'setup' => ['currency' => 'usd']] as $mode => $params) {
                    foreach ([[], ['setup_future_usage' => 'off_session'], ['setup_future_usage' => 'none'], ['request_three_d_secure' => 'any'], ['request_three_d_secure' => 'always'], ['request_three_d_secure' => ''], ['setup_credential_usage' => 'recurring']] as $card) {
                        self::told($story, "{$mode} ".json_encode($card), fn () => $story->stripe->checkout->sessions->create($params + ['mode' => $mode, 'success_url' => 'https://example.com/thanks'] + ($card === [] ? [] : self::card($card))));
                    }
                }
            },
        ];
    }

    /**
     * @param  array<string, string>  $options
     * @return array<string, mixed>
     */
    private static function card(array $options): array
    {
        return ['payment_method_options' => ['card' => $options]];
    }

    private static function save(Story $story): string
    {
        $story->customer(null);

        return $story->chooseCard('pm_card_visa');
    }

    /** @param  array<string, mixed>  $params */
    private static function pay(Story $story, string $step, array $params): ?PaymentIntent
    {
        return self::told($story, $step, fn () => $story->stripe->paymentIntents->create(array_filter($params + self::PAGE + [
            'amount' => 2000, 'currency' => 'gbp', 'customer' => $story->customerId(), 'confirm' => 'true',
        ], fn (mixed $value): bool => $value !== null)));
    }

    /** With the options of the card, which other stories leave out. */
    private static function told(Story $story, string $step, Closure $call): mixed
    {
        $answer = $story->tell($step, $call);
        if ($answer instanceof StripeObject) {
            $story->tell("{$step}: card", fn () => self::optionsOf($answer));
        }

        return $answer;
    }

    /** @return array<string, mixed>|null */
    private static function optionsOf(StripeObject $of): ?array
    {
        $card = $of->payment_method_options?->toArray()['card'] ?? null;
        is_array($card) && ksort($card);

        return $card;
    }
}
