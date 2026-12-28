<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use LogicException;

/**
 * The PaymentIntent endpoints and the rules that Stripe documents for them.
 *
 * @internal
 */
final class PaymentIntents
{
    private const CREATE = 'POST /v1/payment_intents';

    private const UPDATE = 'POST /v1/payment_intents/{intent}';

    private const CANCEL = 'POST /v1/payment_intents/{intent}/cancel';

    private const CONFIRM = 'POST /v1/payment_intents/{intent}/confirm';

    private const CAPTURE = 'POST /v1/payment_intents/{intent}/capture';

    /** @var list<Capture> */
    public array $captured = [];

    /** The payment that a customer or the application last tried to make. */
    public ?PaymentIntent $lastAttempted = null;

    /** @var array<string, PaymentIntent> */
    private array $payments = [];

    public function __construct(
        private readonly Vault $vault,
        private readonly Events $events,
        private readonly Billing $billing,
        public readonly OutcomeQueue $confirmations = new OutcomeQueue,
        public readonly OutcomeQueue $captures = new OutcomeQueue,
    ) {}

    /** @link https://docs.stripe.com/api/payment_intents/create */
    public function create(RecordedRequest $request, ApiVersion $version): Response
    {
        $params = Parameters::read($request, $version, self::CREATE, [
            'amount', 'currency', 'automatic_payment_methods', 'capture_method', 'confirmation_method', 'description',
            'metadata', 'payment_method_types', 'receipt_email', 'statement_descriptor_suffix', 'transfer_group',
            'confirm', 'off_session', 'payment_method', 'return_url', 'customer', 'setup_future_usage',
        ]);

        $amount = $params->amount('amount', $params->required('amount'));
        $currency = $this->currency($params, $params->required('currency'));

        $payment = new PaymentIntent(
            amount: $amount,
            currency: $currency,
            captureMethod: $params->oneOf('capture_method', ['automatic', 'automatic_async', 'manual']) ?? $version->defaultCaptureMethod(),
            confirmationMethod: $params->oneOf('confirmation_method', ['automatic', 'manual']) ?? 'automatic',
            automaticPaymentMethods: AutomaticPaymentMethods::from($params),
            account: $request->account(),
        );
        $payment->description = $params->string('description');
        $payment->metadata = $params->map('metadata');
        $payment->receiptEmail = $params->string('receipt_email');
        $payment->statementDescriptorSuffix = $params->string('statement_descriptor_suffix');
        $payment->transferGroup = $params->string('transfer_group');

        $payment->customer = $this->vault->customerFrom($params, $payment->account);
        $payment->setupFutureUsage = $this->futureUsage($params);

        $confirm = $params->boolean('confirm');
        foreach ($confirm ? [] : ['off_session', 'return_url'] as $name) {
            if ($params->has($name)) {
                throw StripeError::onlyWhenConfirming($name);
            }
        }
        if ($confirm && ! $params->has('payment_method')) {
            throw $params->unsupported('confirm=true without a payment_method');
        }

        if ($confirm) {
            $this->ensureReturnUrl($payment, $params);
        }
        $new = clone $payment;
        $this->usePaymentMethod($payment, $params);
        $this->payments[$payment->id] = $payment;
        // It never shows the payment method or the attempt. Checked in Stripe test mode on 2026-12-28.
        $this->events->record('payment_intent.created', $new);

        return $confirm ? $this->attempt($payment, $params, $version) : new Response(200, $payment->toArray($version));
    }

    /** @link https://docs.stripe.com/api/payment_intents/confirm */
    public function confirm(RecordedRequest $request, string $id, ApiVersion $version): Response
    {
        $params = Parameters::read($request, $version, self::CONFIRM, ['off_session', 'payment_method', 'return_url', 'setup_future_usage']);
        $payment = $this->find($id, $request);

        // https://docs.stripe.com/payments/paymentintents/lifecycle
        if ($payment->status === 'requires_action') {
            // Stripe test mode changes nothing here, checked on 2026-12-28 without parameters.
            if ($request->params === [] && $payment->confirmationMethod === 'automatic') {
                return new Response(200, $payment->toArray($version));
            }
            // Another card starts the payment again. Checked in Stripe test mode on 2026-12-28.
            if (! $params->has('payment_method') || $payment->confirmationMethod !== 'automatic') {
                throw $params->unsupported('confirming again with changes while the payment waits for authentication');
            }
        } elseif (! in_array($payment->status, ['requires_payment_method', 'requires_confirmation'], true)) {
            throw StripeError::unexpectedState($payment, $version, "This PaymentIntent cannot be confirmed because its status is {$payment->status}.");
        }
        if ($payment->paymentMethod === null && ! $params->has('payment_method')) {
            throw StripeError::unexpectedState($payment, $version, 'This PaymentIntent cannot be confirmed because it has no payment method.');
        }

        $this->ensureReturnUrl($payment, $params);
        $usage = $this->futureUsage($params) ?? $payment->setupFutureUsage;
        if ($usage !== null && $params->boolean('off_session')) {
            throw StripeError::futureUsageOffSession()->about($payment, $version); // Checked in Stripe test mode on 2026-12-28.
        }
        if ($this->vault->isDeleted($payment->customer)) {
            throw StripeError::customerWasDeleted($payment, $version);
        }
        try {
            $this->usePaymentMethod($payment, $params);
        } catch (StripeError $error) {
            // Checked in Stripe test mode on 2026-12-28 with the card of another customer and one that was declined.
            throw $error->about($payment, $version);
        }
        $payment->setupFutureUsage = $usage;

        return $this->attempt($payment, $params, $version);
    }

