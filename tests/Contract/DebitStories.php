<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Tests\Contract;

use Closure;
use JonoBuilds\StripeFake\Tests\Version;

/** Stories about direct debits, what they pay for, and methods for which the customer goes to another page. */
final class DebitStories
{
    private const AGREED = ['mandate_data' => ['customer_acceptance' => ['type' => 'offline']]];

    /** @return array<string, string> */
    private const CURRENCIES = ['bacs_debit' => 'gbp', 'sepa_debit' => 'eur', 'us_bank_account' => 'usd'];

    /** @return array<string, list<string>> */
    private static function of(string ...$types): array
    {
        return [Version::isBefore('2026-09-30.endive') ? 'payment_method_types' : 'allowed_payment_method_types' => $types];
    }

    /** @return array<string, Closure(Story): void> */
    public static function all(): array
    {
        return [...self::payments(), ...self::invoices(), ...self::subscriptions(), ...self::pages()];
    }

    /** @return array<string, Closure(Story): void> */
    private static function payments(): array
    {
        $pay = fn (string $type, string $account, bool $pays): Closure => function (Story $story) use ($type, $account, $pays): void {
            if ($type !== 'bacs_debit') { // Stripe makes the charge a moment later then.
                $story->followCharges();
            }
            $stripe = $story->stripe;
            $customer = $story->customer(null);
            $payment = $stripe->paymentIntents->create(['amount' => 2000, 'currency' => self::CURRENCIES[$type], 'customer' => $customer, 'confirm' => true, 'payment_method' => $account] + self::of($type));
            $story->tell('created', fn () => $type === 'bacs_debit' ? $story->soon(fn () => $stripe->paymentIntents->retrieve($payment->id), fn ($payment): bool => $payment->latest_charge !== null) : $payment);
            $story->bankAnswers($payment->id, $pays);
            $story->tell('ended', fn () => $stripe->paymentIntents->retrieve($payment->id));
            $story->tell('its charge', fn () => $stripe->charges->retrieve($stripe->paymentIntents->retrieve($payment->id)->latest_charge));
            if ($pays) {
                $story->tell('refund', fn () => $stripe->refunds->create(['payment_intent' => $payment->id, 'amount' => 500]));
            }
        };
        $save = fn (string $type, string $account): Closure => function (Story $story) use ($type, $account): void {
            $stripe = $story->stripe;
            $customer = $story->customer(null);
            $setup = $story->tell('setup', fn () => $stripe->setupIntents->create(['customer' => $customer, 'confirm' => true, 'payment_method' => $account] + ($type === 'bacs_debit' ? [] : self::AGREED) + self::of($type)));
            $story->tell('saved', fn () => $stripe->paymentMethods->all(['customer' => $customer, 'type' => $type]));
            if ($setup?->status === 'requires_confirmation' || $setup?->status === 'requires_payment_method') {
                $stripe->setupIntents->cancel($setup->id);
            }
        };

        return [
            'direct debit by Bacs' => $pay('bacs_debit', 'pm_bacsDebit_success', true),
            'direct debit by SEPA' => $pay('sepa_debit', 'pm_sepaDebit_success_de', true),
            'direct debit by Bacs that fails' => $pay('bacs_debit', 'pm_bacsDebit_insufficientFunds', false),
            'direct debit by SEPA that fails' => $pay('sepa_debit', 'pm_sepaDebit_failed_fr', false),
            'direct debit in the United States that fails' => $pay('us_bank_account', 'pm_usBankAccount_noAccount', false),
            'account for direct debits by SEPA' => $save('sepa_debit', 'pm_sepaDebit_success_ie'),
            'account for direct debits by Bacs' => $save('bacs_debit', 'pm_bacsDebit_success'),
            'payments on another page' => function (Story $story): void {
                $stripe = $story->stripe;
                foreach (['klarna' => 'gbp', 'ideal' => 'eur', 'bancontact' => 'eur', 'eps' => 'eur', 'revolut_pay' => 'gbp', 'amazon_pay' => 'gbp'] as $type => $currency) {
                    if (Version::isBefore(['revolut_pay' => '2023-10-16', 'amazon_pay' => '2024-04-10'][$type] ?? '2023-08-16')) {
                        continue; // Not in the specification yet.
                    }
                    $id = $story->tell($type, fn () => $stripe->paymentIntents->create(['amount' => 2000, 'currency' => $currency, 'confirm' => true, 'return_url' => 'https://example.com', 'payment_method_data' => ['type' => $type]] + self::of($type)))?->id;
                    if ($id !== null) {
                        $story->tell("{$type} canceled", fn () => $stripe->paymentIntents->cancel($id));
                    }
                }
                $story->tell('manual capture', fn () => $stripe->paymentIntents->create(['amount' => 2000, 'currency' => 'eur', 'capture_method' => 'manual', 'confirm' => true, 'return_url' => 'https://example.com', 'payment_method_data' => ['type' => 'ideal']] + self::of('ideal')));
            },
        ];
    }

