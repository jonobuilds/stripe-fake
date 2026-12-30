<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Tests\Contract;

use Closure;
use JonoBuilds\StripeFake\Tests\OpenApi;
use JonoBuilds\StripeFake\Tests\Version;

/** Stories about what an application can still do with a payment that waits, is on its way, went wrong or is disputed. */
final class AfterPaymentStories
{
    private const DEBITS = [
        'us_bank_account' => ['currency' => 'usd', 'mandate_data' => ['customer_acceptance' => ['type' => 'offline']]],
        'sepa_debit' => ['currency' => 'eur', 'mandate_data' => ['customer_acceptance' => ['type' => 'offline']]],
        'bacs_debit' => ['currency' => 'gbp'],
    ];

    /** @return array<string, Closure(Story): void> */
    public static function all(): array
    {
        return [...self::changes(), ...self::refunds(), ...self::disputes(), ...self::limits(), ...self::saving(), ...self::billing()];
    }

    /** @return array<string, Closure(Story): void> */
    private static function changes(): array
    {
        $changes = [
            'amount' => ['amount' => 1100], 'same amount' => ['amount' => 1000], 'currency' => ['currency' => 'eur'], 'capture method' => ['capture_method' => 'automatic_async'],
            'suffix' => ['statement_descriptor_suffix' => 'tea'], 'receipt' => ['receipt_email' => 'sam@example.com'], 'group' => ['transfer_group' => 'tea'],
            'usage' => ['setup_future_usage' => 'off_session'], 'card' => ['payment_method' => 'pm_card_mastercard'], 'options' => ['payment_method_options' => ['card' => ['request_multicapture' => 'never']]],
            'shipping' => ['shipping' => ['name' => 'Sam', 'address' => ['line1' => 'Test line1']]], 'words' => ['description' => 'Tea', 'metadata' => ['order' => '1']],
        ];
        $change = fn (string $card, array $extra, ?Closure $then = null): Closure => function (Story $story) use ($changes, $card, $extra, $then): void {
            $payments = $story->stripe->paymentIntents;
            $customer = $story->customer(null);
            $id = $payments->create(self::now($card, $extra))->id;
            if ($then !== null) {
                $then($story, $id);
            }
            foreach ($changes + ['customer' => ['customer' => $customer]] as $name => $params) {
                $story->tell($name, fn () => array_intersect_key($payments->update($id, $params)->toArray(), array_flip(['amount', 'currency', 'capture_method', 'statement_descriptor_suffix', 'receipt_email', 'transfer_group', 'setup_future_usage', 'description', 'metadata', 'status'])));
            }
            $charge = $payments->retrieve($id, ['expand' => ['latest_charge']])->latest_charge;
            $story->tell('charge', fn () => $charge === null ? null : array_intersect_key($charge->toArray(), array_flip(['receipt_email', 'statement_descriptor_suffix', 'transfer_group', 'description', 'shipping'])));
        };
        $again = fn (array $extra): Closure => function (Story $story) use ($extra): void {
            $payments = $story->stripe->paymentIntents;
            $id = $payments->create(self::now('pm_card_authenticationRequired', $extra))->id;
            $story->tell('saves the card', fn () => $payments->confirm($id, ['setup_future_usage' => 'off_session'])->toArray()['status']);
            $story->tell('sends it', fn () => $payments->confirm($id, ['shipping' => ['name' => 'Sam', 'address' => ['line1' => 'Test line1']]])->toArray()['status']);
            $story->tell('after that', fn () => $payments->retrieve($id));
            $story->tell('without the customer', fn () => $payments->confirm($id, ['off_session' => true]));
            $other = $payments->create(self::now('pm_card_authenticationRequired', $extra))->id;
            $story->tell('alone', fn () => $payments->confirm($other, ['off_session' => true]));
            $story->tell('alone, after that', fn () => $payments->retrieve($other));
            $third = $payments->create(self::now('pm_card_authenticationRequired', $extra))->id;
            $story->tell('another card', fn () => $payments->confirm($third, ['payment_method' => 'pm_card_visa'])->status);
        };

        return [
            'change a payment that waits for authentication' => $change('pm_card_authenticationRequired', []),
            'change a payment that is on hold' => $change('pm_card_visa', ['capture_method' => 'manual']),
            'change a payment that is paid' => $change('pm_card_visa', []),
            'change a payment that is canceled' => $change('pm_card_visa', ['capture_method' => 'manual'], fn (Story $story, string $id) => $story->stripe->paymentIntents->cancel($id)),
            'confirm again while a card waits for authentication' => $again([]),
            'confirm again on the server while a card waits for authentication' => $again(['confirmation_method' => 'manual', ...self::types('card')]),
            'use a card twice without a customer' => function (Story $story): void {
                $stripe = $story->stripe;
                $customer = $story->customer(null);
                foreach (['unconfirmed' => ['confirm' => false], 'waiting' => ['payment_method' => 'pm_card_authenticationRequired'], 'on hold' => ['capture_method' => 'manual']] as $step => $extra) {
                    $card = $stripe->paymentIntents->create($extra + self::now('pm_card_visa', []))->payment_method;
                    $story->tell("{$step}: again", fn () => $stripe->paymentIntents->create(self::now($card, [])));
                    $story->tell("{$step}: set up", fn () => $stripe->setupIntents->create(['payment_method' => $card] + Scenarios::NO_REDIRECTS));
                    $story->tell("{$step}: attached", fn () => $stripe->paymentMethods->attach($card, ['customer' => $customer]));
                }
                $story->tell('confirm without a card', fn () => $stripe->paymentIntents->create(['amount' => 1000, 'currency' => 'gbp', 'confirm' => true] + Scenarios::NO_REDIRECTS));
            },
            'set up a card for payments on session' => function (Story $story): void {
                $stripe = $story->stripe;
                $customer = $story->customer(null);
                $card = $story->tell('set up', fn () => $stripe->setupIntents->create(['customer' => $customer, 'usage' => 'on_session', 'confirm' => true, 'payment_method' => 'pm_card_authenticationRequiredOnSetup'] + Scenarios::NO_REDIRECTS))->payment_method;
                $story->tell('off session', fn () => $stripe->paymentIntents->create(self::now($card, ['customer' => $customer, 'off_session' => true])));
                $story->tell('on session', fn () => $stripe->paymentIntents->create(self::now($card, ['customer' => $customer]))->status);
            },
        ];
    }

