<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use stdClass;
use Stripe\Util\ApiVersion as StripePhpVersion;

/**
 * The events that Stripe sends about what happened in the test.
 *
 * Which ones are sent, and what they contain, was read from the events that Stripe test mode sent for the contract
 * scenarios on 2026-12-28.
 *
 * @internal
 *
 * @link https://docs.stripe.com/api/events/types
 */
final class Events
{
    private const TYPES = [
        'charge.refund.updated', 'customer.created', 'customer.deleted', 'customer.subscription.created', 'customer.subscription.deleted',
        'customer.subscription.paused', 'customer.subscription.trial_will_end', 'customer.subscription.updated', 'customer.updated', 'invoice.created', 'invoice.finalized',
        'invoice.paid', 'invoice.payment_action_required', 'invoice.payment_failed', 'invoice.payment_succeeded', 'invoice.updated', 'invoice.voided',
        'payment_intent.amount_capturable_updated', 'payment_intent.canceled', 'payment_intent.created', 'payment_intent.payment_failed',
        'payment_intent.processing', 'payment_intent.requires_action', 'payment_intent.succeeded', 'payment_method.attached',
        'payment_method.detached', 'payment_method.updated', 'price.created', 'price.updated', 'product.created', 'product.deleted', 'product.updated',
        'refund.created', 'refund.failed', 'refund.updated', 'setup_intent.canceled', 'setup_intent.created', 'setup_intent.requires_action',
        'setup_intent.setup_failed', 'setup_intent.succeeded',
    ];

    /** @var list<WebhookEvent> */
    public array $sent = [];

    private ?ApiVersion $version = null;

    /** @var array{id: string|null, idempotency_key: string|null} */
    private array $request = ['id' => null, 'idempotency_key' => null];

    /**
     * Runs a request, so that its events name it.
     *
     * @template T
     *
     * @param  callable(): T  $execute
     * @return T
     */
    public function during(string $requestId, ?string $idempotencyKey, ApiVersion $version, callable $execute): mixed
    {
        $this->version = $version;
        $this->request = ['id' => $requestId, 'idempotency_key' => $idempotencyKey];

        try {
            return $execute();
        } finally {
            $this->request = ['id' => null, 'idempotency_key' => null];
        }
    }

    public function last(string $type): WebhookEvent
    {
        foreach (array_reverse($this->sent) as $event) {
            if ($event->type === $type) {
                return $event;
            }
        }
        if (! in_array($type, self::TYPES, true)) {
            throw new StripeFakeException(
                "stripe-fake does not build {$type} events, and will not guess what Stripe would send.\n"
                ."If your test needs one, describe it yourself:\n\n"
                ."    \$stripe->customEvent('{$type}', ['id' => '...', 'object' => '...']);"
            );
        }
        $types = array_unique(array_map(fn (WebhookEvent $event): string => $event->type, $this->sent));

        throw new StripeFakeException("Stripe has sent no {$type} event in this test. It has sent ".($types === [] ? 'none at all' : implode(', ', $types)).'.');
    }

    /** What the status of a payment says has just happened to it. */
    public function payment(PaymentIntent $payment): void
    {
        $name = match ($payment->status) {
            'requires_capture' => 'amount_capturable_updated',
            'requires_payment_method' => 'payment_failed',
            'requires_confirmation' => null, // The server still has to confirm it, and nothing is sent.
            default => $payment->status,
        };
        if ($name !== null) {
            $this->record("payment_intent.{$name}", $payment);
        }
    }

    public function setup(SetupIntent $setup): void
    {
        $this->record('setup_intent.'.($setup->status === 'requires_payment_method' ? 'setup_failed' : $setup->status), $setup);
    }

    public function refundCreated(Refund $refund): void
    {
        if ($this->sendsRefundEvents()) {
            $this->record('refund.created', $refund, new stdClass);
        }
    }

    /** @return WebhookEvent|null Null when nothing changed. */
    public function refundChanged(Refund $before, Refund $refund): ?WebhookEvent
    {
        $previous = $this->previous($before, $refund);
        if ($previous === []) {
            return null;
        }
        $event = $this->sendsRefundEvents()
            ? $this->record($refund->status === 'failed' && $before->status !== 'failed' ? 'refund.failed' : 'refund.updated', $refund, $previous)
            : null;
        $older = $this->record('charge.refund.updated', $refund, $previous);

        return $event ?? $older;
    }

