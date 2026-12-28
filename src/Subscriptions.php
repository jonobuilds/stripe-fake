<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * The Subscription endpoints and the rules that Stripe has for them.
 *
 * The errors come from Stripe test mode, checked on 2026-12-28. Most of them have no code.
 *
 * @internal
 */
final readonly class Subscriptions
{
    private const CREATE = 'POST /v1/subscriptions';

    private const UPDATE = 'POST /v1/subscriptions/{subscription_exposed_id}';

    private const CANCEL = 'DELETE /v1/subscriptions/{subscription_exposed_id}';

    private const LIST = 'GET /v1/subscriptions';

    private const FEEDBACK = ['customer_service', 'low_quality', 'missing_features', 'other', 'switched_service', 'too_complex', 'too_expensive', 'unused'];

    /** @link https://docs.stripe.com/api/subscriptions/list#list_subscriptions-status */
    private const STATUSES = ['active', 'all', 'canceled', 'ended', 'incomplete', 'incomplete_expired', 'past_due', 'paused', 'trialing', 'unpaid'];

    /** "The maximum value is 730 days", which is two years. */
    private const LONGEST_TRIAL = 730;

    private const DAY = 24 * 60 * 60;

    private const LONGEST_DESCRIPTION = 500;

    private const MOST_OF_ONE_PRICE = 999_999;

    public function __construct(
        private Vault $vault,
        private Catalogue $catalogue,
        private Billing $billing,
        private PaymentIntents $payments,
        private SetupIntents $setups,
        private Events $events,
    ) {}

    /** @link https://docs.stripe.com/api/subscriptions/create */
    public function create(RecordedRequest $request, ApiVersion $version): Response
    {
        $params = Parameters::read($request, $version, self::CREATE, [
            'cancel_at_period_end', 'collection_method', 'currency', 'customer', 'default_payment_method', 'description', 'items', 'metadata',
            'off_session', 'payment_behavior', 'payment_settings', 'proration_behavior', 'trial_end', 'trial_period_days', 'trial_settings',
        ]);
        $customer = $this->customer($params, $request->account());
        $behaviour = $this->paymentBehaviour($params);
        $params->oneOf('collection_method', ['charge_automatically']);
        $params->oneOf('proration_behavior', ['always_invoice', 'create_prorations', 'none']); // Nothing is prorated at the start.
        $isOffSession = $params->boolean('off_session');
        $now = time();
        $trialEnd = $this->trialEnd($params, $now);
        $items = $this->items($params, $request->account(), $version);
        $currency = $items[0]->price->currency;
        foreach ($this->billing->running($customer->id) as $other) {
            if ($other->currency !== $currency) {
                throw StripeError::billingRule("This customer has a subscription in {$other->currency}, so another one cannot be in {$currency}.");
            }
        }

        $subscription = new Subscription($customer->id, $currency, $items, $now, $trialEnd, $request->account());
        $subscription->description = $this->description($params, $params->notEmpty('description'));
        $subscription->metadata = Metadata::merge([], $params->map('metadata'));
        $subscription->defaultPaymentMethod = $this->card($params, $params->notEmpty('default_payment_method'), $customer)?->id;
        $this->readSettings($subscription, $params);
        if ($this->isSetToEnd($params) === true) {
            $subscription->cancelAtPeriodEnd();
        }

        $lines = array_map(fn (SubscriptionItem $item): InvoiceLine => new InvoiceLine($subscription, $item, $this->productName($item->price)), $items);
        if (array_sum(array_map(fn (InvoiceLine $line): int => $line->amount, $lines)) > 0) {
            return $this->startWithPayment($subscription, $customer, $lines, $behaviour, $isOffSession, $params, $version);
        }

        return $this->startWithoutPayment($subscription, $customer, $lines, $behaviour, $params, $version);
    }

    /** @link https://docs.stripe.com/api/subscriptions/retrieve */
    public function retrieve(RecordedRequest $request, string $id, ApiVersion $version): Response
    {
        Parameters::refuseAll($request);

        return new Response(200, $this->find($id, $request)->toArray($version));
    }

    /** @link https://docs.stripe.com/api/subscriptions/update */
    public function update(RecordedRequest $request, string $id, ApiVersion $version): Response
    {
        $params = Parameters::read($request, $version, self::UPDATE, [
            'cancel_at_period_end', 'cancellation_details', 'default_payment_method', 'description', 'metadata', 'payment_settings', 'trial_settings',
        ]);
        $subscription = $this->find($id, $request);
        if ($subscription->hasEnded() && array_diff(array_keys($request->params), ['cancellation_details', 'metadata']) !== []) {
            throw StripeError::subscriptionHasEnded();
        }

        // A copy goes first, so that a refused update leaves the subscription as it was.
        $this->change(clone $subscription, $params);
        $newCard = null;
        if ($params->has('default_payment_method')) {
            $given = $params->string('default_payment_method');
            $owner = $this->vault->customer($subscription->customer, $subscription->account);
            $newCard = $given === '' || $owner === null ? null : $this->card($params, $given, $owner)?->id;
        }

        $before = clone $subscription;
        $this->change($subscription, $params);
        if ($version === ApiVersion::August2023 && $subscription->cancelsAtPeriodEnd) {
            $subscription->cancelAtPeriodEnd(); // There every update renews the time of the cancellation. Checked in Stripe test mode on 2026-12-28.
        }
        $isLost = $params->has('default_payment_method') && $newCard !== $subscription->defaultPaymentMethod && $this->useCard($subscription, $newCard, $params);
        $this->events->changed('customer.subscription.updated', $before, $subscription);

        return new Response(200, $subscription->toArray($version), isLost: $isLost);
    }

    /** @link https://docs.stripe.com/api/subscriptions/cancel */
    public function cancel(RecordedRequest $request, string $id, ApiVersion $version): Response
    {
        $params = Parameters::read($request, $version, self::CANCEL, ['cancellation_details', 'invoice_now', 'prorate']);
        foreach (['invoice_now', 'prorate'] as $name) {
            if ($params->boolean($name)) {
                throw $params->unsupported("{$name}=true");
            }
        }
        $subscription = $this->find($id, $request);
        if ($subscription->hasEnded()) {
            throw StripeError::noSuchSubscription($id);
        }
        $this->readCancellationDetails($subscription, $params, isEnding: true);
        $this->billing->cancel($subscription);

        return new Response(200, $subscription->toArray($version));
    }

    /** @link https://docs.stripe.com/api/subscriptions/list */
    public function list(RecordedRequest $request, ApiVersion $version): Response
    {
        $params = Parameters::read($request, $version, self::LIST, [...Page::PARAMETERS, 'customer', 'price', 'status']);
        $customer = $params->notEmpty('customer');
        if ($customer !== null && $this->vault->customer($customer, $request->account()) === null) {
            throw StripeError::noSuchCustomer($customer, 400, 'customer');
        }
        $price = $params->notEmpty('price');
        if ($price !== null && $this->catalogue->price($price, $request->account()) === null) {
            throw StripeError::noSuchPrice($price, 'price');
        }
        $status = $params->string('status');
        if ($status !== null && ! in_array($status, self::STATUSES, true)) {
            throw StripeError::refusedValue('A list of subscriptions takes one of these for status: '.implode(', ', self::STATUSES).'.', 'status');
        }
        $hasStatus = fn (Subscription $subscription): bool => match ($status) {
            null => ! $subscription->hasEnded(), // "If no value is supplied, all subscriptions that have not been canceled are returned."
            'all' => true,
            'ended' => $subscription->hasEnded(),
            default => $subscription->status === $status,
        };

        return Page::of(
            array_filter($this->billing->subscriptions($request->account()), $hasStatus),
            fn (Subscription $subscription): bool => ($customer === null || $subscription->customer === $customer) && ($price === null || $subscription->has($price)),
            $params,
            $request->path,
            StripeError::noSuchSubscription(...),
            $version,
        );
    }

    /** Everything but the card, which takes a setup of its own. */
    private function change(Subscription $subscription, Parameters $params): void
    {
        $subscription->metadata = Metadata::merge($subscription->metadata, $params->metadata());
        if ($params->has('description')) {
            $subscription->description = $params->isEmpty('description') ? null : $this->description($params, $params->string('description'));
        }
        $this->readSettings($subscription, $params);
        match ($this->isSetToEnd($params)) {
            true => $subscription->cancelAtPeriodEnd(),
            false => $subscription->keep(),
            null => null,
        };
        $this->readCancellationDetails($subscription, $params);
    }

    /**
     * @link https://docs.stripe.com/api/subscriptions/create#create_subscription-payment_behavior
     *
     * @param  list<InvoiceLine>  $lines
     */
    private function startWithPayment(Subscription $subscription, Customer $customer, array $lines, string $behaviour, bool $isOffSession, Parameters $params, ApiVersion $version): Response
    {
        $card = $this->vault->card($subscription->defaultPaymentMethod ?? $customer->defaultPaymentMethod);
        if ($card === null && $behaviour !== 'default_incomplete') {
            throw StripeError::noCardToCharge();
        }
        $invoice = new Invoice($subscription, $customer, $lines);
        $payment = $this->payments->forInvoice($invoice, $card, $isOffSession);
        if ($behaviour === 'default_incomplete' || $card === null) {
            $this->announceStart($subscription, $invoice, $customer);

            return new Response(200, $subscription->toArray($version));
        }

        $isLost = $this->payments->charge($payment, $isOffSession, null, $params);
        $this->events->payment($payment);
        if ($payment->status === 'succeeded') {
            $invoice->pay();
            $subscription->status = 'active';
            $this->billing->keepCard($subscription, $payment);
            $this->announceStart($subscription, $invoice, $customer);

            return new Response(200, $subscription->toArray($version), isLost: $isLost);
        }
        if ($behaviour === 'error_if_incomplete') {
            $error = StripeError::firstPaymentFailed($payment, $card, $version);
            $payment->invoice = null;
            $payment->cancel('failed_invoice');
            $this->events->payment($payment);

            throw $error;
        }
        $invoice->isCollecting = true;
        if ($payment->status === 'requires_action' && $payment->latestCharge === null) {
            $invoice->isAttempted = true; // Without a charge the attempt does not count.
        } else {
            $invoice->fail();
        }
        $this->announceStart($subscription, $invoice, $customer);

        return new Response(200, $subscription->toArray($version));
    }

    /**
     * A trial, or prices that add up to nothing. The card is set up for the payments to come.
     *
     * @link https://docs.stripe.com/billing/subscriptions/trials
     *
     * @param  list<InvoiceLine>  $lines
     */
    private function startWithoutPayment(Subscription $subscription, Customer $customer, array $lines, string $behaviour, Parameters $params, ApiVersion $version): Response
    {
        $card = $this->vault->card($subscription->defaultPaymentMethod ?? $customer->defaultPaymentMethod);
        [$setup, $isLost] = $this->setups->forSubscription($subscription, $card, $behaviour !== 'default_incomplete', $params);
        $subscription->pendingSetup = $setup->status === 'succeeded' ? null : $setup;
        $subscription->status = $subscription->trialEnd === null ? 'active' : 'trialing';
        $invoice = new Invoice($subscription, $customer, $lines);
        $invoice->pay();
        $this->announceStart($subscription, $invoice, $customer);

        return new Response(200, $subscription->toArray($version), isLost: $isLost);
    }

    private function announceStart(Subscription $subscription, Invoice $invoice, Customer $customer): void
    {
        $subscription->latestInvoice = $invoice;
        $invoice->number = $customer->nextInvoiceNumber();
        $this->billing->add($subscription, $invoice);
        if ($invoice->isCollecting) {
            $this->events->record('invoice.payment_failed', $invoice);
        }
        if ($invoice->isCollecting && $invoice->payment?->status === 'requires_action') {
            $this->events->record('invoice.payment_action_required', $invoice);
        }
        $before = clone $customer;
        $customer->currency = $subscription->currency;
        $this->events->changed('customer.updated', $before, $customer);
        $this->events->record('invoice.created', $invoice);
        $this->events->record('invoice.finalized', $invoice);
        if ($invoice->status === 'paid') {
            $this->events->record('invoice.paid', $invoice);
            $this->events->record('invoice.payment_succeeded', $invoice);
        }
        $this->events->record('customer.subscription.created', $subscription);
    }

    /**
     * Stripe sets the new card up at once, or the customer's default card when the subscription loses its own.
     * Checked in Stripe test mode on 2026-12-28.
     *
     * @return bool Whether the response is lost.
     */
    private function useCard(Subscription $subscription, ?string $newCard, Parameters $params): bool
    {
        $previous = $subscription->pendingSetup;
        if ($previous !== null && ! in_array($previous->status, ['succeeded', 'canceled'], true)) {
            $this->setups->giveUp($previous);
        }
        $subscription->defaultPaymentMethod = $newCard;
        $card = $this->vault->card($newCard ?? $this->vault->customer($subscription->customer, $subscription->account)?->defaultPaymentMethod);
        [$setup, $isLost] = $this->setups->forSubscription($subscription, $card, true, $params);
        if ($setup->status !== 'succeeded') {
            $subscription->pendingSetup = $setup;
        }

        return $isLost;
    }

    private function customer(Parameters $params, ?string $account): Customer
    {
        $id = $params->notEmpty('customer') ?? throw StripeError::missingSubscriber();
        $customer = $this->vault->customer($id, $account);

        return $customer === null || $customer->isDeleted ? throw StripeError::noSuchCustomer($id, 404, 'customer') : $customer;
    }

    private function paymentBehaviour(Parameters $params): string
    {
        $behaviour = $params->string('payment_behavior') ?? 'allow_incomplete';

        return in_array($behaviour, ['allow_incomplete', 'default_incomplete', 'error_if_incomplete'], true)
            ? $behaviour
            : throw StripeError::refusedValue('A new subscription takes allow_incomplete, default_incomplete or error_if_incomplete for payment_behavior.', 'payment_behavior');
    }

    /** @return non-empty-list<SubscriptionItem> */
    private function items(Parameters $params, ?string $account, ApiVersion $version): array
    {
        if ($params->isEmpty('items')) {
            throw StripeError::emptyParameter('items');
        }
        $items = [];
        $currency = $params->string('currency');
        $currency = $currency === null ? null : strtolower($currency);
        foreach ($params->each('items', ['metadata', 'price', 'quantity']) as $given) {
            $id = $given->string('price') ?? throw StripeError::refusedValue('Every item of a subscription needs a price.');
            $param = $given->name('price');
            $price = $this->catalogue->price($id, $account) ?? throw StripeError::noSuchPrice($id, $param);
            if ($price->recurring === null) {
                throw StripeError::refusedValue("The price {$id} is for one payment. A subscription takes recurring prices.", $param);
            }
            if (! $price->isActive) {
                throw StripeError::billingRule("The price {$id} is not active, so it cannot be used for a new subscription.", $param);
            }
            if ($this->catalogue->product($price->product, $account)?->isActive === false) {
                throw StripeError::billingRule("The product {$price->product} is not active, so its prices cannot be used for a new subscription.");
            }
            $currency ??= $price->currency;
            if ($price->currency !== $currency) {
                throw StripeError::refusedValue("The price {$id} is in {$price->currency}, not in {$currency}.", $param);
            }
            foreach ($items as $other) {
                if ($other->price === $price) {
                    throw StripeError::refusedValue("The price {$id} is in this subscription twice. Use quantity instead.", 'plan');
                }
                if ($other->price->recurring !== $price->recurring) {
                    throw $version === ApiVersion::August2023
                        ? StripeError::refusedValue('All prices of a subscription need the same interval and interval_count.')
                        : $params->unsupported('prices with different intervals in one subscription');
                }
            }
            $items[] = new SubscriptionItem($price, $this->quantity($given, $price), Metadata::merge([], $given->map('metadata')));
        }

        return $items === [] ? throw StripeError::missingParameter('items') : $items;
    }

    private function quantity(Parameters $params, Price $price): int
    {
        $quantity = $this->count($params, 'quantity') ?? 1;
        // Beyond this the sum could be wrong, and Stripe has no payments of such a size.
        if ($quantity > self::MOST_OF_ONE_PRICE || (float) $price->amount * $quantity > 99_999_999) {
            throw $params->unsupported('a subscription that costs so much');
        }

        return $quantity;
    }

    private function count(Parameters $params, string $name): ?int
    {
        $given = $params->string($name);

        return match (true) {
            $given === null => null,
            preg_match('/^[0-9]{1,18}$/', $given) === 1 => (int) $given,
            preg_match('/^-[0-9]+$/', $given) === 1 => throw StripeError::refusedValue("{$params->name($name)} cannot be negative.", $params->name($name)),
            default => throw StripeError::notAnInteger($params->name($name)),
        };
    }

    /** When the trial ends, or null without one. */
    private function trialEnd(Parameters $params, int $now): ?int
    {
        $days = $this->count($params, 'trial_period_days');
        $end = $params->string('trial_end');
        if ($days !== null && $end !== null) {
            throw StripeError::refusedValue('A subscription takes trial_end or trial_period_days, not both.');
        }
        if ($days !== null) {
            return match (true) {
                $days === 0 => null,
                $days > self::LONGEST_TRIAL => throw StripeError::refusedValue('A trial can have at most '.self::LONGEST_TRIAL.' days.', 'trial_period_days'),
                default => $now + $days * self::DAY,
            };
        }

        return match (true) {
            $end === null, $end === 'now' => null,
            preg_match('/^[0-9]{1,18}$/', $end) !== 1 => throw StripeError::refusedValue('trial_end takes a Unix timestamp or now.', 'trial_end'),
            (int) $end <= $now => throw StripeError::refusedValue('trial_end has to be in the future.', 'trial_end'),
            (int) $end > $now + self::LONGEST_TRIAL * self::DAY => throw StripeError::refusedValue('A trial can have at most '.self::LONGEST_TRIAL.' days.', 'trial_end'),
            default => (int) $end,
        };
    }

    private function description(Parameters $params, ?string $description): ?string
    {
        return $description !== null && mb_strlen($description) > self::LONGEST_DESCRIPTION
            ? throw StripeError::refusedValue('A description has at most '.self::LONGEST_DESCRIPTION.' characters.', $params->name('description'))
            : $description;
    }

    /** The card has to be attached to the customer already. */
    private function card(Parameters $params, ?string $id, Customer $customer): ?PaymentMethod
    {
        if ($id === null) {
            return null;
        }
        $card = $this->vault->card($id);
        if ($card === null || $card->account !== $customer->account) {
            throw StripeError::noSuchPaymentMethod($id, param: 'default_payment_method');
        }

        return $card->customer === $customer->id ? $card : throw StripeError::defaultCardNotAttached($id);
    }

    private function readSettings(Subscription $subscription, Parameters $params): void
    {
        $settings = $params->nested('payment_settings', ['payment_method_types', 'save_default_payment_method']);
        $save = $settings->string('save_default_payment_method');
        if ($save !== null && ! in_array($save, ['off', 'on_subscription'], true)) {
            throw StripeError::refusedValue('save_default_payment_method takes off or on_subscription.', $settings->name('save_default_payment_method'));
        }
        $subscription->saveDefaultPaymentMethod = $save ?? $subscription->saveDefaultPaymentMethod;
        if ($settings->isEmpty('payment_method_types')) {
            $subscription->paymentMethodTypes = null;
        } elseif ($settings->has('payment_method_types')) {
            $types = $settings->strings('payment_method_types');
            $subscription->paymentMethodTypes = $types === ['card'] ? $types : throw $params->unsupported('payment_settings[payment_method_types] with anything but card');
        }

        $end = $params->nested('trial_settings', ['end_behavior'])->nested('end_behavior', ['missing_payment_method']);
        $missing = $end->string('missing_payment_method');
        if ($missing !== null && ! in_array($missing, ['cancel', 'create_invoice', 'pause'], true)) {
            throw StripeError::refusedValue('missing_payment_method takes cancel, create_invoice or pause.', $end->name('missing_payment_method'));
        }
        $subscription->whenTrialEndsWithoutCard = $missing ?? $subscription->whenTrialEndsWithoutCard;
    }

    private function isSetToEnd(Parameters $params): ?bool
    {
        if ($params->isEmpty('cancel_at_period_end')) {
            throw StripeError::refusedValue('cancel_at_period_end takes true or false.', 'cancel_at_period_end');
        }

        return $params->has('cancel_at_period_end') ? $params->boolean('cancel_at_period_end') : null;
    }

    /** @link https://docs.stripe.com/api/subscriptions/update#update_subscription-cancellation_details */
    private function readCancellationDetails(Subscription $subscription, Parameters $params, bool $isEnding = false): void
    {
        if ($params->isEmpty('cancellation_details')) {
            throw StripeError::emptyParameter('cancellation_details');
        }
        $details = $params->nested('cancellation_details', ['comment', 'feedback']);
        $comment = $details->string('comment');
        $feedback = $details->string('feedback');
        if ($feedback !== null && $feedback !== '' && ! in_array($feedback, self::FEEDBACK, true)) {
            throw StripeError::refusedValue('The feedback is one of '.implode(', ', self::FEEDBACK).'.', $details->name('feedback'));
        }
        if (($comment ?? $feedback) !== null && ! $isEnding && $subscription->canceledAt === null) {
            throw StripeError::billingRule('Only a subscription that has ended, or is set to end, takes cancellation_details.');
        }
        $subscription->cancellationComment = $comment === '' ? null : $comment ?? $subscription->cancellationComment;
        $subscription->cancellationFeedback = $feedback === '' ? null : $feedback ?? $subscription->cancellationFeedback;
    }

    private function productName(Price $price): string
    {
        return $this->catalogue->product($price->product, $price->account)->name ?? '';
    }

    private function find(string $id, RecordedRequest $request): Subscription
    {
        return $this->billing->subscription($id, $request->account()) ?? throw StripeError::noSuchSubscription($id);
    }
}
