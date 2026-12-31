<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Tests\Contract;

use Closure;
use JonoBuilds\StripeFake\Tests\Version;
use Stripe\Issuing\Card;
use Stripe\StripeClient;
use Stripe\Treasury\CreditReversal;
use Stripe\Treasury\DebitReversal;
use Stripe\Treasury\FinancialAccount;
use Stripe\Treasury\InboundTransfer;
use Stripe\Treasury\OutboundPayment;
use Stripe\Treasury\OutboundTransfer;

/** Stories about financial accounts and the money that they send and receive, in the US sandbox. */
final class TreasuryStories
{
    /** @return array<string, Closure(Story): void> */
    public static function all(): array
    {
        return [...self::accounts(), ...self::payments(), ...self::received(), ...self::transfers()];
    }

    /** @return array<string, Closure(Story): void> */
    private static function accounts(): array
    {
        return [
            'banked: an account' => function (Story $story): void {
                $seller = IssuingSeller::of($story);
                $accounts = $seller->stripe->treasury->financialAccounts;
                $asked = ['requested' => true];
                $story->tell('no currency', fn () => $accounts->create(['supported_currencies' => []]));
                $story->tell('another currency', fn () => $accounts->create(['supported_currencies' => ['eur']]));
                $story->tell('two currencies', fn () => $accounts->create(['supported_currencies' => ['usd', 'eur']]));
                $made = $story->tell('made', fn () => $accounts->create(['supported_currencies' => ['usd'], 'features' => ['financial_addresses' => ['aba' => $asked], 'outbound_payments' => ['ach' => $asked]], 'metadata' => ['a' => 'b']]));
                $isReady = fn (FinancialAccount $one): bool => ($one->pending_features ?? []) === [];
                $story->soon(fn () => $accounts->retrieve($made->id), $isReady, 90);
                $story->tell('ready', fn () => $accounts->retrieve($made->id));
                $story->tell('with its features', fn () => $accounts->retrieve($made->id, ['expand' => ['features']]));
                $story->tell('its features', fn () => $accounts->retrieveFeatures($made->id));
                $story->tell('one more', fn () => $accounts->updateFeatures($made->id, ['intra_stripe_flows' => $asked]));
                $story->soon(fn () => $accounts->retrieve($made->id), $isReady, 60);
                $story->tell('one less', fn () => $accounts->update($made->id, ['features' => ['outbound_payments' => ['ach' => ['requested' => false]]]]));
                $story->soon(fn () => $accounts->retrieve($made->id), fn (FinancialAccount $one): bool => ! in_array('outbound_payments.ach', $one->active_features ?? [], true), 30);
                $story->tell('after that', fn () => $accounts->retrieve($made->id, ['expand' => ['features']]));
                $story->tell('restricted', fn () => $accounts->update($made->id, ['platform_restrictions' => ['inbound_flows' => 'restricted']]));
                $story->tell('restricted: features', fn () => $accounts->retrieveFeatures($made->id));
                $story->tell('open again', fn () => $accounts->update($made->id, ['platform_restrictions' => ['inbound_flows' => 'unrestricted'], 'metadata' => ['a' => '']]));
                $close = fn () => $seller->stripe->request('post', "/v1/treasury/financial_accounts/{$made->id}/close", [], []);
                if (Version::isBefore('2025-01-27')) { // Not documented yet, but the seller has room for three accounts only.
                    $story->isReal() && $close();

                    return;
                }
                $story->tell('closed', $close);
                $story->tell('closed again', $close);
                $story->tell('changed after that', fn () => $accounts->update($made->id, ['metadata' => ['c' => 'd']]));
                $story->tell('looked up', fn () => $accounts->retrieve($made->id));
                $story->tell('money for it', fn () => $seller->stripe->testHelpers->treasury->receivedCredits->create(['financial_account' => $made->id, 'network' => 'ach', 'amount' => 500, 'currency' => 'usd']));
                $story->tell('money from it', fn () => $seller->stripe->testHelpers->treasury->receivedDebits->create(['financial_account' => $made->id, 'network' => 'ach', 'amount' => 500, 'currency' => 'usd']));
                $story->tell('unknown', fn () => $accounts->retrieve('fa_none'));
            },
            'banked: an account that still has something' => function (Story $story): void {
                $shared = IssuingSeller::of($story)->money;
                $seller = IssuingSeller::of($story, isNew: true);
                $treasury = $seller->stripe->treasury;
                $close = fn () => $seller->stripe->request('post', "/v1/treasury/financial_accounts/{$seller->money}/close", [], []);
                $card = $seller->card()->id;
                $bought = $seller->stripe->testHelpers->issuing->authorizations->create(['card' => $card, 'amount' => 2500]);
                $story->tell('a purchase', fn () => $treasury->financialAccounts->retrieve($seller->money));
                $story->tell('its transaction', fn () => $treasury->transactions->retrieve($bought->treasury->transaction, ['expand' => ['entries']]));
                $seller->stripe->testHelpers->issuing->authorizations->capture($bought->id, ['capture_amount' => 2000]);
                $story->tell('its transaction after that', fn () => $treasury->transactions->retrieve($bought->treasury->transaction, ['expand' => ['entries']]));
                $story->tell('the debit', fn () => $treasury->receivedDebits->all(['financial_account' => $seller->money]));
                $refunded = $seller->stripe->testHelpers->issuing->transactions->createUnlinkedRefund(['card' => $card, 'amount' => 300]);
                $story->tell('the credit', fn () => $treasury->receivedCredits->retrieve((string) $refunded->treasury?->received_credit));
                $rest = $treasury->financialAccounts->retrieve($seller->money)->balance->cash['usd'];
                $seller->stripe->testHelpers->treasury->receivedDebits->create(['financial_account' => $seller->money, 'network' => 'ach', 'amount' => $rest, 'currency' => 'usd']);
                $isClosed = ! Version::isBefore('2025-01-27'); // Whether this is documented.
                $isClosed && $story->tell('closed', $close);
                $story->tell('transactions', fn () => $treasury->transactions->all(['financial_account' => $seller->money]));
                $story->tell('transactions by status', fn () => count($treasury->transactions->all(['financial_account' => $seller->money, 'status' => 'posted', 'order_by' => 'posted_at'])->data));
                $story->tell('transactions without an order', fn () => $treasury->transactions->all(['financial_account' => $seller->money, 'status_transitions' => ['posted_at' => ['gte' => 1]]]));
                $story->tell('transactions of all accounts', fn () => count($treasury->transactions->all(['limit' => 1])->data));
                $story->tell('entries', fn () => $treasury->transactionEntries->all(['financial_account' => $seller->money]));
                $sendsOn = fn () => $seller->stripe->request('post', "/v1/treasury/financial_accounts/{$seller->money}/close", ['forwarding_settings' => ['type' => 'financial_account', 'financial_account' => $shared]], []);
                if (! $isClosed) {
                    $story->isReal() && $sendsOn();

                    return;
                }
                $story->tell('closed and sent on', $sendsOn);
                $story->soon(fn () => $seller->stripe->issuing->cards->retrieve($card), fn (Card $one): bool => $one->status === 'canceled', 60);
                $story->tell('its card', fn () => $seller->stripe->issuing->cards->retrieve($card));
            },
        ];
    }

