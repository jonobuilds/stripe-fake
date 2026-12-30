<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Tests\Contract;

use Closure;
use JonoBuilds\StripeFake\Tests\Version;
use Stripe\PaymentIntent;

/**
 * Stories about payment methods that only an account in one country has. Each country has a sandbox of its own, whose key is in STRIPE_SANDBOX_JP_TEST_KEY and so on.
 *
 * @link https://docs.stripe.com/sandboxes
 */
final class CountryStories
{
    private const NAME = 'stripe-fake contract test';

    private const AGREED = ['mandate_data' => ['customer_acceptance' => ['type' => 'offline']]];

    private const ONLINE = ['mandate_data' => ['customer_acceptance' => ['type' => 'online', 'online' => ['ip_address' => '127.0.0.1', 'user_agent' => 'stripe-fake']]]];

    private const ADDRESSES = [
        'JP' => ['line1' => '1-1 Marunouchi', 'city' => 'Chiyoda-ku', 'state' => 'Tokyo', 'postal_code' => '100-0005', 'country' => 'JP'],
        'SG' => ['line1' => '1 Raffles Place', 'city' => 'Singapore', 'postal_code' => '048616', 'country' => 'SG'],
        'AU' => ['line1' => '1 Martin Place', 'city' => 'Sydney', 'state' => 'NSW', 'postal_code' => '2000', 'country' => 'AU'],
        'FR' => ['line1' => '1 Rue de Rivoli', 'city' => 'Paris', 'postal_code' => '75001', 'country' => 'FR'],
    ];

    /** @return array<string, Closure(Story): void> */
    public static function all(): array
    {
        return array_merge(...array_values(self::byCountry()));
    }

    /** @return array<string, array<string, Closure(Story): void>> */
    public static function byCountry(): array
    {
        return [
            'JP' => [...self::pages('JP', ['paypay' => ['jpy', '2026-10-28.endive']]), ...self::konbini(), ...self::yen()],
            'SG' => self::pages('SG', ['grabpay' => ['sgd', '2023-08-16'], 'paynow' => ['sgd', '2023-08-16']]),
            'AU' => [...self::becs(), ...(Version::isBefore('2026-02-25.clover') ? [] : self::payTo())],
            'FR' => self::pages('FR', ['alma' => ['eur', '2025-02-24.acacia'], 'billie' => ['eur', '2025-08-27.basil'], 'mobilepay' => ['dkk', '2023-10-16']]),
        ];
    }

    /** @return array<string, list<string>> */
    private static function of(string ...$types): array
    {
        return [Version::isBefore('2026-09-30.endive') ? 'payment_method_types' : 'allowed_payment_method_types' => $types];
    }

    /**
     * @param  array<string, mixed>  $details
     * @return array<string, mixed>
     */
    private static function data(string $type, string $country, array $details = []): array
    {
        return ['confirm' => true, 'return_url' => 'https://example.com', 'payment_method_data' => ['type' => $type, 'billing_details' => $details + ['name' => 'Sam Smith', 'email' => 'sam@example.com', 'address' => self::ADDRESSES[$country]]]] + self::of($type);
    }