    /** @return array<string, Closure(Story): void> */
    private static function refunds(): array
    {
        $refund = fn (string $type, string $account, bool $pays, ?int $amount): Closure => function (Story $story) use ($type, $account, $pays, $amount): void {
            $stripe = $story->stripe;
            $customer = $story->customer(null);
            $id = $stripe->paymentIntents->create(self::debit($type, $account) + ['customer' => $customer])->id;
            $story->soon(fn () => $stripe->paymentIntents->retrieve($id), fn ($payment): bool => $payment->latest_charge !== null);
            $refund = $story->tell('refund', fn () => $stripe->refunds->create(['payment_intent' => $id] + ($amount === null ? [] : ['amount' => $amount])));
            $story->tell('too much', fn () => $stripe->refunds->create(['payment_intent' => $id, 'amount' => 900]));
            $story->tell('canceled', fn () => $stripe->refunds->cancel($refund->id));
            $story->tell('charge', fn () => $stripe->paymentIntents->retrieve($id, ['expand' => ['latest_charge']])->latest_charge);
            $story->bankAnswers($id, $pays);
            $story->tell('refund after that', fn () => $stripe->refunds->retrieve($refund->id));
            $story->tell('charge after that', fn () => $stripe->paymentIntents->retrieve($id, ['expand' => ['latest_charge']])->latest_charge);
            $story->tell('another', fn () => $stripe->refunds->create(['payment_intent' => $id, 'amount' => 100])->status);
        };

        return [
            'refund a debit in the United States that is on its way' => $refund('us_bank_account', 'pm_usBankAccount_success', true, 300),
            'refund all of a debit by SEPA that is on its way' => $refund('sepa_debit', 'pm_sepaDebit_success_de', true, null),
            'refund a debit in the United States that fails' => $refund('us_bank_account', 'pm_usBankAccount_noAccount', false, 300),
            'refund again after a refund failed' => function (Story $story): void {
                $stripe = $story->stripe;
                $id = $stripe->paymentIntents->create(self::now('pm_card_refundFail', []))->id;
                $refund = $stripe->refunds->create(['payment_intent' => $id, 'amount' => 300])->id;
                $story->inTheFake(fn ($fake) => $fake->lastRefund()->fails('expired_or_canceled_card'));
                for ($tries = 0; $story->isReal() && $tries < 60 && $stripe->refunds->retrieve($refund)->status !== 'failed'; $tries++) {
                    sleep(4);
                }
                $failed = $story->tell('refund', fn () => $stripe->refunds->retrieve($refund));
                $story->tell('money', fn () => $stripe->balanceTransactions->retrieve((string) $failed->failure_balance_transaction));
                $story->tell('charge', fn () => $stripe->paymentIntents->retrieve($id, ['expand' => ['latest_charge']])->latest_charge);
                $story->tell('again', fn () => $stripe->refunds->create(['payment_intent' => $id, 'amount' => 300]));
                $story->tell('the rest', fn () => $stripe->refunds->create(['payment_intent' => $id, 'amount' => 700]));
                $story->tell('all', fn () => $stripe->refunds->create(['payment_intent' => $id]));
            },
        ];
    }

