<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Tests\Examples;

// #region code
use Stripe\Event;
use Stripe\StripeClient;
use Stripe\Subscription;
use Stripe\Webhook;

final class VideoPlan
{
    public bool $canWatch = false;

    /** @var list<string> */
    public array $emails = [];

    public string $subscriptionId = '';

    public function __construct(private readonly StripeClient $stripe, private readonly string $webhookSecret) {}

    /** @return string What Stripe.js needs to take the first payment. */
    public function join(string $customerId, string $priceId): string
    {
        $subscription = $this->stripe->subscriptions->create([
            'customer' => $customerId,
            'items' => [['price' => $priceId]],
            'payment_behavior' => 'default_incomplete',
            'payment_settings' => ['save_default_payment_method' => 'on_subscription'],
            'expand' => ['latest_invoice.confirmation_secret'],
        ], ['idempotency_key' => "join-{$customerId}-{$priceId}"]);
        $this->subscriptionId = $subscription->id;

        return $subscription->latest_invoice->confirmation_secret->client_secret;
    }

    /** For a customer whose card is saved already. */
    public function tryForTwoWeeks(string $customerId, string $priceId): void
    {
        $this->subscriptionId = $this->stripe->subscriptions->create([
            'customer' => $customerId,
            'items' => [['price' => $priceId]],
            'trial_period_days' => 14,
        ])->id;
    }

    /** The customer can go on watching until the end of the time they paid for. */
    public function leave(): void
    {
        $this->stripe->subscriptions->update($this->subscriptionId, ['cancel_at_period_end' => true]);
    }

    /** The webhook route calls this. */
    public function hear(string $payload, string $signature): void
    {
        $event = Webhook::constructEvent($payload, $signature, $this->webhookSecret);

        if (str_starts_with($event->type, 'customer.subscription.')) {
            // Events can arrive late, so ask Stripe how things are now.
            $status = $this->stripe->subscriptions->retrieve($event->data->object->id)->status;
            $this->canWatch = in_array($status, [Subscription::STATUS_ACTIVE, Subscription::STATUS_TRIALING], true);
        }
        if ($event->type === Event::CUSTOMER_SUBSCRIPTION_TRIAL_WILL_END) {
            $this->emails[] = 'Your free trial ends in three days.';
        }
        // A first payment that fails sends this too, but then the customer is still on the page.
        if ($event->type === Event::INVOICE_PAYMENT_FAILED && $event->data->object->billing_reason === 'subscription_cycle') {
            $this->emails[] = 'We could not take your payment. Please check your card.';
        }
    }
}
// #endregion code
