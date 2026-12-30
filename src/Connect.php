<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use JonoBuilds\StripeFake\Exceptions\UnsupportedRequest;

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
        // "we cap the application fee at the captured amount"
        $fee = $terms->fee === null ? 0 : min($terms->fee, $amount);
        $isDirect = $terms->destination === null && $payment->account !== null;
        if ($payment->account === null && $terms->destination !== null && Settlement::rate($payment->currency) !== null) {
            throw new UnsupportedRequest("stripe-fake does not support a payment with transfer_data in {$payment->currency}, which settlesIn() converts. Connected accounts have a currency of their own.");
        }
        $this->balance->move('payment', $isAnother ? Id::make('txn') : $charge->balanceTransaction, PaymentTypes::isCard($charge->type()) ? 'charge' : 'payment', $charge->id, $amount + ($release->amount ?? 0), $payment->currency, $charge->description, $payment->account, $charge->isAvailable, earlier: $isAnother ? $payment->amountReceived - $amount : 0, applicationFee: $isDirect ? $fee : 0);
        if ($release !== null) {
            $this->balance->move('release', $release->balanceTransaction, 'refund', $release->id, -$release->amount, $payment->currency, $release->about(), $payment->account, $charge->isAvailable, reported: 'partial_capture_reversal');
        }
        if ($isDirect && $fee > 0) {
            $charge->fee = $this->fees->take($fee, $payment->currency, (string) $payment->account, $charge->id, null, $charge->isAvailable);
        }
        if ($terms->destination === null) {
            return;
        }
        $transfer = $charge->transfer = $this->transfers->send(min($terms->amount ?? $amount, $amount), $payment->currency, $terms->destination, $payment->account, $charge, fee: $fee);
        // Checked in Stripe test mode on 2026-12-29, for each capture method.
        if ($payment->captureFor($charge->type()) === 'automatic_async') {
            $this->events->following(fn () => $this->transfers->announce($transfer));
        } else {
            $this->transfers->announce($transfer);
        }
        if ($fee > 0) {
            $received = (string) $transfer->text('destination_payment');
            $charge->fee = $this->fees->take($fee, $payment->currency, $terms->destination, $received, $charge->id, $charge->isAvailable);
            $shown = $this->library->record('received_payment', $received, $terms->destination)?->values['payment'] ?? null;
            if ($shown instanceof ReceivedPayment) {
                $shown->fee = $charge->fee->id;
                $shown->feeAmount = $fee;
            }
        }
    }

    /**
     * The money of a bank debit was in the balance already, and goes back. Checked in Stripe test mode on 2026-12-29.
     *
     * @link https://docs.stripe.com/reports/balance-transaction-types
     */
    public function takeBack(PaymentIntent $payment, Charge $charge): void
    {
        $this->balance->move('payment', $charge->balanceTransaction, 'payment', $charge->id, $payment->amount, $payment->currency, $charge->description, $payment->account);
        $charge->failureBalanceTransaction = Id::make('txn');
        $this->balance->move('failure', $charge->failureBalanceTransaction, 'payment_failure_refund', $charge->id, -$payment->amount, $payment->currency, "Funds reversed due to payment {$charge->id} failed", $payment->account, reported: 'charge_failure', undoes: $charge->balanceTransaction);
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
            $isRefundingFee && $charge->fee?->number('amount_refunded') > 0 => 'refund_application_fee after a part of the fee was refunded',
            $isReversing && $charge->transfer?->number('amount_reversed') > 0 => 'reverse_transfer after a part of the transfer was reversed',
            default => null,
        };
        if ($problem !== null) {
            throw StripeError::rule("Stripe does not support {$problem}, for a payment with multicapture.");
        }
    }

    /**
     * "If the refund results in the entire charge being refunded, the entire transfer is reversed. Otherwise, a proportional amount"
     *
     * @param  bool  $isLast  Whether nothing of the payment is left after this refund.
     */
    public function giveBack(Refund $refund, Charge $charge, int $total, bool $isLast, bool $isReversing, bool $isRefundingFee): void
    {
        if ($isReversing && $charge->transfer !== null) {
            $amount = ApplicationFees::share($charge->transfer->number('amount'), $charge->transfer->number('amount_reversed'), $refund->amount, $total, $isLast);
            if ($amount > 0) {
                $refund->transferReversal = $this->transfers->reverse($charge->transfer, $amount, $refund)->id;
            }
        }
        if ($isRefundingFee && $charge->fee !== null) {
            $this->fees->refundPart($charge->fee, $refund->amount, $total, $isLast);
        }
    }
}