    /** The newest payment of a customer. */
    private static function payment(Story $story, string $customer): string
    {
        return $story->stripe->paymentIntents->all(['customer' => $customer, 'limit' => 1])->data[0]->id;
    }

    /** @return array<string, Closure(Story): void> */
    private static function invoices(): array
    {
        $pay = fn (bool $pays): Closure => function (Story $story) use ($pays): void {
            $stripe = $story->stripe;
            $customer = $story->customer($pays ? 'pm_bacsDebit_success' : 'pm_bacsDebit_insufficientFunds');
            $invoice = $stripe->invoices->create(['customer' => $customer, 'currency' => 'gbp', 'auto_advance' => false])->id;
            $stripe->invoiceItems->create(['customer' => $customer, 'invoice' => $invoice, 'amount' => 2000, 'currency' => 'gbp', 'description' => 'Mugs']);
            $stripe->invoices->finalizeInvoice($invoice);
            $story->tell('pay', fn () => $stripe->invoices->pay($invoice));
            $payment = self::payment($story, $customer);
            if ($pays) {
                $story->tell('pay again', fn () => $stripe->invoices->pay($invoice));
                $story->tell('void', fn () => $stripe->invoices->voidInvoice($invoice));
                $story->tell('credit', fn () => $stripe->creditNotes->create(['invoice' => $invoice, 'amount' => 100]));
            }
            $story->bankAnswers($payment, $pays);
            $story->tell('ended', fn () => $stripe->invoices->retrieve($invoice));
        };

        return ['invoice by direct debit' => $pay(true), 'invoice by direct debit that fails' => $pay(false)];
    }

    /** @return array<string, Closure(Story): void> */
    private static function subscriptions(): array
    {
        $look = function (Story $story, string $step, string $id): void {
            $story->tell($step, fn () => $story->stripe->subscriptions->retrieve($id, ['expand' => ['latest_invoice']]));
        };
        $subscribe = fn (bool $pays, array $extra = []): Closure => function (Story $story) use ($pays, $extra, $look): void {
            $customer = $story->customer($pays ? 'pm_bacsDebit_success' : 'pm_bacsDebit_insufficientFunds');
            $id = $story->tell('subscribed', fn () => $story->stripe->subscriptions->create($extra + ['customer' => $customer, 'items' => [['price' => SubscriptionScenarios::price($story->stripe)]], 'expand' => ['latest_invoice']]))->id;
            $story->bankAnswers(self::payment($story, $customer), $pays);
            $look($story, 'ended', $id);
            $story->tell('customer', fn () => $story->stripe->customers->retrieve($customer));
        };
        $change = fn (array $extra): Closure => function (Story $story) use ($extra, $look): void {
            $customer = $story->customer('pm_bacsDebit_success');
            $subscription = $story->stripe->subscriptions->create(['customer' => $customer, 'items' => [['price' => SubscriptionScenarios::price($story->stripe)]]]);
            $story->bankAnswers(self::payment($story, $customer));
            $story->tell('changed', fn () => $story->stripe->subscriptions->update($subscription->id, $extra + ['items' => [['id' => $subscription->items->data[0]->id, 'quantity' => 3]], 'proration_behavior' => 'always_invoice']));
            $story->bankAnswers(self::payment($story, $customer));
            $look($story, 'ended', $subscription->id);
        };
        $try = fn (string $account, string $currency): Closure => function (Story $story) use ($account, $currency, $look): void {
            $customer = $story->customer(null);
            $method = $story->stripe->paymentMethods->attach($account, ['customer' => $customer])->id;
            $id = $story->tell('trial', fn () => $story->stripe->subscriptions->create(['customer' => $customer, 'default_payment_method' => $method, 'trial_period_days' => 7, 'items' => [['price' => SubscriptionScenarios::price($story->stripe, ['currency' => $currency])]]]))->id;
            $look($story, 'now', $id);
        };

        return [
            'subscription by direct debit' => $subscribe(true),
            'subscription by direct debit that fails' => $subscribe(false),
            'subscription by direct debit or not at all' => $subscribe(true, ['payment_behavior' => 'error_if_incomplete']),
            'subscription that waits for a direct debit' => function (Story $story) use ($look): void {
                $stripe = $story->stripe;
                $customer = $story->customer(null);
                $method = $stripe->paymentMethods->attach('pm_bacsDebit_success', ['customer' => $customer])->id;
                $id = $story->tell('subscribed', fn () => $stripe->subscriptions->create(['customer' => $customer, 'items' => [['price' => SubscriptionScenarios::price($stripe)]], 'payment_behavior' => 'default_incomplete', 'payment_settings' => ['payment_method_types' => ['card', 'bacs_debit'], 'save_default_payment_method' => 'on_subscription']]))->id;
                $payment = self::payment($story, $customer);
                $story->tell('confirmed', fn () => $stripe->paymentIntents->confirm($payment, ['payment_method' => $method]));
                $look($story, 'begins', $id);
                $story->bankAnswers($payment);
                $look($story, 'ended', $id);
            },
            'subscription that renews by direct debit' => function (Story $story): void {
                $customer = $story->customer('pm_bacsDebit_success', hasClock: true);
                $id = $story->stripe->subscriptions->create(['customer' => $customer, 'items' => [['price' => SubscriptionScenarios::price($story->stripe)]]])->id;
                $story->bankAnswers(self::payment($story, $customer));
                $story->periodEnds($id, fn ($times) => $times->renews());
                $story->bankAnswers(self::payment($story, $customer));
                $story->tell('renewed', fn () => $story->stripe->subscriptions->retrieve($id));
                $story->tell('its invoice', fn () => $story->stripe->invoices->all(['customer' => $customer])->data[0]->status);
            },
            'change by direct debit' => $change([]),
            'change by direct debit or not at all' => $change(['payment_behavior' => 'error_if_incomplete']),
            'trial with Bacs' => $try('pm_bacsDebit_success', 'gbp'),
            'trial with SEPA' => $try('pm_sepaDebit_success_de', 'eur'),
            'trial with a bank account in the United States' => $try('pm_usBankAccount_success', 'usd'),
            'mistakes with direct debits' => function (Story $story): void {
                $stripe = $story->stripe;
                $customer = $story->customer(null);
                $euro = $stripe->paymentMethods->attach('pm_sepaDebit_success_de', ['customer' => $customer])->id;
                $pound = $stripe->paymentMethods->attach('pm_bacsDebit_success', ['customer' => $customer])->id;
                $plan = ['customer' => $customer, 'items' => [['price' => SubscriptionScenarios::price($stripe)]]];
                $story->tell('another currency', fn () => $stripe->subscriptions->create(['default_payment_method' => $euro] + $plan));
                $story->tell('another type', fn () => $stripe->subscriptions->create(['default_payment_method' => $pound, 'payment_settings' => ['payment_method_types' => ['card']]] + $plan));
                $subscription = $stripe->subscriptions->create(['default_payment_method' => $pound] + $plan);
                $story->bankAnswers(self::payment($story, $customer));
                $story->tell('a change that waits', fn () => $stripe->subscriptions->update($subscription->id, ['items' => [['id' => $subscription->items->data[0]->id, 'quantity' => 3]], 'proration_behavior' => 'always_invoice', 'payment_behavior' => 'pending_if_incomplete']));
            },
        ];
    }

