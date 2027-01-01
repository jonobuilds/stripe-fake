<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/** @internal */
final class SetupIntent
{
    public readonly string $id;

    public readonly int $created;

    public string $status = 'requires_payment_method';

    public ?string $paymentMethod = null;

    public ?string $latestAttempt = null;

    /** Whether the card belonged to a customer before the last attempt. */
    public bool $hadSavedCard = false;

    /** @var array<string, mixed>|null */
    public ?array $lastSetupError = null;

    /** @var array<string, string|null>|null What the bank of the customer said about them, when it asked. */
    public ?array $authentication = null;

    /** The payment method of the last error. */
    private ?PaymentMethod $refused = null;

    /** What the last attempt was made with, for the page of the customer. */
    public ?string $refusedMethod = null;

    /** @var array<string, mixed>|null */
    public ?array $nextAction = null;

    public ?string $cancellationReason = null;

    public ?string $description = null;

    /** @var array<array-key, mixed> */
    public array $metadata = [];

    /** @var list<string>|null Whether Treasury takes money from the bank account or sends money to it. */
    public ?array $directions = null;

    /** Whether it saves a bank account for the Stripe account itself. Null when no request said so, and then an answer does not have it. */
    public ?bool $isForSelf = null;

    /** What can be saved with it. */
    public PaymentTypes $types;

    /** How often the wrong microdeposits were given. */
    public int $wrongMicrodeposits = 0;

    /** What the customer agreed to, when a bank account is saved. */
    public ?string $mandate = null;

    /** @var array{amount: int, currency: string}|null The only payment that the customer agrees to. */
    public ?array $singleUse = null;

    /** The account that it is for. */
    public ?string $onBehalfOf = null;

    /** @var array<string, mixed>|null How the customer agreed to it, when the request said so. */
    public ?array $acceptance = null;

    /** The subscription that needs this card. */
    public ?Subscription $subscription = null;

    /** Whether a Checkout Session asked for it, which then ends it. */
    public bool $isOfCheckout = false;

    /** @param  array{enabled: bool, allow_redirects: string}|null  $automaticPaymentMethods */
    public function __construct(
        public readonly string $usage,
        public ?string $customer,
        public ?array $automaticPaymentMethods,
        public readonly ?string $account,
    ) {
        $this->id = Id::make('seti');
        $this->created = Clock::now();
        $this->types = new PaymentTypes;
    }

    public function waitForMicrodeposits(bool $isInCanada): void
    {
        $this->status = 'requires_action';
        $this->nextAction = NextAction::verify($this->id, $isInCanada);
        $this->wrongMicrodeposits = 0; // Each bank account gets microdeposits of its own. Checked in Stripe test mode on 2026-12-29.
    }

    public function start(): void
    {
        $this->authentication = null;
        $this->latestAttempt = Id::make('setatt');
        $this->lastSetupError = null;
        $this->nextAction = null;
    }

    public function succeed(): void
    {
        $this->status = 'succeeded';
        $this->nextAction = null;
    }

    /** @link https://docs.stripe.com/api/setup_intents/cancel It forgets the last error. Checked in Stripe test mode on 2026-12-28. */
    public function cancel(?string $reason): void
    {
        $this->status = 'canceled';
        $this->cancellationReason = $reason;
        $this->lastSetupError = null;
        $this->nextAction = null;
    }

    /** @param  array<string, mixed>|null  $action  What the customer has to do, unless it is to authenticate a card. */
    public function requireAction(?string $returnUrl, ?array $action = null): void
    {
        $this->status = 'requires_action';
        $this->nextAction = $action ?? NextAction::authenticate($this->id, $returnUrl);
    }

    /**
     * @link https://docs.stripe.com/payments/paymentintents/lifecycle Back to requires_payment_method.
     *
     * @param  array<string, mixed>  $error
     */
    public function fail(array $error, ?PaymentMethod $method = null): void
    {
        $this->status = 'requires_payment_method';
        $this->refused = $method;
        $this->refusedMethod = $this->paymentMethod;
        $this->paymentMethod = null;
        $this->nextAction = null;
        $this->lastSetupError = $error;
    }

    /** @return array<string, mixed>|null */
    public function lastError(ApiVersion $version): ?array
    {
        return $this->lastSetupError === null ? null
            : StripeError::explained($this->lastSetupError) + ($this->refused === null ? [] : ['payment_method' => $this->refused->toArray($version)]);
    }

    public function clientSecret(): string
    {
        return $this->id.'_secret_'.substr(hash('sha256', $this->id), 0, 25);
    }

    /**
     * @link https://docs.stripe.com/api/setup_intents/object
     *
     * @return array<string, mixed>
     */
    public function toArray(ApiVersion $version): array
    {
        return Specification::only('setup_intent', [
            'id' => $this->id,
            'object' => 'setup_intent',
            'allowed_payment_method_types' => $this->types->allowed, // Checked in Stripe test mode on 2026-12-29.
            'application' => null,
            ...($this->isForSelf === null ? [] : ['attach_to_self' => $this->isForSelf]),
            'automatic_payment_methods' => $this->automaticPaymentMethods,
            'cancellation_reason' => $this->cancellationReason,
            'client_secret' => $this->clientSecret(),
            'created' => $this->created,
            'customer' => $this->customer,
            'description' => $this->description,
            'flow_directions' => $this->directions,
            'last_setup_error' => $this->lastError($version),
            'latest_attempt' => $this->latestAttempt,
            'livemode' => false,
            'managed_payments' => ['enabled' => false],
            'mandate' => $this->singleUse === null ? $this->mandate : null,
            'metadata' => (object) $this->metadata,
            'next_action' => $this->nextAction,
            'on_behalf_of' => $this->onBehalfOf,
            'payment_method' => $this->paymentMethod,
            'payment_method_configuration_details' => $this->subscription === null ? $this->types->configurationDetails() : null,
            'payment_method_options' => $this->types->options(isSetup: true),
            'payment_method_types' => $this->types->types,
            'single_use_mandate' => $this->singleUse === null ? null : $this->mandate,
            'status' => $this->status,
            'usage' => $this->usage,
            ...($this->types->excluded === null ? [] : ['excluded_payment_method_types' => $this->types->excluded]),
        ], $version);
    }
}