    /** @return array<string, Closure(Story): void> */
    private static function payments(): array
    {
        return [
            'banked: a payment' => function (Story $story): void {
                [$seller, $pays] = self::payer($story);
                $treasury = $seller->stripe->treasury;
                $tests = $seller->stripe->testHelpers->treasury->outboundPayments;
                $paid = $story->tell('made', fn () => $pays(1500, ['description' => 'Rent', 'statement_descriptor' => 'RENT', 'metadata' => ['a' => 'b'], 'end_user_details' => ['present' => true, 'ip_address' => '8.8.8.8']]));
                $look = fn (string $transaction) => $treasury->transactions->retrieve($transaction, ['expand' => ['entries', 'flow_details']]);
                $story->tell('its transaction', fn () => $look($paid->transaction));
                $story->tell('returned too early', fn () => $tests->returnOutboundPayment($paid->id));
                $story->tell('posted', fn () => $tests->post($paid->id));
                $story->tell('its transaction after that', fn () => $look($paid->transaction));
                $story->tell('posted again', fn () => $tests->post($paid->id));
                $story->tell('failed after that', fn () => $tests->fail($paid->id));
                $story->tell('canceled after that', fn () => $treasury->outboundPayments->cancel($paid->id));
                $back = $story->tell('returned', fn () => $tests->returnOutboundPayment($paid->id, ['returned_details' => ['code' => 'account_closed']]));
                $story->tell('the transaction of the return', fn () => $look((string) $back->returned_details?->transaction));
                $story->tell('returned again', fn () => $tests->returnOutboundPayment($paid->id));
            },
            'banked: payments that end otherwise' => function (Story $story): void {
                [$seller, $pays] = self::payer($story);
                $treasury = $seller->stripe->treasury;
                $tests = $seller->stripe->testHelpers->treasury->outboundPayments;
                $failed = $pays(1000);
                $story->tell('failed', fn () => $tests->fail($failed->id));
                $story->tell('its transaction', fn () => $treasury->transactions->retrieve($failed->transaction, ['expand' => ['entries']]));
                $story->tell('posted after that', fn () => $tests->post($failed->id));
                $canceled = $pays(1000);
                $story->tell('canceled', fn () => $treasury->outboundPayments->cancel($canceled->id));
                $story->tell('its transaction as well', fn () => $treasury->transactions->retrieve($canceled->transaction, ['expand' => ['entries']]));
                $story->tell('canceled again', fn () => $treasury->outboundPayments->cancel($canceled->id));
                $returned = $pays(1000);
                $tests->post($returned->id);
                $story->tell('returned without a reason', fn () => $tests->returnOutboundPayment($returned->id));
                $wire = $story->tell('by wire', fn () => $pays(1000, ['destination_payment_method_options' => ['us_bank_account' => ['network' => 'us_domestic_wire']]]));
                if (Version::isBefore('2024-04-10')) { // Without tracking details.
                    return;
                }
                $story->tell('with a number too early', fn () => $seller->stripe->request('post', "/v1/test_helpers/treasury/outbound_payments/{$wire->id}", ['tracking_details' => ['type' => 'us_domestic_wire', 'us_domestic_wire' => ['imad' => '20220217MMQFMP31005597', 'omad' => '20220217MMQFMP31005598']]], []));
                $tests->post($wire->id);
                $story->tell('with a number', fn () => $seller->stripe->request('post', "/v1/test_helpers/treasury/outbound_payments/{$wire->id}", ['tracking_details' => ['type' => 'us_domestic_wire', 'us_domestic_wire' => ['imad' => '20220217MMQFMP31005597', 'omad' => '20220217MMQFMP31005598']]], []));
                $story->tell('with the wrong number', fn () => $seller->stripe->request('post', "/v1/test_helpers/treasury/outbound_payments/{$wire->id}", ['tracking_details' => ['type' => 'ach', 'ach' => ['trace_id' => '1234']]], []));
            },
            'banked: payments by themselves' => function (Story $story): void {
                $seller = null;
                foreach (['success' => 'posted', 'accountClosed' => 'returned', 'noAccount' => 'returned'] as $bank => $end) {
                    [$seller, $pays] = self::payer($story, "pm_usBankAccount_{$bank}", $seller);
                    $paid = $story->tell("{$bank}: made", fn () => $pays(1000));
                    if ($paid === null) {
                        continue;
                    }
                    $story->passes('10 seconds');
                    $payments = $seller->stripe->treasury->outboundPayments;
                    $story->soon(fn () => $payments->retrieve($paid->id), fn (OutboundPayment $one): bool => $one->status === $end, 20);
                    $story->tell("{$bank}: later", fn () => $payments->retrieve($paid->id));
                }
            },
            'banked: a payment to another account' => function (Story $story): void {
                $seller = IssuingSeller::of($story);
                $treasury = $seller->stripe->treasury;
                [$platform, $theirs] = self::platform($story);
                $own = $seller->otherMoney();
                $sends = fn (int $amount, string $to, array $with = []) => $treasury->outboundPayments->create($with + ['financial_account' => $seller->money, 'amount' => $amount, 'currency' => 'usd', 'destination_payment_method_data' => ['type' => 'financial_account', 'financial_account' => $to]]);
                $story->tell('to an account of its own', fn () => $sends(100, $own));
                $story->tell('to itself', fn () => $sends(100, $seller->money));
                $story->tell('to nobody', fn () => $sends(100, 'fa_none'));
                $paid = $story->tell('made', fn () => $sends(1200, $theirs, ['statement_descriptor' => 'GIFT']));
                $story->soon(fn () => $treasury->outboundPayments->retrieve($paid->id), fn (OutboundPayment $one): bool => $one->status === 'posted');
                $story->tell('later', fn () => $treasury->outboundPayments->retrieve($paid->id));
                $story->tell('its transaction', fn () => $treasury->transactions->retrieve($paid->transaction, ['expand' => ['entries']]));
                $credit = $platform->treasury->receivedCredits->all(['financial_account' => $theirs, 'limit' => 1, 'linked_flows' => ['source_flow_type' => 'outbound_payment']])->data[0]->id;
                $story->tell('received', fn () => $platform->treasury->receivedCredits->retrieve($credit));
                $story->tell('given back', fn () => $platform->treasury->creditReversals->create(['received_credit' => $credit]));
                if (Version::isBefore('2025-01-27')) { // Transfers go to banks only.
                    return;
                }
                $moved = $story->tell('a transfer', fn () => $treasury->outboundTransfers->create(['financial_account' => $seller->money, 'amount' => 800, 'currency' => 'usd', 'destination_payment_method_data' => ['type' => 'financial_account', 'financial_account' => $own]]));
                $story->waits(4);
                $story->tell('the transfer later', fn () => $treasury->outboundTransfers->retrieve($moved->id));
                $moved = $story->tell('received as well', fn () => $treasury->receivedCredits->all(['financial_account' => $own, 'limit' => 1]))->data[0]->id;
                $story->tell('a transfer given back', fn () => $treasury->creditReversals->create(['received_credit' => $moved]));
            },
            'banked: payments that Stripe refuses' => function (Story $story): void {
                [$seller, $pays] = self::payer($story);
                foreach (['nothing' => [0], 'less than nothing' => [-5], 'too much' => [900000000], 'another currency' => [100, ['currency' => 'eur']], 'an unknown account' => [100, ['financial_account' => 'fa_none']], 'an unknown bank' => [100, ['destination_payment_method' => 'pm_none']],
                    'a long text' => [100, ['statement_descriptor' => str_repeat('RENT ', 40)]], 'no address' => [100, ['end_user_details' => ['present' => true]]], 'a bank and its details' => [100, ['destination_payment_method_data' => ['type' => 'financial_account', 'financial_account' => $seller->money]]],
                ] as $name => $with) {
                    $story->tell($name, fn () => $pays(...$with));
                }
                $story->tell('without a bank', fn () => $seller->stripe->treasury->outboundPayments->create(['financial_account' => $seller->money, 'amount' => 100, 'currency' => 'usd']));
                $story->tell('without a customer', fn () => $seller->stripe->treasury->outboundPayments->create(['financial_account' => $seller->money, 'amount' => 100, 'currency' => 'usd', 'destination_payment_method' => 'pm_usBankAccount']));
            },
        ];
    }