    /**
     * What Stripe does by itself a moment after a request. Those events name no request. Checked in Stripe test mode on 2026-12-28.
     *
     * @param  callable(): void  $change
     */
    public function afterwards(callable $change): void
    {
        $request = $this->request;
        $this->request = ['id' => null, 'idempotency_key' => null];
        try {
            $change();
        } finally {
            $this->request = $request;
        }
    }

    /** Nothing is sent when nothing changed. */
    public function changed(string $type, Customer|PaymentMethod|Product|Price|Subscription|Invoice $before, Customer|PaymentMethod|Product|Price|Subscription|Invoice $after): void
    {
        $previous = $this->previous($before, $after);
        if ($previous !== []) {
            $this->record($type, $after, $previous);
        }
    }

    /** @param  array<array-key, mixed>|stdClass|null  $previous */
    public function record(string $type, PaymentIntent|SetupIntent|Refund|Customer|PaymentMethod|Product|Price|Subscription|Invoice $object, array|stdClass|null $previous = null): WebhookEvent
    {
        return $this->sent[] = $this->build(
            $type,
            $object->toArray($this->version()),
            $previous,
            $object instanceof Refund ? $object->payment->account : $object->account,
        );
    }

    /**
     * An event that the test describes. It is not one that Stripe sent, so it is not kept.
     *
     * @param  array<array-key, mixed>  $object
     */
    public function custom(string $type, array $object, ?string $account): WebhookEvent
    {
        if (! is_string($object['object'] ?? null)) {
            throw new StripeFakeException("The object of a {$type} event needs an 'object' entry that names its type, such as 'invoice'. stripe-php uses it to choose the class.");
        }

        return $this->build($type, $object, null, $account);
    }

    /**
     * @link https://docs.stripe.com/api/events/object
     *
     * @param  array<array-key, mixed>  $object
     * @param  array<array-key, mixed>|stdClass|null  $previous
     */
    private function build(string $type, array $object, array|stdClass|null $previous, ?string $account): WebhookEvent
    {
        return new WebhookEvent($type, json_encode([
            'id' => Id::make('evt'),
            'object' => 'event',
            ...($account === null ? [] : ['account' => $account]),
            'api_version' => $this->version->value ?? StripePhpVersion::CURRENT,
            'created' => time(),
            'data' => ['object' => $object, ...($previous === null ? [] : ['previous_attributes' => $previous])],
            'livemode' => false,
            'pending_webhooks' => 1, // The delivery to your application, which has not answered yet.
            'request' => $this->request,
            'type' => $type,
        ], JSON_THROW_ON_ERROR), $account);
    }

    /**
     * Before that version, card refunds had only charge.* events.
     *
     * @link https://docs.stripe.com/changelog/acacia/2024-10-28/refund-webhook-update
     */
    private function sendsRefundEvents(): bool
    {
        return $this->version() !== ApiVersion::August2023;
    }

    public function version(): ApiVersion
    {
        return $this->version ?? throw new StripeFakeException('Nothing can happen in Stripe before the first request of a test.');
    }

    /** @return array<array-key, mixed> The values that changed, as they were. */
    private function previous(Customer|Refund|PaymentMethod|Product|Price|Subscription|Invoice $before, Customer|Refund|PaymentMethod|Product|Price|Subscription|Invoice $after): array
    {
        return $this->difference($this->decoded($before), $this->decoded($after));
    }

    /** @return array<array-key, mixed> */
    private function decoded(Customer|Refund|PaymentMethod|Product|Price|Subscription|Invoice $object): array
    {
        $decoded = json_decode(json_encode($object->toArray($this->version()), JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * Inside an object only the entries that changed are listed. One that is new was null before.
     *
     * @param  array<array-key, mixed>  $before
     * @param  array<array-key, mixed>  $after
     * @return array<array-key, mixed>
     */
    private function difference(array $before, array $after): array
    {
        $changed = [];
        foreach (array_keys($before + $after) as $name) {
            $old = $before[$name] ?? null;
            $new = $after[$name] ?? null;
            if ($old !== $new) {
                $changed[$name] = is_array($old) && is_array($new) ? $this->difference($old, $new) : $old;
            }
        }

        return $changed;
    }
}