    /**
     * Payment methods whose test page approves or refuses.
     *
     * @param  array<string, array{string, string}>  $types  The currency, and the first API version whose specification has it.
     * @return array<string, Closure(Story): void>
     */
    private static function pages(string $country, array $types): array
    {
        $stories = [];
        foreach ($types as $type => [$currency, $since]) {
            if (Version::isBefore($since)) {
                continue;
            }
            foreach (['approved' => true, 'refused' => false] as $name => $approves) {
                $stories["payment by {$type} that was {$name}"] = function (Story $story) use ($type, $currency, $country, $approves): void {
                    $stripe = $story->stripe;
                    $payment = $story->tell('waits', fn () => $stripe->paymentIntents->create(['amount' => 60000, 'currency' => $currency, 'capture_method' => 'automatic'] + self::data($type, $country)));
                    $story->answersPage($payment, $approves);
                    $story->tell('answered', fn () => $stripe->paymentIntents->retrieve($payment->id, ['expand' => ['latest_charge']]));
                    if ($approves) {
                        $refund = $story->tell('refunded', fn () => $stripe->refunds->create(['payment_intent' => $payment->id, 'amount' => 500]));
                        if ($refund !== null) {
                            $story->tell('arrived', fn () => $story->refundArrives($refund));
                        }
                    } else {
                        $story->tell('canceled', fn () => $stripe->paymentIntents->cancel($payment->id));
                    }
                };
            }
            $stories["money that is held by {$type}"] = function (Story $story) use ($type, $currency, $country): void {
                $stripe = $story->stripe;
                $payment = $story->tell('waits', fn () => $stripe->paymentIntents->create(['amount' => 60000, 'currency' => $currency, 'capture_method' => 'manual'] + self::data($type, $country)));
                if ($payment === null) {
                    return;
                }
                $story->answersPage($payment);
                $story->tell('on hold', fn () => $stripe->paymentIntents->retrieve($payment->id, ['expand' => ['latest_charge']]));
                $story->tell('captured', fn () => $stripe->paymentIntents->capture($payment->id, ['amount_to_capture' => 50000, 'expand' => ['latest_charge']]));
            };
            $stories["{$type} in other ways"] = function (Story $story) use ($type, $currency, $country): void {
                $stripe = $story->stripe;
                $data = ['amount' => 60000, 'currency' => $currency] + self::data($type, $country);
                $story->tell('another currency', fn () => $stripe->paymentIntents->create(['currency' => 'usd'] + $data));
                $story->tell('nowhere to return to', fn () => $stripe->paymentIntents->create(array_diff_key($data, ['return_url' => 1])));
                $payment = $story->tell('no details', fn () => $stripe->paymentIntents->create(['payment_method_data' => ['type' => $type]] + $data));
                if ($payment !== null) {
                    $story->tell('another amount', fn () => $stripe->paymentIntents->update($payment->id, ['amount' => 70000]));
                    $story->tell('canceled', fn () => $stripe->paymentIntents->cancel($payment->id));
                }
                $customer = $story->customer(null);
                $story->tell('saved', fn () => $stripe->setupIntents->create(['customer' => $customer] + self::data($type, $country) + self::AGREED));
                $story->tell('saved with a payment', fn () => $stripe->paymentIntents->create(['customer' => $customer, 'setup_future_usage' => 'off_session'] + $data));
                $method = $story->tell('made', fn () => $stripe->paymentMethods->create(['type' => $type]))?->id;
                $story->tell('attached', fn () => $stripe->paymentMethods->attach($method, ['customer' => $customer]));
            };
        }

        return $stories;
    }

    /**
     * The day in Japan on which it ends, whatever the time at which the story is told, and which of its numbers there are.
     *
     * @return array<string, mixed>
     */
    private static function voucher(PaymentIntent $payment): array
    {
        $details = $payment->next_action->konbini_display_details;
        $day = fn (int $time): int => intdiv($time + 9 * 3600, 86400);

        return [
            'status' => $payment->status,
            'ends' => $day($details->expires_at) - $day($payment->created).' days later'.(isset($payment->payment_method_options->konbini->expires_at) ? '' : gmdate(' H:i:s', $details->expires_at + 9 * 3600)),
            'stores' => array_map(fn (array $store): array => ['payment_code' => $store['payment_code'], 'digits' => strlen($store['confirmation_number'])], $details->stores->toArray()),
            'options' => array_diff_key($payment->payment_method_options->konbini->toArray(), ['expires_at' => 1]),
        ];
    }

