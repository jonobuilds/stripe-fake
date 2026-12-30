<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use stdClass;

/** @internal */
final class Refund
{
    public readonly string $id;

    /** Tells which of two in the same second came first. */
    public readonly int $madeAt;

    public readonly int $created;

    public string $status = 'succeeded';

    /** Where the money of a refund went, by the type of the payment. */
    private const DESTINATIONS = [
        PaymentTypes::BACS => 'gb_bank_transfer', PaymentTypes::BANK_ACCOUNT => 'us_bank_transfer', PaymentTypes::SEPA => 'eu_bank_transfer',
        'bancontact' => 'eu_bank_transfer', 'p24' => 'p24',
        'konbini' => 'jp_bank_transfer', 'mb_way' => 'mb_way', 'multibanco' => 'multibanco', 'promptpay' => 'th_bank_transfer',
        'upi' => 'upi', 'wero' => 'eu_bank_transfer',
    ];

    /** Those about which Stripe says nothing more than their name. */
    private const WITHOUT_REFERENCE = ['affirm', 'afterpay_clearpay', 'alipay', 'alma', 'amazon_pay', 'cashapp', 'eps', 'grabpay', 'paynow', 'pix', 'scalapay', 'wechat_pay', 'zip'];

    /**
     * Those whose money cannot simply go back. The customer gets an email that asks for a bank account.
     *
     * @link https://docs.stripe.com/refunds#refunds-requiring-action
     */
    private const ASKS_CUSTOMER = ['boleto', 'konbini', 'promptpay', PaymentTypes::CASH];

    /** How long the customer has to answer. Stripe shows the time and does not document how it is chosen. */
    public const TIME_TO_ANSWER = 45 * 24 * 60 * 60;

    public readonly string $balanceTransaction;

    /** @var array{failure_reason?: string, failure_balance_transaction?: string}|null */
    public ?array $failure = null;

    /** Where Stripe sent the email that asks for a bank account. */
    public ?string $askedAt = null;

    /** Whether the money of the payment has not arrived itself, so that there is nothing to give back yet. */
    public bool $waitsForCharge = false;

    /** What banks find it by, for the customer who asks where the money is. */
    public ?string $reference = null;

    /** Whether the bank says that there will be no reference. */
    public bool $hasNoReference = false;

    /** Whether it did not go through at once. */
    public bool $wasPending = false;

    /** Whether nobody has the money for it, so that Stripe waits. */
    public bool $isStuck = false;

    /** What it took back from the connected account that had got the money. */
    public ?string $transferReversal = null;

    /**
     * @param  array<array-key, mixed>  $metadata
     * @param  bool  $isRelease  Whether Stripe made it, for money that was held but never taken.
     */
    public function __construct(
        public readonly PaymentIntent $payment,
        public readonly int $amount,
        public readonly ?string $reason,
        public array $metadata,
        public readonly bool $isRelease = false,
    ) {
        $this->id = Id::make($this->isByCard() ? 're' : 'pyr');
        $this->madeAt = hrtime(true);
        $this->created = Clock::now();
        $this->balanceTransaction = Id::make('txn');
    }

    public function isByCard(): bool
    {
        $type = $this->payment->latestCharge?->type() ?? PaymentTypes::CARD;

        return PaymentTypes::isCard($type) || $type === 'mobilepay'; // Which is a card in an app. Checked in Stripe test mode on 2026-12-30.
    }

    /** What the balance of the account says about it. */
    public function about(): string
    {
        $description = $this->payment->latestCharge?->description;

        return 'REFUND FOR CHARGE'.($description === null ? '' : " ({$description})");
    }

    /** Whether Stripe asks the customer by email where the money should go. */
    public static function asksCustomer(string $type): bool
    {
        return in_array($type, self::ASKS_CUSTOMER, true);
    }

    /**
     * What the refund waits for.
     *
     * @return array<string, mixed>
     */
    public static function asksByEmail(?string $email, int $at): array
    {
        return [
            'display_details' => [
                'email_sent' => ['email_sent_at' => $at, 'email_sent_to' => $email],
                'expires_at' => $at + self::TIME_TO_ANSWER,
            ],
            'type' => 'display_details',
        ];
    }

    /** Whether the money went back to the customer, or is on its way. */
    public function counts(): bool
    {
        return ! in_array($this->status, ['canceled', 'failed'], true);
    }

    /**
     * The number that the bank gave it: of the refund, or of the reversal when the money was only held. Checked in Stripe test mode on 2026-12-30.
     *
     * @link https://docs.stripe.com/refunds#tracing-refunds
     */
    public function refer(): void
    {
        $this->reference = str_pad((string) (crc32($this->id) % 1_000_000), 6, '0', STR_PAD_LEFT);
        if (! $this->isRelease) {
            $this->reference = '7'.str_pad((string) (crc32(strrev($this->id)) % 1_000_000_000), 9, '0', STR_PAD_LEFT).$this->reference;
        }
    }

    /** @link https://docs.stripe.com/refunds#failed-refunds The money comes back to the business. */
    public function fail(string $reason): void
    {
        $this->status = 'failed';
        // The money of the payment never came, so none comes back. Checked in Stripe test mode on 2026-12-30.
        $this->failure = ['failure_reason' => $reason] + ($this->waitsForCharge ? [] : ['failure_balance_transaction' => Id::make('txn')]);
    }