    /** @return array<string, Closure(Story): void> */
    private static function saving(): array
    {
        $agreed = ['mandate_data' => ['customer_acceptance' => ['type' => 'online', 'online' => ['ip_address' => '127.0.0.1', 'user_agent' => 'Pest']]]];
        $address = ['line1' => '1 MG Road', 'city' => 'Mumbai', 'state' => 'MH', 'postal_code' => '400001', 'country' => 'IN'];
        $given = [
            'blik' => ['pln', ['email' => 'sam@example.com'], ['payment_method_options' => ['blik' => ['code' => '777123']]]],
            'pix' => ['brl', ['email' => 'succeed_immediately@example.com', 'name' => 'Sam', 'tax_id' => '000.000.000-00'], []],
            'upi' => ['inr', ['email' => 'sam@example.com', 'name' => 'Sam', 'address' => $address], []],
        ];
        $stories = [];
        foreach ($given as $type => [$currency, $details, $options]) {
            $data = ['confirm' => true, 'return_url' => 'https://example.com', 'payment_method_data' => ['type' => $type, 'billing_details' => $details]] + $options + self::types($type);
            $stories["saved {$type}"] = function (Story $story) use ($type, $currency, $data, $agreed): void {
                if (Version::isBefore('2026-05-27')) {
                    return; // The oldest version with all three in its specification.
                }
                $stripe = $story->stripe;
                $customer = $story->customer(null);
                $story->tell('without agreeing', fn () => $stripe->setupIntents->create(['customer' => $customer] + $data));
                $setup = $story->tell('setup', fn () => $stripe->setupIntents->create(['customer' => $customer] + $data + $agreed));
                $story->approves($setup, $type);
                $setup = $story->tell('approved', fn () => $stripe->setupIntents->retrieve($setup->id));
                $saved = $setup->payment_method;
                $story->tell('saved', fn () => $stripe->paymentMethods->retrieve($saved));
                $again = ['amount' => 5000, 'currency' => $currency, 'customer' => $customer, 'confirm' => true, 'payment_method' => $saved, 'capture_method' => 'automatic'] + self::types($type);
                $later = $story->tell('later', fn () => $stripe->paymentIntents->create($again + ['off_session' => true]));
                if ($type !== 'pix') {
                    $story->tell('too much', fn () => $type === 'upi' ? $stripe->paymentIntents->create(['amount' => 1_600_000] + $again + ['off_session' => true]) : null);
                }
                $there = $story->tell('with the customer', fn () => $stripe->paymentIntents->create($again + ['return_url' => 'https://example.com']));
                if ($type === 'pix') {
                    $story->approves($there, $type);
                } elseif ($there !== null) {
                    $stripe->paymentIntents->cancel($there->id);
                }
                if ($type !== 'upi') { // Its money takes more than a day, also in Stripe test mode.
                    $story->bankAnswers($later->id);
                    $story->tell('paid', fn () => $stripe->paymentIntents->retrieve($later->id, ['expand' => ['latest_charge']]));
                }
                $price = ['price_data' => ['currency' => $currency, 'unit_amount' => 5000, 'product' => $stripe->products->create(['name' => 'Plan'])->id, 'recurring' => ['interval' => 'month']]];
                $id = $story->tell('subscribed', fn () => $stripe->subscriptions->create(['customer' => $customer, 'items' => [$price], 'default_payment_method' => $saved, 'off_session' => true]))?->id;
                $story->tell('its invoice', fn () => $stripe->subscriptions->retrieve($id, ['expand' => ['latest_invoice']])->latest_invoice);
                if ($type !== 'upi') {
                    $story->bankAnswers(DebitStories::payment($story, $customer));
                    $story->tell('its invoice then', fn () => $stripe->subscriptions->retrieve($id, ['expand' => ['latest_invoice']])->latest_invoice);
                }
                if ($type === 'pix') {
                    return; // The customer of this test would approve it at some moment.
                }
                $story->tell('with the customer there', fn () => $stripe->subscriptions->create(['customer' => $customer, 'items' => [$price], 'default_payment_method' => $saved]));
            };
            $stories["save {$type} with a payment"] = function (Story $story) use ($type, $currency, $data, $agreed): void {
                if (Version::isBefore('2026-05-27')) {
                    return;
                }
                $stripe = $story->stripe;
                $customer = $story->customer(null);
                $data = ['amount' => 10000, 'currency' => $currency, 'customer' => $customer] + $data;
                foreach (['off_session', 'on_session'] as $usage) {
                    $story->tell("{$usage} without agreeing", fn () => $stripe->paymentIntents->create($data + ['setup_future_usage' => $usage]));
                }
                $payment = $story->tell('payment', fn () => $stripe->paymentIntents->create($data + $agreed + ['setup_future_usage' => 'off_session']));
                if ($type === 'upi') {
                    return; // Nothing names the attempt that its test page asks for.
                }
                $story->approves($payment, $type);
                $paid = $story->tell('paid', fn () => $stripe->paymentIntents->retrieve($payment->id, ['expand' => ['latest_charge']]));
                $story->tell('saved', fn () => $stripe->paymentMethods->retrieve($paid->payment_method));
            };
        }

        return $stories;
    }