    /** @return array<string, Closure(Story): void> */
    private static function konbini(): array
    {
        $data = fn (string $who = 'sam', array $options = []): array => ['amount' => 6000, 'currency' => 'jpy', 'capture_method' => 'automatic'] + ($options === [] ? [] : ['payment_method_options' => ['konbini' => $options]]) + self::data('konbini', 'JP', ['email' => "{$who}@example.com"]);
        $pay = fn (bool $pays): Closure => function (Story $story) use ($pays, $data): void {
            $stripe = $story->stripe;
            $payment = $stripe->paymentIntents->create($data($pays ? 'succeed_immediately' : 'expire_immediately'));
            $story->paysElsewhere($payment, $pays);
            $story->tell('answered', fn () => $stripe->paymentIntents->retrieve($payment->id, ['expand' => ['latest_charge']]));
            if ($pays) {
                return; // Stripe sends the customer an email before a refund, which a sandbox may only do to its owner.
            }
            $story->tell('canceled', fn () => $stripe->paymentIntents->cancel($payment->id));
        };

        return [
            'payment by konbini that was paid' => $pay(true),
            'payment by konbini that nobody paid' => $pay(false),
            'konbini in other ways' => function (Story $story) use ($data): void {
                $stripe = $story->stripe;
                $of = $stripe->paymentIntents;
                $payment = $of->create($data());
                $story->tell('waits', fn () => self::voucher($payment));
                $story->tell('another amount', fn () => $of->update($payment->id, ['amount' => 7000]));
                $story->tell('another description', fn () => $of->update($payment->id, ['description' => 'Mugs']));
                $story->tell('canceled', fn () => $of->cancel($payment->id));
                $wanted = [
                    'five days' => ['expires_after_days' => 5], 'today' => ['expires_after_days' => 0], 'too many days' => ['expires_after_days' => 61], 'a time' => ['expires_at' => $story->start + 3 * 86400], 'too soon' => ['expires_at' => $story->start + 60],
                    'too late' => ['expires_at' => $story->start + 70 * 86400], 'both' => ['expires_after_days' => 5, 'expires_at' => $story->start + 3 * 86400],
                    'a number' => ['confirmation_number' => '09012345678'], 'letters' => ['confirmation_number' => 'abc'], 'a short number' => ['confirmation_number' => '123'],
                    'a description' => ['product_description' => 'マグ'], 'a description in English' => ['product_description' => 'Mugs'], 'a long description' => ['product_description' => str_repeat('マ', 23)],
                ];
                foreach ($wanted as $name => $options) {
                    $story->tell($name, fn () => self::voucher($of->create($data('sam', $options))));
                }
                $story->tell('no name', fn () => $of->create(['payment_method_data' => ['type' => 'konbini', 'billing_details' => ['email' => 'sam@example.com']]] + $data()));
                $story->tell('no address for mail', fn () => $of->create(['payment_method_data' => ['type' => 'konbini', 'billing_details' => ['name' => 'Sam']]] + $data()));
                $story->tell('too little', fn () => $of->create(['amount' => 119] + $data()));
                $story->tell('too much', fn () => $of->create(['amount' => 300001] + $data()));
                $story->tell('another currency', fn () => $of->create(['currency' => 'usd'] + $data()));
                $story->tell('money on hold', fn () => $of->create(['capture_method' => 'manual'] + $data()));
                $customer = $story->customer(null);
                $story->tell('saved', fn () => $stripe->setupIntents->create(['customer' => $customer] + self::data('konbini', 'JP') + self::AGREED));
                $story->tell('made', fn () => $stripe->paymentMethods->create(['type' => 'konbini']));
                $method = $stripe->paymentMethods->create(['type' => 'konbini', 'billing_details' => ['name' => 'Sam', 'email' => 'sam@example.com']])->id;
                $story->tell('attached', fn () => $stripe->paymentMethods->attach($method, ['customer' => $customer]));
            },
        ];
    }

