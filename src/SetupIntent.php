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

    /** @var array<string, string>|null */
    public ?array $lastSetupError = null;

    /** @var array<string, mixed>|null */
    public ?array $nextAction = null;

    public ?string $cancellationReason = null;

    public ?string $description = null;

    /** @var array<array-key, mixed> */
    public array $metadata = [];

    /** The subscription that needs this card. */
    public ?Subscription $subscription = null;

    /** @param  array{enabled: bool, allow_redirects: string}|null  $automaticPaymentMethods */
    public function __construct(
        public readonly string $usage,
        public ?string $customer,
        public ?array $automaticPaymentMethods,
        public readonly ?string $account,
    ) {
        $this->id = Id::make('seti');
        $this->created = time();
    }

    public function start(): void
    {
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

    public function requireAction(?string $returnUrl): void
    {
        $this->status = 'requires_action';
        $this->nextAction = NextAction::authenticate($this->id, $returnUrl);
    }

    /**
     * @link https://docs.stripe.com/payments/paymentintents/lifecycle Back to requires_payment_method.
     *
     * @param  array<string, string>  $error
     */
    public function fail(array $error): void
    {
        $this->status = 'requires_payment_method';
        $this->paymentMethod = null;
        $this->nextAction = null;
        $this->lastSetupError = $error;
    }

    /**
     * @link https://docs.stripe.com/api/setup_intents/object
     *
     * @return array<string, mixed>
     */
    public function toArray(ApiVersion $version): array
    {
        return [
            'id' => $this->id,
            'object' => 'setup_intent',
            'application' => null,
            'automatic_payment_methods' => $this->automaticPaymentMethods,
            'cancellation_reason' => $this->cancellationReason,
            'client_secret' => $this->id.'_secret_'.substr(hash('sha256', $this->id), 0, 25),
            'created' => $this->created,
            'customer' => $this->customer,
            'description' => $this->description,
            'flow_directions' => null,
            'last_setup_error' => $this->lastSetupError,
            'latest_attempt' => $this->latestAttempt,
            'livemode' => false,
            'mandate' => null,
            'metadata' => (object) $this->metadata,
            'next_action' => $this->nextAction,
            'on_behalf_of' => null,
            'payment_method' => $this->paymentMethod,
            'payment_method_configuration_details' => null,
            'payment_method_options' => ['card' => ['mandate_options' => null, 'network' => null, 'request_three_d_secure' => 'automatic']],
            'payment_method_types' => ['card'],
            'single_use_mandate' => null,
            'status' => $this->status,
            'usage' => $this->usage,
            ...array_fill_keys($version->ownSetupIntentFields(), null),
        ];
    }
}