    /** @link https://docs.stripe.com/api/payment_intents/update */
    public function update(RecordedRequest $request, string $id, ApiVersion $version): Response
    {
        $params = Parameters::read($request, $version, self::UPDATE, [
            'amount', 'currency', 'capture_method', 'description', 'metadata', 'payment_method',
            'receipt_email', 'statement_descriptor_suffix', 'transfer_group', 'customer', 'setup_future_usage',
        ]);
        $payment = $this->find($id, $request);

        foreach ($payment->invoice === null ? [] : ['amount', 'capture_method', 'currency', 'customer', 'transfer_group'] as $name) {
            if ($params->has($name)) {
                throw StripeError::paymentOfInvoice("The {$name} of this PaymentIntent cannot change because it pays an invoice.")->about($payment, $version);
            }
        }

        // Stripe test mode allows metadata and description at any time, checked on 2026-12-28. What else can change is not documented.
        if (! in_array($payment->status, ['requires_payment_method', 'requires_confirmation'], true)) {
            if (in_array($payment->status, ['requires_capture', 'succeeded'], true) && $params->has('amount')) {
                throw StripeError::unexpectedState($payment, $version, 'The amount cannot change because the payment is already authorised.', 'amount');
            }
            $changeable = ['metadata', 'description', ...($payment->status === 'requires_action' ? ['amount'] : [])];
            foreach (array_diff(array_keys($request->params), $changeable) as $name) {
                throw $params->unsupported("changing {$name} while the status is {$payment->status}, which Stripe does not document,");
            }
        }

        // Everything is read before anything changes, so that a refused update leaves the payment as it was.
        $amount = $params->string('amount');
        $amount = $amount === null ? $payment->amount : $params->amount('amount', $amount);
        $currency = $this->currency($params, $params->string('currency') ?? $payment->currency);
        $captureMethod = $params->oneOf('capture_method', ['automatic', 'automatic_async', 'manual']) ?? $payment->captureMethod;
        $description = $params->string('description') ?? $payment->description;
        $receiptEmail = $params->string('receipt_email') ?? $payment->receiptEmail;
        $descriptorSuffix = $params->string('statement_descriptor_suffix') ?? $payment->statementDescriptorSuffix;
        $transferGroup = $params->string('transfer_group') ?? $payment->transferGroup;
        $metadata = $params->metadata();
        $usage = $this->futureUsage($params) ?? $payment->setupFutureUsage;
        $customer = $this->vault->customerFrom($params, $payment->account) ?? $payment->customer;
        if ($payment->customer !== null && $customer !== $payment->customer) {
            throw StripeError::unexpectedState($payment, $version, 'The customer of a PaymentIntent cannot change once it is set.');
        }
        $previousCustomer = $payment->customer;
        $payment->customer = $customer;

        if ($params->isEmpty('payment_method')) {
            $payment->paymentMethod = null;
            $payment->status = 'requires_payment_method';
        } else {
            try {
                $this->usePaymentMethod($payment, $params);
            } catch (StripeError $error) {
                $payment->customer = $previousCustomer;

                throw $error;
            }
        }
        $payment->setupFutureUsage = $usage;
        if ($payment->status === 'requires_action' && $params->has('amount')) {
            $payment->stopWaiting();
        }
        $payment->amount = $amount;
        $payment->currency = $currency;
        $payment->captureMethod = $captureMethod;
        $payment->description = $description;
        $payment->receiptEmail = $receiptEmail === '' ? null : $receiptEmail;
        $payment->statementDescriptorSuffix = $descriptorSuffix;
        $payment->transferGroup = $transferGroup;
        $payment->mergeMetadata($metadata);

        return new Response(200, $payment->toArray($version));
    }