    /** @return array<string, Closure(Story): void> */
    private static function yen(): array
    {
        $options = ['payment_method_options' => ['customer_balance' => ['funding_type' => 'bank_transfer', 'bank_transfer' => ['type' => 'jp_bank_transfer']]]];
        $wait = fn (Story $story, string $customer, int $amount = 6000) => $story->stripe->paymentIntents->create(['amount' => $amount, 'currency' => 'jpy', 'customer' => $customer, 'capture_method' => 'automatic', 'confirm' => true, 'payment_method_data' => ['type' => 'customer_balance']] + $options + self::of('customer_balance'));
        $fund = function (Story $story, string $customer, int $amount) {
            $made = $story->stripe->testHelpers->customers->fundCashBalance($customer, ['amount' => $amount, 'currency' => 'jpy']);
            $story->isReal() && sleep(14); // Stripe uses yen some seconds later.

            return $made;
        };
        $left = fn (Story $story, $payment): string => $story->stripe->paymentIntents->retrieve($payment->id)->status.' '.($story->stripe->paymentIntents->retrieve($payment->id)->next_action?->display_bank_transfer_instructions?->amount_remaining ?? 0);

        return [
            'bank transfer in yen' => function (Story $story) use ($wait, $fund, $options): void {
                $stripe = $story->stripe;
                $customer = $story->customer(null);
                $story->tell('instructions', fn () => $stripe->customers->createFundingInstructions($customer, ['funding_type' => 'bank_transfer', 'currency' => 'jpy', 'bank_transfer' => ['type' => 'jp_bank_transfer']]));
                $payment = $story->tell('waits', fn () => $wait($story, $customer));
                $story->tell('a part', fn () => $fund($story, $customer, 1000));
                $story->tell('partly there', fn () => $stripe->paymentIntents->retrieve($payment->id));
                $story->tell('more than the rest', fn () => $fund($story, $customer, 7000));
                $story->tell('there', fn () => $stripe->paymentIntents->retrieve($payment->id, ['expand' => ['latest_charge']]));
                $story->tell('cash', fn () => $stripe->customers->retrieveCashBalance($customer));
                $story->tell('transactions', fn () => $stripe->customers->allCashBalanceTransactions($customer));
                $story->tell('paid from the cash', fn () => $wait($story, $customer, 2000));
                $story->tell('without the type', fn () => $stripe->paymentIntents->create(['amount' => 6000, 'currency' => 'jpy', 'customer' => $customer, 'confirm' => true, 'payment_method_data' => ['type' => 'customer_balance']] + self::of('customer_balance')));
                $story->tell('of another country', fn () => $stripe->paymentIntents->create(['amount' => 6000, 'currency' => 'jpy', 'customer' => $customer, 'confirm' => true, 'payment_method_data' => ['type' => 'customer_balance'], 'payment_method_options' => ['customer_balance' => ['funding_type' => 'bank_transfer', 'bank_transfer' => ['type' => 'gb_bank_transfer']]]] + $options + self::of('customer_balance')));
            },
            'bank transfer in yen that several payments wait for' => function (Story $story) use ($wait, $fund, $left): void {
                $customer = $story->customer(null);
                // Confirmed in another order than they were made.
                $first = $story->stripe->paymentIntents->create(['amount' => 3000, 'currency' => 'jpy', 'customer' => $customer] + self::of('customer_balance'));
                self::secondsPass($story);
                $second = $wait($story, $customer, 5000);
                self::secondsPass($story);
                $first = $story->stripe->paymentIntents->confirm($first->id, ['payment_method_data' => ['type' => 'customer_balance'], 'payment_method_options' => ['customer_balance' => ['funding_type' => 'bank_transfer', 'bank_transfer' => ['type' => 'jp_bank_transfer']]]]);
                self::secondsPass($story);
                $third = $wait($story, $customer, 4000);
                foreach ([1000, 4000, 7000, 2000] as $step => $amount) {
                    $fund($story, $customer, $amount);
                    $story->tell("after transfer {$step}", fn () => array_map(fn ($payment): string => $left($story, $payment), [$first, $second, $third]));
                }
            },
            'invoices and payments that wait for yen' => function (Story $story) use ($wait, $fund, $left, $options): void {
                $stripe = $story->stripe;
                $customer = $story->customer(null);
                $invoice = function (int $amount, int $days) use ($stripe, $customer, $options, $story) {
                    $made = $stripe->invoices->create(['customer' => $customer, 'currency' => 'jpy', 'collection_method' => 'send_invoice', 'days_until_due' => $days, 'auto_advance' => false, 'payment_settings' => ['payment_method_types' => ['customer_balance']] + $options])->id;
                    $stripe->invoiceItems->create(['customer' => $customer, 'invoice' => $made, 'amount' => $amount, 'currency' => 'jpy']);
                    self::secondsPass($story);

                    return $stripe->invoices->finalizeInvoice($made)->id;
                };
                $payment = $wait($story, $customer, 5000);
                $late = $invoice(3000, 30);
                $soon = $invoice(4000, 5);
                foreach ([3500, 4500, 1000, 3000] as $step => $amount) {
                    $fund($story, $customer, $amount);
                    $story->tell("after transfer {$step}", fn () => [$left($story, $payment), $stripe->invoices->retrieve($late)->status, $stripe->invoices->retrieve($soon)->status, $stripe->customers->retrieveCashBalance($customer)->available?->toArray()]);
                }
            },
        ];
    }