    /** @return array<string, Closure(Story): void> */
    private static function received(): array
    {
        return [
            'banked: money that arrives' => function (Story $story): void {
                $seller = IssuingSeller::of($story);
                $treasury = $seller->stripe->treasury;
                $tests = $seller->stripe->testHelpers->treasury->receivedCredits;
                $gets = fn (array $with = []) => $tests->create($with + ['financial_account' => $seller->money, 'network' => 'ach', 'amount' => 1100, 'currency' => 'usd']);
                $credit = $story->tell('by ACH', fn () => $gets(['description' => 'Salary']));
                $story->tell('its transaction', fn () => $treasury->transactions->retrieve($credit->transaction, ['expand' => ['entries']]));
                $wire = $story->tell('by wire', fn () => $gets(['network' => 'us_domestic_wire']));
                $story->tell('the wire given back', fn () => $treasury->creditReversals->create(['received_credit' => $wire->id]));
                $back = $story->tell('given back', fn () => $treasury->creditReversals->create(['received_credit' => $credit->id, 'metadata' => ['a' => 'b']]));
                $story->tell('given back twice', fn () => $treasury->creditReversals->create(['received_credit' => $credit->id]));
                $story->passes('10 seconds');
                $story->soon(fn () => $treasury->creditReversals->retrieve($back->id), fn (CreditReversal $one): bool => $one->status === 'posted', 20);
                $story->tell('given back later', fn () => $treasury->creditReversals->retrieve($back->id));
                $story->tell('the credit after that', fn () => $treasury->receivedCredits->retrieve($credit->id));
                $story->tell('the transaction of the reversal', fn () => $treasury->transactions->retrieve($back->transaction, ['expand' => ['entries']]));
                $story->tell('nothing', fn () => $gets(['amount' => 0]));
                $story->tell('another currency', fn () => $gets(['currency' => 'eur']));
                $story->tell('an unknown credit', fn () => $treasury->creditReversals->create(['received_credit' => 'rc_none']));
                $story->tell('an unknown account', fn () => $gets(['financial_account' => 'fa_none']));
            },
            'banked: money that others take' => function (Story $story): void {
                $seller = IssuingSeller::of($story);
                $treasury = $seller->stripe->treasury;
                $takes = fn (array $with = []) => $seller->stripe->testHelpers->treasury->receivedDebits->create($with + ['financial_account' => $seller->money, 'network' => 'ach', 'amount' => 1100, 'currency' => 'usd']);
                $debit = $story->tell('by ACH', fn () => $takes(['description' => 'Water']));
                $story->tell('its transaction', fn () => $treasury->transactions->retrieve($debit->transaction, ['expand' => ['entries']]));
                $back = $story->tell('taken back', fn () => $treasury->debitReversals->create(['received_debit' => $debit->id]));
                $story->tell('taken back twice', fn () => $treasury->debitReversals->create(['received_debit' => $debit->id]));
                $story->passes('10 seconds');
                $back = $story->soon(fn () => $treasury->debitReversals->retrieve($back->id), fn (DebitReversal $one): bool => $one->status === 'succeeded', 20);
                $story->tell('taken back later', fn () => $treasury->debitReversals->retrieve($back->id));
                $story->tell('the debit after that', fn () => $treasury->receivedDebits->retrieve($debit->id));
                $story->tell('the transaction of the reversal', fn () => $treasury->transactions->retrieve((string) $back->transaction, ['expand' => ['entries']]));
                $poor = $story->tell('too much', fn () => $takes(['amount' => 900000000]));
                $story->tell('too much and taken back', fn () => $treasury->debitReversals->create(['received_debit' => $poor->id]));
                $story->tell('by wire', fn () => $takes(['network' => 'us_domestic_wire']));
            },
        ];
    }