    /** @link https://docs.stripe.com/api/payment_intents/cancel */
    public function cancel(RecordedRequest $request, string $id, ApiVersion $version): Response
    {
        $params = Parameters::read($request, $version, self::CANCEL, ['cancellation_reason']);
        $reason = $params->oneOf('cancellation_reason', ['abandoned', 'duplicate', 'fraudulent', 'requested_by_customer']);
        $payment = $this->find($id, $request);

        if ($payment->invoice !== null) {
            throw StripeError::paymentOfInvoice('This PaymentIntent cannot be canceled because it pays an invoice. Cancel the subscription instead.')->about($payment, $version);
        }
        if ($payment->status === 'processing') {
            throw $params->unsupported('cancelling a processing payment, which depends on the payment method,');
        }
        if (in_array($payment->status, ['succeeded', 'canceled'], true)) {
            throw StripeError::unexpectedState($payment, $version, "This PaymentIntent cannot be canceled because its status is {$payment->status}.");
        }
        $payment->cancel($reason);
        $this->events->payment($payment);

        return new Response(200, $payment->toArray($version));
    }

    /**
     * Each account sees only its own payments.
     *
     * @link https://docs.stripe.com/connect/authentication
     */
    public function named(string $id, ?string $account): ?PaymentIntent
    {
        $payment = $this->payments[$id] ?? null;

        return $payment?->account === $account ? $payment : null;
    }

    public function withCharge(string $charge, ?string $account): ?PaymentIntent
    {
        foreach ($this->payments as $payment) {
            if ($payment->latestCharge?->id === $charge && $payment->account === $account) {
                return $payment;
            }
        }

        return null;
    }

    /** The payment that a test means, whichever account it belongs to. */
    public function onAnyAccount(string $id): ?PaymentIntent
    {
        return $this->payments[$id] ?? null;
    }

    /** The name of the test card that a payment uses. */
    public function cardOf(PaymentIntent $payment): string
    {
        return $this->vault->card($payment->paymentMethod)->testCard ?? '';
    }

    /** The customer chose a card in the browser. */
    public function useCard(PaymentIntent $payment): void
    {
        if ($payment->paymentMethod === null) {
            $card = $this->vault->makeCard('pm_card_visa', $payment->account);
            $card->isUsed = true;
            $payment->paymentMethod = $card->id;
        }
        $this->lastAttempted = $payment;
    }

    /** The bank turned down the card that the customer used in the browser. */
    public function decline(PaymentIntent $payment, string $declineCode): void
    {
        $payment->decline(CardDecline::error($declineCode), $this->cardFor($payment));
    }

    /** The payment went through. The money is held when capture is manual, and taken otherwise. */
    public function succeed(PaymentIntent $payment): void
    {
        if ($this->vault->isDeleted($payment->customer)) {
            throw new StripeFakeException("The customer {$payment->customer} was deleted, so this payment cannot succeed.");
        }
        $this->vault->ensureUsable($payment->paymentMethod);
        $payment->authorise($this->cardFor($payment));
        $this->saveCard($payment);
        if ($payment->captureMethod !== 'manual') {
            $this->take($payment);
        }
    }

    /** The customer has confirmed, but the money takes days to arrive. */
    public function process(PaymentIntent $payment): void
    {
        $payment->process($this->cardFor($payment));
        $this->saveCard($payment);
    }

    /** @link https://docs.stripe.com/api/payment_intents/retrieve */
    public function retrieve(RecordedRequest $request, string $id, ApiVersion $version): Response
    {
        Parameters::refuseAll($request);

        return new Response(200, $this->find($id, $request)->toArray($version));
    }

    /** @link https://docs.stripe.com/api/payment_intents/capture */
    public function capture(RecordedRequest $request, string $id, ApiVersion $version): Response
    {
        $params = Parameters::read($request, $version, self::CAPTURE, ['amount_to_capture', 'metadata']);
        $given = $params->string('amount_to_capture');
        $metadata = $params->map('metadata');
        $payment = $this->find($id, $request);

        if ($payment->status !== 'requires_capture') {
            throw $payment->status === 'succeeded'
                ? StripeError::alreadyCaptured($payment, $version)
                : StripeError::unexpectedState($payment, $version, "This PaymentIntent cannot be captured because its status is {$payment->status}.");
        }
        if ($given !== null && ! Parameters::isAmount($given)) {
            throw StripeError::badCaptureAmount($given, $payment, $version);
        }
        $amount = $given === null ? $payment->amountCapturable : (int) $given;
        if ($amount > $payment->amountCapturable) {
            throw StripeError::captureTooLarge($amount, $payment, $version);
        }

        $planned = $this->captures->take();
        if ($planned?->outcome === Outcome::IsRejected) {
            $payment->expireAuthorisation();
            $this->events->payment($payment);

            throw StripeError::authorisationExpired($payment, $version);
        }

        $payment->mergeMetadata($metadata);
        $this->take($payment, $amount);
        $this->events->payment($payment);

        return new Response(200, $payment->toArray($version), isLost: $planned?->outcome === Outcome::SucceedsButLosesResponse);
    }