    /** @return array<string, Closure(Story): void> */
    private static function becs(): array
    {
        $data = fn (string $customer, string $account): array => ['amount' => 6000, 'currency' => 'aud', 'customer' => $customer, 'confirm' => true, 'payment_method' => $account] + self::of('au_becs_debit');
        $pay = fn (string $account, bool $pays): Closure => function (Story $story) use ($account, $pays, $data): void {
            $story->followCharges();
            $stripe = $story->stripe;
            $customer = $story->customer(null);
            $payment = $story->tell('created', fn () => $stripe->paymentIntents->create($data($customer, $account) + self::AGREED));
            $story->bankAnswers($payment->id, $pays);
            $story->tell('ended', fn () => $stripe->paymentIntents->retrieve($payment->id, ['expand' => ['latest_charge']]));
            if ($pays) {
                $refund = $story->tell('refunded', fn () => $stripe->refunds->create(['payment_intent' => $payment->id, 'amount' => 500]));
                $refund === null || $story->tell('arrived', fn () => $story->refundArrives($refund));
            }
        };
        $stories = ['direct debit in Australia' => $pay('pm_auBecsDebit_success', true)];
        foreach (['accountClosed', 'debitNotAuthorized', 'noAccount', 'referToCustomer'] as $problem) {
            $stories["direct debit in Australia that fails with {$problem}"] = $pay("pm_auBecsDebit_{$problem}", false);
        }

        return $stories + [
            'direct debits in Australia that Stripe refuses' => function (Story $story) use ($data): void {
                $stripe = $story->stripe;
                $customer = $story->customer(null);
                $story->tell('no mandate', fn () => $stripe->paymentIntents->create($data($customer, 'pm_auBecsDebit_success')));
                foreach (['exceedsTransactionLimit', 'exceedsWeeklyLimit'] as $account) {
                    $story->tell($account, fn () => $stripe->paymentIntents->create($data($customer, "pm_auBecsDebit_{$account}") + self::AGREED));
                    $story->tell("{$account}, its charge", fn () => $stripe->charges->all(['customer' => $customer, 'limit' => 1])->data[0]);
                }
                $story->tell('another currency', fn () => $stripe->paymentIntents->create(['currency' => 'usd'] + $data($customer, 'pm_auBecsDebit_success') + self::AGREED));
                $story->tell('money on hold', fn () => $stripe->paymentIntents->create(['capture_method' => 'manual'] + $data($customer, 'pm_auBecsDebit_success') + self::AGREED));
            },
            'account for direct debits in Australia' => function (Story $story) use ($data): void {
                $stripe = $story->stripe;
                $customer = $story->customer(null, hasClock: true);
                $story->tell('no mandate', fn () => $stripe->setupIntents->create(['customer' => $customer, 'confirm' => true, 'payment_method' => 'pm_auBecsDebit_success'] + self::of('au_becs_debit')));
                $setup = $story->tell('setup', fn () => $stripe->setupIntents->create(['customer' => $customer, 'confirm' => true, 'payment_method' => 'pm_auBecsDebit_success', 'expand' => ['latest_attempt']] + self::of('au_becs_debit') + self::AGREED));
                $story->tell('saved', fn () => $stripe->paymentMethods->retrieve($setup->payment_method));
                $story->tell('its mandate', fn () => $stripe->mandates->retrieve($setup->mandate));
                $payment = $story->tell('later', fn () => $stripe->paymentIntents->create(['off_session' => true] + $data($customer, $setup->payment_method)));
                $payment === null || $story->bankAnswers($payment->id);
                $price = $stripe->prices->create(['currency' => 'aud', 'unit_amount' => 6000, 'recurring' => ['interval' => 'month'], 'product_data' => ['name' => self::NAME]])->id;
                $subscription = $story->tell('subscribed', fn () => $stripe->subscriptions->create(['customer' => $customer, 'default_payment_method' => $setup->payment_method, 'items' => [['price' => $price]]]));
                $story->bankAnswers(DebitStories::payment($story, $customer));
                $story->tell('paid', fn () => $stripe->subscriptions->retrieve($subscription->id, ['expand' => ['latest_invoice']]));
                $story->periodEnds($subscription->id, fn ($times) => $times->renews());
                $story->bankAnswers(DebitStories::payment($story, $customer));
                $story->tell('renewed', fn () => $stripe->subscriptions->retrieve($subscription->id));
                $story->tell('its invoice', fn () => $stripe->invoices->all(['customer' => $customer])->data[0]->status);
            },
            'direct debit in Australia that is disputed' => function (Story $story) use ($data): void {
                $stripe = $story->stripe;
                $customer = $story->customer(null);
                $payment = $stripe->paymentIntents->create($data($customer, 'pm_auBecsDebit_dispute') + self::AGREED);
                $story->bankAnswers($payment->id);
                $story->isReal() && sleep(30); // It comes some time after the money.
                $story->tell('dispute', fn () => $story->soon(fn () => $stripe->disputes->all(['payment_intent' => $payment->id]), fn ($all): bool => $all->data !== []));
                $story->tell('its charge', fn () => $stripe->paymentIntents->retrieve($payment->id, ['expand' => ['latest_charge']]));
            },
        ];
    }

