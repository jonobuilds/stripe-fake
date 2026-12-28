<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use stdClass;

/** @internal */
final class PaymentIntent
{
    public readonly string $id;

    public readonly int $created;

    public string $status = 'requires_payment_method';

    public int $amountCapturable = 0;

    public int $amountReceived = 0;

    public ?string $paymentMethod = null;

    /** The charge of the last attempt that reached the bank. */
    public ?Charge $latestCharge = null;

    /** @var array<string, mixed>|null */
    public ?array $lastPaymentError = null;

    /** @var array<string, mixed>|null */
    public ?array $nextAction = null;

    /** @var array<array-key, mixed> */
    public array $metadata = [];

    public ?int $canceledAt = null;

    public ?string $cancellationReason = null;

    /** The customer has passed authentication, so the next server confirmation does not ask again. */
    public bool $isAuthenticated = false;

    public ?string $description = null;

    public ?string $receiptEmail = null;

    public ?string $statementDescriptorSuffix = null;

    public ?string $transferGroup = null;

    public ?string $customer = null;

    /** Whether, and for what, the card is saved when the payment succeeds. */
    public ?string $setupFutureUsage = null;

    /** The invoice that it pays. */
    public ?Invoice $invoice = null;

    /** Why Stripe refuses every refund of this payment, when the test planned that. */
    public ?string $refundRefusal = null;

    /** @param  array{enabled: bool, allow_redirects: string}|null  $automaticPaymentMethods */
    public function __construct(
        public int $amount,
        public string $currency,
        public string $captureMethod,
        public readonly string $confirmationMethod,
        public readonly ?array $automaticPaymentMethods,
        public readonly ?string $account = null,
    ) {
        $this->id = Id::make('pi');
        $this->created = time();
    }

    /** @link https://docs.stripe.com/payments/place-a-hold-on-a-payment-method */
    public function authorise(PaymentMethod $card): void
    {
        $this->status = 'requires_capture';
        $this->amountCapturable = $this->amount;
        $this->latestCharge = new Charge($this, $card);
        $this->lastPaymentError = null;
        $this->nextAction = null;
    }

    /** @link https://docs.stripe.com/payments/place-a-hold-on-a-payment-method A partial capture releases the rest. */
    public function capture(int $amount): void
    {
        $this->status = 'succeeded';
        $this->amountCapturable = 0;
        $this->amountReceived = $amount;
    }

    /**
     * The funds are released and the payment is canceled. The documentation does not name the
     * cancellation_reason that goes with this, so it stays null.
     *
     * @link https://docs.stripe.com/payments/place-a-hold-on-a-payment-method
     */
    public function expireAuthorisation(): void
    {
        $this->cancel(null);
    }

    /** @link https://docs.stripe.com/api/payment_intents/cancel */
    public function cancel(?string $reason): void
    {
        $this->status = 'canceled';
        $this->lastPaymentError = null; // Checked in Stripe test mode on 2026-12-28.
        $this->amountCapturable = 0;
        $this->nextAction = null;
        $this->canceledAt = time();
        $this->cancellationReason = $reason;
    }

    /** @link https://docs.stripe.com/payments/payment-intents/verifying-status The money has not arrived yet. */
    public function process(PaymentMethod $card): void
    {
        $this->status = 'processing';
        $this->latestCharge = new Charge($this, $card, isDelayed: true);
        $this->lastPaymentError = null;
        $this->nextAction = null;
    }

    /** @param  array<array-key, mixed>|string  $metadata */
    public function mergeMetadata(array|string $metadata): void
    {
        $this->metadata = Metadata::merge($this->metadata, $metadata);
    }

    /**
     * @link https://docs.stripe.com/payments/paymentintents/lifecycle Back to requires_payment_method.
     *
     * @param  array<string, string>  $error
     */
    public function decline(array $error, PaymentMethod $card, bool $isAskedByBank = false): void
    {
        // When Stripe itself asks for authentication there is no charge, and the one of an earlier attempt stays. Checked in Stripe test mode on 2026-12-28.
        if ($error['code'] !== 'authentication_required' || $isAskedByBank) {
            $this->latestCharge = new Charge($this, $card, $error);
            $error['charge'] = $this->latestCharge->id;
        }
        $this->fail($error);
    }

    /** Stripe test mode does this when the amount changes during authentication. Checked on 2026-12-28. */
    public function stopWaiting(): void
    {
        $this->status = 'requires_confirmation';
        $this->nextAction = null;
    }

    /** @param  array<string, string>  $error */
    public function fail(array $error): void
    {
        $this->status = 'requires_payment_method';
        $this->paymentMethod = null;
        $this->nextAction = null;
        $this->isAuthenticated = false;
        $this->lastPaymentError = $error;
    }

    public function requireAction(?string $returnUrl): void
    {
        $this->status = 'requires_action';
        $this->lastPaymentError = null; // Checked in Stripe test mode on 2026-12-28.
        $this->nextAction = NextAction::authenticate($this->id, $returnUrl);
    }

    /** The customer can still pay with the card that needed them. */
    public function tryAgainWithAuthentication(PaymentMethod $card): void
    {
        $this->paymentMethod = $card->id;
        $this->requireAction(null);
    }

    public function clientSecret(): string
    {
        return $this->id.'_secret_'.substr(hash('sha256', $this->id), 0, 25);
    }

    /**
     * @link https://docs.stripe.com/api/payment_intents/object
     *
     * @return array<string, mixed>
     */
    public function toArray(ApiVersion $version): array
    {
        return [
            'id' => $this->id,
            'object' => 'payment_intent',
            'amount' => $this->amount,
            'amount_capturable' => $this->amountCapturable,
            'amount_details' => ['tip' => new stdClass],
            'amount_received' => $this->amountReceived,
            'application' => null,
            'application_fee_amount' => null,
            'automatic_payment_methods' => $this->automaticPaymentMethods,
            'canceled_at' => $this->canceledAt,
            'cancellation_reason' => $this->cancellationReason,
            'capture_method' => $this->captureMethod,
            'client_secret' => $this->clientSecret(),
            'confirmation_method' => $this->confirmationMethod,
            'created' => $this->created,
            'currency' => $this->currency,
            'customer' => $this->customer,
            'description' => $this->description,
            'last_payment_error' => $this->lastPaymentError,
            'latest_charge' => $this->latestCharge?->id,
            'livemode' => false,
            'metadata' => (object) $this->metadata,
            'next_action' => $this->nextAction,
            'on_behalf_of' => null,
            'payment_method' => $this->paymentMethod,
            'payment_method_configuration_details' => null,
            'payment_method_options' => new stdClass,
            'payment_method_types' => ['card'],
            'processing' => null,
            'receipt_email' => $this->receiptEmail,
            'review' => null,
            'setup_future_usage' => $this->setupFutureUsage,
            'shipping' => null,
            'statement_descriptor' => null,
            'statement_descriptor_suffix' => $this->statementDescriptorSuffix,
            'status' => $this->status,
            'transfer_data' => null,
            'transfer_group' => $this->transferGroup,
            ...array_fill_keys($version->ownPaymentIntentFields(), null),
            ...($version === ApiVersion::August2023 ? ['invoice' => $this->invoice?->id] : []),
        ];
    }
}