    /** @link https://docs.stripe.com/refunds#refunds-requiring-action */
    public function cancel(): void
    {
        $this->status = 'canceled';
        $this->failure = ['failure_balance_transaction' => Id::make('txn')];
    }

    private function pendingReason(): string
    {
        return match (true) {
            $this->waitsForCharge => 'charge_pending',
            $this->isByCard() => 'insufficient_funds', // Of its test card. Checked in Stripe test mode on 2026-12-28.
            default => 'processing',
        };
    }

    /**
     * @link https://docs.stripe.com/api/refunds/object
     *
     * @return array<string, mixed>
     */
    public function toArray(ApiVersion $version): array
    {
        return Specification::only('refund', [
            'id' => $this->id,
            'object' => 'refund',
            'amount' => $this->amount,
            // No money moved then. PayPal takes a few seconds. Checked in Stripe test mode on 2026-12-30.
            'balance_transaction' => $this->waitsForCharge || ($this->isRelease && $this->payment->amountReceived === 0) || ($this->status === 'pending' && $this->payment->latestCharge?->type() === 'paypal') ? null : $this->balanceTransaction,
            'charge' => $this->payment->latestCharge?->id,
            'created' => $this->created,
            'currency' => $this->payment->currency,
            'metadata' => (object) $this->metadata,
            'payment_intent' => $this->payment->id,
            'reason' => $this->reason,
            'receipt_number' => null,
            'source_transfer_reversal' => null,
            'status' => $this->status,
            'transfer_reversal' => $this->transferReversal,
            ...($this->failure ?? []),
            ...($this->status === 'pending' ? ['pending_reason' => $this->pendingReason()] : []),
            ...($this->status === 'requires_action' ? ['next_action' => self::asksByEmail($this->askedAt, $this->created)] : []),
            'application' => $this->payment->application(),
            // Only the refund of a card names them. Checked in Stripe test mode on 2026-12-29.
            'customer' => $this->isByCard() ? $this->payment->customer : null,
            'customer_account' => null,
            ...(($destination = $this->destination()) === null ? [] : ['destination_details' => $destination]),
            'payment_method' => match (true) {
                ! $this->isByCard() => null,
                // Stripe names a card that is no payment method. Checked in Stripe test mode on 2026-12-29.
                PaymentTypes::isPresent($this->payment->latestCharge?->type() ?? ''), $this->payment->latestCharge?->type() === 'mobilepay' => 'card_'.substr(hash('sha256', $this->payment->id), 0, 24),
                default => $this->payment->paymentMethod,
            },
        ], $version);
    }

    /**
     * Stripe adds the reference later, which a refund that was pending does not say. Checked in Stripe test mode on 2026-12-29 and 2026-12-30 for the money that it releases, and for refunds of payments that
     * are not by card. Those of iDEAL, Pay by Bank and PayTo have none, and that of TWINT was not compared. Bizum, MB WAY,
     * Multibanco, Pix, GrabPay, PayNow, PayPay, Alma, Billie, MobilePay and debits in Australia were checked on 2026-12-30, and the other newer types follow the specification.
     *
     * @return array<string, mixed>|null
     */
    private function destination(): ?array
    {
        $type = $this->payment->latestCharge?->type() ?? PaymentTypes::CARD;
        $sent = ['reference' => $this->status === 'succeeded' ? strtoupper(substr(hash('sha256', $this->id), 0, 7)) : null, 'reference_status' => $this->status === 'succeeded' ? 'available' : 'pending'];

        return match (true) {
            $this->isByCard() => ['card' => $this->ofCard(), 'type' => 'card'],
            $type === 'paypal' => ['paypal' => ['network_decline_code' => null, ...$sent], 'type' => 'paypal'],
            $type === 'bizum' => ['bizum' => $sent, 'type' => 'bizum'],
            $type === 'afterpay_clearpay', $type === 'klarna' => [$type => new stdClass, 'type' => $type],
            $type === 'upi' && $this->status !== 'succeeded' => ['type' => 'upi', 'upi' => new stdClass],
            $this->status !== 'succeeded' => null,
            $type === 'blik' => ['blik' => ['network_decline_code' => null, ...$sent], 'type' => 'blik'],
            $type === PaymentTypes::AU_BECS => ['au_bank_transfer' => new stdClass, 'type' => 'au_bank_transfer'],
            isset(self::DESTINATIONS[$type]) => [self::DESTINATIONS[$type] => $sent, 'type' => self::DESTINATIONS[$type]],
            in_array($type, self::WITHOUT_REFERENCE, true) => [$type => new stdClass, 'type' => $type],
            $type === 'revolut_pay' => ['revolut' => new stdClass, 'type' => 'revolut'],
            default => null,
        };
    }

    /** @return array<string, string> */
    private function ofCard(): array
    {
        return match (true) {
            $this->reference !== null => [
                'reference' => $this->reference, 'reference_status' => 'available',
                ...($this->isRelease ? ['reference_type' => 'system_trace_audit_number', 'type' => 'reversal'] : ['reference_type' => 'acquirer_reference_number', 'type' => 'refund']),
            ],
            $this->isRelease => ['type' => 'pending'],
            $this->wasPending => ['type' => 'refund'],
            default => ['reference_status' => $this->hasNoReference ? 'unavailable' : 'pending', 'reference_type' => 'acquirer_reference_number', 'type' => 'refund'],
        };
    }
}