    /** @return array<string, Closure(Story): void> */
    private static function billing(): array
    {
        $transfer = ['payment_method_types' => ['customer_balance'], 'payment_method_options' => ['customer_balance' => ['funding_type' => 'bank_transfer', 'bank_transfer' => ['type' => 'gb_bank_transfer']]]];
        $agreed = ['mandate_data' => ['customer_acceptance' => ['type' => 'online', 'online' => ['ip_address' => '127.0.0.1', 'user_agent' => 'Pest']]]];
        $terms = ['acss_debit' => ['mandate_options' => ['interval_description' => 'monthly', 'payment_schedule' => 'interval', 'transaction_type' => 'personal']]];
        $save = fn (Story $story, string $customer) => $story->stripe->setupIntents->create([
            'customer' => $customer, 'confirm' => true, 'payment_method' => 'pm_acssDebit_success', 'payment_method_options' => ['acss_debit' => ['currency' => 'cad'] + $terms['acss_debit']],
        ] + $agreed + self::types('acss_debit'));

        return [
            'invoice by bank transfer' => function (Story $story) use ($transfer): void {
                $stripe = $story->stripe;
                $story->follow($customer = $stripe->customers->create(['email' => 'sam@example.com'])->id);
                $id = $stripe->invoices->create(['customer' => $customer, 'currency' => 'gbp', 'collection_method' => 'send_invoice', 'days_until_due' => 7, 'auto_advance' => false, 'payment_settings' => $transfer])->id;
                $stripe->invoiceItems->create(['customer' => $customer, 'invoice' => $id, 'amount' => 2000, 'currency' => 'gbp', 'description' => 'Mugs']);
                $story->tell('final', fn () => $stripe->invoices->finalizeInvoice($id));
                $story->tell('its payment', fn () => $stripe->paymentIntents->retrieve(DebitStories::payment($story, $customer)));
                $stripe->testHelpers->customers->fundCashBalance($customer, ['amount' => 500, 'currency' => 'gbp']);
                if ($story->isReal()) {
                    sleep(4); // Stripe uses the money a moment later.
                }
                $story->tell('with a part', fn () => $stripe->invoices->retrieve($id));
                $story->tell('the payment of a part', fn () => $stripe->paymentIntents->retrieve(DebitStories::payment($story, $customer)));
                $stripe->testHelpers->customers->fundCashBalance($customer, ['amount' => 1500, 'currency' => 'gbp']);
                if ($story->isReal()) {
                    sleep(4); // Stripe uses the money a moment later.
                }
                $story->tell('with all', fn () => $stripe->invoices->retrieve($id));
                $story->tell('the payment of all', fn () => $stripe->paymentIntents->retrieve(DebitStories::payment($story, $customer)));
            },
            'subscription by bank transfer' => function (Story $story) use ($transfer): void {
                $stripe = $story->stripe;
                $story->follow($customer = $stripe->customers->create(['email' => 'sam@example.com'])->id);
                $data = ['customer' => $customer, 'items' => [['price' => SubscriptionScenarios::price($stripe)]], 'payment_settings' => $transfer];
                $story->tell('charged automatically', fn () => $stripe->subscriptions->create($data));
                $id = $story->tell('subscribed', fn () => $stripe->subscriptions->create($data + ['collection_method' => 'send_invoice', 'days_until_due' => 7]))->id;
                $invoice = $stripe->subscriptions->retrieve($id)->latest_invoice;
                $story->tell('final', fn () => $stripe->invoices->finalizeInvoice($invoice));
                $stripe->testHelpers->customers->fundCashBalance($customer, ['amount' => 2000, 'currency' => 'gbp']);
                if ($story->isReal()) {
                    sleep(4); // Stripe uses the money a moment later.
                }
                $story->tell('paid', fn () => $stripe->invoices->retrieve($invoice));
            },
            'default account in another currency' => function (Story $story): void {
                $stripe = $story->stripe;
                $customer = $story->customer(null);
                $account = $stripe->setupIntents->create(['customer' => $customer, 'confirm' => true, 'payment_method' => 'pm_sepaDebit_success_de', 'mandate_data' => ['customer_acceptance' => ['type' => 'offline']]] + self::types('sepa_debit'))->payment_method;
                $stripe->customers->update($customer, ['invoice_settings' => ['default_payment_method' => $account]]);
                $data = ['customer' => $customer, 'items' => [['price' => SubscriptionScenarios::price($stripe)]]];
                $story->tell('subscribed', fn () => $stripe->subscriptions->create($data));
                $id = $story->tell('incomplete', fn () => $stripe->subscriptions->create($data + ['payment_behavior' => 'default_incomplete']))?->id;
                $story->tell('its payment', fn () => $stripe->paymentIntents->retrieve(DebitStories::payment($story, $customer)));
                $stripe->subscriptions->cancel($id);
                $invoice = $stripe->invoices->create(['customer' => $customer, 'currency' => 'gbp', 'auto_advance' => false])->id;
                $stripe->invoiceItems->create(['customer' => $customer, 'invoice' => $invoice, 'amount' => 2000, 'currency' => 'gbp', 'description' => 'Mugs']);
                $story->tell('final', fn () => $stripe->invoices->finalizeInvoice($invoice));
                $story->tell('the payment of the invoice', fn () => $stripe->paymentIntents->retrieve(DebitStories::payment($story, $customer)));
                $story->tell('pay', fn () => $stripe->invoices->pay($invoice));
                $story->tell('after that', fn () => $stripe->invoices->retrieve($invoice));
            },
            'invoice by a debit in Canada' => function (Story $story) use ($save): void {
                $stripe = $story->stripe;
                $customer = $story->customer(null);
                $setup = $save($story, $customer);
                $id = $stripe->invoices->create(['customer' => $customer, 'currency' => 'cad', 'auto_advance' => false])->id;
                $stripe->invoiceItems->create(['customer' => $customer, 'invoice' => $id, 'amount' => 2000, 'currency' => 'cad', 'description' => 'Mugs']);
                $stripe->invoices->finalizeInvoice($id);
                $story->tell('without the mandate', fn () => $stripe->invoices->pay($id, ['payment_method' => $setup->payment_method]));
                $story->tell('after that', fn () => $stripe->invoices->retrieve($id));
                $story->tell('with the mandate', fn () => $stripe->invoices->pay($id, ['payment_method' => $setup->payment_method, 'mandate' => $setup->mandate]));
                $story->tell('its payment', fn () => $stripe->paymentIntents->retrieve(DebitStories::payment($story, $customer)));
                $story->bankAnswers(DebitStories::payment($story, $customer));
                $story->tell('paid', fn () => $stripe->invoices->retrieve($id));
            },
        ];
    }