    /** @return array<string, Closure(Story): void> */
    private static function payTo(): array
    {
        $who = fn (string $does): array => array_replace_recursive(self::data('payto', 'AU'), ['payment_method_data' => ['payto' => ['pay_id' => "sam+{$does}@example.com"]]]);
        $stories = [];
        foreach (['succeed' => true, 'decline' => false, 'expire' => false, 'insufficient_funds' => false, 'agreement_type_not_supported' => false] as $does => $pays) {
            $stories["payment by payto: {$does}"] = function (Story $story) use ($does, $pays, $who): void {
                $stripe = $story->stripe;
                $payment = $story->tell('waits', fn () => $stripe->paymentIntents->create(['amount' => 6000, 'currency' => 'aud', 'capture_method' => 'automatic'] + $who($does)));
                $story->paysElsewhere($payment, $pays);
                $story->tell('answered', fn () => $stripe->paymentIntents->retrieve($payment->id, ['expand' => ['latest_charge']]));
                if ($pays) {
                    $refund = $story->tell('refunded', fn () => $stripe->refunds->create(['payment_intent' => $payment->id, 'amount' => 500]));
                    $refund === null || $story->tell('arrived', fn () => $story->refundArrives($refund));
                } else {
                    $story->tell('canceled', fn () => $stripe->paymentIntents->cancel($payment->id));
                }
            };
        }

        $agree = fn (array $wanted = []): array => self::ONLINE + ['payment_method_options' => ['payto' => ['mandate_options' => $wanted + ['amount' => 10000, 'purpose' => 'retail']]]];
        $later = fn (string $customer, ?string $method, int $amount): array => ['amount' => $amount, 'currency' => 'aud', 'customer' => $customer, 'capture_method' => 'automatic', 'confirm' => true, 'off_session' => true, 'payment_method' => $method] + self::of('payto');

        return $stories + [
            'payto that was saved' => function (Story $story) use ($who, $agree, $later): void {
                $stripe = $story->stripe;
                $customer = $story->customer(null, hasClock: true);
                $setup = $story->tell('waits', fn () => $stripe->setupIntents->create(['customer' => $customer] + $who('succeed') + $agree()));
                self::setupEnds($story, $setup->id);
                $story->tell('answered', fn () => $stripe->setupIntents->retrieve($setup->id, ['expand' => ['latest_attempt']]));
                $story->tell('saved', fn () => $stripe->paymentMethods->retrieve($setup->payment_method));
                $story->tell('its mandate', fn () => $stripe->mandates->retrieve($stripe->setupIntents->retrieve($setup->id)->mandate));
                $payment = $story->tell('later', fn () => $stripe->paymentIntents->create($later($customer, $setup->payment_method, 6000)));
                if ($payment !== null) {
                    $story->bankAnswers($payment->id);
                    $story->tell('later, paid', fn () => $stripe->paymentIntents->retrieve($payment->id, ['expand' => ['latest_charge']]));
                }
                $story->tell('too much', fn () => $stripe->paymentIntents->create($later($customer, $setup->payment_method, 10001)));
                $price = $stripe->prices->create(['currency' => 'aud', 'unit_amount' => 6000, 'recurring' => ['interval' => 'month'], 'product_data' => ['name' => self::NAME]])->id;
                $subscription = $story->tell('subscribed', fn () => $stripe->subscriptions->create(['customer' => $customer, 'default_payment_method' => $setup->payment_method, 'items' => [['price' => $price]]]));
                $story->paysElsewhere($stripe->paymentIntents->retrieve(DebitStories::payment($story, $customer)));
                $story->tell('paid', fn () => $stripe->subscriptions->retrieve($subscription->id, ['expand' => ['latest_invoice']]));
                $story->periodEnds($subscription->id, fn ($times) => $times->renews());
                $story->bankAnswers(DebitStories::payment($story, $customer));
                $story->tell('renewed', fn () => $stripe->subscriptions->retrieve($subscription->id));
                $story->tell('its invoice', fn () => $stripe->invoices->all(['customer' => $customer])->data[0]->status);
            },
            'payto above the limit of its mandate' => function (Story $story) use ($who, $agree): void {
                $stripe = $story->stripe;
                $customer = $story->customer(null, hasClock: true);
                $setup = $stripe->setupIntents->create(['customer' => $customer] + $who('succeed') + $agree());
                self::setupEnds($story, $setup->id);
                $price = $stripe->prices->create(['currency' => 'aud', 'unit_amount' => 12000, 'recurring' => ['interval' => 'month'], 'product_data' => ['name' => self::NAME]])->id;
                $data = ['customer' => $customer, 'default_payment_method' => $setup->payment_method, 'items' => [['price' => $price]]];
                $first = $story->tell('subscribed', fn () => $stripe->subscriptions->create($data));
                $story->tell('its payment', fn () => $stripe->paymentIntents->retrieve(DebitStories::payment($story, $customer))->status);
                $stripe->subscriptions->cancel($first->id);
                $later = $story->tell('on trial', fn () => $stripe->subscriptions->create($data + ['trial_period_days' => 7]));
                $story->daysPass(8, $later->id, fn ($times) => $times->trialEnds());
                $story->tell('after the trial', fn () => $stripe->subscriptions->retrieve($later->id));
                $story->tell('its invoice', fn () => $stripe->invoices->all(['subscription' => $later->id, 'limit' => 1])->data[0]);
                $story->tell('its later payment', fn () => $stripe->paymentIntents->retrieve(DebitStories::payment($story, $customer)));
            },
            'payto whose mandate the customer ends' => function (Story $story) use ($who, $later): void {
                $stripe = $story->stripe;
                $customer = $story->customer(null, hasClock: true);
                $payment = $stripe->paymentIntents->create(['amount' => 6000, 'currency' => 'aud', 'customer' => $customer, 'capture_method' => 'automatic', 'setup_future_usage' => 'off_session'] + $who('revoke') + self::ONLINE);
                $story->paysElsewhere($payment);
                $paid = $story->tell('answered', fn () => $stripe->paymentIntents->retrieve($payment->id, ['expand' => ['latest_charge']]));
                $mandate = $paid->latest_charge->payment_method_details->payto->mandate;
                $story->inTheFake(fn ($fake) => $fake->timePasses('1 minute'));
                for ($tries = 0; $story->isReal() && $tries < 60 && $stripe->mandates->retrieve($mandate)->status !== 'inactive'; $tries++) {
                    sleep(3);
                }
                $story->tell('its mandate', fn () => $stripe->mandates->retrieve($mandate));
                $story->tell('saved', fn () => $stripe->paymentMethods->retrieve($paid->payment_method));
                $story->tell('later', fn () => $stripe->paymentIntents->create($later($customer, $paid->payment_method, 6000)));
                $there = $story->tell('while the customer is there', fn () => $stripe->paymentIntents->create(['off_session' => false, 'return_url' => 'https://example.com'] + $later($customer, $paid->payment_method, 6000)));
                $stripe->paymentIntents->cancel($there->id); // Otherwise the bank answers by itself, sooner or later.
                $price = $stripe->prices->create(['currency' => 'aud', 'unit_amount' => 6000, 'recurring' => ['interval' => 'month'], 'product_data' => ['name' => self::NAME]])->id;
                $subscription = $story->tell('on trial', fn () => $stripe->subscriptions->create(['customer' => $customer, 'default_payment_method' => $paid->payment_method, 'items' => [['price' => $price]], 'trial_period_days' => 7]));
                $story->daysPass(8, $subscription->id, fn ($times) => $times->trialEnds());
                $story->tell('after the trial', fn () => $stripe->subscriptions->retrieve($subscription->id));
                $story->tell('its invoice', fn () => $stripe->invoices->all(['subscription' => $subscription->id, 'limit' => 1])->data[0]);
            },
            'payto that was not saved' => function (Story $story) use ($who, $agree): void {
                $stripe = $story->stripe;
                foreach (['decline', 'expire', 'agreement_type_not_supported'] as $does) {
                    $setup = $story->tell($does, fn () => $stripe->setupIntents->create($who($does) + $agree()));
                    self::setupEnds($story, $setup->id, false);
                    $story->tell("{$does}, answered", fn () => $stripe->setupIntents->retrieve($setup->id, ['expand' => ['latest_attempt']]));
                }
            },
            'payto that was saved with a payment' => function (Story $story) use ($who, $agree, $later): void {
                $stripe = $story->stripe;
                $customer = $story->customer(null);
                $payment = $story->tell('waits', fn () => $stripe->paymentIntents->create(['amount' => 6000, 'currency' => 'aud', 'customer' => $customer, 'capture_method' => 'automatic', 'setup_future_usage' => 'off_session'] + $who('succeed') + $agree(['amount_type' => 'fixed', 'payment_schedule' => 'monthly', 'amount' => 6000])));
                $story->paysElsewhere($payment);
                $paid = $story->tell('answered', fn () => $stripe->paymentIntents->retrieve($payment->id, ['expand' => ['latest_charge']]));
                $story->tell('its mandate', fn () => $stripe->mandates->retrieve($paid->latest_charge->payment_method_details->payto->mandate));
                $story->tell('saved', fn () => $stripe->paymentMethods->retrieve($paid->payment_method));
                $story->tell('another amount', fn () => $stripe->paymentIntents->create($later($customer, $paid->payment_method, 5000)));
            },
            'payto in other ways' => function (Story $story) use ($who, $agree): void {
                $stripe = $story->stripe;
                $data = ['amount' => 6000, 'currency' => 'aud'] + $who('succeed');
                $story->tell('another currency', fn () => $stripe->paymentIntents->create(['currency' => 'usd'] + $data));
                $story->tell('nowhere to return to', fn () => $stripe->paymentIntents->create(array_diff_key($data, ['return_url' => 1])));
                $story->tell('no account', fn () => $stripe->paymentIntents->create(['payment_method_data' => ['type' => 'payto', 'billing_details' => ['name' => 'Sam', 'email' => 'sam@example.com']]] + $data));
                $story->tell('no name', fn () => $stripe->paymentIntents->create(['payment_method_data' => ['type' => 'payto', 'payto' => ['pay_id' => 'sam+succeed@example.com']]] + $data));
                $story->tell('an unknown account', fn () => $stripe->paymentIntents->create(['payment_method_data' => ['type' => 'payto', 'payto' => ['pay_id' => 'sam@example.com'], 'billing_details' => ['name' => 'Sam', 'email' => 'sam@example.com']]] + $data));
                $payment = $story->tell('waits', fn () => $stripe->paymentIntents->create($data));
                $payment === null || $story->tell('canceled', fn () => $stripe->paymentIntents->cancel($payment->id));
                $story->tell('money on hold', fn () => $stripe->paymentIntents->create(['capture_method' => 'manual'] + $data));
                $customer = $story->customer(null);
                $story->tell('no mandate', fn () => $stripe->setupIntents->create(['customer' => $customer] + $who('succeed')));
                $story->tell('agreed on paper', fn () => $stripe->setupIntents->create(['customer' => $customer] + $who('succeed') + self::AGREED));
                $story->tell('no limit', fn () => $stripe->setupIntents->create(['customer' => $customer] + $who('succeed') + self::ONLINE));
                $story->tell('on session', fn () => $stripe->setupIntents->create(['customer' => $customer, 'usage' => 'on_session'] + $who('succeed') + $agree()));
                $method = $story->tell('made', fn () => $stripe->paymentMethods->create(['type' => 'payto', 'payto' => ['pay_id' => 'sam+succeed@example.com'], 'billing_details' => ['name' => 'Sam', 'email' => 'sam@example.com']]))?->id;
                $method === null || $story->tell('attached', fn () => $stripe->paymentMethods->attach($method, ['customer' => $customer]));
            },
        ];
    }

    private static function secondsPass(Story $story): void
    {
        $story->isReal() ? sleep(2) : $story->inTheFake(fn ($fake) => $fake->timePasses('2 seconds'));
    }

    /** The customer answers in the app of their bank, which happens by itself in test mode. */
    private static function setupEnds(Story $story, string $setup, bool $approves = true): void
    {
        $story->inTheFake(fn ($fake) => $approves ? $fake->browserSetup($setup)->completesAuthentication() : $fake->browserSetup($setup)->failsAuthentication());
        for ($tries = 0; $story->isReal() && $tries < 40 && in_array($story->stripe->setupIntents->retrieve($setup)->status, ['processing', 'requires_action'], true); $tries++) {
            sleep(2);
        }
    }
}