    /** @return array<string, Closure(Story): void> */
    private static function transfers(): array
    {
        return [
            'banked: transfers from a bank account' => function (Story $story): void {
                [$stripe, $account, $bank] = self::platform($story);
                $treasury = $stripe->treasury;
                $tests = $stripe->testHelpers->treasury->inboundTransfers;
                $pulls = fn (array $with = []) => $treasury->inboundTransfers->create($with + ['financial_account' => $account, 'amount' => 700, 'currency' => 'usd', 'origin_payment_method' => $bank]);
                $done = $story->tell('made', fn () => $pulls(['description' => 'Savings']));
                $done = $story->tell('succeeded', fn () => $tests->succeed($done->id));
                $done = $story->soon(fn () => $treasury->inboundTransfers->retrieve($done->id), fn (InboundTransfer $one): bool => $one->transaction !== null);
                $story->tell('its transaction', fn () => $treasury->transactions->retrieve($done->transaction, ['expand' => ['entries']]));
                $story->tell('failed after that', fn () => $tests->fail($done->id));
                $story->tell('canceled after that', fn () => $treasury->inboundTransfers->cancel($done->id));
                $done = $story->tell('returned', fn () => $tests->returnInboundTransfer($done->id));
                $story->tell('the debit of the return', fn () => $treasury->receivedDebits->retrieve((string) $done->linked_flows->received_debit));
                $story->tell('returned again', fn () => $tests->returnInboundTransfer($done->id));
                $early = $pulls();
                $story->tell('returned early', fn () => $tests->returnInboundTransfer($early->id));
                $failed = $pulls();
                $story->tell('failed', fn () => $tests->fail($failed->id, ['failure_details' => ['code' => 'insufficient_funds']]));
                $unexplained = $pulls();
                $story->tell('failed without a reason', fn () => $tests->fail($unexplained->id));
                $canceled = $pulls();
                $story->tell('canceled', fn () => $treasury->inboundTransfers->cancel($canceled->id));
                $story->tell('of nothing', fn () => $pulls(['amount' => 0]));
                $story->tell('from an unknown bank', fn () => $pulls(['origin_payment_method' => 'pm_none']));
                $story->tell('from a bank of nobody', fn () => $pulls(['origin_payment_method' => 'pm_usBankAccount']));
            },
            'banked: transfers to a bank account' => function (Story $story): void {
                [$stripe, $account, $bank] = self::platform($story);
                $treasury = $stripe->treasury;
                $tests = $stripe->testHelpers->treasury->outboundTransfers;
                $sends = fn (array $with = []) => $treasury->outboundTransfers->create($with + ['financial_account' => $account, 'amount' => 700, 'currency' => 'usd', 'destination_payment_method' => $bank]);
                $done = $story->tell('made', fn () => $sends(['description' => 'Profit']));
                $story->tell('its transaction', fn () => $treasury->transactions->retrieve($done->transaction, ['expand' => ['entries']]));
                $story->tell('posted', fn () => $tests->post($done->id));
                $story->tell('returned', fn () => $tests->returnOutboundTransfer($done->id, ['returned_details' => ['code' => 'declined']]));
                $failed = $sends();
                $story->tell('failed', fn () => $tests->fail($failed->id));
                $canceled = $sends();
                $story->tell('canceled', fn () => $treasury->outboundTransfers->cancel($canceled->id));
                $story->tell('its transaction as well', fn () => $treasury->transactions->retrieve($canceled->transaction, ['expand' => ['entries']]));
                $story->tell('too much', fn () => $sends(['amount' => 900000000]));
                $plain = $story->tell('to a bank of nobody', fn () => $sends(['destination_payment_method' => 'pm_usBankAccount']));
                $story->passes('10 seconds');
                $story->soon(fn () => $treasury->outboundTransfers->retrieve($plain->id), fn (OutboundTransfer $one): bool => $one->status === 'posted', 20);
            },
        ];
    }

