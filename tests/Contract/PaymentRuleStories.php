<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Tests\Contract;

use Closure;
use JonoBuilds\StripeFake\Tests\Version;
use Stripe\Exception\CardException;
use Stripe\Invoice;
use Stripe\PaymentIntent;

/** Stories about mandates, test cards, several payments that wait for one bank transfer, and requests that Stripe refuses. */
final class PaymentRuleStories
{
    private const AGREED = ['mandate_data' => ['customer_acceptance' => ['type' => 'online', 'online' => ['ip_address' => '127.0.0.1', 'user_agent' => 'Pest']]]];

    private const TRANSFER = ['customer_balance' => ['funding_type' => 'bank_transfer', 'bank_transfer' => ['type' => 'gb_bank_transfer']]];

    /** @return array<string, Closure(Story): void> */
    public static function all(): array
    {
        return [
            'test cards by their other names' => function (Story $story): void {
                foreach (['visa_chargeDeclinedFraudulent', 'chargeDeclinedLostCard', 'visa_chargeDeclinedExpiredCard', 'gb', 'de', 'br', 'mx', 'jp', 'visa_debit'] as $name) {
                    $card = $story->stripe->paymentMethods->retrieve("pm_card_{$name}")->card;
                    $story->tell($name, function () use ($story, $name, $card): array {
                        try {
                            $answer = $story->stripe->paymentIntents->create(self::pays("pm_card_{$name}"))->status;
                        } catch (CardException $e) {
                            $answer = $e->getDeclineCode();
                        }

                        return [$card?->brand, $card?->country, $card?->last4, $card?->funding, $answer];
                    });
                }
            },
            'mandates of bank accounts' => function (Story $story): void {
                $stripe = $story->stripe;
                foreach (['us_bank_account' => 'pm_usBankAccount_success', 'sepa_debit' => 'pm_sepaDebit_success_de'] as $type => $account) {
                    $customer = $story->customer(null);
                    $setup = $stripe->setupIntents->create(self::AGREED + ['customer' => $customer, 'confirm' => true, 'payment_method' => $account] + self::types($type));
                    $mandate = (string) $setup->mandate;
                    $story->tell("{$type}: mandate", fn () => self::mandate($story, $mandate));
                    $stripe->paymentMethods->detach((string) $setup->payment_method);
                    $story->tell("{$type}: detached", fn () => $stripe->mandates->retrieve($mandate)->status);
                }
                $once = $stripe->paymentIntents->create(self::AGREED + ['amount' => 2000, 'currency' => 'eur', 'confirm' => true, 'payment_method' => 'pm_sepaDebit_success_de', 'expand' => ['latest_charge']] + self::types('sepa_debit'));
                $story->tell('once', fn () => self::mandate($story, (string) $once->latest_charge?->payment_method_details?->sepa_debit?->mandate));
                $story->tell('unknown', fn () => $stripe->mandates->retrieve('mandate_nope'));
            },
            'confirm again while the customer is at their bank' => function (Story $story): void {
                $payments = $story->stripe->paymentIntents;
                $eps = ['confirm' => true, 'return_url' => 'https://example.com', 'payment_method_data' => ['type' => 'eps']];
                $id = $payments->create($eps + ['amount' => 2000, 'currency' => 'eur'] + self::types('eps'))->id;
                $story->tell('again', fn () => $payments->confirm($id, ['return_url' => 'https://example.com/again'])->status);
                $story->tell('without a page to return to', fn () => $payments->confirm($id));
                $story->tell('after that', fn () => $payments->retrieve($id)->status);
            },
            'refuse smaller mistakes in payments' => function (Story $story): void {
                $stripe = $story->stripe;
                $customer = $story->customer(null);
                $story->tell('currency', fn () => $stripe->paymentIntents->create(['amount' => 2000, 'currency' => 'xyz']));
                $story->tell('payment method', fn () => $stripe->paymentIntents->create(self::pays('pm_nope')));
                $story->tell('type', fn () => $stripe->paymentMethods->create(['type' => 'nope']));
                $story->tell('mandate', fn () => $stripe->paymentIntents->create(self::pays('pm_card_visa') + ['mandate' => 'mandate_nope']));
                $story->tell('token', fn () => $stripe->paymentMethods->create(['type' => 'card', 'card' => ['token' => 'tok_nope']]));
                $story->tell('default payment method', fn () => $stripe->customers->update($customer, ['invoice_settings' => ['default_payment_method' => 'pm_nope']]));
                $story->tell('a card that needs the customer', fn () => $stripe->paymentIntents->create(self::pays('pm_card_threeDSecure2Required') + ['error_on_requires_action' => true]));
                $story->tell('a card that needs the customer, by its type', fn () => $stripe->paymentIntents->create(['error_on_requires_action' => true] + array_diff_key(self::pays('pm_card_threeDSecure2Required'), Scenarios::NO_REDIRECTS) + self::types('card')));
                $story->tell('a mandate for invoices in a payment', fn () => $stripe->paymentIntents->create(['amount' => 2000, 'currency' => 'cad', 'payment_method_options' => ['acss_debit' => ['mandate_options' => ['default_for' => ['invoice', 'subscription'], 'transaction_type' => 'personal']]]] + self::types('acss_debit')));
                $story->tell('a mandate for a card', fn () => $stripe->paymentIntents->create(self::pays('pm_card_visa') + self::AGREED)->status);
            },
            'pay by sofort, which is discontinued' => function (Story $story): void {
                $story->tell('paid', fn () => $story->stripe->paymentIntents->create(['amount' => 2000, 'currency' => 'eur', 'confirm' => true, 'return_url' => 'https://example.com', 'payment_method_data' => ['type' => 'sofort', 'sofort' => ['country' => 'DE']]] + self::types('sofort')));
            },
            'one bank transfer for several payments' => self::transfers([
                'exact amount' => [[['p', 1000, 0], ['p', 2000, 0], ['p', 3000, 0]], 2000, null],
                'two together' => [[['p', 1000, 0], ['p', 2500, 0], ['p', 3000, 0]], 4000, null],
                'the oldest first' => [[['p', 1000, 0], ['p', 2000, 0]], 1500, null],
                'the reference' => [[['p', 1000, 0], ['p', 2000, 0]], 1000, 1],
            ]),
            'one bank transfer for several invoices' => self::transfers([
                'an invoice before a payment' => [[['p', 1000, 0], ['i', 1000, 5]], 1000, null],
                'the invoice that is due first' => [[['i', 1000, 9], ['i', 2000, 3], ['p', 500, 0]], 2700, null],
                'no part of an invoice' => [[['i', 3000, 5], ['i', 1000, 9], ['p', 500, 0]], 1200, null],
                'the number of an invoice' => [[['i', 1000, 3], ['i', 1000, 9]], 1000, 1],
            ]),
            'subscription by a debit in Canada' => function (Story $story): void {
                $stripe = $story->stripe;
                $customer = $story->customer(null);
                $setup = $stripe->setupIntents->create(self::AGREED + ['customer' => $customer, 'confirm' => true, 'payment_method' => 'pm_acssDebit_success', 'payment_method_options' => ['acss_debit' => ['currency' => 'cad', 'mandate_options' => ['default_for' => ['invoice', 'subscription'], 'transaction_type' => 'personal']]]] + self::types('acss_debit'));
                $data = ['customer' => $customer, 'default_payment_method' => $setup->payment_method, 'items' => [['price' => SubscriptionScenarios::price($stripe, ['currency' => 'cad'])]]];
                $story->tell('must be paid at once', fn () => $stripe->subscriptions->create($data + ['payment_behavior' => 'error_if_incomplete']));
                $id = $stripe->subscriptions->create($data)->id;
                $story->tell('subscribed', fn () => $stripe->subscriptions->retrieve($id)->status);
                $payment = DebitStories::payment($story, $customer);
                $story->tell('confirmed', fn () => $stripe->paymentIntents->confirm($payment, ['payment_method' => $setup->payment_method, 'mandate' => $setup->mandate, 'return_url' => 'https://example.com'])->status);
                $story->bankAnswers($payment);
                $story->tell('paid', fn () => $stripe->subscriptions->retrieve($id)->status);
            },
            'invoice from a bank account that has to be verified' => function (Story $story): void {
                $stripe = $story->stripe;
                $customer = $story->customer(null);
                $invoice = self::invoice($story, $customer, 'usd', 1000, 5, ['payment_method_types' => ['us_bank_account']])->id;
                $payment = DebitStories::payment($story, $customer);
                $story->tell('confirmed', fn () => $stripe->paymentIntents->confirm($payment, self::AGREED + ['payment_method' => 'pm_usBankAccount_failMicrodeposits', 'return_url' => 'https://example.com'])->status);
                $story->tell('its invoice', fn () => $stripe->invoices->retrieve($invoice)->status);
                $story->tell('verified', fn () => $stripe->paymentIntents->verifyMicrodeposits($payment, ['amounts' => [32, 45]])->status);
                $story->bankAnswers($payment);
                $story->tell('paid', fn () => $stripe->invoices->retrieve($invoice)->status);
            },
            'pay an invoice in a way that it does not name' => function (Story $story): void {
                $stripe = $story->stripe;
                $customer = $story->customer(null);
                $account = $stripe->setupIntents->create(self::AGREED + ['customer' => $customer, 'confirm' => true, 'payment_method' => 'pm_usBankAccount_success'] + self::types('us_bank_account'))->payment_method;
                $invoice = self::invoice($story, $customer, 'usd', 2000, 5, ['payment_method_types' => ['card']])->id;
                $story->tell('pay', fn () => $stripe->invoices->pay($invoice, ['payment_method' => $account])->status);
                $story->tell('its payment', fn () => $stripe->paymentIntents->retrieve(DebitStories::payment($story, $customer))->status);
                $story->bankAnswers(DebitStories::payment($story, $customer));
                $story->tell('paid', fn () => $stripe->invoices->retrieve($invoice)->status);
            },
            'renew from a bank account in another currency' => function (Story $story): void {
                $stripe = $story->stripe;
                $customer = $story->customer(hasClock: true);
                $id = $stripe->subscriptions->create(['customer' => $customer, 'items' => [['price' => SubscriptionScenarios::price($stripe)]]])->id;
                $account = $stripe->setupIntents->create(self::AGREED + ['customer' => $customer, 'confirm' => true, 'payment_method' => 'pm_usBankAccount_success'] + self::types('us_bank_account'))->payment_method;
                $stripe->customers->update($customer, ['invoice_settings' => ['default_payment_method' => $account]]);
                $story->periodEnds($id, fn ($subscription) => $subscription->renews());
                $story->tell('renewed', fn () => $stripe->subscriptions->retrieve($id)->status);
                $invoice = (string) $stripe->subscriptions->retrieve($id)->latest_invoice;
                $story->tell('its invoice', fn () => array_intersect_key($stripe->invoices->retrieve($invoice)->toArray(), array_flip(['status', 'attempted', 'attempt_count', 'amount_due'])));
                $story->tell('its payment', fn () => array_intersect_key($stripe->paymentIntents->retrieve(DebitStories::payment($story, $customer))->toArray(), array_flip(['status', 'last_payment_error', 'latest_charge'])));
                $story->tell('pay', fn () => $stripe->invoices->pay($invoice));
            },
        ];
    }

