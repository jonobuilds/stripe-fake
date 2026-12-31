<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Tests\Contract;

use Closure;
use JonoBuilds\StripeFake\SubscriptionTimes;
use Stripe\StripeClient;

/**
 * Stories about the bank accounts that customers have as sources, and about card tokens, which Stripe no longer saves.
 *
 * Only Stripe's test tokens are sent.
 *
 * @link https://docs.stripe.com/api/customer_bank_accounts
 */
final class SourceStories
{
    private const PRICE = ['currency' => 'usd', 'recurring' => ['interval' => 'month'], 'unit_amount' => 1000, 'product_data' => ['name' => 'stripe-fake contract test']];

    /** @return array<string, Closure(Story): void> */
    public static function all(): array
    {
        return [
            'card tokens for customers' => function (Story $story): void {
                $stripe = $story->stripe;
                $customer = $story->customer(null);
                $story->tell('source', fn () => @$stripe->customers->createSource($customer, ['source' => 'tok_visa']));
                $story->tell('updated customer', fn () => $stripe->customers->update($customer, ['source' => 'tok_visa']));
                $story->tell('new customer', fn () => $stripe->customers->create(['source' => 'tok_visa']));
                $story->tell('declined token', fn () => @$stripe->customers->createSource($customer, ['source' => 'tok_visa_chargeDeclined']));
                $story->tell('customer', fn () => $stripe->customers->retrieve($customer, ['expand' => ['sources']]));
            },
            'save bank accounts as sources' => function (Story $story): void {
                $stripe = $story->stripe;
                $customer = $story->customer();
                $add = fn (string $token): Closure => fn () => @$stripe->customers->createSource($customer, ['source' => $token, 'metadata' => ['a' => 'b']]);
                $first = $story->tell('first', $add('btok_us_verified'))->id;
                $story->pause();
                foreach (['same again' => 'btok_us', 'unknown' => 'btok_nope', 'payment method' => 'pm_card_visa'] as $step => $token) {
                    $story->tell($step, $add($token));
                }
                $second = $story->tell('second', $add('btok_us_verified_noAccount'))->id;
                $story->tell('third', $add('btok_us_verified_accountClosed'));
                $story->tell('without a token', fn () => $stripe->customers->createSource($customer, []));
                $story->tell('for nobody', fn () => $stripe->customers->createSource('cus_nope', ['source' => 'btok_us']));
                $story->tell('all', fn () => $stripe->customers->allSources($customer, ['expand' => ['data.customer']]));
                $story->tell('one', fn () => $stripe->customers->allSources($customer, ['limit' => 1, 'object' => 'bank_account']));
                $story->tell('after the first', fn () => $stripe->customers->allSources($customer, ['starting_after' => $first]));
                $story->tell('after an unknown one', fn () => $stripe->customers->allSources($customer, ['starting_after' => 'ba_nope']));
                $story->tell('cards', fn () => $stripe->customers->allSources($customer, ['object' => 'card']));
                $story->tell('of nobody', fn () => $stripe->customers->allSources('cus_nope'));
                $story->tell('retrieved', fn () => $stripe->customers->retrieveSource($customer, $second, ['expand' => ['customer']]));
                $story->tell('unknown one', fn () => $stripe->customers->retrieveSource($customer, 'ba_nope'));
                $story->tell('customer', fn () => $stripe->customers->retrieve($customer, ['expand' => ['sources', 'default_source']]));
                $story->tell('another default', fn () => $stripe->customers->update($customer, ['default_source' => $second]));
                $story->tell('unknown default', fn () => $stripe->customers->update($customer, ['default_source' => 'ba_nope']));
                $story->tell('no default', fn () => $stripe->customers->update($customer, ['default_source' => '']));
                $story->tell('deleted', fn () => $stripe->customers->deleteSource($customer, $second));
                $story->pause();
                $story->tell('deleted again', fn () => $stripe->customers->deleteSource($customer, $second));
                $story->tell('new default', fn () => $stripe->customers->retrieve($customer, ['expand' => ['default_source']]));
                $story->tell('replaced', fn () => $stripe->customers->update($customer, ['source' => 'btok_us_verified_insufficientFunds']));
                $story->tell('what is left', fn () => $stripe->customers->allSources($customer));
            },
            'change and verify a bank account' => function (Story $story): void {
                $stripe = $story->stripe;
                $customer = $story->customer(null);
                $bank = $story->tell('new', fn () => $stripe->customers->createSource($customer, ['source' => 'btok_us']))->id;
                $story->pause();
                $story->tell('as a payment method', fn () => $stripe->paymentMethods->retrieve($bank));
                $story->tell('changed', fn () => $stripe->customers->updateSource($customer, $bank, ['account_holder_name' => 'Sam', 'account_holder_type' => 'company', 'metadata' => ['c' => 'd']]));
                foreach (['name of a card' => ['name' => 'Sam'], 'unknown type' => ['account_holder_type' => 'nobody'], 'no name' => ['account_holder_name' => '']] as $step => $params) {
                    $story->tell($step, fn () => $stripe->customers->updateSource($customer, $bank, $params));
                }
                $verify = fn (array $params): Closure => fn () => $stripe->customers->verifySource($customer, $bank, $params);
                $story->tell('no amounts', $verify([]));
                $story->tell('one amount', $verify(['amounts' => [32]]));
                $story->tell('no number', $verify(['amounts' => ['x', 45]]));
                $story->tell('wrong amounts', $verify(['amounts' => [1, 2]]));
                $story->tell('right amounts', $verify(['amounts' => [45, 32]]));
                $story->tell('verified again', $verify(['amounts' => [32, 45]]));
                $story->tell('as a verified payment method', fn () => $stripe->paymentMethods->retrieve($bank));
                $story->tell('default', fn () => $stripe->customers->update($customer, ['invoice_settings' => ['default_payment_method' => $bank]]));
                $story->tell('deleted', fn () => $stripe->customers->deleteSource($customer, $bank));
                $story->tell('customer', fn () => $stripe->customers->retrieve($customer));
            },
            'fail to verify a bank account' => function (Story $story): void {
                $customer = $story->customer(null);
                $bank = $story->stripe->customers->createSource($customer, ['source' => 'btok_us'])->id;
                foreach (['first', 'second', 'third'] as $try) {
                    $story->tell($try, fn () => $story->stripe->customers->verifySource($customer, $bank, ['amounts' => [1, 2]]));
                }
                $story->tell('bank account', fn () => $story->stripe->customers->retrieveSource($customer, $bank));
                $story->tell('right amounts', fn () => $story->stripe->customers->verifySource($customer, $bank, ['amounts' => [32, 45]]));
            },
            'make a customer with a source' => function (Story $story): void {
                $stripe = $story->stripe;
                $customer = $story->tell('customer', fn () => $stripe->customers->create(['email' => 'sam@example.com', 'source' => 'btok_us_verified', 'expand' => ['sources']]))->id;
                $story->follow($customer);
                $story->tell('unknown token', fn () => $stripe->customers->create(['source' => 'btok_nope']));
                $story->tell('source and payment method', fn () => $stripe->customers->create(['source' => 'btok_us', 'payment_method' => 'pm_card_visa']));
                $story->tell('default source', fn () => $stripe->customers->create(['default_source' => 'ba_nope']));
                $bank = $stripe->customers->retrieve($customer)->default_source;
                $story->tell('detached', fn () => $stripe->paymentMethods->detach($bank));
            },
            'pay by a bank account that is a source' => function (Story $story): void {
                $stripe = $story->stripe;
                [$customer, $bank] = self::customer($story);
                $pay = fn (array $params): Closure => fn () => $stripe->paymentIntents->create($params + ['amount' => 1000, 'currency' => 'usd', 'customer' => $customer, 'return_url' => 'https://example.com']);
                $story->tell('confirmed at once', $pay(['confirm' => true]));
                $open = $story->tell('open', fn () => $stripe->paymentIntents->create(['amount' => 1000, 'currency' => 'usd', 'customer' => $customer]))->id;
                foreach (['this source' => $bank, 'unknown source' => 'ba_nope'] as $step => $source) {
                    $story->tell("made with {$step}", fn () => $stripe->paymentIntents->create(['amount' => 1000, 'currency' => 'usd', 'customer' => $customer, 'source' => $source]));
                    $story->tell("updated with {$step}", fn () => $stripe->paymentIntents->update($open, ['source' => $source]));
                    $story->tell("confirmed with {$step}", fn () => $stripe->paymentIntents->confirm($open, ['source' => $source, 'return_url' => 'https://example.com']));
                }
                $story->tell('both', fn () => $stripe->paymentIntents->create(['amount' => 1000, 'currency' => 'usd', 'customer' => $customer, 'source' => $bank, 'payment_method' => 'pm_card_visa']));
                $story->tell('confirmed with nothing', fn () => $stripe->paymentIntents->confirm($open, ['return_url' => 'https://example.com']));
                $story->tell('setup', fn () => $stripe->setupIntents->create(['customer' => $customer, 'source' => $bank]));
                $charge = fn (array $params): Closure => fn () => @$stripe->charges->create($params + ['amount' => 1000, 'currency' => 'usd']);
                $story->tell('charge', $charge(['customer' => $customer]));
                $story->tell('charge to the source', $charge(['customer' => $customer, 'source' => $bank]));
                $story->tell('charge to a token', $charge(['source' => 'btok_us_verified']));
                $story->tell('charge to an unknown token', $charge(['source' => 'btok_nope']));
                $story->tell('charge to the token for a customer', $charge(['customer' => $customer, 'source' => 'btok_us_verified']));
                $story->tell('charge in another currency', $charge(['customer' => $customer, 'currency' => 'gbp']));
                $stripe->customers->update($customer, ['source' => 'btok_us']);
                $story->tell('charge to an unverified one', $charge(['customer' => $customer]));
            },
            'invoices for a bank account that is a source' => function (Story $story): void {
                $stripe = $story->stripe;
                [$customer, $bank] = self::customer($story);
                $invoice = self::invoice($stripe, $customer);
                $story->tell('unknown default', fn () => $stripe->invoices->update($invoice, ['default_source' => 'ba_nope']));
                $story->tell('default', fn () => $stripe->invoices->update($invoice, ['default_source' => $bank, 'expand' => ['default_source']]));
                $story->tell('no default', fn () => $stripe->invoices->update($invoice, ['default_source' => '']));
                $story->tell('new one with an empty default', fn () => $stripe->invoices->create(['customer' => $customer, 'default_source' => '']));
                $story->tell('final', fn () => $stripe->invoices->finalizeInvoice($invoice));
                self::payments($story, 'after it is final', $customer);
                $story->tell('unknown source', fn () => $stripe->invoices->pay($invoice, ['source' => 'ba_nope']));
                $story->tell('both', fn () => $stripe->invoices->pay($invoice, ['source' => $bank, 'payment_method' => 'pm_card_visa']));
                $story->tell('paid', fn () => $stripe->invoices->pay($invoice));
                $story->tell('paid with the source', fn () => $stripe->invoices->pay($invoice, ['source' => $bank]));
                $story->tell('invoice', fn () => $stripe->invoices->retrieve($invoice));
                self::payments($story, 'after paying', $customer);
                $draft = self::invoice($stripe, $customer);
                $story->tell('paid as a draft', fn () => $stripe->invoices->pay($draft));
                $story->tell('draft', fn () => $stripe->invoices->retrieve($draft));
                $card = $stripe->paymentMethods->attach('pm_card_visa', ['customer' => $customer])->id;
                $story->tell('paid by card', fn () => $stripe->invoices->pay($invoice, ['payment_method' => $card]));
            },
            'subscriptions for a bank account that is a source' => function (Story $story): void {
                $stripe = $story->stripe;
                [$customer, $bank] = self::customer($story);
                $price = $stripe->prices->create(self::PRICE)->id;
                $start = fn (array $params): Closure => fn () => $stripe->subscriptions->create($params + ['customer' => $customer, 'items' => [['price' => $price]]]);
                $story->tell('error_if_incomplete', $start(['payment_behavior' => 'error_if_incomplete']));
                $story->tell('unknown source', $start(['default_source' => 'ba_nope']));
                $story->tell('empty source', $start(['default_source' => '']));
                $subscription = $story->tell('incomplete', $start(['default_source' => $bank, 'expand' => ['latest_invoice', 'default_source']]))->id;
                self::payments($story, 'payment', $customer);
                $stripe->subscriptions->cancel($subscription);
                $subscription = $story->tell('as a payment method', $start(['default_payment_method' => $bank, 'expand' => ['latest_invoice']]))->id;
                $stripe->subscriptions->cancel($subscription);
                $subscription = $story->tell('default_incomplete', $start(['payment_behavior' => 'default_incomplete', 'expand' => ['latest_invoice']]))->id;
                $stripe->subscriptions->cancel($subscription);
                self::payments($story, 'payments', $customer);
                $card = $stripe->paymentMethods->attach('pm_card_visa', ['customer' => $customer])->id;
                $subscription = $story->tell('with a card first', $start(['default_payment_method' => $card, 'default_source' => $bank]))->id;
                $story->tell('without the card', fn () => $stripe->subscriptions->update($subscription, ['default_payment_method' => '', 'expand' => ['pending_setup_intent']]));
                $story->tell('without both', fn () => $stripe->subscriptions->update($subscription, ['default_source' => '']));
                $story->tell('deleted', fn () => $stripe->customers->deleteSource($customer, $bank));
                $story->tell('subscription', fn () => $stripe->subscriptions->retrieve($subscription));
            },
            'subscriptions for an unverified bank account' => function (Story $story): void {
                $stripe = $story->stripe;
                [$customer, $bank] = self::customer($story, 'btok_us');
                $price = $stripe->prices->create(self::PRICE)->id;
                $start = fn (array $params): Closure => fn () => $stripe->subscriptions->create($params + ['customer' => $customer, 'items' => [['price' => $price]]]);
                $story->tell('error_if_incomplete', $start(['payment_behavior' => 'error_if_incomplete']));
                $story->tell('named', $start(['default_source' => $bank]));
                $story->tell('incomplete', $start(['expand' => ['latest_invoice']]));
                self::payments($story, 'payment', $customer);
            },
            'renew with a bank account that is a source' => function (Story $story): void {
                $stripe = $story->stripe;
                $customer = $story->customer(null, hasClock: true);
                $stripe->customers->createSource($customer, ['source' => 'btok_us_verified']);
                $story->pause();
                $price = $stripe->prices->create(self::PRICE)->id;
                $subscription = $story->tell('trial', fn () => $stripe->subscriptions->create(['customer' => $customer, 'items' => [['price' => $price]], 'trial_period_days' => 3, 'expand' => ['pending_setup_intent']]))->id;
                $story->periodEnds($subscription, fn (SubscriptionTimes $times) => $times->trialEnds());
                $story->tell('after the trial', fn () => $stripe->subscriptions->retrieve($subscription, ['expand' => ['latest_invoice']]));
                self::payments($story, 'payment', $customer);
            },
            'renew with a bank account as a payment method' => function (Story $story): void {
                $stripe = $story->stripe;
                $customer = $story->customer(null, hasClock: true);
                $bank = $stripe->customers->createSource($customer, ['source' => 'btok_us_verified'])->id;
                $story->pause();
                $price = $stripe->prices->create(self::PRICE)->id;
                $subscription = $story->tell('trial', fn () => $stripe->subscriptions->create(['customer' => $customer, 'items' => [['price' => $price]], 'trial_period_days' => 3, 'default_payment_method' => $bank, 'expand' => ['pending_setup_intent']]))->id;
                $story->periodEnds($subscription, fn (SubscriptionTimes $times) => $times->trialEnds());
                $story->tell('after the trial', fn () => $stripe->subscriptions->retrieve($subscription, ['expand' => ['latest_invoice']]));
                self::payments($story, 'payment', $customer);
            },
        ];
    }

    /** @return array{string, string} */
    private static function customer(Story $story, string $token = 'btok_us_verified'): array
    {
        $customer = $story->customer(null);

        $bank = $story->stripe->customers->createSource($customer, ['source' => $token])->id;
        $story->pause();

        return [$customer, $bank];
    }

    private static function invoice(StripeClient $stripe, string $customer): string
    {
        $invoice = $stripe->invoices->create(['customer' => $customer, 'currency' => 'usd'])->id;
        $stripe->invoiceItems->create(['customer' => $customer, 'invoice' => $invoice, 'amount' => 1000, 'currency' => 'usd']);

        return $invoice;
    }

    private static function payments(Story $story, string $step, string $customer): void
    {
        $story->tell($step, fn () => $story->stripe->paymentIntents->all(['customer' => $customer]));
    }
}