    /** @return array<string, Closure(Story): void> */
    private static function disputes(): array
    {
        $dispute = fn (string $type, string $account): Closure => function (Story $story) use ($type, $account): void {
            $stripe = $story->stripe;
            $customer = $story->customer(null);
            $id = $stripe->paymentIntents->create(self::debit($type, $account) + ['customer' => $customer])->id;
            $story->bankAnswers($id);
            $dispute = null;
            for ($tries = 0; $dispute === null && $tries < 60; $tries++) {
                $tries === 0 || sleep(3);
                $dispute = $stripe->disputes->all(['payment_intent' => $id])->data[0] ?? null;
            }
            // Its money is in the currency of the account, and there at a moment that differs.
            $story->tell('dispute', fn () => array_diff_key((array) OpenApi::documented($stripe->disputes->retrieve((string) $dispute?->id)->toArray(), 'dispute'), ['id' => 1, 'balance_transaction' => 1, 'balance_transactions' => 1, 'charge' => 1, 'created' => 1, 'payment_intent' => 1]));
            $story->tell('charge', fn () => $stripe->paymentIntents->retrieve($id, ['expand' => ['latest_charge']])->latest_charge);
            $story->tell('refund', fn () => $stripe->refunds->create(['payment_intent' => $id]));
            $story->tell('evidence', fn () => $stripe->disputes->update((string) $dispute?->id, ['evidence' => ['uncategorized_text' => 'winning_evidence']]));
            $story->tell('accepted', fn () => $stripe->disputes->close((string) $dispute?->id));
            $story->tell('named', fn () => $stripe->disputes->update((string) $dispute?->id, ['metadata' => ['order' => '1']])->metadata);
        };

        return [
            'dispute about a debit in the United States' => $dispute('us_bank_account', 'pm_usBankAccount_dispute'),
            'dispute about a debit by SEPA' => $dispute('sepa_debit', 'pm_sepaDebit_disputed_de'),
            'dispute about a debit by Bacs' => $dispute('bacs_debit', 'pm_bacsDebit_dispute'),
        ];
    }