    /** @link https://docs.stripe.com/payments/paymentintents/lifecycle */
    private function attempt(PaymentIntent $payment, Parameters $params, ApiVersion $version): Response
    {
        $card = $this->cardFor($payment);
        if ($card->isDetached) {
            $payment->fail(StripeError::detachedCardError($card->id));
            $this->announce($payment);

            throw StripeError::detachedBeforePayment($payment, $version);
        }
        $isLost = $this->charge($payment, $params->boolean('off_session'), $params->string('return_url'), $params);
        $this->announce($payment);

        return $payment->status === 'requires_payment_method'
            ? throw StripeError::cardDeclined($payment, $version)
            : new Response(200, $payment->toArray($version), isLost: $isLost);
    }

    /** Sends the event about what happened to a payment, and lets the subscription that it is for go on. */
    public function announce(PaymentIntent $payment): void
    {
        $this->events->payment($payment);
        $this->billing->paymentChanged($payment);
    }

    /**
     * The payment of an invoice of a subscription. Checked in Stripe test mode on 2026-12-28.
     *
     * @link https://docs.stripe.com/billing/subscriptions/overview
     */
    public function forInvoice(Invoice $invoice, ?PaymentMethod $card, bool $isOffSession): PaymentIntent
    {
        $subscription = $invoice->subscription;
        $payment = new PaymentIntent($invoice->amount, $subscription->currency, 'automatic', 'automatic', null, $invoice->account);
        $payment->customer = $subscription->customer;
        $payment->description = $subscription->description ?? ($subscription->latestInvoice === $invoice ? 'Subscription update' : 'Subscription creation');
        $payment->setupFutureUsage = $isOffSession ? null : 'off_session'; // The customer is not there to agree to it.
        $payment->invoice = $invoice;
        $invoice->payment = $this->payments[$payment->id] = $payment;
        $this->events->record('payment_intent.created', $payment);
        if ($card !== null) {
            $card->isUsed = true;
            $payment->paymentMethod = $card->id;
            $payment->status = 'requires_confirmation';
        }

        return $payment;
    }

    /**
     * Tries the card of a payment. Its status says how that ended: requires_payment_method when it was declined.
     *
     * @return bool Whether the response is lost.
     */
    public function charge(PaymentIntent $payment, bool $isOffSession, ?string $returnUrl, Parameters $params): bool
    {
        $card = $this->cardFor($payment);
        $chosen = $this->confirmations->take();
        $planned = $chosen
            ?? TestCards::payment($card, $isOffSession)
            ?? throw $params->unsupported("paying with {$card->testCard} in this way, which Stripe does not document clearly,");
        if ($planned->outcome === Outcome::StaysProcessing && $payment->captureMethod === 'manual') {
            throw $params->unsupported('staysProcessing() with manual capture');
        }
        if ($planned->outcome === Outcome::StaysProcessing && $payment->invoice !== null) {
            throw $params->unsupported('staysProcessing() with the payment of a subscription');
        }
        $isStart = $payment->invoice !== null && $payment->invoice->subscription->latestInvoice === null;
        $this->carryOut($payment, $planned, $chosen !== null, $isOffSession, isByStripe: $isStart, returnUrl: $returnUrl);

        return $payment->status !== 'requires_payment_method' && $planned->outcome === Outcome::SucceedsButLosesResponse;
    }

    /**
     * Stripe tries the payment of a renewal by itself, so outcomes that were planned for the application stay unused.
     *
     * @param  PlannedOutcome|null  $chosen  What the test wants. The card decides when null.
     * @return bool Whether the bank was asked, which leaves a charge.
     */
    public function collect(PaymentIntent $payment, PaymentMethod $card, ?PlannedOutcome $chosen): bool
    {
        $previousCharge = $payment->latestCharge;
        $card->isUsed = true;
        $payment->paymentMethod = $card->id;
        $payment->status = 'requires_confirmation';
        $planned = $chosen
            ?? TestCards::payment($card, isOffSession: true)
            ?? throw new StripeFakeException("Stripe does not document clearly how a renewal with {$card->testCard} ends here. Choose it with failsToRenew(), renewalRequiresAction() or retryFails(), or use another card.");
        $this->carryOut($payment, $planned, $chosen !== null, isOffSession: true, isByStripe: true, returnUrl: null);
        $this->events->payment($payment);

        return $payment->latestCharge !== $previousCharge;
    }