    /** @return array<string, Closure(Story): void> */
    private static function pages(): array
    {
        $open = fn (string $mode, bool $pays): Closure => function (Story $story) use ($mode, $pays): void {
            $stripe = $story->stripe;
            $customer = $story->customer(null);
            $line = $mode === 'subscription' ? ['price' => SubscriptionScenarios::price($stripe)] : ['price_data' => ['currency' => 'gbp', 'unit_amount' => 1000, 'product_data' => ['name' => 'stripe-fake contract test']]];
            $session = $stripe->checkout->sessions->create(['mode' => $mode, 'customer' => $customer, 'success_url' => 'https://example.com'] + ($mode === 'setup' ? [] : ['line_items' => [$line + ['quantity' => 1]]]) + self::of('bacs_debit'))->id;
            $story->completesFromBank($session, $pays ? 'pm_bacsDebit_success' : 'pm_bacsDebit_insufficientFunds', $mode === 'setup' ? null : $stripe->checkout->sessions->retrieve($session)->amount_total);
            $story->tell('completed', fn () => $story->soon(fn () => $stripe->checkout->sessions->retrieve($session, $mode === 'subscription' ? ['expand' => ['subscription', 'invoice']] : []), fn ($session): bool => $session->status === 'complete' && ($mode !== 'subscription' || ($session->invoice?->attempted && (! Version::isBefore('2025-03-31.basil') || $session->invoice->attempt_count === 1)))));
            if ($mode !== 'setup') {
                $story->bankAnswers(self::payment($story, $customer), $pays);
                $story->tell('ended', fn () => $stripe->checkout->sessions->retrieve($session));
            }
        };

        return [
            'checkout by direct debit' => $open('payment', true),
            'checkout by direct debit that fails' => $open('payment', false),
            'checkout for a subscription by direct debit' => $open('subscription', true),
            'checkout for a subscription by direct debit that fails' => $open('subscription', false),
            'checkout to save a bank account' => $open('setup', true),
        ];
    }
}
