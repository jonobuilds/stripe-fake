<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * The bank answers a debit after some days. Whether the money comes depends on the test account.
 *
 * @internal
 *
 * @link https://docs.stripe.com/payments/bacs-debit#timing
 */
final readonly class DebitTimes implements Deadlines
{
    /** Stripe counts about four business days, which also depend on the bank and the hour. */
    private const DAYS = 5;

    public function __construct(private PaymentIntents $payments, private Events $events, private Checkout $checkout) {}

    public function deadlines(): array
    {
        $all = [];
        foreach ($this->payments->everywhere() as $payment) {
            if ($payment->status === 'processing' && $payment->processingSince !== null) { // Such as Pix.
                $all[] = [$payment->processingSince + (int) RedirectMethods::takes((string) $this->payments->cardOf($payment)), (new LastPayment($this->payments, $this->events, $this->checkout, $payment->id))->settles(...)];

                continue;
            }
            if ($payment->status !== 'processing' || $payment->latestCharge === null) {
                continue;
            }
            if ($payment->latestCharge->type() === 'payto') {
                $all[] = [$payment->latestCharge->created + (int) RedirectMethods::takes('payto'), (new LastPayment($this->payments, $this->events, $this->checkout, $payment->id))->settles(...)];

                continue;
            }
            $account = $this->payments->cardOf($payment);
            if (TestBankAccounts::isKnown($account) && ! TestBankAccounts::isEndless($account)) {
                $times = new LastPayment($this->payments, $this->events, $this->checkout, $payment->id);
                $all[] = [$payment->latestCharge->created + self::DAYS * 86400, TestBankAccounts::pays($account) ? $times->settles(...) : $times->failsToSettle(...)];
            }
        }

        return $all;
    }
}
