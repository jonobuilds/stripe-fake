<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * What the payments of a platform do with the money of connected accounts.
 *
 * Follows Stripe's documentation, and was compared with Stripe test mode on 2026-12-29, on 2026-12-16.endive. Several captures were not.
 *
 * @internal
 *
 * @link https://docs.stripe.com/connect/charges
 */
final readonly class Connect
{
    public function __construct(
        private Library $library,
        private Events $events,
        private Balance $balance,
        public Accounts $accounts,
        private Transfers $transfers,
        private ApplicationFees $fees,
        private Delays $delays,
    ) {}

    /**
     * A payment has taken its money. On a connected account your platform gets its fee. With a destination, all of the
     * money goes on to that account, and the fee comes back.
     *
     * @link https://docs.stripe.com/connect/destination-charges
     * @link https://docs.stripe.com/connect/direct-charges
     *
     * @param  Refund|null  $release  For the rest of what was held. The balance then gets all of it, and gives the rest back.
     * @param  bool  $isAnother  Whether an earlier capture has an entry in the balance already.
     */
    public function pass(PaymentIntent $payment, Charge $charge, int $amount, ?Refund $release = null, bool $isAnother = false): void
    {
        $terms = $payment->terms;
        $charge->settlesLater = $this->delays->isOn();
        // "we cap the application fee at the captured amount"
        $fee = $terms->fee === null ? 0 : min(self::left($payment, $terms->fee, $charge->fees), $amount);
        $isDirect = $terms->destination === null && $payment->account !== null;
        // "Stripe converts the charge from the presentment currency to the connected account's settlement currency", or else to that of your platform.
        $payment->settlesIn = $payment->account === null && $terms->onBehalfOf !== null ? $this->transfers->currencyOf($terms->onBehalfOf) : null;
        $transaction = $isAnother ? Id::make('txn') : $charge->balanceTransaction;
        if ($payment->captures > 0) { // One of several, which only Sigma shows.
            $this->library->add(new Record('capture', Id::make('capture'), $payment->account, ['amount' => $amount, 'balance_transaction_id' => $transaction, 'charge_id' => $charge->id, 'created' => Clock::now(), 'currency' => $payment->currency]));
        }
        $this->balance->move('payment', $transaction, PaymentTypes::isCard($charge->type()) ? 'charge' : 'payment', $charge->id, $amount + ($release->amount ?? 0), $payment->currency, $charge->description, $payment->account, $charge->isAvailable, earlier: $isAnother ? $payment->amountReceived - $amount : 0, applicationFee: $isDirect ? $fee : 0, settles: $payment->settlesIn);
        if ($release !== null) {
            $this->balance->move('release', $release->balanceTransaction, 'refund', $release->id, -$release->amount, $payment->currency, $release->about(), $payment->account, $charge->isAvailable, reported: 'partial_capture_reversal', settles: $payment->settlesIn);
        }
        if ($isDirect && $fee > 0) {
            $charge->fees[] = $this->fees->take($fee, $payment->currency, (string) $payment->account, $charge->id, null, $charge->isAvailable);
            $charge->fee ??= $charge->fees[0];
        }
        $passed = min($terms->amount === null ? $amount : self::left($payment, $terms->amount, $charge->transfers), $amount);
        if ($terms->destination === null || ($passed === 0 && $charge->transfers !== [])) {
            return;
        }
        $transfer = $charge->transfers[] = $this->transfers->send($passed, $payment->currency, $terms->destination, $payment->account, $charge, fee: $fee, settles: $payment->settlesIn, texts: $terms->texts);
        $charge->transfer ??= $transfer;
        // Checked in Stripe test mode on 2026-12-29, for each capture method.
        if ($payment->captureFor($charge->type()) === 'automatic_async') {
            $this->events->following(fn () => $this->transfers->announce($transfer));
        } else {
            $this->transfers->announce($transfer);
        }
        if ($fee > 0) {
            $received = (string) $transfer->text('destination_payment');
            $taken = $charge->fees[] = $this->fees->take($fee, $payment->currency, $terms->destination, $received, $charge->id, $charge->isAvailable);
            $charge->fee ??= $taken;
            $shown = $this->library->record('received_payment', $received, $terms->destination)?->values['payment'] ?? null;
            if ($shown instanceof ReceivedPayment) {
                $shown->fee = $taken->id;
                $shown->feeAmount = $fee;
            }
        }
    }

    /**
     * What was agreed on before the first of several captures counts once, for all of them. What a capture names is its own.
     *
     * @param  list<Record>  $earlier
     */
    private static function left(PaymentIntent $payment, int $agreed, array $earlier): int
    {
        return $payment->sharesEachCapture !== null ? $agreed : max(0, $agreed - array_sum(array_map(fn (Record $record): int => $record->number('amount'), $earlier)));
    }

    /**
     * The money of a bank debit was in the balance already, and goes back. Checked in Stripe test mode on 2026-12-29.
     *
     * @link https://docs.stripe.com/reports/balance-transaction-types
     */
    public function takeBack(PaymentIntent $payment, Charge $charge): void
    {
        $this->balance->move('payment', $charge->balanceTransaction, 'payment', $charge->id, $payment->amount, $payment->currency, $charge->description, $payment->account, settles: $payment->settlesIn);
        $charge->failureBalanceTransaction = Id::make('txn');
        $this->balance->move('failure', $charge->failureBalanceTransaction, 'payment_failure_refund', $charge->id, -$payment->amount, $payment->currency, "Funds reversed due to payment {$charge->id} failed", $payment->account, reported: 'charge_failure', undoes: $charge->balanceTransaction);
    }

    /** Whether the transfers of a charge can give back their part of a refund. They all went to the same account. */
    public function ensureReturnable(Charge $charge, int $amount, int $total, bool $isLast): void
    {
        if ($charge->transfers !== []) {
            $this->transfers->ensureReversible($charge->transfers[0], array_sum(array_map(
                fn (Record $transfer): int => ApplicationFees::share($transfer->number('amount'), $transfer->number('amount_reversed'), $amount, $total, $isLast),
                $charge->transfers,
            )));
        }
    }

    /**
     * What a refund may ask for. The first two errors come from Stripe test mode, checked on 2026-12-28.
     *
     * @link https://docs.stripe.com/connect/destination-charges#issue-refunds
     */
    public static function ensureRefundable(Charge $charge, int $amount, bool $isReversing, bool $isRefundingFee): void
    {
        if ($isReversing && $charge->transfer === null) {
            throw StripeError::rule("The transfer of the charge {$charge->id} cannot be reversed, because it has none.");
        }
        if ($isRefundingFee && $charge->fee === null) {
            throw StripeError::rule("The charge {$charge->id} has no application fee to refund.");
        }
        if ($isRefundingFee && $charge->transfer !== null && ! $isReversing) {
            throw StripeError::rule('refund_application_fee also needs reverse_transfer for a payment with a destination.');
        }
        if ($charge->mayCaptureAgain) {
            self::ensureWhole($charge, $amount, $isReversing, $isRefundingFee);
        }
    }

    /**
     * "Stripe doesn't support partial refunds with refund_application_fee=true or reverse_transfer=true." And after "the application fee refund
     * or transfer reversal endpoints, Stripe doesn't support any further refunds with" them. How it words that is not documented.
     *
     * @link https://docs.stripe.com/payments/multicapture#refunds
     */
    private static function ensureWhole(Charge $charge, int $amount, bool $isReversing, bool $isRefundingFee): void
    {
        $isPartial = $amount < $charge->payment->amountReceived - $charge->amountRefunded();
        // Only what is left can be refunded with these parameters, so an earlier part of the fee or the transfer went back by itself.
        $problem = match (true) {
            $isPartial && $isRefundingFee => 'a partial refund with refund_application_fee',
            $isPartial && $isReversing => 'a partial refund with reverse_transfer',
            $isRefundingFee && self::hasGiven($charge->fees, 'amount_refunded') => 'refund_application_fee after a part of the fee was refunded',
            $isReversing && self::hasGiven($charge->transfers, 'amount_reversed') => 'reverse_transfer after a part of the transfer was reversed',
            default => null,
        };
        if ($problem !== null) {
            throw StripeError::rule("Stripe does not support {$problem}, for a payment with multicapture.");
        }
    }

    /**
     * Whether a part of these went back, and not only all of what came from earlier captures.
     *
     * @param  list<Record>  $records
     */
    private static function hasGiven(array $records, string $returned): bool
    {
        $isOver = fn (Record $record): bool => $record->number('amount') > 0 && $record->number($returned) === $record->number('amount');

        return array_filter($records, fn (Record $record): bool => $record->number($returned) > 0 && ! $isOver($record)) !== []
            || ($records !== [] && array_filter($records, $isOver) === $records);
    }

    /**
     * "If the refund results in the entire charge being refunded, the entire transfer is reversed. Otherwise, a proportional amount"
     *
     * @param  bool  $isLast  Whether nothing of the payment is left after this refund.
     */
    public function giveBack(Refund $refund, Charge $charge, int $total, bool $isLast, bool $isReversing, bool $isRefundingFee): void
    {
        foreach ($isReversing ? $charge->transfers : [] as $transfer) {
            $amount = ApplicationFees::share($transfer->number('amount'), $transfer->number('amount_reversed'), $refund->amount, $total, $isLast);
            if ($amount > 0) {
                $reversal = $this->transfers->reverse($transfer, $amount, $refund)->id;
                $refund->transferReversal ??= $reversal;
            }
        }
        foreach ($isRefundingFee ? $charge->fees : [] as $fee) {
            $this->fees->refundPart($fee, $refund->amount, $total, $isLast);
        }
    }
}