    /**
     * What each payment and invoice still needs after a bank transfer, and what is left in the balance.
     *
     * @param  array<string, array{list<array{string, int, int}>, int, int|null}>  $cases  Payments ("p") and invoices ("i") with an amount and the days until they are due, the money that comes, and what its reference names.
     * @return Closure(Story): void
     */
    private static function transfers(array $cases): Closure
    {
        return function (Story $story) use ($cases): void {
            $stripe = $story->stripe;
            foreach ($cases as $name => [$all, $sent, $named]) {
                $customer = $stripe->customers->create(['email' => 'sam@example.com'])->id;
                $story->remove(fn () => $stripe->customers->delete($customer));
                $made = [];
                foreach ($all as [$kind, $amount, $days]) {
                    $made[] = $kind === 'i'
                        ? self::invoice($story, $customer, 'gbp', $amount, $days, ['payment_method_types' => ['customer_balance'], 'payment_method_options' => self::TRANSFER])
                        : $stripe->paymentIntents->create(['amount' => $amount, 'currency' => 'gbp', 'customer' => $customer, 'confirm' => true, 'payment_method_data' => ['type' => 'customer_balance'], 'payment_method_options' => self::TRANSFER] + self::types('customer_balance'));
                    if ($story->isReal()) {
                        sleep(1); // Stripe knows the oldest by the second.
                    }
                }
                $one = $named === null ? null : $made[$named];
                $reference = $one instanceof Invoice ? $one->number : $one?->next_action?->display_bank_transfer_instructions?->reference;
                $stripe->testHelpers->customers->fundCashBalance($customer, ['amount' => $sent, 'currency' => 'gbp'] + ($reference === null ? [] : ['reference' => $reference]));
                if ($story->isReal()) {
                    sleep(5); // Stripe uses the money a moment later.
                }
                $left = array_map(fn (PaymentIntent|Invoice $one): int => $one instanceof Invoice
                    ? $stripe->invoices->retrieve($one->id)->amount_remaining
                    : $stripe->paymentIntents->retrieve($one->id)->next_action?->display_bank_transfer_instructions->amount_remaining ?? 0, $made);
                $story->tell($name, fn () => [...$left, $stripe->customers->retrieveCashBalance($customer)->available->gbp ?? 0]);
            }
        };
    }

