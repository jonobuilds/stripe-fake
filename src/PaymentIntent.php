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

    /** Whether the payment method was named as a source, the way from before payment methods. */
    public bool $isBySource = false;

    /** Whether it was tried with a bank account as a source, which Stripe no longer debits. */
    public bool $isLegacyDebit = false;

    /** The charge of the last attempt that reached the bank. */
    public ?Charge $latestCharge = null;

    /** @var array<string, Charge> Every attempt to take the money, by ID. */
    public array $charges = [];

    /** @var array<string, mixed>|null */
    public ?array $lastPaymentError = null;

    /** The payment method of the last error. */
    private ?PaymentMethod $refused = null;

    /** The payment method that Stripe does not try again by itself, because the bank refused it for good. */
    public ?string $refusedForGood = null;

    /** What the last attempt was made with, for the page of the customer. */
    public ?string $refusedMethod = null;

    /** @var array<string, mixed>|null */
    public ?array $nextAction = null;

    /** @var array<array-key, mixed> */
    public array $metadata = [];

    public ?int $canceledAt = null;

    /** @var array<string, mixed>|null How the customer agreed to a debit, when the request said so. */
    public ?array $acceptance = null;

    /** The mandate that a request named. */
    public ?string $mandate = null;

    /** Whether the network of its card has no multicapture where your account is. */
    public bool $isCapturedOnce = false;

    /** Whether each capture names its own application_fee_amount or transfer_data[amount]. */
    public ?string $sharesEachCapture = null;

    /** The currency of the connected account that it is made for with on_behalf_of, when settlesIn() converts. */
    public ?string $settlesIn = null;

    /** Since when it waits for a bank transfer. */
    public ?int $waitsSince = null;

    /** Since when a saved payment method such as Pix is being charged. */
    public ?int $processingSince = null;

    public ?string $cancellationReason = null;

    /** The customer has passed authentication, so the next server confirmation does not ask again. */
    public bool $isAuthenticated = false;

    public ?string $description = null;

    public ?string $receiptEmail = null;

    public ?string $statementDescriptor = null;

    public ?string $statementDescriptorSuffix = null;

    public ?string $transferGroup = null;

    /** The review that it waits for, or had. */
    public ?string $review = null;

    /** How your platform and a connected account share the money. */
    public ConnectTerms $terms;

    public ?string $customer = null;

    /** @var array<string, mixed>|null Where it is sent. */
    public ?array $shipping = null;

    /** @var array<string, mixed> What Checkout knows about the shipping and the tax in it. */
    public array $amountDetails = [];

    /** What the application said about the amount. */
    public AmountDetails $details;

    /** @var array<string, mixed>|null The order that it is for. @link https://docs.stripe.com/payments/payment-line-items */
    public ?array $paymentDetails = null;

    /** The tax calculation that Stripe records when it succeeds. @link https://docs.stripe.com/tax/payment-intent/simplified */
    public ?string $taxCalculation = null;

    /** What the customer added on the reader. The amount has it too. */
    public ?int $tip = null;

    /** Whether, and for what, the card is saved when the payment succeeds. */
    public ?string $setupFutureUsage = null;

    /** Where the account is that takes the money. */
    public string $country = 'US';

    /** @var list<array<string, mixed>>|null With what the card can be paid in parts, until it is confirmed. Null when the account does not have that by itself. */
    public ?array $plans = null;

    /** Whether the page of Checkout may show the card that is saved with it. */
    public ?string $allowRedisplay = null;

    /** What it can be paid with. */
    public PaymentTypes $types;

    /** The token of an AI agent that it was last confirmed with. */
    public ?SharedPaymentToken $sharedToken = null;

    /** Stripe also makes a payment record when it is confirmed with a shared payment token. Checked in Stripe test mode on 2026-12-29. */
    public ?string $recordId = null;

    /** What has come for it from the cash of the customer so far. */
    public int $amountFunded = 0;

    /** How many captures took a part of it. */
    public int $captures = 0;

    /** How often the application asked for a higher authorisation. */
    public int $increases = 0;

    /** How often the wrong microdeposits were given. */
    public int $wrongMicrodeposits = 0;

    /** The invoice that it pays. */
    public ?Invoice $invoice = null;

    /** Why Stripe refuses every refund of this payment, when the test planned that. */
    public ?string $refundRefusal = null;

    /** Whether Stripe itself last tried to collect an invoice with it, without the customer. */
    public bool $isUnattended = false;

    /** Whether the request said that the customer is not there, or Stripe itself charges a saved card. */
    public bool $isOffSession = false;

    /** Whether the account that takes it is in Europe, where banks ask more often who pays. */
    public bool $isInEurope = false;

    /** Whether it was made by a Checkout Session. */
    public bool $isFromCheckout = false;

    /** What Radar said about the attempt that is going on. */
    public ?Assessment $assessment = null;

    /** The network of the card takes the money at once, although the application would rather wait. */
    public bool $isTakenAtOnce = false;

    /** @param  array{enabled: bool, allow_redirects: string}|null  $automaticPaymentMethods */
    public function __construct(
        public int $amount,
        public string $currency,
        public string $captureMethod,
        public readonly string $confirmationMethod,
        public ?array $automaticPaymentMethods,
        public readonly ?string $account = null,
    ) {
        $this->id = Id::make('pi');
        $this->created = Clock::now();
        $this->terms = new ConnectTerms;
        $this->details = new AmountDetails;
        $this->types = new PaymentTypes;
    }

    /** The application that made it: your platform, when that acts for a connected account. */
    public function application(): ?string
    {
        return $this->account === null ? null : Accounts::APPLICATION;
    }

    private function addCharge(Charge $charge): void
    {
        $this->latestCharge = $this->charges[$charge->id] = $charge;
    }

    /** @link https://docs.stripe.com/payments/place-a-hold-on-a-payment-method */
    public function authorise(PaymentMethod $card): void
    {
        $this->status = 'requires_capture';
        $this->amountCapturable = $this->amount;
        $this->addCharge(new Charge($this, $card));
        $this->lastPaymentError = null;
        $this->nextAction = null;
    }

    /** How its money is taken with a payment method of this type: automatic, automatic_async or manual. */
    public function captureFor(string $type): string
    {
        return $this->isTakenAtOnce && $type === PaymentTypes::PRESENT ? 'automatic' : $this->types->captureMethod($type, $this->captureMethod);
    }

    /** For what a payment method of this type is saved with it: off_session, on_session or null. */
    public function usageFor(string $type): ?string
    {
        return $this->types->usage($type, $this->setupFutureUsage);
    }

    /** @link https://docs.stripe.com/payments/place-a-hold-on-a-payment-method A partial capture releases the rest. */
    public function capture(int $amount): void
    {
        $this->status = 'succeeded';
        $this->amountCapturable = 0;
        $this->amountReceived = $amount;
    }

    /** @link https://docs.stripe.com/payments/multicapture The rest stays on hold. */
    public function capturePart(int $amount): void
    {
        $this->captures++;
        $this->amountReceived += $amount;
        $this->amountCapturable -= $amount;
    }

    /**
     * The funds are released and the payment is canceled.
     *
     * @link https://docs.stripe.com/payments/place-a-hold-on-a-payment-method
     * @link https://docs.stripe.com/changelog/basil/2025-03-31/remove-refund-from-partial-capture-and-payment-cancellation-flow "expired" replaces "automatic"
     */
    public function expireAuthorisation(ApiVersion $version): void
    {
        $this->cancel($version->isBefore(ApiVersion::March2025) ? 'automatic' : 'expired');
    }

    /** @link https://docs.stripe.com/api/payment_intents/cancel */
    public function cancel(?string $reason): void
    {
        $this->status = 'canceled';
        $this->lastPaymentError = null; // Checked in Stripe test mode on 2026-12-28.
        $this->amountCapturable = 0;
        $this->nextAction = null;
        $this->canceledAt = Clock::now();
        $this->cancellationReason = $reason;
    }

    /** @link https://docs.stripe.com/payments/payment-intents/verifying-status The money has not arrived yet. */
    public function process(PaymentMethod $card): void
    {
        $this->status = 'processing';
        $this->processingSince = null;
        $this->addCharge(new Charge($this, $card, isDelayed: true));
        $this->lastPaymentError = null;
        $this->nextAction = null;
    }

    /** The same without a charge, which Stripe makes once the bank has answered. */
    public function processSaved(): void
    {
        $this->status = 'processing';
        $this->processingSince = Clock::now();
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
     * @param  array<string, string|null>  $error
     */
    public function decline(array $error, PaymentMethod $card, bool $isAskedByBank = false): void
    {
        $this->refusedForGood = CardDecline::isHard($error['decline_code'] ?? null) ? $card->id : null;
        // When Stripe itself asks for authentication there is no charge, and the one of an earlier attempt stays. Checked in Stripe test mode on 2026-12-28.
        if ($error['code'] !== 'authentication_required' || $isAskedByBank) {
            $this->addCharge(new Charge($this, $card, $error));
            if (PaymentTypes::isCard($card->type())) {
                $error['charge'] = $this->latestCharge->id; // Not for a bank account. Checked in Stripe test mode on 2026-12-28.
            }
        }
        $this->fail($error, $card);
    }

    /** @param  array<string, string|null>  $error */
    public function fail(array $error, ?PaymentMethod $method = null): void
    {
        $this->status = 'requires_payment_method';
        $this->refused = $method;
        $this->refusedMethod = $this->paymentMethod;
        $this->paymentMethod = null;
        $this->nextAction = null;
        $this->isAuthenticated = false;
        $this->lastPaymentError = $error;
    }

    /** @param  array<string, mixed>|null  $action  What the customer has to do, unless it is to authenticate a card. */
    public function requireAction(?string $returnUrl, ?array $action = null): void
    {
        $this->status = 'requires_action';
        $this->lastPaymentError = null; // Checked in Stripe test mode on 2026-12-28.
        $this->nextAction = $this->sharedToken === null ? $action ?? NextAction::authenticate($this->id, $returnUrl) : NextAction::askAgent();
    }

    /** @param  array<string, mixed>  $nextAction  How the customer sends the money, or proves that a bank account is theirs. */
    public function waitForBank(array $nextAction): void
    {
        $this->status = 'requires_action';
        $this->lastPaymentError = null;
        $this->nextAction = $nextAction;
        $this->waitsSince ??= Clock::now();
        $this->wrongMicrodeposits = 0; // Each bank account gets microdeposits of its own. Checked in Stripe test mode on 2026-12-29.
    }

    /** Whether it waits for this step of the customer. */
    public function waitsFor(string $action): bool
    {
        return $this->status === 'requires_action' && ($this->nextAction['type'] ?? null) === $action;
    }

    /** @link https://docs.stripe.com/payments/incremental-authorization */
    public function raise(int $amount): void
    {
        $this->amount = $this->amountCapturable = $amount;
        $this->latestCharge?->raise($amount);
    }

    /** "The captured PaymentIntent that returns has an updated amount" @link https://docs.stripe.com/payments/overcapture */
    public function overcapture(int $amount): void
    {
        $this->amount = $amount;
        $this->latestCharge?->overcapture($amount);
    }

    /** The customer can still pay with the card that needed them. */
    public function tryAgainWithAuthentication(PaymentMethod $card): void
    {
        $this->paymentMethod = $card->id;
        $this->requireAction(null);
    }

    /**
     * Stripe shows the payment method as it is now, so that the customer can use it again. Checked in Stripe test mode on 2026-12-30.
     *
     * @return array<string, mixed>|null
     */
    public function lastError(ApiVersion $version): ?array
    {
        if ($this->lastPaymentError === null) {
            return null;
        }

        return StripeError::explained($this->lastPaymentError) + ($this->refused === null ? []
            : $this->refused($version) + ['payment_method_type' => $this->isLegacyDebit ? PaymentTypes::LEGACY_DEBIT : $this->refused->type()]);
    }

    /** @return array{payment_method?: array<string, mixed>, source?: array<string, mixed>} */
    public function refused(ApiVersion $version): array
    {
        if ($this->isBySource && $this->refused?->source !== null) {
            return ['source' => $this->refused->source->toArray($version)];
        }

        return $this->refused === null ? [] : ['payment_method' => $this->refused->toArray($version)];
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
        $shown = Specification::only('payment_intent', [
            'id' => $this->id,
            'object' => 'payment_intent',
            'allowed_payment_method_types' => $this->types->allowed, // Checked in Stripe test mode on 2026-12-29.
            'amount' => $this->amount,
            'amount_capturable' => $this->amountCapturable,
            'amount_details' => [...$this->amountDetails, ...$this->details->toArray(), 'tip' => $this->tip === null ? new stdClass : ['amount' => $this->tip]],
            'amount_received' => $this->amountReceived,
            'application' => $this->application(),
            'application_fee_amount' => $this->terms->fee,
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
            ...($this->taxCalculation === null ? [] : ['hooks' => ['inputs' => ['tax' => ['calculation' => $this->taxCalculation]]]]),
            'last_payment_error' => $this->lastError($version),
            'latest_charge' => $this->latestCharge?->id,
            'livemode' => false,
            'managed_payments' => ['enabled' => false],
            'metadata' => (object) $this->metadata,
            'next_action' => $this->nextAction,
            'on_behalf_of' => $this->terms->onBehalfOf,
            'payment_method' => $this->isBySource ? null : $this->paymentMethod,
            ...($this->paymentDetails === null ? [] : ['payment_details' => $this->paymentDetails + ['customer_reference' => null, 'order_reference' => null]]),
            'payment_method_configuration_details' => $this->invoice === null ? $this->types->configurationDetails() : null,
            'payment_method_options' => $this->types->options(plans: $this->plans),
            'payment_method_types' => $this->types->types,
            'processing' => null,
            'receipt_email' => $this->receiptEmail,
            'review' => $this->review,
            'setup_future_usage' => $this->setupFutureUsage,
            'shipping' => $this->shipping,
            'statement_descriptor' => $this->statementDescriptor,
            'statement_descriptor_suffix' => $this->statementDescriptorSuffix,
            'status' => $this->status,
            'transfer_data' => $this->terms->transferData(),
            'transfer_group' => $this->transferGroup,
            'invoice' => $this->invoice?->id,
            ...($this->types->excluded === null ? [] : ['excluded_payment_method_types' => $this->types->excluded]),
            ...($this->recordId === null ? [] : ['payment_record' => $this->recordId]),
        ], $version);
        $shown['shared_payment_granted_token'] = null; // Every API version shows it, and the specification of none. Checked in Stripe test mode on 2026-12-30.
        if ($this->isBySource) {
            $shown['source'] = $this->paymentMethod; // The specification has it in no version.
        }
        if ($this->sharedToken !== null) {
            // Every API version shows both. A payment that was declined no longer names it.
            $shown['next_action'] = $this->nextAction;
            $shown['shared_payment_granted_token'] = in_array($this->status, ['requires_payment_method', 'requires_confirmation'], true) ? null : $this->sharedToken->id;
        }

        return $shown;
    }

    /** Stripe test mode does this when the amount changes during authentication. Checked on 2026-12-28. */
    public function stopWaiting(): void
    {
        $this->status = 'requires_confirmation';
        $this->nextAction = null;
    }
}