    /**
     * @param  bool  $isByStripe  Without the customer, a payment that needs authentication fails. When Stripe itself collects an
     *                            invoice, it then waits for them all the same. Checked in Stripe test mode on 2026-12-28.
     */
    private function carryOut(PaymentIntent $payment, PlannedOutcome $planned, bool $isChosen, bool $isOffSession, bool $isByStripe, ?string $returnUrl): void
    {
        $card = $this->cardFor($payment);
        $this->lastAttempted = $payment;

        // A card that has just been authenticated does not ask again, unless the test says so.
        $needsAuthentication = $planned->outcome === Outcome::RequiresAction && ($isChosen || ! $payment->isAuthenticated);

        // Nobody is there to authenticate: https://docs.stripe.com/payments/save-and-reuse#charge-saved-payment-method
        $isRefused = $needsAuthentication && $isOffSession;
        $declineCode = $isRefused ? 'authentication_required' : $planned->code;

        if ($declineCode !== null) {
            $this->vault->wasDeclined($payment->paymentMethod);
            $payment->decline(CardDecline::error($declineCode), $card, ! $isChosen && TestCards::isAskedByBank($card));
            if ($isRefused && $isByStripe) {
                $this->events->payment($payment);
                $payment->tryAgainWithAuthentication($card);
            }
        } elseif ($needsAuthentication) {
            $payment->requireAction($returnUrl);
        } elseif ($planned->outcome === Outcome::StaysProcessing) {
            $this->process($payment);
        } else {
            $this->succeed($payment);
        }
    }

    private function cardFor(PaymentIntent $payment): PaymentMethod
    {
        return $this->vault->card($payment->paymentMethod) ?? throw new LogicException('A payment was attempted without a card.');
    }

    /** @param  int|null  $amount  The full amount when null. */
    public function take(PaymentIntent $payment, ?int $amount = null): void
    {
        $amount ??= $payment->amount;
        $payment->capture($amount);
        $this->captured[] = new Capture($payment->id, $amount, $payment->currency, $payment->account);
    }

    /**
     * "you can use this parameter to attach the payment method to the Customer after the PaymentIntent is confirmed
     * and the customer completes any required actions"
     *
     * @link https://docs.stripe.com/api/payment_intents/create#create_payment_intent-setup_future_usage
     */
    private function saveCard(PaymentIntent $payment): void
    {
        $this->vault->hasPaid($payment->paymentMethod);
        if ($payment->setupFutureUsage !== null) {
            $this->vault->save($payment->paymentMethod, $payment->setupFutureUsage, $payment->customer);
        }
    }

    private function futureUsage(Parameters $params): ?string
    {
        $usage = $params->oneOf('setup_future_usage', ['off_session', 'on_session']);
        if ($usage !== null && $params->boolean('off_session')) {
            throw StripeError::futureUsageOffSession();
        }

        return $usage;
    }

    private function usePaymentMethod(PaymentIntent $payment, Parameters $params): void
    {
        $given = $params->string('payment_method');
        if ($given === null) {
            return;
        }

        if ($given !== $payment->paymentMethod) {
            $given = $this->vault->useCard($given, $payment->customer, $payment->account, $params, isPayment: true)->id;
            $payment->isAuthenticated = false;
        }

        $payment->paymentMethod = $given;
        $payment->status = 'requires_confirmation';
    }

    private function ensureReturnUrl(PaymentIntent $payment, Parameters $params): void
    {
        if (! $params->boolean('off_session')) {
            AutomaticPaymentMethods::ensureReturnUrl($payment->automaticPaymentMethods, $params);
        }
    }

    /** @link https://docs.stripe.com/currencies Lowercase three-letter codes. */
    private function currency(Parameters $params, string $currency): string
    {
        if (preg_match('/^[a-z]{3}$/', $currency) !== 1) {
            throw $params->unsupported("the currency '{$currency}' (Stripe documents lowercase three-letter codes)");
        }

        return $currency;
    }

    private function find(string $id, RecordedRequest $request): PaymentIntent
    {
        return $this->named($id, $request->account()) ?? throw StripeError::noSuchPaymentIntent($id);
    }
}