    /** @return array{IssuingSeller, Closure(int, array<string, mixed>=): OutboundPayment} The seller, and how it pays someone's bank account. */
    private static function payer(Story $story, string $bank = 'pm_usBankAccount_processing', ?IssuingSeller $seller = null): array
    {
        $seller ??= IssuingSeller::of($story);
        $customer = $seller->stripe->customers->create(['name' => 'Bo'])->id;
        $bank = $seller->stripe->paymentMethods->attach($bank, ['customer' => $customer])->id;

        return [$seller, fn (int $amount, array $with = []): OutboundPayment => $seller->stripe->treasury->outboundPayments->create($with + ['financial_account' => $seller->money, 'amount' => $amount, 'currency' => 'usd', 'customer' => $customer, 'destination_payment_method' => $bank])];
    }

    /** @return array{StripeClient, string, string} The platform itself, its financial account, and its own bank account, which Stripe only saves for a platform. */
    private static function platform(Story $story): array
    {
        $accounts = $story->stripe->treasury->financialAccounts;
        $account = null;
        foreach ($accounts->all(['limit' => 100])->data as $one) {
            $account = $one->status === 'open' && in_array('inbound_transfers.ach', $one->active_features ?? [], true) ? $one->id : $account;
        }
        $isAsked = ['requested' => true];
        $account ??= $accounts->create(['supported_currencies' => ['usd'], 'features' => ['financial_addresses' => ['aba' => $isAsked], 'inbound_transfers' => ['ach' => $isAsked], 'outbound_transfers' => ['ach' => $isAsked]]])->id;
        $story->stripe->testHelpers->treasury->receivedCredits->create(['financial_account' => $account, 'network' => 'ach', 'amount' => 5000, 'currency' => 'usd']);
        $saved = $story->stripe->setupIntents->create([
            'attach_to_self' => true, 'confirm' => true, 'flow_directions' => ['inbound', 'outbound'], 'mandate_data' => ['customer_acceptance' => ['type' => 'offline']], 'payment_method' => 'pm_usBankAccount_processing', 'payment_method_types' => ['us_bank_account'],
        ], ['stripe_version' => '2026-06-24.dahlia']);

        return [$story->stripe, $account, (string) $saved->payment_method];
    }
}
