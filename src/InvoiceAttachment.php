<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * A payment that was made apart from an invoice, and that pays all or a part of it.
 *
 * Checked in Stripe test mode on 2026-12-30.
 *
 * @internal
 *
 * @link https://docs.stripe.com/api/invoice-payment/object
 */
final readonly class InvoiceAttachment
{
    /**
     * @param  Record|PaymentIntent  $payment  A payment record, or a payment.
     * @param  int  $amount  What it is for, or what it paid.
     * @param  'open'|'paid'|'canceled'  $status
     */
    private function __construct(
        public string $id,
        public Record|PaymentIntent $payment,
        public int $amount,
        public string $status,
        public int $created,
        public ?int $paidAt = null,
        public ?int $canceledAt = null,
    ) {}

    public static function of(Record|PaymentIntent $payment, int $amount, int $created): self
    {
        return new self(Id::make('inpay'), $payment, $amount, 'open', $created);
    }

    public function paid(int $amount, int $at): self
    {
        return new self($this->id, $this->payment, $amount, 'paid', $this->created, $at);
    }

    public function canceled(?int $at): self
    {
        return new self($this->id, $this->payment, $this->amount, 'canceled', $this->created, null, $at);
    }

    /** What it paid without Stripe. */
    public function paidElsewhere(): int
    {
        return $this->status === 'paid' && $this->payment instanceof Record ? $this->amount : 0;
    }

    public function toRecord(Invoice $invoice): Record
    {
        $isRecord = $this->payment instanceof Record;

        return new Record('invoice_payment', $this->id, $invoice->account, [
            'amount_paid' => $this->status === 'paid' ? $this->amount : ($isRecord ? 0 : null),
            'amount_requested' => $this->amount,
            'currency' => $invoice->currency,
            'invoice' => $invoice->id,
            'is_default' => false,
            'payment' => $isRecord ? ['payment_record' => $this->payment->id, 'type' => 'payment_record'] : ['payment_intent' => $this->payment->id, 'type' => 'payment_intent'],
            'status' => $this->status,
            'status_transitions' => ['canceled_at' => $this->canceledAt, 'paid_at' => $this->paidAt],
        ], $this->created);
    }
}