    /** @param  array<string, mixed>  $settings */
    private static function invoice(Story $story, string $customer, string $currency, int $amount, int $days, array $settings): Invoice
    {
        $id = $story->stripe->invoices->create(['customer' => $customer, 'currency' => $currency, 'collection_method' => 'send_invoice', 'days_until_due' => $days, 'auto_advance' => false, 'payment_settings' => $settings])->id;
        $story->stripe->invoiceItems->create(['customer' => $customer, 'invoice' => $id, 'amount' => $amount, 'currency' => $currency, 'description' => 'Mugs']);

        return $story->stripe->invoices->finalizeInvoice($id);
    }

    /** @return array<string, mixed> What Stripe says about a mandate, without the numbers of its own. */
    private static function mandate(Story $story, string $id): array
    {
        $mandate = $story->stripe->mandates->retrieve($id)->toArray();
        unset($mandate['id'], $mandate['payment_method'], $mandate['customer_acceptance']['accepted_at'], $mandate['payment_method_details']['sepa_debit']['reference'], $mandate['payment_method_details']['sepa_debit']['url']);
        ksort($mandate);

        return $mandate;
    }

    /** @return array<string, mixed> */
    private static function pays(string $card): array
    {
        return ['amount' => 2000, 'currency' => 'gbp', 'confirm' => true, 'payment_method' => $card] + Scenarios::NO_REDIRECTS;
    }

    /** @return array<string, list<string>> */
    private static function types(string $type): array
    {
        return [Version::isBefore('2026-09-30.endive') ? 'payment_method_types' : 'allowed_payment_method_types' => [$type]];
    }
}
