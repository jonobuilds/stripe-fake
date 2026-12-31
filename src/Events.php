<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;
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
        'billing.alert.triggered', 'billing.credit_balance_transaction.created', 'billing.credit_grant.created', 'billing.credit_grant.updated', 'billing.meter.created', 'billing.meter.deactivated', 'billing.meter.reactivated', 'billing.meter.updated',
        'cash_balance.funds_available', 'customer_cash_balance_transaction.created', 'customer.tax_id.created', 'customer.tax_id.deleted', 'customer.tax_id.updated', 'entitlements.active_entitlement_summary.updated', 'plan.created', 'plan.deleted', 'plan.updated', 'price.deleted', 'file.created',
        'tax.settings.updated', 'test_helpers.test_clock.advancing', 'test_helpers.test_clock.created', 'test_helpers.test_clock.deleted', 'test_helpers.test_clock.ready',
        'app.install.created', 'app.install.deleted', 'app.install.updated', 'apps.install.created', 'apps.install.deleted', 'apps.install.updated',
        'coupon.created', 'coupon.deleted', 'coupon.updated', 'customer.discount.created', 'customer.discount.deleted', 'customer.discount.updated', 'promotion_code.created', 'promotion_code.updated', 'tax_rate.created', 'tax_rate.updated',
        'charge.captured', 'charge.expired', 'charge.failed', 'charge.pending', 'charge.refund.updated', 'charge.refunded', 'charge.succeeded', 'charge.updated', 'customer.created', 'customer.deleted', 'customer.source.created', 'customer.source.expiring', 'customer.source.deleted', 'customer.source.updated', 'customer.subscription.created', 'customer.subscription.deleted',
        'customer.subscription.paused', 'customer.subscription.trial_will_end', 'customer.subscription.updated', 'customer.updated', 'invoice.created', 'invoice.deleted', 'invoice.finalization_failed', 'invoice.finalized',
        'invoice.marked_uncollectible', 'invoice.paid', 'invoice.payment_action_required', 'invoice.payment_failed', 'invoice.payment_succeeded', 'invoice.sent', 'invoice.upcoming', 'invoice.updated', 'invoice.voided', 'invoice.overdue', 'invoice.overpaid', 'invoice.will_be_due', 'invoice_payment.paid', 'invoiceitem.created', 'invoiceitem.deleted',
        'payment_intent.amount_capturable_updated', 'payment_intent.canceled', 'payment_intent.created', 'payment_intent.partially_funded', 'payment_intent.payment_failed',
        'payment_intent.processing', 'payment_intent.requires_action', 'payment_intent.succeeded', 'payment_method.attached', 'payment_method.automatically_updated',
        'payment_method.detached', 'payment_method.updated', 'price.created', 'price.updated', 'product.created', 'product.deleted', 'product.updated',
        'refund.created', 'refund.failed', 'refund.updated', 'setup_intent.canceled', 'setup_intent.created', 'setup_intent.requires_action',
        'setup_intent.setup_failed', 'setup_intent.succeeded', 'shared_payment.granted_token.deactivated',
        'checkout.session.async_payment_failed', 'checkout.session.async_payment_succeeded', 'checkout.session.completed', 'checkout.session.expired', 'payment_link.created', 'payment_link.updated',
        'billing_portal.configuration.created', 'billing_portal.configuration.updated', 'billing_portal.session.created', 'credit_note.created', 'credit_note.updated', 'credit_note.voided',
        'quote.accepted', 'quote.canceled', 'quote.created', 'quote.finalized', 'customer.subscription.pending_update_applied', 'customer.subscription.pending_update_expired', 'customer.subscription.resumed',
        'subscription_schedule.aborted', 'subscription_schedule.canceled', 'subscription_schedule.completed', 'subscription_schedule.created', 'subscription_schedule.expiring', 'subscription_schedule.released', 'subscription_schedule.updated',
        'account.application.authorized', 'account.application.deauthorized', 'account.external_account.created', 'account.external_account.deleted', 'account.external_account.updated', 'account.updated', 'capability.updated',
        'person.created', 'person.deleted', 'person.updated', 'application_fee.created', 'application_fee.refund.updated', 'application_fee.refunded', 'payment.created', 'transfer.created', 'transfer.reversed', 'transfer.updated',
        'charge.dispute.closed', 'charge.dispute.created', 'charge.dispute.funds_reinstated', 'charge.dispute.funds_withdrawn', 'charge.dispute.updated', 'radar.early_fraud_warning.created', 'radar.early_fraud_warning.updated', 'review.closed', 'review.opened',
        'balance.available', 'balance_settings.updated', 'payout.canceled', 'payout.created', 'payout.failed', 'payout.paid', 'payout.reconciliation_completed', 'payout.updated', 'source.chargeable', 'topup.canceled', 'topup.created', 'topup.failed', 'topup.reversed', 'topup.succeeded',
        'climate.order.canceled', 'climate.order.created', 'climate.order.delayed', 'climate.order.delivered', 'climate.order.product_substituted', 'climate.product.created', 'climate.product.pricing_updated',
        'financial_connections.account.created', 'financial_connections.account.deactivated', 'financial_connections.account.disconnected', 'financial_connections.account.reactivated',
        'financial_connections.account.refreshed_balance', 'financial_connections.account.refreshed_ownership', 'financial_connections.account.refreshed_transactions',
        'reporting.report_run.failed', 'reporting.report_run.succeeded', 'reporting.report_type.updated', 'sigma.scheduled_query_run.created',
        'identity.verification_session.canceled', 'identity.verification_session.created', 'identity.verification_session.processing', 'identity.verification_session.redacted', 'identity.verification_session.requires_input', 'identity.verification_session.verified',
        'issuing_authorization.created', 'issuing_authorization.request', 'issuing_authorization.updated', 'issuing_card.created', 'issuing_card.updated', 'issuing_cardholder.created', 'issuing_cardholder.updated',
        'issuing_dispute.closed', 'issuing_dispute.created', 'issuing_dispute.funds_reinstated', 'issuing_dispute.submitted', 'issuing_dispute.updated', 'issuing_personalization_design.activated',
        'issuing_personalization_design.deactivated', 'issuing_personalization_design.rejected', 'issuing_personalization_design.updated', 'issuing_token.created', 'issuing_token.updated', 'issuing_transaction.created', 'issuing_transaction.updated',
        'terminal.reader.action_failed', 'terminal.reader.action_succeeded', 'terminal.reader.action_updated',
        'treasury.credit_reversal.created', 'treasury.credit_reversal.posted', 'treasury.debit_reversal.completed', 'treasury.debit_reversal.created',
        'treasury.financial_account.closed', 'treasury.financial_account.created', 'treasury.financial_account.features_status_updated', 'treasury.inbound_transfer.canceled',
        'treasury.inbound_transfer.created', 'treasury.inbound_transfer.failed', 'treasury.inbound_transfer.succeeded', 'treasury.outbound_payment.canceled',
        'treasury.outbound_payment.created', 'treasury.outbound_payment.expected_arrival_date_updated', 'treasury.outbound_payment.failed', 'treasury.outbound_payment.posted',
        'treasury.outbound_payment.returned', 'treasury.outbound_payment.tracking_details_updated', 'treasury.outbound_transfer.canceled', 'treasury.outbound_transfer.created',
        'treasury.outbound_transfer.expected_arrival_date_updated', 'treasury.outbound_transfer.failed', 'treasury.outbound_transfer.posted', 'treasury.outbound_transfer.returned',
        'treasury.outbound_transfer.tracking_details_updated', 'treasury.received_credit.created', 'treasury.received_credit.failed', 'treasury.received_credit.succeeded',
        'treasury.received_debit.created',
    ];

    /** @var list<WebhookEvent> */
    public array $sent = [];

    /** @var (Closure(PaymentIntent): void)|null What follows from a payment, such as the dispute of a test card. */
    public ?Closure $afterPayment = null;

    /** @var (Closure(Refund): void)|null What follows from a refund that begins or changes. */
    public ?Closure $afterRefund = null;

    /** @var (Closure(string, array<array-key, mixed>, string|null): void)|null Hears of what only has a thin event. */
    public ?Closure $afterThin = null;

    /** @var (Closure(string): (Record|null))|null Finds a mandate on any account. */
    public ?Closure $findMandate = null;

    /** @var (Closure(Subscription): void)|null What else happens when a subscription begins, changes or ends. */
    public ?Closure $afterSubscription = null;

    /** @var (Closure(string, Customer): void)|null What a change of a customer does to the account below /v2 that it is. */
    public ?Closure $afterCustomer = null;

    /** @var list<Closure(): mixed> What happens to the money of a payment, once its own events were sent. */
    private array $following = [];

    private ?ApiVersion $version = null;

    /** The version of the webhook endpoint of a test, when that is not the one of the requests. */
    public ?ApiVersion $received = null;

    /** @var (Closure(): list<ApiVersion>)|null The versions of all webhook endpoints that the server delivers to. */
    public ?Closure $endpointVersions = null;

    /** The version of the webhook endpoint of a test, when it is older than the ones that stripe-php asks for. */
    public ?string $receivedOlder = null;

    /** @var (Closure(): list<string>)|null The older versions of webhook endpoints that the server delivers to. */
    public ?Closure $endpointOlderVersions = null;

    /** @var array<string, int> The versions that a test compares its webhooks with, and how many events there were before. */
    public array $compared = [];

    /** Goes back to them. */
    public ?OlderVersions $olderVersions = null;

    /** The version in which an event is being built for another endpoint. */
    private ?ApiVersion $other = null;

    /** What a test moves ahead by itself, so that everything it causes is sent in its time. */
    private ?Subscription $moved = null;

    /** @var array{id: string|null, idempotency_key: string|null} */
    private array $request = ['id' => null, 'idempotency_key' => null];

    public function __construct(private readonly PageAddresses $pages = new PageAddresses) {}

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
        $before = $this->request; // An application can ask something while it answers an event.
        $this->request = ['id' => $requestId, 'idempotency_key' => $idempotencyKey];

        try {
            return $execute();
        } finally {
            $this->request = $before;
        }
    }

    /**
     * What happens to a subscription that a test moves ahead of the other objects, such as a renewal.
     *
     * @template T
     *
     * @param  callable(): T  $happens
     * @return T
     */
    public function inTimeOf(Subscription $subscription, callable $happens): mixed
    {
        [$before, $this->moved] = [$this->moved, $subscription];
        try {
            return $happens();
        } finally {
            $this->moved = $before;
        }
    }

    /**
     * When Stripe sends an event. That is the time of the subscription that it is about, which can be later than for the rest of the test. With a
     * test clock it stays the real time. Checked in Stripe test mode on 2026-12-30.
     *
     * @link https://docs.stripe.com/api/events/object#event_object-created
     */
    private function time(?object $object): int
    {
        $about = match (true) {
            $object instanceof Subscription => $object,
            $object instanceof Invoice => $object->subscription,
            $object instanceof PaymentIntent => $object->invoice?->subscription,
            default => null,
        } ?? $this->moved;

        return $about === null || $about->clock !== null ? Clock::now() : $about->now();
    }

    /** @return array{id: string|null, idempotency_key: string|null} The request that is being answered. */
    public function request(): array
    {
        return $this->request;
    }

    public function last(string $type): WebhookEvent
    {
        foreach (array_reverse($this->sent) as $event) {
            if ($event->type === $type && ! $event->isOnlyElsewhere()) {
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

    /** The bank of the customer answered about a mandate of PayTo. Checked in Stripe test mode on 2026-12-30. */
    public function mandateChanged(string $id, string $before): void
    {
        $mandate = $this->findMandate === null ? null : ($this->findMandate)($id);
        if ($mandate !== null) {
            $this->record('mandate.updated', $mandate, ['status' => $before]);
        }
    }

    /** What the status of a payment says has just happened to it. */
    public function payment(PaymentIntent $payment): void
    {
        $this->announcePayment($payment);
        $this->follow();
        if ($this->afterPayment !== null) {
            ($this->afterPayment)($payment);
        }
    }

    /**
     * An event that comes after those of the payment that caused it, as that of an application fee. With automatic_async
     * the one of a transfer does too. Checked in Stripe test mode on 2026-12-29.
     *
     * @param  Closure(): mixed  $announce
     */
    public function following(Closure $announce): void
    {
        $this->following[] = $announce;
    }

    /** Records what following() has kept. */
    public function follow(): void
    {
        [$following, $this->following] = [$this->following, []];
        foreach ($following as $announce) {
            $announce();
        }
    }

    private function announcePayment(PaymentIntent $payment): void
    {
        $name = match ($payment->status) {
            'requires_capture' => 'amount_capturable_updated',
            'requires_payment_method' => 'payment_failed',
            'requires_confirmation' => null, // The server still has to confirm it, and nothing is sent.
            default => $payment->status,
        };
        $isByCard = PaymentTypes::isCard($payment->latestCharge?->type() ?? PaymentTypes::CARD);
        if ($isByCard) {
            $this->charge($payment);
        }
        if ($name !== null) {
            $this->record("payment_intent.{$name}", $payment);
        }
        if (! $isByCard && $payment->status !== 'canceled') { // Stripe then only sends the event of the payment. Checked in Stripe test mode on 2026-12-28.
            $this->charge($payment);
        }
    }

    /**
     * What has happened to the last charge of a payment since its last event. Nothing is known about a card whose money is on its way.
     *
     * @param  bool  $isSilent  Whether only the payment has an event about it.
     */
    public function charge(PaymentIntent $payment, ?Charge $charge = null, bool $isSilent = false): void
    {
        $charge ??= $payment->latestCharge;
        if ($charge === null || ! $charge->isKnown()) {
            return;
        }
        $shown = $this->decoded($charge);
        $previous = $charge->announced === null ? [] : $this->difference($charge->announced, $shown);
        $isNews = $charge->announced === null || ($charge->announced['status'] ?? null) === 'pending';
        $type = match (true) {
            $isNews && ($previous !== [] || $charge->announced === null) => "charge.{$charge->status()}",
            isset($previous['captured']) => 'charge.captured',
            isset($previous['amount_refunded']) => 'charge.refunded',
            $previous !== [] => 'charge.updated',
            default => null,
        };
        $others = $this->inOtherVersions(fn (): array => $this->decoded($charge));
        if ($type !== null && ! $isSilent) {
            $before = [$this->shown()->value => $charge->announced] + $charge->announcedElsewhere;
            $this->record($type, $charge, $isNews ? null : fn (): array => isset($before[$this->shown()->value]) ? $this->difference($before[$this->shown()->value], $this->decoded($charge)) : $previous);
        }
        [$charge->announced, $charge->announcedElsewhere] = [$shown, $others];
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $build
     * @return array<string, T> By version, without the one that every event has.
     */
    private function inOtherVersions(Closure $build): array
    {
        $all = [];
        foreach ($this->other !== null ? [] : $this->otherVersions() as $version) {
            if ($version === $this->shown()) {
                continue;
            }
            $this->other = $version;
            try {
                $all[$version->value] = $build();
            } finally {
                $this->other = null;
            }
        }

        return $all;
    }

    /** @return list<ApiVersion> In which versions somebody else wants the events too. An older one goes back from the first of these. */
    private function otherVersions(): array
    {
        $versions = $this->endpointVersions === null ? [] : ($this->endpointVersions)();
        foreach (array_keys($this->compared) as $name) {
            $version = ApiVersion::tryFrom($name) ?? ApiVersion::August2023;
            if (! in_array($version, $versions, true)) {
                $versions[] = $version;
            }
        }

        return $versions;
    }

    /** @return list<string> */
    private function otherOlderVersions(): array
    {
        return array_values(array_unique([
            ...($this->endpointOlderVersions === null ? [] : ($this->endpointOlderVersions)()),
            ...array_filter(array_keys($this->compared), OlderVersions::has(...)),
        ]));
    }

    /** In which version an event shows its object. */
    private function shown(): ApiVersion
    {
        return $this->other ?? $this->received ?? $this->version();
    }

    public function setup(SetupIntent $setup): void
    {
        $this->record('setup_intent.'.($setup->status === 'requires_payment_method' ? 'setup_failed' : $setup->status), $setup);
    }

    public function refundCreated(Refund|Record $refund): void
    {
        if ($this->sendsRefundEvents() || $this->sendsRefundEventsElsewhere()) {
            $this->record('refund.created', $refund, new stdClass, ! $this->sendsRefundEvents());
        }
        if ($refund instanceof Refund && $this->afterRefund !== null) {
            ($this->afterRefund)($refund);
        }
    }

    /**
     * @param  bool  $isNamed  Whether the events say what changed.
     * @return WebhookEvent|null Null when nothing changed.
     */
    public function refundChanged(Refund|Record $before, Refund|Record $refund, bool $isNamed = true): ?WebhookEvent
    {
        $previous = $this->previous($before, $refund);
        if ($previous === []) {
            return null;
        }
        $shown = fn (): array => $this->previous($before, $refund);
        if (! $isNamed || ($refund instanceof Refund && $before instanceof Refund && ! $refund->isByCard() && $before->status !== $refund->status)) {
            $shown = new stdClass; // Stripe does not say what changed. Checked in Stripe test mode on 2026-12-30.
        }
        $isForAll = $this->sendsRefundEvents();
        $hasFailed = fn (Refund|Record $one): bool => ($one instanceof Refund ? $one->status : $one->text('status')) === 'failed';
        $type = $hasFailed($refund) && ! $hasFailed($before) ? 'refund.failed' : 'refund.updated';
        $event = $isForAll || $this->sendsRefundEventsElsewhere() ? $this->record($type, $refund, $shown, ! $isForAll) : null;
        $older = $this->record('charge.refund.updated', $refund, $shown);
        if ($refund instanceof Refund && $this->afterRefund !== null) {
            ($this->afterRefund)($refund);
        }

        return $isForAll ? $event : $older;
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

    /** Without the events of one type, for a request that does several things at once. */
    public function without(string $type, callable $change): mixed
    {
        $before = count($this->sent);
        try {
            $result = $change();
        } catch (StripeError $refused) {
            $this->sent = array_slice($this->sent, 0, $before); // Then nothing happened.
            throw $refused;
        }
        $this->sent = [...array_slice($this->sent, 0, $before), ...array_values(array_filter(array_slice($this->sent, $before), fn (WebhookEvent $event): bool => $event->type !== $type))];

        return $result;
    }

    /** Nothing is sent when nothing changed. */
    public function changed(string $type, Customer|PaymentMethod|Product|Price|Subscription|Invoice|Charge|Discount|Record $before, Customer|PaymentMethod|Product|Price|Subscription|Invoice|Charge|Discount|Record $after): void
    {
        if ($before instanceof Invoice && $after instanceof Invoice && $before->isDraft() && ! $after->isDraft() && $after->reason === 'manual') {
            $before = $before->withoutBalance();
        }
        $previous = $this->previous($before, $after);
        if ($previous !== []) {
            $this->record($type, $after, fn (): array => $this->previous($before, $after));
        }
    }

    /**
     * As an object is now, for changedFrom(). A copy is not enough for an invoice, whose items can change by themselves.
     *
     * @return array<string, array<array-key, mixed>> By version.
     */
    public function snapshot(Invoice $object): array
    {
        return [$this->shown()->value => $this->decoded($object)] + $this->inOtherVersions(fn (): array => $this->decoded($object));
    }

    /** @param  array<string, array<array-key, mixed>>  $snapshot */
    public function changedFrom(string $type, array $snapshot, Invoice $after): void
    {
        $previous = fn (): array => $this->difference($snapshot[$this->shown()->value] ?? $this->decoded($after), $this->decoded($after));
        if ($previous() !== []) {
            $this->record($type, $after, $previous);
        }
    }

    /** @param  array<array-key, mixed>|stdClass|(Closure(): array<array-key, mixed>)|null  $previous  A function when it depends on the version of the event. */
    public function record(string $type, PaymentIntent|SetupIntent|Refund|Customer|PaymentMethod|Source|Product|Price|Subscription|Invoice|InvoiceItem|Charge|Discount|Record|ReceivedPayment|SharedPaymentToken $object, array|stdClass|Closure|null $previous = null, bool $isOnlyElsewhere = false): WebhookEvent
    {
        // A recurring price is also a plan. Checked in Stripe test mode on 2026-12-28.
        if ($object instanceof Price && $object->recurring !== null) {
            $changes = $previous instanceof Closure ? $previous() : $previous;
            $before = is_array($changes) ? array_intersect_key($changes, ['active' => 1, 'metadata' => 1, 'nickname' => 1]) : null;
            if ($before !== []) {
                $this->record(str_replace('price.', 'plan.', $type), Plans::of($object), $before);
            }
        }

        $payment = $type === 'invoice.paid' && $object instanceof Invoice && ! $this->shown()->isBefore(ApiVersion::May2025) ? $object->ownPaid() : null;
        if ($payment !== null) { // Not for money from elsewhere, or for a payment that was attached. Checked in Stripe test mode on 2026-12-30.
            $this->record('invoice_payment.paid', $payment);
        }

        $event = $this->sent[] = $this->build(
            $type,
            fn (): array => $object->toArray($this->shown()),
            $previous,
            match (true) {
                $object instanceof Refund, $object instanceof Charge => $object->payment->account,
                $object instanceof Record && $object->kind === 'account' => $object->id, // What happens to a connected account is its own event.
                default => $object->account,
            },
            $this->time($object),
            $isOnlyElsewhere,
        );
        if ($object instanceof Subscription && $this->afterSubscription !== null) {
            ($this->afterSubscription)($object);
        }
        if ($object instanceof Customer && $this->afterCustomer !== null) {
            ($this->afterCustomer)($type, $object);
        }

        return $event;
    }

    /** What only /v2 has an event for, such as payment_method.created. */
    public function thin(string $type, PaymentMethod|InvoiceItem|Record $object): void
    {
        if ($this->afterThin !== null && $this->isListening()) {
            ($this->afterThin)($type, $object->toArray($this->shown()), $object->account);
        }
    }

    /**
     * About something that is only seen in events.
     *
     * @param  array<string, mixed>  $object
     * @param  array<string, mixed>|null  $previous
     */
    public function describe(string $type, array $object, ?array $previous, ?string $account): void
    {
        $this->sent[] = $this->build($type, $object, $previous, $account);
    }

    /**
     * An event that the test describes. It is not one that Stripe sent, so it is not kept.
     *
     * @param  array<array-key, mixed>|object  $object  An object of the fake has the shape of the version that the event has.
     */
    public function custom(string $type, array|object $object, ?string $account): WebhookEvent
    {
        if (is_object($object)) {
            return $this->build($type, fn (): array => Library::show($object, $this->shown()), null, $account);
        }
        if (! is_string($object['object'] ?? null)) {
            throw new StripeFakeException("The object of a {$type} event needs an 'object' entry that names its type, such as 'invoice'. stripe-php uses it to choose the class.");
        }

        return $this->build($type, $object, null, $account);
    }

    /**
     * @link https://docs.stripe.com/api/events/object
     *
     * @param  array<array-key, mixed>|(Closure(): array<array-key, mixed>)  $object
     * @param  array<array-key, mixed>|stdClass|(Closure(): array<array-key, mixed>)|null  $previous
     */
    private function build(string $type, array|Closure $object, array|stdClass|Closure|null $previous, ?string $account, ?int $created = null, bool $isOnlyElsewhere = false): WebhookEvent
    {
        [$id, $created] = [Id::make('evt'), $created ?? $this->time(null)];
        $payload = function (string $version) use ($type, $object, $previous, $account, $id, $created): string {
            $shown = $object instanceof Closure ? $object() : $object;
            $before = $previous instanceof Closure ? $previous() : $previous;

            return $this->pages->in(json_encode([
                'id' => $id,
                'object' => 'event',
                ...($account === null ? [] : ['account' => $account]),
                'api_version' => $version,
                'created' => $created,
                'data' => Contents::cutOff(['object' => $shown, ...($before === null ? [] : ['previous_attributes' => $before])]),
                // "Connect events include both the context and account fields.": https://docs.stripe.com/changelog/basil/2025-04-30/additional-context-organization-events
                ...($account === null || $version < ApiVersion::April2025->value ? [] : ['context' => $account]),
                'livemode' => false,
                'pending_webhooks' => 1, // The delivery to your application, which has not answered yet.
                'request' => $this->request,
                'type' => OlderVersions::typeOf($type, $version),
            ], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
        };
        $isShown = $this->received !== null || $this->version !== null;
        $sent = $payload($isShown ? $this->shown()->value : StripePhpVersion::CURRENT);
        $elsewhere = $isShown ? $this->inOtherVersions(fn (): string => $payload($this->shown()->value)) : [];
        $older = $this->olderVersions;
        if ($isShown && $older !== null) {
            $first = $elsewhere[ApiVersion::August2023->value] ?? $sent;
            foreach ($this->otherOlderVersions() as $name) {
                $elsewhere[$name] = $older->payload($first, $name, $account);
            }
            if ($this->receivedOlder !== null) {
                $elsewhere[$this->shown()->value] = $sent;
            }
            $sent = $this->receivedOlder === null ? $sent : $older->payload($sent, $this->receivedOlder, $account);
        }

        return new WebhookEvent(OlderVersions::typeOf($type, $isShown ? $this->shown()->value : null), $sent, $account, $elsewhere, $isOnlyElsewhere);
    }

    /**
     * Before that version, card refunds had only charge.* events.
     *
     * @link https://docs.stripe.com/changelog/acacia/2024-10-28/refund-webhook-update
     */
    private function sendsRefundEvents(): bool
    {
        return ! $this->shown()->isBefore(ApiVersion::October2024);
    }

    /** Whether only a webhook endpoint of the server has a version with those events. */
    private function sendsRefundEventsElsewhere(): bool
    {
        return array_filter($this->endpointVersions === null ? [] : ($this->endpointVersions)(), fn (ApiVersion $version): bool => ! $version->isBefore(ApiVersion::October2024)) !== [];
    }

    /** Whether there has been a request, which decides the API version of the events. */
    public function isListening(): bool
    {
        return $this->version !== null;
    }

    /** For what Stripe does although an application asked for nothing yet. The event has the version that stripe-php asks for. */
    public function begin(): void
    {
        $this->version ??= ApiVersion::from(StripePhpVersion::CURRENT);
    }

    /** That of the last request, or null before the first one. */
    public function latestVersion(): ?ApiVersion
    {
        return $this->version;
    }

    public function version(): ApiVersion
    {
        return $this->version ?? throw new StripeFakeException('Nothing can happen in Stripe before the first request of a test.');
    }

    /**
     * A mistyped type would never come, and the test would pass without it.
     *
     * @param  list<string>  $types
     */
    public function ensureAreTypes(array $types): void
    {
        /** @var array{snapshot: list<string>, thin: list<string>} $all */
        $all = require __DIR__.'/event-types.php';
        $unknown = array_diff($types, ['*'], $all['snapshot'], array_map(fn (WebhookEvent $event): string => $event->type, $this->sent));
        if ($unknown !== []) {
            throw new StripeFakeException('Stripe has no webhook '.implode(', ', $unknown).'. See https://docs.stripe.com/api/events/types');
        }
    }

    /** @return array<array-key, mixed> The values that changed, as they were. */
    private function previous(Customer|Refund|PaymentMethod|Product|Price|Subscription|Invoice|Charge|Discount|Record $before, Customer|Refund|PaymentMethod|Product|Price|Subscription|Invoice|Charge|Discount|Record $after): array
    {
        return $this->difference($this->decoded($before), $this->decoded($after));
    }

    /** @return array<array-key, mixed> */
    private function decoded(Customer|Refund|PaymentMethod|Product|Price|Subscription|Invoice|Charge|Discount|Record $object): array
    {
        $decoded = json_decode(json_encode($object->toArray($this->shown()), JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION), true, flags: JSON_THROW_ON_ERROR);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * Inside an object only the entries that changed are listed. One that is new was null before. A list that changed is there as a whole.
     *
     * @link https://docs.stripe.com/api/events/object#event_object-data-previous_attributes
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
                $changed[$name] = is_array($old) && is_array($new) && ! (array_is_list($old) && array_is_list($new)) ? $this->difference($old, $new) : $old;
            }
        }

        return $changed;
    }
}