    /** @return array<string, Closure(Story): void> */
    private static function limits(): array
    {
        return ['bank accounts that Stripe does not debit' => function (Story $story): void {
            $stripe = $story->stripe;
            $customer = $story->customer(null);
            $accounts = [
                'pm_bacsDebit_exceedsTransactionLimit' => 'bacs_debit', 'pm_bacsDebit_exceedsWeeklyLimit' => 'bacs_debit', 'pm_sepaDebit_exceedsWeeklyTransactionLimit_fr' => 'sepa_debit',
                'pm_sepaDebit_exceedsWeeklyVolumeLimit_de' => 'sepa_debit', 'pm_usBankAccount_weeklyLimitExceeded' => 'us_bank_account', 'pm_usBankAccount_riskLevelHighest' => 'us_bank_account',
                'pm_bacsDebit_mandateRefused' => 'bacs_debit',
            ];
            foreach ($accounts as $account => $type) {
                $id = $stripe->paymentIntents->create(['confirm' => false, 'payment_method' => $account] + array_diff_key(self::debit($type, $account), ['mandate_data' => 1]) + ['customer' => $customer])->id;
                $story->tell($account, fn () => $stripe->paymentIntents->confirm($id, array_intersect_key(self::DEBITS[$type], ['mandate_data' => 1])));
                $payment = $story->tell("{$account}: payment", fn () => $stripe->paymentIntents->retrieve($id, ['expand' => ['latest_charge']]));
                $outcome = $payment->latest_charge?->outcome?->toArray();
                $story->tell("{$account}: outcome", fn () => $outcome === null ? null : array_intersect_key($outcome, array_flip(['network_status', 'reason', 'risk_level', 'rule', 'type'])));
            }
        }];
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private static function now(string $card, array $extra): array
    {
        return $extra + ['amount' => 1000, 'currency' => 'gbp', 'confirm' => true, 'payment_method' => $card] + (isset($extra['confirmation_method']) ? [] : Scenarios::NO_REDIRECTS);
    }

    /** @return array<string, list<string>> */
    private static function types(string $type): array
    {
        return [Version::isBefore('2026-09-30.endive') ? 'payment_method_types' : 'allowed_payment_method_types' => [$type]];
    }

    /** @return array<string, mixed> */
    private static function debit(string $type, string $account): array
    {
        return self::DEBITS[$type] + ['amount' => 1000, 'confirm' => true, 'payment_method' => $account] + self::types($type);
    }
}
