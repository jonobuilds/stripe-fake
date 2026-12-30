<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Tests\Contract;

use Closure;
use JonoBuilds\StripeFake\Tests\Version;
use Stripe\PaymentIntent;

/** Stories about payments that are not by card, about raising an authorisation and about charges without a payment. */
final class PaymentStories
{
    private const TRANSFER = ['payment_method_options' => ['customer_balance' => ['funding_type' => 'bank_transfer', 'bank_transfer' => ['type' => 'gb_bank_transfer']]]];

    /** @return array<string, mixed> */
    private static function of(string ...$types): array
    {
        return [Version::isBefore('2026-09-30.endive') ? 'payment_method_types' : 'allowed_payment_method_types' => $types];
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private static function transfer(string $customer, array $extra = []): array
    {
        return $extra + ['amount' => 2000, 'currency' => 'gbp', 'customer' => $customer, 'confirm' => true, 'description' => 'Mugs', 'payment_method_data' => ['type' => 'customer_balance']] + self::TRANSFER + self::of('customer_balance');
    }

    /** @param  array<string, mixed>  $kind */
    private static function transferFrom(Story $story, string $currency, array $kind): void
    {
        $stripe = $story->stripe;
        $customer = $story->customer(null);
        $options = ['customer_balance' => ['funding_type' => 'bank_transfer', 'bank_transfer' => $kind]];
        $payment = $story->tell('waits', fn () => $stripe->paymentIntents->create(['currency' => $currency, 'payment_method_options' => $options, 'capture_method' => 'automatic'] + self::transfer($customer)))->id;
        $story->tell('part', fn () => $stripe->testHelpers->customers->fundCashBalance($customer, ['amount' => 500, 'currency' => $currency]));
        $story->tell('rest', fn () => $stripe->testHelpers->customers->fundCashBalance($customer, ['amount' => 1500, 'currency' => $currency]));
        $story->soon(fn () => $stripe->paymentIntents->retrieve($payment), fn ($now): bool => $now->status === 'succeeded');
        $story->tell('paid', fn () => $stripe->paymentIntents->retrieve($payment));
        $story->tell('cash', fn () => $stripe->customers->allCashBalanceTransactions($customer));
    }

    /** Stripe only deletes a customer without cash. */
    public static function spend(Story $story, string $customer, int $amount): PaymentIntent
    {
        return $story->stripe->paymentIntents->applyCustomerBalance($story->stripe->paymentIntents->create(self::transfer($customer, ['amount' => $amount]))->id);
    }

    /** @return array<string, mixed> */
    private static function debit(string $account): array
    {
        return ['amount' => 2000, 'currency' => 'usd', 'confirm' => true, 'payment_method' => $account, 'description' => 'Mugs'] + self::of('us_bank_account');
    }

    /** A payment that is over does not have to be canceled. */
    private static function giveUp(Story $story, string $payment): void
    {
        $story->remove(fn () => $story->stripe->paymentIntents->cancel($payment));
    }

    /** @return array<string, Closure(Story): void> */
    public static function all(): array
    {
        return [
            'charge without a payment' => function (Story $story): void {
                $customer = $story->customer();
                // stripe-php gives a warning of its own about tokens.
                $create = fn (array $params): Closure => fn () => @$story->stripe->charges->create($params + ['amount' => 1000, 'currency' => 'gbp']);
                $card = $story->stripe->customers->allPaymentMethods($customer)->data[0]->id;
                $steps = [
                    'token' => ['source' => 'tok_visa'],
                    'declined token' => ['source' => 'tok_visa_chargeDeclined', 'capture' => false],
                    'token as a card' => ['card' => 'tok_visa'],
                    'payment method' => ['source' => $card],
                    'payment method of a customer' => ['source' => $card, 'customer' => $customer],
                    'test payment method' => ['source' => 'pm_card_visa'],
                    'unknown token' => ['source' => 'tok_nope'],
                    'card without its customer' => ['source' => 'card_nope'],
                    'token for a customer' => ['source' => 'tok_visa', 'customer' => $customer],
                    'unknown card of a customer' => ['source' => 'card_nope', 'customer' => $customer],
                    'customer' => ['customer' => $customer],
                    'unknown customer' => ['customer' => 'cus_nope'],
                    'nothing to charge' => [],
                    'no money' => ['source' => 'tok_visa', 'amount' => 0],
                    'bad email address' => ['source' => 'tok_visa', 'receipt_email' => 'x'],
                    'unknown parameter' => ['source' => 'tok_visa', 'foo' => 'bar'],
                ];
                foreach ($steps as $step => $params) {
                    $story->tell($step, $create($params));
                }
            },
            'bank transfer that the application applies' => function (Story $story): void {
                $story->followCharges();
                $stripe = $story->stripe;
                $customer = $story->customer(null);
                $stripe->customers->update($customer, ['cash_balance' => ['settings' => ['reconciliation_mode' => 'manual']]]);
                $story->tell('settings', fn () => $stripe->customers->retrieveCashBalance($customer));
                $payment = $story->tell('payment', fn () => $stripe->paymentIntents->create(self::transfer($customer)))->id;
                $story->tell('its method', fn () => $stripe->paymentMethods->retrieve($stripe->paymentIntents->retrieve($payment)->payment_method));
                $apply = fn (array $params): Closure => fn () => $stripe->paymentIntents->applyCustomerBalance($payment, $params);
                $story->tell('without cash', $apply([]));
                $stripe->testHelpers->customers->fundCashBalance($customer, ['amount' => 1500, 'currency' => 'gbp']);
                $story->tell('more than the cash', $apply(['amount' => 1800, 'currency' => 'gbp']));
                $story->tell('more than the payment', $apply(['amount' => 2500, 'currency' => 'gbp']));
                $story->tell('no currency', $apply(['amount' => 500]));
                $story->tell('another currency', $apply(['amount' => 500, 'currency' => 'usd']));
                $story->tell('nothing', $apply(['amount' => 0, 'currency' => 'gbp']));
                $story->tell('part', $apply(['amount' => 500, 'currency' => 'gbp']));
                $story->tell('payment with a part', fn () => $stripe->paymentIntents->retrieve($payment));
                $stripe->testHelpers->customers->fundCashBalance($customer, ['amount' => 500, 'currency' => 'gbp']);
                $story->tell('the rest', $apply([]));
                $paid = $story->tell('paid', fn () => $stripe->paymentIntents->retrieve($payment));
                $story->tell('charge', fn () => $stripe->charges->retrieve($paid->latest_charge));
                $story->tell('again', $apply([]));
                $story->tell('unknown', fn () => $stripe->paymentIntents->applyCustomerBalance('pi_nope'));
                $story->tell('movements', fn () => $stripe->customers->allCashBalanceTransactions($customer));
            },
            'bank transfer that is canceled' => function (Story $story): void {
                $stripe = $story->stripe;
                $customer = $story->customer(null);
                $stripe->customers->updateCashBalance($customer, ['settings' => ['reconciliation_mode' => 'manual']]);
                $payment = $stripe->paymentIntents->create(self::transfer($customer))->id;
                $stripe->testHelpers->customers->fundCashBalance($customer, ['amount' => 500, 'currency' => 'gbp']);
                $stripe->paymentIntents->applyCustomerBalance($payment, ['amount' => 300, 'currency' => 'gbp']);
                $story->tell('canceled', fn () => $stripe->paymentIntents->cancel($payment));
                $story->tell('cash', fn () => $stripe->customers->retrieveCashBalance($customer));
                $story->tell('movements', fn () => $stripe->customers->allCashBalanceTransactions($customer));
                $story->tell('used after all', fn () => $stripe->paymentIntents->applyCustomerBalance($payment));
                $story->tell('deleted with cash', fn () => $stripe->customers->delete($customer));
                self::spend($story, $customer, 500);
            },
            'bank transfer that Stripe applies' => function (Story $story): void {
                $stripe = $story->stripe;
                $customer = $story->customer(null);
                $few = fn (string $id): array => array_intersect_key($stripe->paymentIntents->retrieve($id)->toArray(), array_flip(['amount', 'amount_received', 'status', 'last_payment_error']));
                $payment = $stripe->paymentIntents->create(self::transfer($customer))->id;
                $stripe->testHelpers->customers->fundCashBalance($customer, ['amount' => 700, 'currency' => 'gbp']);
                $left = fn () => $stripe->paymentIntents->retrieve($payment)->next_action?->display_bank_transfer_instructions?->amount_remaining;
                $story->tell('part', fn () => $story->soon($left, fn ($left): bool => $left === 1300));
                $stripe->testHelpers->customers->fundCashBalance($customer, ['amount' => 1500, 'currency' => 'gbp']);
                $story->soon($left, fn ($left): bool => $left === null);
                $story->tell('paid', fn () => $few($payment));
                $story->tell('cash', fn () => $stripe->customers->retrieveCashBalance($customer));
                $story->tell('paid at once', fn () => $few($stripe->paymentIntents->create(self::transfer($customer, ['amount' => 150]))->id));
                $story->tell('too little cash and no transfer', fn () => $stripe->paymentIntents->create(self::transfer($customer, ['amount' => 100, 'payment_method_options' => []])));
                $story->tell('the last of it', fn () => $few($stripe->paymentIntents->create(self::transfer($customer, ['amount' => 50, 'payment_method_options' => []]))->id));
                $story->tell('movements', fn () => $stripe->customers->allCashBalanceTransactions($customer));
                $story->tell('no customer', fn () => $stripe->paymentIntents->create(['amount' => 100, 'currency' => 'gbp'] + self::of('customer_balance')));
                $story->tell('captured later', fn () => $stripe->paymentIntents->create(['capture_method' => 'manual'] + self::transfer($customer)));
                $story->tell('another kind of transfer', fn () => $stripe->paymentIntents->create(self::transfer($customer, ['currency' => 'usd'])));
            },
            'bank transfer in euros' => fn (Story $story) => self::transferFrom($story, 'eur', ['type' => 'eu_bank_transfer', 'eu_bank_transfer' => ['country' => 'FR']]),
            'bank transfer in dollars' => fn (Story $story) => self::transferFrom($story, 'usd', ['type' => 'us_bank_transfer']),
            'where euros can be sent' => function (Story $story): void {
                $customer = $story->customer(null);
                foreach (['DE', 'IE', 'NL', 'BE'] as $country) {
                    $wanted = ['type' => 'eu_bank_transfer', 'eu_bank_transfer' => ['country' => $country]];
                    $payment = $story->tell("payment to {$country}", fn () => $story->stripe->paymentIntents->create(['currency' => 'eur', 'payment_method_options' => ['customer_balance' => ['funding_type' => 'bank_transfer', 'bank_transfer' => $wanted]]] + self::transfer($customer)));
                    $story->tell("country of {$country}", fn () => $payment?->next_action->display_bank_transfer_instructions->financial_addresses[0]->iban->country);
                    $story->tell("instructions for {$country}", fn () => $story->stripe->customers->createFundingInstructions($customer, ['funding_type' => 'bank_transfer', 'currency' => 'eur', 'bank_transfer' => $wanted])->bank_transfer->country);
                    $payment !== null && $story->stripe->paymentIntents->cancel($payment->id);
                }
            },
            'cash of a canceled bank transfer' => function (Story $story): void {
                $stripe = $story->stripe;
                $customer = $story->customer(null);
                $left = fn (string $payment): Closure => fn () => $stripe->paymentIntents->retrieve($payment)->next_action?->display_bank_transfer_instructions?->amount_remaining;
                $first = $stripe->paymentIntents->create(self::transfer($customer))->id;
                $stripe->testHelpers->customers->fundCashBalance($customer, ['amount' => 500, 'currency' => 'gbp']);
                $story->tell('first', fn () => $story->soon($left($first), fn ($left): bool => $left === 1500));
                $second = $stripe->paymentIntents->create(self::transfer($customer))->id;
                $story->tell('canceled', fn () => $stripe->paymentIntents->cancel($first));
                $story->tell('second', fn () => $story->soon($left($second), fn ($left): bool => $left === 1500));
                $story->tell('cash', fn () => $stripe->customers->retrieveCashBalance($customer));
                $third = $stripe->paymentIntents->create(self::transfer($customer, ['amount' => 300]))->id;
                $stripe->paymentIntents->cancel($second);
                $story->soon($left($third), fn ($left): bool => $left === null);
                $story->tell('third', fn () => $stripe->paymentIntents->retrieve($third));
                $story->tell('cash that is left', fn () => $stripe->customers->retrieveCashBalance($customer));
                $story->tell('movements', fn () => $stripe->customers->allCashBalanceTransactions($customer));
                // Stripe only deletes a customer without cash.
                $stripe->paymentIntents->create(self::transfer($customer, ['amount' => 200, 'payment_method_options' => []]));
            },
            'bank account that pays after microdeposits' => function (Story $story): void {
                $story->followCharges();
                $stripe = $story->stripe;
                $payment = $story->tell('waiting', fn () => $stripe->paymentIntents->create(self::debit('pm_usBankAccount_failMicrodeposits')))->id;
                self::giveUp($story, $payment);
                $verify = fn (array $proof): Closure => fn () => $stripe->paymentIntents->verifyMicrodeposits($payment, $proof);
                $story->tell('wrong', $verify(['amounts' => [7, 8]]));
                $verified = $story->tell('verified', $verify(['amounts' => [45, 32]]));
                $story->tell('charge', fn () => $stripe->charges->retrieve($verified->latest_charge));
                $story->tell('verified again', $verify(['descriptor_code' => 'SM11AA']));
                $story->tell('canceled', fn () => $stripe->paymentIntents->cancel($payment));
                $story->tell('charge after that', fn () => $stripe->charges->retrieve($verified->latest_charge));
                $story->tell('unknown', fn () => $stripe->paymentIntents->verifyMicrodeposits('pi_nope', ['amounts' => [32, 45]]));
                $story->tell('pounds', fn () => $stripe->paymentIntents->create(['currency' => 'gbp'] + self::debit('pm_usBankAccount_success')));
                $story->tell('captured later', fn () => $stripe->paymentIntents->create(['capture_method' => 'manual'] + self::debit('pm_usBankAccount_success')));
                $story->tell('by card', fn () => $stripe->paymentIntents->create(self::debit('pm_card_visa')));
            },
            'microdeposits that are refused' => function (Story $story): void {
                $story->followCharges();
                $stripe = $story->stripe;
                $created = $stripe->paymentIntents->create(self::debit('pm_usBankAccount_failMicrodeposits'));
                $payment = $created->id;
                self::giveUp($story, $payment);
                $verify = fn (string $payment, array $proof): Closure => fn () => $stripe->paymentIntents->verifyMicrodeposits($payment, $proof);
                $story->tell('both', $verify($payment, ['amounts' => [32, 45], 'descriptor_code' => 'SM11AA']));
                $story->tell('one amount', $verify($payment, ['amounts' => [32]]));
                $story->tell('neither', $verify($payment, []));
                $story->tell('too often', $verify($payment, ['amounts' => [10, 11]]));
                $failed = $story->tell('failed', fn () => $stripe->paymentIntents->retrieve($payment));
                $story->tell('its charge', fn () => $stripe->charges->retrieve($failed->latest_charge));
                $late = $stripe->paymentIntents->create(self::debit('pm_usBankAccount_failMicrodeposits'))->id;
                self::giveUp($story, $late);
                $story->tell('too late', $verify($late, ['descriptor_code' => 'SM44DD']));
                $story->tell('the same account', fn () => $stripe->paymentIntents->confirm($payment, ['payment_method' => $created->payment_method]));
                $story->tell('another account', fn () => $stripe->paymentIntents->confirm($payment, ['payment_method' => 'pm_usBankAccount_failMicrodeposits']));
                $story->tell('wrong again', $verify($payment, ['amounts' => [7, 8]]));
                $stripe->paymentIntents->cancel($payment); // Otherwise the account fails by itself a few seconds later.
            },
            'bank account that is saved' => function (Story $story): void {
                $stripe = $story->stripe;
                $customer = $story->customer(null);
                $save = fn (array $params): Closure => fn () => $stripe->setupIntents->create($params + ['customer' => $customer, 'confirm' => true, 'mandate_data' => ['customer_acceptance' => ['type' => 'offline']]] + self::of('us_bank_account'));
                $setup = $story->tell('waiting', $save(['payment_method' => 'pm_usBankAccount_failMicrodeposits']));
                $verify = fn (string $setup, array $proof): Closure => fn () => $stripe->setupIntents->verifyMicrodeposits($setup, $proof);
                $story->tell('not saved yet', fn () => $stripe->paymentMethods->retrieve($setup->payment_method));
                $story->tell('attached too early', fn () => $stripe->paymentMethods->attach($setup->payment_method, ['customer' => $customer]));
                $story->tell('attached without microdeposits', fn () => $stripe->paymentMethods->attach('pm_usBankAccount_failMicrodeposits', ['customer' => $customer]));
                $story->tell('wrong', $verify($setup->id, ['descriptor_code' => 'SM99ZZ']));
                $story->tell('verified', $verify($setup->id, ['descriptor_code' => 'SM11AA']));
                $story->tell('verified again', $verify($setup->id, ['descriptor_code' => 'SM11AA']));
                $story->tell('saved', fn () => $stripe->paymentMethods->all(['customer' => $customer, 'type' => 'us_bank_account']));
                $late = $save(['payment_method' => 'pm_usBankAccount_failMicrodeposits'])()->id;
                $story->tell('too late', $verify($late, ['amounts' => [40, 41]]));
                $often = $save(['payment_method' => 'pm_usBankAccount_failMicrodeposits'])()->id;
                $story->tell('too often', $verify($often, ['descriptor_code' => 'SM33CC']));
                $story->tell('needs no microdeposits', $save(['payment_method' => 'pm_usBankAccount_success']));
                $bare = $stripe->setupIntents->create(['payment_method' => 'pm_usBankAccount_success'] + self::of('us_bank_account'))->id;
                $story->tell('no mandate', fn () => $stripe->setupIntents->confirm($bare));
                $story->tell('unknown', $verify('seti_nope', ['amounts' => [32, 45]]));
            },
            // Stripe only lets some accounts raise an authorisation, so this stays with what it refuses to all.
            'raising an authorisation that was not asked for' => function (Story $story): void {
                $stripe = $story->stripe;
                $card = 'pm_card_debit_incrementalAuthAuthorized';
                $payment = $stripe->paymentIntents->create(['amount' => 1000, 'currency' => 'usd', 'confirm' => true, 'capture_method' => 'manual', 'payment_method' => $card] + self::of('card'))->id;
                self::giveUp($story, $payment);
                $raise = fn (string $payment, array $params): Closure => fn () => $stripe->paymentIntents->incrementAuthorization($payment, $params);
                $story->tell('raised', $raise($payment, ['amount' => 1500]));
                foreach (['Long enough hotel stays', 'Hotel <b>', '12345', ''] as $descriptor) {
                    $story->tell("descriptor '{$descriptor}'", $raise($payment, ['amount' => 1500, 'statement_descriptor' => $descriptor]));
                }
                $story->tell('no amount', $raise($payment, []));
                $story->tell('unknown', $raise('pi_nope', ['amount' => 1500]));
                $stripe->paymentIntents->capture($payment);
                $story->tell('after the capture', $raise($payment, ['amount' => 1500]));
                $story->tell('its card', fn () => $stripe->paymentMethods->retrieve($card));
                $story->tell('a card that declines it', fn () => $stripe->paymentMethods->retrieve('pm_card_credit_disableEnterpriseCardFeatures'));
            },
        ];
    }
}
