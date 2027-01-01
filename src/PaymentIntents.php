<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;
use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use JonoBuilds\StripeFake\Exceptions\UnsupportedRequest;
use LogicException;
use Throwable;

/**
 * The PaymentIntent endpoints and the rules that Stripe documents for them.
 *
 * @internal
 */
final class PaymentIntents implements Deadlines, Endpoints
{
    private const CREATE = 'POST /v1/payment_intents';

    private const UPDATE = 'POST /v1/payment_intents/{intent}';

    private const CANCEL = 'POST /v1/payment_intents/{intent}/cancel';

    private const CONFIRM = 'POST /v1/payment_intents/{intent}/confirm';

    /** Before anything holds or takes the money. */
    private const OPEN = ['requires_payment_method', 'requires_confirmation', 'requires_action'];

    /** In which statuses a parameter can change. The others can always change. Checked in Stripe test mode on 2026-12-30. */
    private const CHANGEABLE = [
        'amount' => self::OPEN,
        'currency' => self::OPEN,
        'payment_method' => self::OPEN,
        'setup_future_usage' => self::OPEN,
        'payment_method_options' => self::OPEN,
        'payment_method_configuration' => self::OPEN,
        'excluded_payment_method_types' => self::OPEN,
        'amount_details' => [...self::OPEN, 'requires_capture'],
        'payment_details' => [...self::OPEN, 'requires_capture'],
        'hooks' => [...self::OPEN, 'requires_capture'],
        'statement_descriptor' => ['requires_payment_method', 'requires_confirmation', 'requires_capture'],
        'capture_method' => ['requires_payment_method', 'requires_confirmation'],
        'statement_descriptor_suffix' => ['requires_payment_method', 'requires_confirmation', 'requires_capture'],
        'application_fee_amount' => [...self::OPEN, 'requires_capture', 'succeeded'],
        'receipt_email' => [...self::OPEN, 'requires_capture', 'succeeded'],
        'customer' => [...self::OPEN, 'requires_capture', 'succeeded'],
        'transfer_data' => [...self::OPEN, 'requires_capture'], // Stripe does not document it. A capture can still change it.
        'transfer_group' => [...self::OPEN, 'processing', 'requires_capture', 'succeeded'],
    ];

    private const CAPTURE = 'POST /v1/payment_intents/{intent}/capture';

    /** How often a part can be captured before the last time. @link https://docs.stripe.com/payments/multicapture#capture-the-paymentintent */
    private const CAPTURES = 50;

    /** @var list<Capture> */
    public array $captured = [];

    /** The payment that a customer or the application last tried to make. */
    public ?PaymentIntent $lastAttempted = null;

    /** @var (Closure(Refund): Refund)|null Keeps the refund that Stripe made by itself. */
    public ?Closure $afterRelease = null;

    /** @var (Closure(PaymentIntent, bool): void)|null What the end of a bank debit does to its refunds. */
    public ?Closure $afterDebit = null;

    /** @var array<string, PaymentIntent> */
    private array $payments = [];

    public function __construct(
        private readonly Vault $vault,
        private readonly Events $events,
        private readonly Billing $billing,
        private readonly Connect $connect,
        private readonly ConfirmationTokens $tokens,
        private readonly CashBalances $cash,
        private readonly SharedPaymentTokens $sharedTokens,
        private readonly Delays $delays,
        private readonly MethodConfigurations $offers,
        private readonly Library $library,
        private readonly Radar $radar,
        public readonly OutcomeQueue $confirmations = new OutcomeQueue,
        public readonly OutcomeQueue $captures = new OutcomeQueue,
    ) {}

    /** @return array<string, Closure(RecordedRequest, ApiVersion, string, string): Response> */
    public function routes(): array
    {
        return [
            'POST /v1/payment_intents' => fn (RecordedRequest $request, ApiVersion $version): Response => $this->create($request, $version),
            'GET /v1/payment_intents/{id}' => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => $this->retrieve($request, $id, $version),
            'POST /v1/payment_intents/{id}' => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => $this->update($request, $id, $version),
            'GET /v1/payment_intents/{id}/amount_details_line_items' => $this->listLines(...),
            'POST /v1/payment_intents/{id}/confirm' => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => $this->confirm($request, $id, $version),
            'POST /v1/payment_intents/{id}/capture' => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => $this->capture($request, $id, $version),
        ];
    }

    /** @link https://docs.stripe.com/api/payment_intents/create */
    public function create(RecordedRequest $request, ApiVersion $version): Response
    {
        $sent = $request;
        $request = $this->tokens->replace($request, 'payment_intent');
        $params = Parameters::read($request, $version, self::CREATE, [
            'amount', 'currency', 'automatic_payment_methods', 'capture_method', 'confirmation_method', 'description',
            'metadata', 'payment_method_types', 'receipt_email', 'statement_descriptor_suffix', 'transfer_group',
            'confirm', 'off_session', 'payment_method', 'return_url', 'customer', 'setup_future_usage',
            'application_fee_amount', 'on_behalf_of', 'transfer_data',
            'allowed_payment_method_types', 'error_on_requires_action', 'mandate', 'mandate_data', 'payment_method_data', 'payment_method_options', 'shipping', 'use_stripe_sdk', 'source',
            'amount_details', 'excluded_payment_method_types', 'hooks', 'payment_details', 'payment_method_configuration', 'radar_options', 'statement_descriptor',
        ], undocumented: ['source']);
        [$params, $isBySource] = $this->withSource($request, $params, $params->string('customer'), $params->boolean('confirm'), $version, self::CREATE);

        $shared = $this->sharedTokens->named($params, $request->account());
        if ($shared !== null && ! $params->boolean('confirm')) {
            throw StripeError::rule('A shared payment token can only be given when a payment is created with confirm=true, or when it is confirmed.');
        }
        if ($params->has('automatic_payment_methods') && $params->has('confirmation_method')) { // Checked in Stripe test mode on 2026-12-30.
            throw StripeError::rule('You may only specify one of these parameters: automatic_payment_methods, confirmation_method.', 'automatic_payment_methods');
        }
        $amount = $params->required('amount');
        $amount = $amount === '0' ? throw StripeError::nothingToPay() : $params->amount('amount', $amount);
        $currency = $this->currency($params, $params->required('currency'));

        $payment = new PaymentIntent(
            amount: $amount,
            currency: $currency,
            captureMethod: $params->oneOf('capture_method', ['automatic', 'automatic_async', 'manual']) ?? $version->defaultCaptureMethod(),
            confirmationMethod: $params->oneOf('confirmation_method', ['automatic', 'manual']) ?? 'automatic',
            // Without this parameter, a shared payment token makes it a payment by card. Checked in Stripe test mode on 2026-12-29.
            automaticPaymentMethods: $shared !== null && ! $params->has('automatic_payment_methods') ? null : AutomaticPaymentMethods::from($params),
            account: $request->account(),
        );
        $this->tokens->ensureFits($sent, $payment->automaticPaymentMethods);
        $payment->description = $params->string('description');
        $payment->metadata = $params->map('metadata');
        $payment->receiptEmail = $params->string('receipt_email');
        foreach (['statement_descriptor', 'statement_descriptor_suffix'] as $name) {
            if ($params->isEmpty($name)) { // There is nothing to take away yet. Checked in Stripe test mode on 2026-12-30.
                throw StripeError::emptyParameter($name);
            }
        }
        $payment->statementDescriptor = StatementDescriptor::read($params, 'statement_descriptor');
        $payment->statementDescriptorSuffix = StatementDescriptor::read($params, 'statement_descriptor_suffix');
        $payment->details = $payment->details->with($params, $amount, $payment->account);
        $payment->paymentDetails = self::orderOf($params, null);
        $payment->taxCalculation = $this->calculation($params, null, $payment->account);
        $payment->transferGroup = $params->string('transfer_group');
        $payment->terms = $this->terms($payment, $params)->ensureWithin($amount);
        $payment->shipping = ShippingDetails::read($params);

        $payment->customer = $this->vault->customerFrom($params, $payment->account);
        $payment->setupFutureUsage = $this->futureUsage($params, null);
        RadarOptions::ensure($params, $this->library, $payment->account);
        self::refuseSetupOptions($params);
        $payment->types = $this->offers->choose(PaymentTypes::read($params, PaymentTypes::known()), $params, 'payment', $payment->account, $currency);
        StatementDescriptor::ensureNoCard($params, $payment->types);
        $payment->types->ensureFor($params, $currency, $payment->captureMethod, $payment->customer);
        $payment->types->ensureSaves($payment->setupFutureUsage);
        $payment->types->ensurePayTo($amount, $payment->setupFutureUsage);
        $payment->types = $payment->types->forAmount($amount, $currency);

        $confirm = $params->boolean('confirm');
        if ($confirm) {
            $this->ensureReady($payment, $payment->types, $params);
        }
        $this->ensureSavesOnSession($payment, $payment->types, $payment->setupFutureUsage, $params);
        $this->ensureCardOptions($payment, $params, $confirm);
        $this->ensureChargeable($amount, $currency, $params, $request->account());
        foreach ($confirm ? [] : ['error_on_requires_action', 'mandate', 'mandate_data', 'off_session', 'return_url'] as $name) {
            $isOff = in_array($name, ['error_on_requires_action', 'off_session'], true) && $params->string($name) === 'false'; // Checked in Stripe test mode on 2027-01-01.
            if ($params->has($name) && ! $isOff) {
                throw StripeError::onlyWhenConfirming($name);
            }
        }
        // Not refused by confirm() of a payment that was made without it. Checked in Stripe test mode on 2026-12-30.
        if ($payment->automaticPaymentMethods !== null && $params->boolean('error_on_requires_action')) {
            throw StripeError::rule('error_on_requires_action can only be used together with payment_method_types, or allowed_payment_method_types since 2026-09-30.endive.');
        }
        if (! $confirm && isset($sent->params['confirmation_token'])) {
            throw StripeError::onlyWhenConfirming('confirmation_token');
        }
        if ($confirm && ! $params->has('payment_method') && ! $params->has('payment_method_data')) {
            throw StripeError::missingPaymentMethod();
        }

        if ($shared !== null) {
            $this->sharedTokens->ensureUsable($shared, $payment, $params);
            $payment->sharedToken = $shared;
        }
        $new = clone $payment;
        $this->locate($payment);
        $this->usePaymentMethod($payment, $params, $version, $isBySource);
        if ($confirm) {
            $payment->types = $this->cardOptions($payment, $payment->types, $params);
        }
        $this->showPlans($payment);
        $this->payments[$payment->id] = $payment;
        $this->tokens->wasUsed($sent, 'payment_intent', $payment->id);
        // It never shows the payment method or the attempt. Checked in Stripe test mode on 2026-12-28.
        $this->events->record('payment_intent.created', $new);

        return $confirm ? $this->attempt($payment, $params, $version) : new Response(200, $payment->toArray($version));
    }

    /** @link https://docs.stripe.com/api/payment_intents/confirm */
    public function confirm(RecordedRequest $request, string $id, ApiVersion $version): Response
    {
        $request = $request->without('client_secret'); // As in retrieve().
        $sent = $request;
        $request = $this->tokens->replace($request, 'payment_intent');
        $readParams = fn (RecordedRequest $request): Parameters => Parameters::read($request, $version, self::CONFIRM, ['capture_method', 'error_on_requires_action', 'mandate', 'mandate_data', 'payment_method_types', 'allowed_payment_method_types', 'receipt_email', 'off_session', 'payment_method', 'payment_method_data', 'payment_method_options', 'return_url', 'setup_future_usage', 'shipping', 'use_stripe_sdk', 'source', 'amount_details', 'excluded_payment_method_types', 'hooks', 'payment_details', 'radar_options'], undocumented: ['use_stripe_sdk', 'source']);
        $params = $readParams($request);
        $payment = $this->find($id, $request);
        [$params, $isBySource] = $this->withSource($request, $params, $payment->customer, false, $version, self::CONFIRM);

        $isWaiting = false;
        $startsAgain = false;
        $keepsPage = false;
        $returnsElsewhere = false;
        // https://docs.stripe.com/payments/paymentintents/lifecycle
        if ($payment->status === 'requires_action') {
            $isCard = $this->cardFor($payment)->type() === PaymentTypes::CARD;
            // Stripe test mode changes nothing here, checked on 2026-12-28 without parameters.
            if ($isCard && $request->params === [] && $payment->confirmationMethod === 'automatic') {
                return new Response(200, $payment->toArray($version));
            }
            // Another card starts the payment again, also when the customer came back from Klarna. Any other type starts again whatever the request says. Checked in Stripe test mode on 2026-12-28 and 2026-12-30.
            $isWaiting = in_array($params->string('payment_method'), [null, $payment->paymentMethod], true) && ! $params->has('payment_method_data') && ! self::changesAuthentication($params);
            $startsAgain = $isWaiting && ! $isCard;
            $address = array_column(array_filter($payment->nextAction ?? [], is_array(...)), 'return_url')[0] ?? null;
            // Until 2025-02-24.acacia the customer comes back to the page of the first request. Checked in Stripe test mode on 2026-12-30.
            $returnsElsewhere = $params->has('return_url') && $params->string('return_url') !== $address; // Stripe announces it. Checked in Stripe test mode on 2026-12-30.
            $keepsPage = $startsAgain && $version->isBefore(ApiVersion::March2025) && $address !== null && ! $params->has('return_url');
            $params = $keepsPage ? $readParams($request->with(['return_url' => $address])) : $params;
        } elseif (! in_array($payment->status, ['requires_payment_method', 'requires_confirmation'], true)) {
            throw StripeError::unexpectedState($payment, $version, "This PaymentIntent cannot be confirmed because its status is {$payment->status}.");
        }
        if ($payment->paymentMethod === null && ! $params->has('payment_method') && ! $params->has('payment_method_data')) {
            throw StripeError::unexpectedState($payment, $version, 'This PaymentIntent cannot be confirmed because it has no payment method.');
        }

        $this->tokens->ensureFits($sent, $payment->automaticPaymentMethods);
        $shared = $this->sharedTokens->named($params, $payment->account);
        $types = $this->typesNamed($payment, $params);
        if ($params->has('excluded_payment_method_types')) {
            if ($payment->automaticPaymentMethods === null) {
                throw StripeError::refusedValue('Only a payment with automatic_payment_methods can leave out payment methods with excluded_payment_method_types.'); // Checked in Stripe test mode on 2026-12-31.
            }
            $types = $this->offers->choose($types, $params, 'payment', $payment->account, $payment->currency);
        }
        try {
            $this->ensureReady($payment, $types, $params);
        } catch (StripeError $error) {
            if ($startsAgain) {
                $payment->stopWaiting(); // Checked in Stripe test mode on 2026-12-30.
            }

            throw $error;
        }
        $captureMethod = $params->oneOf('capture_method', ['automatic', 'automatic_async', 'manual']) ?? $payment->captureMethod;
        $types->ensureFor($params, $payment->currency, $captureMethod, $payment->customer);
        $shipping = ShippingDetails::read($params, $payment->shipping);
        $usage = $this->futureUsage($params, $payment->setupFutureUsage);
        RadarOptions::ensure($params, $this->library, $payment->account);
        $details = $params->has('amount_details') ? $payment->details->with($params, $payment->amount, $payment->account) : $payment->details;
        $order = self::orderOf($params, $payment->paymentDetails);
        $calculation = $this->calculation($params, $payment->taxCalculation, $payment->account);
        try {
            $this->ensureSavesOnSession($payment, $types, $usage, $params);
            $this->ensureCardOptions($payment, $params, isConfirming: true);
        } catch (StripeError $error) {
            throw $error->about($payment, $version); // Checked in Stripe test mode on 2026-12-28.
        }
        if ($this->vault->isDeleted($payment->customer)) {
            throw StripeError::customerWasDeleted($payment, $version);
        }
        try {
            SharedPaymentTokens::ensureSame($shared, $payment, $params, $this->vault->card($payment->paymentMethod));
            if ($shared !== null || $payment->sharedToken !== null) { // The amount can be another one than when it was tried before.
                $this->sharedTokens->ensureUsable($shared ?? $payment->sharedToken, $payment, $params);
                $payment->sharedToken = $shared ?? $payment->sharedToken;
            }
            $this->usePaymentMethod($payment, $params, $version, $isBySource);
            $types = $this->cardOptions($payment, $types, $params);
        } catch (StripeError $error) {
            // Checked in Stripe test mode on 2026-12-28 with the card of another customer and one that was declined.
            throw $error->about($payment, $version);
        }
        $isSame = $usage === $payment->setupFutureUsage && $captureMethod === $payment->captureMethod;
        $payment->setupFutureUsage = $usage;
        $payment->captureMethod = $captureMethod;
        $payment->receiptEmail = $params->has('receipt_email') ? ($params->isEmpty('receipt_email') ? null : $params->string('receipt_email')) : $payment->receiptEmail;
        $payment->types = $types->including($this->cardFor($payment)->type());
        if ($startsAgain) {
            $payment->status = 'requires_confirmation';
        }
        $payment->shipping = $shipping;
        $payment->details = $details;
        $payment->paymentDetails = $order;
        $payment->taxCalculation = $calculation;
        $this->tokens->wasUsed($sent, 'payment_intent', $payment->id);

        return $this->attempt($payment, $params, $version, $isWaiting, isSilent: $isWaiting && (! $startsAgain || $keepsPage) && $isSame, returnsElsewhere: $returnsElsewhere);
    }

    /** @link https://docs.stripe.com/api/payment_intents/update */
    public function update(RecordedRequest $request, string $id, ApiVersion $version): Response
    {
        $params = Parameters::read($request, $version, self::UPDATE, [
            'amount', 'currency', 'capture_method', 'description', 'metadata', 'payment_method',
            'receipt_email', 'statement_descriptor_suffix', 'transfer_group', 'customer', 'setup_future_usage',
            'application_fee_amount', 'transfer_data', 'payment_method_options', 'shipping',
            'allowed_payment_method_types', 'payment_method_data', 'payment_method_types', 'source',
            'amount_details', 'excluded_payment_method_types', 'hooks', 'payment_details', 'payment_method_configuration', 'statement_descriptor',
        ], undocumented: ['source']);
        $payment = $this->find($id, $request);
        [$params, $isBySource] = $this->withSource($request, $params, $payment->customer ?? $params->string('customer'), false, $version, self::UPDATE);

        foreach ($payment->invoice === null ? [] : ['amount', 'capture_method', 'currency', 'customer', 'transfer_group'] as $name) {
            if ($params->has($name)) {
                throw StripeError::paymentOfInvoice("The {$name} of this PaymentIntent cannot change because it pays an invoice.")->about($payment, $version);
            }
        }

        $this->ensureChangeable($payment, $params, $version);
        try {
            $this->ensureCardOptions($payment, $params, isConfirming: false);
        } catch (StripeError $error) {
            throw $error->about($payment, $version);
        }

        if ($payment->automaticPaymentMethods !== null && $params->has('allowed_payment_method_types')) { // Checked in Stripe test mode on 2027-01-01.
            throw StripeError::rule("The `allowed_payment_method_types` parameter can't be used with PaymentIntents created with Dynamic Payment Methods.");
        }

        // Everything is read before anything changes, so that a refused update leaves the payment as it was.
        $amount = $params->string('amount');
        $amount = match ($amount) {
            null => $payment->amount,
            '0' => throw StripeError::nothingToPay()->about($payment, $version),
            default => $params->amount('amount', $amount),
        };
        $currency = $this->currency($params, $params->string('currency') ?? $payment->currency);
        $captureMethod = $params->oneOf('capture_method', ['automatic', 'automatic_async', 'manual']) ?? $payment->captureMethod;
        $description = $params->string('description') ?? $payment->description;
        $receiptEmail = $params->string('receipt_email') ?? $payment->receiptEmail;
        $descriptor = StatementDescriptor::read($params, 'statement_descriptor', $payment->statementDescriptor);
        $descriptorSuffix = StatementDescriptor::read($params, 'statement_descriptor_suffix', $payment->statementDescriptorSuffix);
        $details = $payment->details->with($params, $amount, $payment->account);
        $order = self::orderOf($params, $payment->paymentDetails);
        $calculation = $this->calculation($params, $payment->taxCalculation, $payment->account);
        $transferGroup = $params->string('transfer_group') ?? $payment->transferGroup;
        ConnectTerms::ensureChangeable($params, $payment->terms);
        $terms = $this->terms($payment, $params)->ensureWithin($amount);
        $metadata = $params->metadata();
        $shipping = ShippingDetails::read($params, $payment->shipping, canGo: true);
        $usage = $this->futureUsage($params, $payment->setupFutureUsage);
        $customer = $this->vault->customerFrom($params, $payment->account) ?? $payment->customer;
        if ($payment->customer !== null && $customer !== $payment->customer) {
            throw StripeError::unexpectedState($payment, $version, 'The customer of a PaymentIntent cannot change once it is set.');
        }
        $isWaiting = $payment->status === 'requires_action';
        // The same amount or currency again changes nothing. Checked in Stripe test mode on 2026-12-30.
        $startsAgain = $amount !== $payment->amount || $currency !== $payment->currency || $usage !== $payment->setupFutureUsage || $params->has('payment_method_options');
        if ($params->has('amount') || $params->has('currency')) {
            $this->ensureChargeable($amount, $currency, $params, $payment->account, fn (StripeError $error): StripeError => $error->about($payment, $version));
        }
        $types = $this->typesNamed($payment, $params);
        if ($payment->invoice === null) {
            $types = $this->offers->choose($types, $params, 'payment', $payment->account, $currency);
            StatementDescriptor::ensureNoCard($params, $types);
        }
        $types->ensureFor($params, $currency, $captureMethod, $customer);
        $types->ensureSaves($usage);
        $types->ensurePayTo($amount, $usage);
        $types = $payment->invoice === null ? $types->forAmount($amount, $currency) : $types;
        $previousCustomer = $payment->customer;
        $payment->customer = $customer;

        if ($params->isEmpty('payment_method')) {
            $payment->paymentMethod = null;
            $payment->status = 'requires_payment_method';
            $payment->nextAction = null;
        } else {
            try {
                $this->usePaymentMethod($payment, $params, $version, $isBySource);
            } catch (StripeError $error) {
                $payment->customer = $previousCustomer;

                throw $error;
            }
        }
        $payment->setupFutureUsage = $usage;
        if ($isWaiting && $payment->status !== 'requires_payment_method' && ($startsAgain || $payment->status === 'requires_confirmation')) {
            $payment->stopWaiting();
            if ($payment->amountFunded > 0) { // What came by bank transfer goes back to the customer's balance. Checked in Stripe test mode on 2026-12-31.
                $this->cash->apply($payment, -$payment->amountFunded);
                $payment->amountFunded = 0;
            }
        }
        $method = $this->methodOf($payment);
        $payment->types = $method === null ? $types : $types->including($method->type());
        $payment->amount = $amount;
        $payment->currency = $currency;
        $payment->captureMethod = $captureMethod;
        $payment->description = $description;
        $payment->receiptEmail = $receiptEmail === '' ? null : $receiptEmail;
        $payment->statementDescriptor = $descriptor;
        $payment->statementDescriptorSuffix = $descriptorSuffix;
        $payment->details = $details;
        $payment->paymentDetails = $order;
        $payment->taxCalculation = $calculation;
        $payment->transferGroup = $transferGroup;
        $payment->terms = $terms;
        $payment->shipping = $shipping;
        $payment->latestCharge?->follow($params);
        $payment->mergeMetadata($metadata);
        $this->showPlans($payment);
        $payment->lastPaymentError = null; // Whatever changes. Checked in Stripe test mode on 2026-12-29.

        return new Response(200, $payment->toArray($version));
    }

    /**
     * What the application says about the order when it raises the authorisation. Follows the documentation.
     *
     * @return array{AmountDetails, array<string, mixed>|null, string|null}
     */
    public function orderAfter(PaymentIntent $payment, Parameters $params, int $amount): array
    {
        return [$payment->details->with($params, $amount, $payment->account), self::orderOf($params, $payment->paymentDetails), $this->calculation($params, $payment->taxCalculation, $payment->account)];
    }

    /**
     * What the application says about the order. A request changes only what it names.
     *
     * @link https://docs.stripe.com/payments/payment-line-items
     *
     * @param  array<string, mixed>|null  $before
     * @return array<string, mixed>|null
     */
    private static function orderOf(Parameters $params, ?array $before): ?array
    {
        if (! $params->has('payment_details')) {
            return $before;
        }
        $types = Specification::parameters(self::CREATE, $params->version())['payment_details'] ?? null;
        $given = $params->isEmpty('payment_details') ? null : $params->typed('payment_details', is_array($types) ? $types : null);

        return $given === null ? null : array_filter($given + ($before ?? []), fn (mixed $value): bool => $value !== null);
    }

    /** @link https://docs.stripe.com/tax/payment-intent/simplified */
    private function calculation(Parameters $params, ?string $before, ?string $account): ?string
    {
        if (! $params->has('hooks')) {
            return $before;
        }
        $id = $params->nested('hooks', ['inputs'])->nested('inputs', ['tax'])->nested('tax', ['calculation'])->string('calculation') ?? throw StripeError::missingParameter('hooks[inputs][tax][calculation]');

        if ($id === '') {
            return null; // Checked in Stripe test mode on 2026-12-31.
        }

        return $this->library->record('tax.calculation', $id, $account) === null ? throw StripeError::refusedValue("There is no tax calculation '{$id}'.", 'hooks[inputs][tax][calculation]') : $id;
    }

    /** Where the account is, on which some answers depend. */
    private function locate(PaymentIntent $payment): void
    {
        $payment->country = $this->connect->accounts->countryOf($payment->account);
        $payment->plans = Installments::areOn($payment->country) ? [] : null;
    }

    /** With what the card can be paid in parts, once the payment has one. Checked in Stripe test mode on 2026-12-30. */
    private function showPlans(PaymentIntent $payment): void
    {
        $wanted = $payment->types->wantedFor(PaymentTypes::CARD)['installments'] ?? null;
        $isOn = is_array($wanted) ? ($wanted['enabled'] ?? null) === true : Installments::areOn($payment->country);
        $card = $this->methodOf($payment);
        $payment->plans = $isOn && $card !== null && $payment->status === 'requires_confirmation' ? Installments::plans($payment->country, $payment->currency, $card) : ($payment->plans === null ? null : []);
    }

    /**
     * What a request to confirm says about the card. Everything is checked before the bank is asked. Checked in Stripe test mode on 2026-12-30.
     */
    private function cardOptions(PaymentIntent $payment, PaymentTypes $types, Parameters $params): PaymentTypes
    {
        $card = $this->methodOf($payment);
        $wanted = $types->wantedFor(PaymentTypes::CARD);
        if ($card?->type() !== PaymentTypes::CARD || $wanted === []) {
            return $types;
        }
        $name = 'payment_method_options[card]';
        if (isset($wanted['three_d_secure']) && $types->asksToAuthenticate()) {
            throw StripeError::refusedValue('Either Stripe asks for 3D Secure with request_three_d_secure, or another provider did it already and you send three_d_secure.', 'payment_method_options[card][request_three_d_secure]');
        }
        if (is_string($wanted['cvc_token'] ?? null)) {
            $token = $this->library->record('token', $wanted['cvc_token'], $payment->account);
            if ($token?->text('type') !== 'cvc_update') {
                throw StripeError::noSuch(400, 'token', $wanted['cvc_token'], "{$name}[cvc_token]");
            }
            if ($token->is('used')) {
                throw StripeError::rule('A token for a security code counts once.', "{$name}[cvc_token]", 'token_already_used');
            }
            $token->values['used'] = true;
        }
        $parts = is_array($wanted['installments'] ?? null) ? $wanted['installments'] : [];
        if (! is_array($parts['plan'] ?? null)) {
            return $types;
        }
        $plan = Installments::chosen(Installments::plans($payment->country, $payment->currency, $card), $parts['plan'])
            ?? throw StripeError::rule('This card cannot be paid in parts with this plan. See available_plans.', code: 'payment_intent_invalid_parameter');

        return $types->wanting(PaymentTypes::CARD, 'installments', ['plan' => $plan] + $parts);
    }

    /** With the types and options that a later request names. Checked in Stripe test mode on 2026-12-30. */
    private function typesNamed(PaymentIntent $payment, Parameters $params): PaymentTypes
    {
        self::refuseSetupOptions($params);
        if (PaymentTypes::parameter($params) === null) {
            return $payment->types->with($params);
        }
        if ($payment->invoice !== null) {
            throw StripeError::refusedValue('The payment of an invoice takes its types from the invoice, and not from '.PaymentTypes::parameter($params).'.');
        }
        $types = PaymentTypes::read($params, PaymentTypes::known())->remembering($payment->types)->with($params);
        $type = $this->typeIn($payment, $params);
        if ($type !== null && ! in_array($type, $types->types, true)) {
            throw StripeError::refusedValue("The payment has a payment method of type {$type}, but the types in this request are ".implode(', ', $types->types).'.');
        }

        return $types;
    }

    /** Only a SetupIntent can ask for a mandate for later invoices. Checked in Stripe test mode on 2026-12-30. */
    private static function refuseSetupOptions(Parameters $params): void
    {
        $canadian = $params->map('payment_method_options')[PaymentTypes::ACSS] ?? null;
        $mandate = is_array($canadian) ? $canadian['mandate_options'] ?? null : null;
        if (is_array($mandate) && isset($mandate['default_for'])) {
            throw StripeError::unknownParameter('default_for');
        }
    }

    /** What can still change depends on the status. Checked in Stripe test mode on 2026-12-30. */
    private function ensureChangeable(PaymentIntent $payment, Parameters $params, ApiVersion $version): void
    {
        if ($payment->status === 'succeeded' && $params->has('application_fee_amount')) { // Whether it had one or not. Checked in Stripe test mode on 2026-12-30.
            throw StripeError::refusedValue('The application_fee_amount cannot change after the payment was captured.')->about($payment, $version);
        }
        if ($params->has('amount')) {
            $this->ensureNoVoucher($payment, $version);
        }
        foreach (self::CHANGEABLE as $name => $statuses) {
            if ($params->has($name) && ! in_array($payment->status, $statuses, true)) {
                $isUnnamed = ($name === 'payment_method' && $payment->status === 'requires_capture') || ($name === 'transfer_group' && $payment->status === 'canceled');

                throw StripeError::unexpectedState($payment, $version, "The {$name} of this PaymentIntent cannot change because its status is {$payment->status}.", $isUnnamed ? null : $name);
            }
        }
    }

    /** Somebody can still pay a voucher of OXXO. Checked in Stripe test mode on 2026-12-30. */
    private function ensureNoVoucher(PaymentIntent $payment, ApiVersion $version): void
    {
        if ($payment->status === 'requires_action' && $this->methodOf($payment)?->type() === 'oxxo') {
            throw StripeError::rule('This PaymentIntent cannot be updated or canceled because the customer can still pay its OXXO voucher.')->about($payment, $version);
        }
    }

    /**
     * @link https://docs.stripe.com/api/payment_intents/cancel
     *
     * @param  Closure(PaymentIntent): void  $use  Gives the cash that comes back to the payment that waits for it.
     */
    public function cancel(RecordedRequest $request, string $id, ApiVersion $version, Closure $use): Response
    {
        $params = Parameters::read($request, $version, self::CANCEL, ['cancellation_reason']);
        $reason = $params->oneOf('cancellation_reason', ['abandoned', 'duplicate', 'fraudulent', 'requested_by_customer']);
        $payment = $this->find($id, $request);

        if ($payment->invoice !== null) {
            throw StripeError::paymentOfInvoice('This PaymentIntent cannot be canceled because it pays an invoice. Cancel the subscription instead.')->about($payment, $version);
        }
        if ($payment->status === 'processing' && $this->cardFor($payment)->type() === PaymentTypes::CARD) {
            throw $params->unsupported('cancelling a processing payment, which depends on the payment method,');
        }
        if (in_array($payment->status, ['succeeded', 'canceled'], true)) {
            throw StripeError::unexpectedState($payment, $version, "This PaymentIntent cannot be canceled because its status is {$payment->status}.");
        }
        $this->ensureNoVoucher($payment, $version);
        $funded = $payment->amountFunded;
        if ($funded > 0) {
            $this->cash->apply($payment, -$funded);
            $payment->amountFunded = 0;
        }
        $payment->cancel($reason);
        $this->release($payment);
        $this->events->payment($payment);
        if ($funded > 0) {
            $this->events->afterwards(function () use ($payment, $use): void {
                $use($payment);
                if ($this->cash->available($payment) > 0) {
                    $this->cash->announce((string) $payment->customer, $payment->account);
                }
            });
        }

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

    /** @link https://docs.stripe.com/api/payment-line-item/list */
    private function listLines(RecordedRequest $request, ApiVersion $version, string $id): Response
    {
        Input::read($request, $version, 'GET /v1/payment_intents/{id}/amount_details_line_items');
        $payment = $this->named($id, $request->account()) ?? throw StripeError::noSuch(404, 'payment_intent', $id, 'intent');

        return Page::inOrder(
            array_column($payment->details->lines(), null, 'id'),
            fn (Record $line): bool => true,
            fn (Record $line): array => $line->toArray($version),
            Parameters::ofPage($request),
            $request->path,
            fn (string $line, string $name): StripeError => StripeError::noSuch(400, 'payment_intent_amount_details_line_item', $line, $name),
        );
    }

    /** @return array<string, PaymentIntent> By ID, oldest first. */
    public function all(?string $account): array
    {
        return array_filter($this->payments, fn (PaymentIntent $payment): bool => $payment->account === $account);
    }

    /** @return array<string, Charge> Every attempt to take money, oldest first. */
    public function charges(?string $account): array
    {
        $charges = array_merge(...array_values(array_map(fn (PaymentIntent $payment): array => $payment->charges, $this->all($account))));
        usort($charges, fn (Charge $one, Charge $other): int => $one->created <=> $other->created);

        return array_combine(array_map(fn (Charge $charge): string => $charge->id, $charges), $charges);
    }

    public function withChargeAnywhere(string $charge): ?PaymentIntent
    {
        foreach ($this->payments as $payment) {
            if (isset($payment->charges[$charge])) {
                return $payment;
            }
        }

        return null;
    }

    public function withCharge(string $charge, ?string $account): ?PaymentIntent
    {
        foreach ($this->payments as $payment) {
            if (isset($payment->charges[$charge]) && $payment->account === $account) {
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

    public function methodOf(PaymentIntent $payment): ?PaymentMethod
    {
        return $this->vault->card($payment->paymentMethod);
    }

    public function payerOf(PaymentIntent $payment): ?Customer
    {
        return $payment->customer === null ? null : $this->vault->customer($payment->customer, $payment->account);
    }

    /** Where Stripe can write to the customer who paid. */
    public function emailOf(PaymentIntent $payment): ?string
    {
        return $this->payerOf($payment)->email ?? $this->methodOf($payment)?->billingDetails->email();
    }

    /** The name of the test card that a payment uses. */
    public function cardOf(PaymentIntent $payment): string
    {
        return $this->vault->card($payment->paymentMethod)->testCard ?? '';
    }

    /**
     * The customer chose how to pay in the browser.
     *
     * @param  string|null  $name  The name of a test card or a test account, or a type such as klarna. When null, what the payment has already, or else a card.
     */
    public function useMethod(PaymentIntent $payment, ?string $name): void
    {
        if ($name !== null || $payment->paymentMethod === null) {
            $method = $this->vault->makeCard($name ?? 'pm_card_visa', $payment->account);
            $payment->types = $payment->types->including($method->type());
            PaymentTypes::ensureTakes($method->type(), $payment->currency, $payment->captureFor($method->type()));
            $method->billingDetails = RedirectMethods::details($method->type(), $method->billingDetails);
            $method->bank = $method->type() === 'fpx' ? 'maybank2u' : null;
            $method->isUsed = true;
            $payment->paymentMethod = $method->id;
        }
        $this->lastAttempted = $payment;
    }

    /** The customer did not approve the payment on the page of the provider. */
    public function refuse(PaymentIntent $payment): void
    {
        $method = $this->cardFor($payment);
        if (RedirectMethods::failsAfterwards($method)) { // The customer agrees, and then has too little money.
            $method->isApproved = true;
            $this->sendByPayTo($payment, $method);
            $this->failToSettle($payment);

            return;
        }
        $error = RedirectMethods::refusal($method);
        if (RedirectMethods::isVoucher($method->type()) && $method->type() !== 'konbini') { // Nobody paid it in time. Checked in Stripe test mode on 2026-12-30.
            $payment->status = 'processing';
            $payment->nextAction = null;
            $this->events->payment($payment);
        }
        $this->vault->wasDeclined($method->id);
        RedirectMethods::leavesCharge($method->type()) ? $payment->decline($error, $method) : $payment->fail($error, $method);
        if ($method->type() === 'payto' && $payment->latestCharge !== null) {
            $this->events->mandateChanged($method->mandate ?? $payment->latestCharge->mandate, 'pending');
        }
    }

    /** The bank turned down the card that the customer used in the browser. */
    public function decline(PaymentIntent $payment, string $declineCode): void
    {
        $payment->decline(CardDecline::error($declineCode), $this->cardFor($payment));
    }

    /** The customer authenticated. The bank turns some of Stripe's test cards down even then. */
    public function authenticated(PaymentIntent $payment): void
    {
        $method = $this->cardFor($payment);
        $code = $method->type() === PaymentTypes::CARD ? TestCards::declineWhenAuthenticated($method) : null;
        if ($code === null) {
            $this->succeed($payment);

            return;
        }
        $this->vault->wasDeclined($payment->paymentMethod);
        $payment->decline(CardDecline::error($code), $method);
    }

    /** The payment went through. The money is held when capture is manual, and taken otherwise. */
    public function succeed(PaymentIntent $payment): void
    {
        if ($this->vault->isDeleted($payment->customer)) {
            throw new StripeFakeException("The customer {$payment->customer} was deleted, so this payment cannot succeed.");
        }
        $this->vault->ensureUsable($payment->paymentMethod);
        $this->ensureCardFeatures($payment);
        $method = $this->cardFor($payment);
        if ($method->type() === PaymentTypes::CARD) {
            $payment->assessment = $this->radar->assess($payment, $method);
            if ($payment->assessment->isBlocked()) {
                $this->block($payment, $method);

                return;
            }
        }
        $method->isApproved = true;
        $usage = $payment->usageFor($method->type());
        if ($method->type() === 'payto') {
            $payment->status === 'processing' || $this->sendByPayTo($payment, $method);
            $this->take($payment);

            return;
        }
        if ($usage === 'off_session' && $method->type() === 'pix') {
            $method->mandate ??= Id::make('mandate');
        }
        $account = $usage === null ? null : RedirectMethods::accountOf($method->type());
        $saved = $account === null ? null : $this->vault->saveAccountOf($method, $account, (string) $usage, $payment->customer);
        if ($usage !== null && $this->vault->agree($method, $payment->types)) { // Without saving the card there is no mandate.
            $method->mandate = Id::make('mandate');
        }
        $payment->authorise($method);
        if ($saved !== null) {
            $saved->generatedFrom = ['charge' => (string) $payment->latestCharge?->id];
        }
        $this->group($payment);
        $this->saveCard($payment);
        if ($payment->captureFor($method->type()) !== 'manual') {
            $this->take($payment);
        }
    }

    /** Radar stops a payment like the bank does for a card that it takes for stolen. Checked in Stripe test mode on 2026-12-30. */
    private function block(PaymentIntent $payment, PaymentMethod $card): void
    {
        $this->vault->wasDeclined($payment->paymentMethod);
        $payment->decline(CardDecline::error($payment->assessment?->declineCode() ?? 'fraudulent'), $card);
    }

    /** Whether a rule of Radar would stop a payment on a page, before anything of it is there. */
    public function wouldBlock(PaymentIntent $payment, PaymentMethod $card): bool
    {
        return $card->type() === PaymentTypes::CARD && $this->radar->assess($payment, $card)->isBlocked();
    }

    /** The customer tries to pay on a page, and Radar stops it. */
    public function blockOnPage(PaymentIntent $payment): void
    {
        $card = $this->cardFor($payment);
        $payment->assessment = $this->radar->assess($payment, $card);
        $this->block($payment, $card);
    }

    /**
     * What a rule of Radar changes about how a payment ends: it can ask the customer to authenticate, stop the payment before the bank is
     * asked, or let one through that the built-in rule would stop.
     *
     * @param  bool  $isTyped  Whether someone else types in the card, so that nobody can authenticate.
     */
    private function underRules(PaymentIntent $payment, PaymentMethod $card, PlannedOutcome $planned, bool $isChosen, bool $isTyped): PlannedOutcome
    {
        $isStopped = ! $isChosen && $planned->outcome === Outcome::Declines && $planned->code === 'fraudulent' ? TestCards::rule($card->testCard) : null;
        $isGood = in_array($planned->outcome, [Outcome::Succeeds, Outcome::SucceedsButLosesResponse], true);
        // Nobody is there to authenticate when the customer is not. What Stripe does then is not documented.
        if (($isGood || $isStopped !== null) && ! $payment->isOffSession && ! $isTyped && ! $payment->isAuthenticated && TestCards::is3ds($card->testCard) && $this->radar->asksToAuthenticate($payment, $card)) {
            return new PlannedOutcome(Outcome::RequiresAction, plannedBy: $planned->plannedBy);
        }
        $payment->assessment = $this->radar->assess($payment, $card, $isStopped);
        if ($payment->assessment->isBlocked() && $planned->outcome === Outcome::Declines && ! $payment->assessment->isAfterBank) {
            return new PlannedOutcome(Outcome::Declines, $payment->assessment->declineCode(), $planned->plannedBy);
        }
        if ($isStopped !== null) {
            return new PlannedOutcome(Outcome::Succeeds);
        }
        $payment->assessment = $payment->assessment->withoutRule(); // The bank decides, or succeed() asks again.

        return $planned;
    }

    /** The customer agreed in the app of their bank, which then sends the money some seconds later. Checked in Stripe test mode on 2026-12-30. */
    private function sendByPayTo(PaymentIntent $payment, PaymentMethod $method): void
    {
        $isNew = $method->mandate === null;
        if ($payment->usageFor('payto') === 'off_session') {
            $method->mandate ??= Id::make('mandate');
            $method->mandateSince ??= Clock::now();
        }
        $payment->process($method);
        if ($isNew && $payment->latestCharge !== null) {
            $this->events->mandateChanged($method->mandate ?? $payment->latestCharge->mandate, 'pending');
        }
        $this->saveCard($payment);
        $this->announce($payment);
    }

    /** Whether the server or the customer in the browser confirms it. @link https://docs.stripe.com/payments/incremental-authorization#availability */
    private function ensureCardFeatures(PaymentIntent $payment): void
    {
        $card = $this->cardFor($payment);
        $captureMethod = $payment->captureFor($card->type());
        if ($card->type() === PaymentTypes::CARD && $payment->types->mayIncrease() && ($captureMethod !== 'manual' || ! TestCards::mayIncrease($card))) {
            throw new UnsupportedRequest('stripe-fake does not support payment_method_options[card][request_incremental_authorization] '.($captureMethod === 'manual'
                ? 'with '.TestCards::details($card->testCard)[0].', which only some businesses can use.'
                : 'without capture_method=manual.'));
        }
        if ($card->type() === PaymentTypes::CARD && $payment->types->mayOvercapture() && $captureMethod !== 'manual') {
            throw new UnsupportedRequest('stripe-fake does not support payment_method_options[card][request_overcapture] without capture_method=manual.');
        }
        if ($captureMethod !== 'manual' || ! $payment->types->mayCaptureAgain() || $card->type() !== PaymentTypes::CARD) {
            return;
        }
        // "CUP multicapture is only available in the United States. JCB multicapture is only available in the United States, Canada, Australia, and New Zealand."
        $countries = ['jcb' => ['US', 'CA', 'AU', 'NZ'], 'unionpay' => ['US']][TestCards::details($card->testCard)[0]] ?? null;
        $payment->isCapturedOnce = $countries !== null && ! in_array($this->connect->accounts->countryOf($payment->account), $countries, true);
    }

    /** The customer has confirmed, but the money takes days to arrive. */
    public function process(PaymentIntent $payment): void
    {
        $this->ensureCardFeatures($payment);
        $payment->process($this->cardFor($payment));
        $this->saveCard($payment);
    }

    /** @link https://docs.stripe.com/api/payment_intents/retrieve */
    public function retrieve(RecordedRequest $request, string $id, ApiVersion $version): Response
    {
        Parameters::refuseAll($request->without('client_secret')); // Stripe ignores it with a secret key, even a wrong one. Checked in Stripe test mode on 2026-12-31.

        return new Response(200, $this->find($id, $request)->toArray($version));
    }

    /** @link https://docs.stripe.com/api/payment_intents/capture */
    public function capture(RecordedRequest $request, string $id, ApiVersion $version): Response
    {
        $params = Parameters::read($request, $version, self::CAPTURE, ['amount_details', 'amount_to_capture', 'application_fee_amount', 'final_capture', 'hooks', 'metadata', 'payment_details', 'statement_descriptor', 'statement_descriptor_suffix', 'transfer_data']);
        $given = $params->string('amount_to_capture');
        $metadata = $params->map('metadata');
        $payment = $this->find($id, $request);

        if ($payment->status !== 'requires_capture') {
            throw $payment->status === 'succeeded'
                ? StripeError::alreadyCaptured($payment, $version)
                : StripeError::unexpectedState($payment, $version, "This PaymentIntent cannot be captured because its status is {$payment->status}.");
        }
        $isOneOfSeveral = $payment->latestCharge?->mayCaptureAgain === true;
        if ($params->has('final_capture') && ! $isOneOfSeveral) {
            throw StripeError::onlyOneCapture($payment, $version);
        }
        $isFinal = ! $params->has('final_capture') || $params->boolean('final_capture');
        // "If you performed at least one capture and want to release the remaining uncaptured funds, set the amount to 0"
        $releasesTheRest = ($given === '0' || ($given === null && $payment->amountCapturable === 0)) && $isFinal && $payment->amountReceived > 0;
        if ($given !== null && ! $releasesTheRest && ! Parameters::isAmount($given)) {
            throw StripeError::badCaptureAmount($given, $payment, $version);
        }
        $amount = $given === null ? $payment->amountCapturable : (int) $given;
        $isPart = $isOneOfSeveral && (! $isFinal || $payment->amountReceived > 0); // Several take at most "the full amount of the PaymentIntent".
        $most = $isPart ? $payment->amountCapturable : max($payment->amountCapturable, $payment->latestCharge?->mostCapturable() ?? 0);
        if ($amount > $most) {
            throw StripeError::captureTooLarge($amount, $most, $payment, $version);
        }
        if ($amount < $payment->amountCapturable && ! $releasesTheRest && ! RedirectMethods::takesParts($payment->latestCharge?->type() ?? PaymentTypes::CARD)) {
            throw StripeError::rule("Only the whole amount of a payment by {$payment->latestCharge?->type()} can be captured.")->about($payment, $version);
        }
        if (! $releasesTheRest) {
            $this->ensureChargeable($amount, $payment->currency, $params, $payment->account, fn (StripeError $error): StripeError => $error->about($payment, $version));
        }

        $terms = $this->terms($payment, $params);
        if (! $isFinal && $payment->captures >= self::CAPTURES) { // "Stripe allows up to 50 non-final captures for a single PaymentIntent."
            throw StripeError::refusedValue('A payment takes at most '.self::CAPTURES.' captures with final_capture=false, and then a last one.')->about($payment, $version);
        }
        $details = $releasesTheRest || $isPart ? $payment->details : $payment->details->with($params, $amount, $payment->account);
        $order = self::orderOf($params, $payment->paymentDetails);
        $calculation = $this->calculation($params, $payment->taxCalculation, $payment->account);
        $descriptor = StatementDescriptor::read($params, 'statement_descriptor', $payment->statementDescriptor);
        $descriptorSuffix = StatementDescriptor::read($params, 'statement_descriptor_suffix', $payment->statementDescriptorSuffix);
        $share = $isOneOfSeveral && ! $releasesTheRest ? $this->shareOf($payment, $params, $version) : null;

        $planned = $this->captures->take();
        if ($planned?->outcome === Outcome::IsRejected) {
            $wasTaken = $payment->amountReceived > 0;
            $this->events->afterwards(fn () => $this->expire($payment, $version)); // It expired by itself, before this request.

            throw $wasTaken ? StripeError::alreadyCaptured($payment, $version) : StripeError::authorisationExpired($payment, $version);
        }

        $payment->mergeMetadata($metadata);
        $payment->terms = $terms;
        $payment->sharesEachCapture ??= $share;
        $payment->details = $details;
        $payment->paymentDetails = $order;
        $payment->taxCalculation = $calculation;
        $payment->statementDescriptor = $descriptor;
        $payment->statementDescriptorSuffix = $descriptorSuffix;
        if ($isOneOfSeveral && $amount > $payment->amount) {
            $payment->overcapture($amount);
        }
        if ($isOneOfSeveral) {
            $this->takePart($payment, $amount, $isFinal);
        } else {
            if ($amount > $payment->amount) {
                $payment->overcapture($amount);
            }
            $this->take($payment, $amount);
            $this->events->payment($payment);
        }

        return new Response(200, $payment->toArray($version), isLost: $planned?->outcome === Outcome::SucceedsButLosesResponse);
    }

    /**
     * Nobody took the money in time. Follows the documentation, because it cannot happen in test mode. In which order the events come is not documented.
     *
     * After a part was captured, "Stripe releases any remaining funds and transitions the PaymentIntent to a succeeded state".
     *
     * @link https://docs.stripe.com/payments/multicapture
     * @link https://docs.stripe.com/changelog/basil/2025-03-31/remove-refund-from-partial-capture-and-payment-cancellation-flow
     */
    private function expire(PaymentIntent $payment, ApiVersion $version): void
    {
        if ($payment->amountReceived > 0) {
            $this->takePart($payment, 0, true);

            return;
        }
        $payment->expireAuthorisation($version);
        $this->release($payment);
        if ($payment->latestCharge !== null) {
            $this->events->record('charge.expired', $payment->latestCharge); // "Occurs whenever an uncaptured charge expires."
        }
        $this->events->payment($payment);
    }

    /**
     * "Setting application_fee_amount or transfer_data[amount] on the first capture makes it required for all subsequent captures."
     *
     * @link https://docs.stripe.com/payments/multicapture#connect
     */
    private function shareOf(PaymentIntent $payment, Parameters $params, ApiVersion $version): ?string
    {
        $named = match (true) {
            $params->has('application_fee_amount') => 'application_fee_amount',
            isset($params->map('transfer_data')['amount']) => 'transfer_data[amount]',
            default => null,
        };
        if ($payment->sharesEachCapture !== null && $named !== $payment->sharesEachCapture) {
            throw StripeError::missingParameter($payment->sharesEachCapture)->about($payment, $version);
        }

        return $named;
    }

    /**
     * One of several captures. Follows the documentation. It was not compared with Stripe test mode, which needs an account with other prices.
     *
     * @link https://docs.stripe.com/payments/multicapture
     */
    private function takePart(PaymentIntent $payment, int $amount, bool $isFinal): void
    {
        $charge = $payment->latestCharge;
        $before = $payment->amountCapturable;
        // In older versions Stripe also makes a refund for what is left, as after a single capture.
        $isReleased = $isFinal && $this->events->version()->isBefore(ApiVersion::March2025);
        if ($amount > 0 && $charge !== null) {
            $payment->capturePart($amount);
            $charge->wasCaptured();
            $this->captured[] = new Capture($payment->id, $amount, $payment->currency, $payment->account);
        }
        if ($isReleased) {
            $payment->capture($payment->amountReceived);
        }
        $release = $isReleased ? $this->release($payment) : null;
        if (($amount > 0 || $release !== null) && $charge !== null) {
            $this->connect->pass($payment, $charge, $amount, $release, isAnother: $payment->captures > 1);
        }
        if ($amount > 0) {
            $this->events->charge($payment); // "We send a charge.updated webhook each time you capture a payment."
        }
        if ($isFinal) {
            $payment->capture($payment->amountReceived);
        }
        $this->events->record('payment_intent.amount_capturable_updated', $payment, ['amount_capturable' => $before]); // "on every capture"
        if ($isFinal) {
            $this->events->payment($payment);
        } else {
            $this->events->follow();
        }
    }

    /** @link https://docs.stripe.com/payments/paymentintents/lifecycle */
    private function attempt(PaymentIntent $payment, Parameters $params, ApiVersion $version, bool $isWaiting = false, bool $isSilent = false, bool $returnsElsewhere = false): Response
    {
        $card = $this->cardFor($payment);
        if ($card->isDetached) {
            $payment->fail(StripeError::detachedCardError($card->id), $card);
            $this->announce($payment);

            throw StripeError::detachedBeforePayment($payment, $version);
        }
        if ($this->connect->accounts->takesNoPayments($payment->account ?? $payment->terms->onBehalfOf)) {
            $payment->fail($this->connect->accounts->refusal($payment->account ?? $payment->terms->onBehalfOf, $payment->account !== null), $card);
            $this->announce($payment);

            throw StripeError::chargesDisabled($payment, $version, $this->connect->accounts->refusal($payment->account ?? $payment->terms->onBehalfOf, $payment->account !== null));
        }
        if ($card->isBlocked) {
            throw StripeError::unusableBankAccount()->about($payment, $version);
        }
        if ($params->isOffSession() && ! $isWaiting && IndianMandate::isNeededFor($card) && $params->string('off_session') !== 'one_off') { // The payment stays. Checked in Stripe test mode on 2026-12-30.
            throw StripeError::needsIndianMandate()->about($payment, $version);
        }
        // PayPal wants to know the device of a customer who is there. The payment stays. Checked in Stripe test mode on 2026-12-30.
        if ($card->type() === 'paypal' && $card->setUpFor !== null && ! $params->isOffSession() && ! isset($payment->types->wantedFor('paypal')['risk_correlation_id'])) {
            throw StripeError::missingParameter('payment_method_options[paypal][risk_correlation_id]')->about($payment, $version);
        }
        // off_session does not stop the waiting, unless Stripe misses the return_url. Checked in Stripe test mode on 2026-12-30.
        $isOffSession = $params->isOffSession() && (! $isWaiting || (($payment->automaticPaymentMethods['allow_redirects'] ?? 'never') === 'always' && ! $params->has('return_url')));
        $isLost = $this->charge($payment, $isOffSession, $params->string('return_url'), $params, isWaiting: $isWaiting);
        $payment->types = $payment->types->afterAttempt();
        $this->showPlans($payment);
        if (! $isSilent || $payment->status !== 'requires_action') { // Stripe says so again only when setup_future_usage changed. Checked in Stripe test mode on 2026-12-30.
            $this->announce($payment);
        } elseif ($returnsElsewhere) { // The invoice has said already that it waits for the customer. Checked in Stripe test mode on 2026-12-30.
            $this->events->payment($payment);
        }

        return $payment->status === 'requires_payment_method'
            ? throw StripeError::cardDeclined($payment, $version)
            : new Response(200, $payment->toArray($version), isLost: $isLost);
    }

    /** The customer held a card against a reader, which waits for it. Nothing is asked of the bank yet. */
    public function present(PaymentIntent $payment, string $testCard, PresentedCard $presented, int $tip): PaymentMethod
    {
        $card = $this->vault->makeCard($testCard, $payment->account, $presented);
        $card->isUsed = true;
        $payment->types = $payment->types->including($card->type());
        $payment->amount += $tip;
        $payment->tip = $tip === 0 ? $payment->tip : ($payment->tip ?? 0) + $tip;
        $payment->paymentMethod = $card->id;
        $payment->status = 'requires_confirmation';
        $payment->lastPaymentError = null;

        return $card;
    }

    /**
     * The reader asks the bank for the money. Checked in Stripe test mode on 2026-12-29.
     *
     * @link https://docs.stripe.com/terminal/payments/collect-card-payment?terminal-sdk-platform=server-driven
     */
    public function payOnReader(PaymentIntent $payment): void
    {
        $card = $this->cardFor($payment);
        $code = $card->presented?->declines($card->testCard, $payment->amount);
        $isEftpos = $card->presented?->network === TestCards::EFTPOS_NETWORK;
        $payment->isTakenAtOnce = $isEftpos && $payment->types->prefersToWait();
        if (($isEftpos || $card->type() === PaymentTypes::INTERAC) && $payment->captureFor($card->type()) === 'manual') {
            $code ??= 'generic_decline'; // "Interac card payments are always declined." "eftpos card payments will always decline."
        }
        $planned = $code === null ? new PlannedOutcome(Outcome::Succeeds) : new PlannedOutcome(Outcome::Declines, $code);
        $this->carryOut($payment, $planned, isChosen: true, isOffSession: false, isByStripe: false, returnUrl: null);
        $generated = $this->vault->card($card->presented?->generatedCard);
        if ($generated !== null && $payment->customer !== null) {
            $this->events->charge($payment);
            $this->vault->save($generated->id, (string) $payment->setupFutureUsage, $payment->customer);
        }
        $this->announce($payment);
    }

    /**
     * Someone types in the card of a customer who orders by phone or by mail.
     *
     * @link https://docs.stripe.com/terminal/features/mail-telephone-orders/payments
     */
    public function payTyped(PaymentIntent $payment, string $testCard, int $month, int $year, ?string $allowRedisplay): void
    {
        $card = $this->vault->makeTyped($testCard, $payment->account, $month, $year, $allowRedisplay);
        $payment->paymentMethod = $card->id;
        $payment->lastPaymentError = null;
        $code = TestCards::decline($testCard);
        $planned = $code === null ? new PlannedOutcome(Outcome::Succeeds) : new PlannedOutcome(Outcome::Declines, $code);
        $this->carryOut($payment, $planned, isChosen: true, isOffSession: false, isByStripe: false, returnUrl: null, isTyped: true);
        $this->announce($payment);
    }

    /** Sends the event about what happened to a payment, and lets the invoice that it is for go on. */
    public function announce(PaymentIntent $payment): void
    {
        $this->events->payment($payment);
        $this->billing->paymentChanged($payment);
    }

    /**
     * The payment of an invoice. Checked in Stripe test mode on 2026-12-28.
     *
     * @link https://docs.stripe.com/billing/subscriptions/overview
     */
    public function forInvoice(Invoice $invoice, ?PaymentMethod $card, bool $isOffSession): PaymentIntent
    {
        $earlier = $invoice->payment; // Of an attempt in Checkout, which goes on.
        $payment = $earlier ?? new PaymentIntent($invoice->amountDue(), $invoice->currency, 'automatic', 'automatic', null, $invoice->account);
        $payment->customer = $invoice->customer->id;
        $this->locate($payment);
        $payment->description = match ($invoice->reason) {
            'manual' => $invoice->subscription === null ? 'Payment for Invoice' : $invoice->subscription->description ?? 'Subscription update',
            'subscription_create' => $invoice->subscription->description ?? 'Subscription creation',
            default => $invoice->subscription->description ?? ($invoice->isEarliest ? 'Subscription creation' : 'Subscription update'),
        };
        $payment->setupFutureUsage = $isOffSession || $invoice->reason === 'manual' ? null : 'off_session'; // The customer is not there to agree to it.
        $payment->statementDescriptor = $invoice->statementDescriptor;
        $payment->invoice = $invoice;
        $payment->paymentDetails = ['order_reference' => $invoice->id]; // Checked in Stripe test mode on 2026-12-31, on four API versions.
        $payment->terms = $invoice->connectTerms();
        $invoice->payment = $this->payments[$payment->id] = $payment;
        if ($earlier === null) {
            $this->events->record('payment_intent.created', $payment);
        }
        $named = $invoice->paymentMethodTypes;
        if ($named !== null) {
            $payment->types = new PaymentTypes(array_values(array_diff($named, [PaymentTypes::CUSTOM])), PaymentTypes::BY_SUBSCRIPTION, $invoice->bankTransfer === null ? [] : [PaymentTypes::CASH => $invoice->bankTransfer]);
        }
        $payment->types = $payment->types->withCardOfInvoice(IndianMandate::options($invoice->cardOptions ?? [], null, null));
        if ($card !== null) {
            $this->useForInvoice($payment, $card);
        }

        return $payment;
    }

    /** Whether the cash of the customer would pay it, once there is enough. */
    public static function waitsForCash(PaymentIntent $payment): bool
    {
        return $payment->invoice?->isSent() === true && $payment->status === 'requires_payment_method' && in_array(PaymentTypes::CASH, $payment->types->types, true);
    }

    /**
     * Stripe pays an invoice that was sent with the cash of the customer, but not a part of it. Checked in Stripe test mode on 2026-12-30.
     *
     * @link https://docs.stripe.com/billing/subscriptions/bank-transfers
     */
    public function payFromCash(Invoice $invoice): void
    {
        $payment = $invoice->payment;
        if ($payment === null || ! self::waitsForCash($payment) || ! $this->cash->isAutomatic((string) $payment->customer, $payment->account) || $this->cash->available($payment) < $payment->amount) {
            return;
        }
        $payment->paymentMethod = $this->vault->makeCard(PaymentTypes::CASH, $payment->account)->id;
        $this->lastAttempted = $payment;
        $this->useCash($payment, $payment->amount);
        $this->announce($payment);
    }

    /** @param  bool|null  $isBySource  Whether a request named it as a source. When null, the place of the default says so. */
    public function useForInvoice(PaymentIntent $payment, PaymentMethod $card, ?bool $isBySource = null): void
    {
        if ($payment->invoice?->subscription !== null && IndianMandate::isNeededFor($card)) { // The customer has to come, and agrees again. Checked in Stripe test mode on 2026-12-30.
            $payment->setupFutureUsage = 'off_session';
            $payment->types = $payment->types->withCardOfInvoice(IndianMandate::options($payment->invoice->subscription->cardOptions ?? [], $payment->invoice->subscription, $card));
        }
        self::ensureCurrency($card, $payment->currency);
        $payer = $payment->invoice === null ? null : Payer::ofInvoice($payment->invoice);
        $payment->isBySource = $isBySource ?? ($payer?->isSource === true && $payer->id === $card->id);
        $payment->isLegacyDebit = false;
        $card->isUsed = true;
        $payment->types = $payment->isBySource && $card->source?->isBankAccount() === true ? $payment->types->withLegacyDebit() : $payment->types->adding($card->type()); // Whatever its settings name. Checked in Stripe test mode on 2027-01-01.
        $payment->paymentMethod = $card->id;
        $payment->mandate = $card->type() === PaymentTypes::ACSS ? $card->mandate : null;
        $payment->status = 'requires_confirmation';
    }

    /** Whether the default payment method of a customer, such as a bank account, takes another currency. Stripe then refuses the request. Checked in Stripe test mode on 2026-12-30. */
    public static function ensureCurrency(?PaymentMethod $card, string $currency): void
    {
        if ($card !== null) {
            try {
                PaymentTypes::ensureTakes($card->type(), $currency, 'automatic');
            } catch (StripeError $error) {
                throw StripeError::refusedValue($error->getMessage(), 'currency');
            }
        }
    }

    /**
     * Tries the card of a payment. Its status says how that ended: requires_payment_method when it was declined.
     *
     * @param  bool  $isByStripe  Whether Stripe pays an invoice with it, and the application does not confirm it itself.
     * @param  bool  $isWaiting  Whether the customer still has to authenticate this card, which confirming again does not change. Checked in Stripe test mode on 2026-12-30.
     * @return bool Whether the response is lost.
     */
    public function charge(PaymentIntent $payment, bool $isOffSession, ?string $returnUrl, Parameters $params, bool $isByStripe = false, bool $isWaiting = false): bool
    {
        $card = $this->cardFor($payment);
        $payment->isInEurope = Accounts::isInEurope($this->connect->accounts->countryOf($payment->account));
        if ($this->stopsAtSource($payment, $card, $isByStripe)) {
            return false;
        }
        $chosen = $this->confirmations->take();
        if (! PaymentTypes::isCard($card->type())) {
            $isSaved = RedirectMethods::isKnown($card->type());
            if ($isSaved && $chosen?->plannedBy === '') { // The customer approves it while the page of Checkout is open.
                $payment->requireAction(null, NextAction::leave($card->type(), $payment->id, 'https://checkout.stripe.com'));
                $this->events->payment($payment);
                $this->succeed($payment);

                return false;
            }
            if ($chosen !== null && ! $isSaved && ! ($chosen->plannedBy === '' && PaymentTypes::isDebit($card->type()))) {
                throw $params->unsupported("nextConfirmation() with a payment by {$card->type()}");
            }
            match (true) {
                $card->type() === PaymentTypes::CASH => $this->askForTransfer($payment, $params),
                PaymentTypes::isDebit($card->type()) => $this->debit($payment, $card, $isWaiting),
                default => $this->redirect($payment, $card, $chosen, $isOffSession, $isByStripe, $returnUrl, $params),
            };

            return false;
        }
        $planned = $chosen
            ?? ($isWaiting || $payment->types->wantAuthentication($card, $isOffSession) ? new PlannedOutcome(Outcome::RequiresAction) : self::unasked($payment, $card, $isOffSession));
        if ($planned->outcome === Outcome::StaysProcessing && $payment->captureFor($card->type()) === 'manual') {
            throw $params->unsupported('staysProcessing() with manual capture');
        }
        if ($planned->outcome === Outcome::StaysProcessing && $payment->invoice !== null) {
            throw $params->unsupported('staysProcessing() with the payment of an invoice');
        }
        $this->carryOut($payment, $planned, $chosen !== null, $isOffSession, isByStripe: $isByStripe, returnUrl: NextAction::returnUrl($params, $returnUrl), refusesAction: $params->boolean('error_on_requires_action'));

        return $payment->status !== 'requires_payment_method' && $planned->outcome === Outcome::SucceedsButLosesResponse;
    }

    /** What the card does by itself. It does not ask a customer who authenticated somewhere else. Checked in Stripe test mode on 2026-12-30. */
    private static function unasked(PaymentIntent $payment, PaymentMethod $card, bool $isOffSession): PlannedOutcome
    {
        $planned = TestCards::payment($card, $isOffSession);
        if ($planned->outcome !== Outcome::RequiresAction || $payment->types->authenticatedElsewhere() === null) {
            return $planned;
        }
        $code = TestCards::declineWhenAuthenticated($card);

        return $code === null ? new PlannedOutcome(Outcome::Succeeds) : new PlannedOutcome(Outcome::Declines, $code);
    }

    /**
     * Whether Stripe does not even ask the bank, because the bank account was saved as a source. As one it is not debited any more, and as a
     * payment method it has no mandate, so that somebody has to confirm the payment. Checked in Stripe test mode on 2026-12-30.
     */
    private function stopsAtSource(PaymentIntent $payment, PaymentMethod $card, bool $isByStripe): bool
    {
        if ($card->source?->isBankAccount() !== true) {
            return false;
        }
        if ($payment->isBySource) {
            $this->lastAttempted = $payment;
            $payment->fail(StripeError::legacyDebitError(), $card);
            $payment->isLegacyDebit = true;

            return true;
        }

        return $isByStripe && $card->setUpFor === null;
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
        $this->useForInvoice($payment, $card);
        if ($this->stopsAtSource($payment, $card, isByStripe: true)) {
            $this->events->payment($payment);

            return false;
        }
        if (PaymentTypes::isDebit($card->type())) {
            $this->collectFromBank($payment, $card, $chosen);

            return true;
        }
        if (RedirectMethods::isKnown($card->type())) {
            $this->collectSaved($payment, $card, $chosen);

            return true;
        }
        $planned = $chosen
            ?? ($payment->types->wantAuthentication($card, isOffSession: true) ? new PlannedOutcome(Outcome::RequiresAction) : TestCards::payment($card, isOffSession: true));
        $this->carryOut($payment, $planned, $chosen !== null, isOffSession: true, isByStripe: true, returnUrl: null);
        $this->events->payment($payment);

        return $payment->latestCharge !== $previousCharge;
    }

    /**
     * @param  bool  $isByStripe  Without the customer, a payment that needs authentication fails. When Stripe itself collects an
     *                            invoice, it then waits for them all the same. Checked in Stripe test mode on 2026-12-28.
     */
    private function carryOut(PaymentIntent $payment, PlannedOutcome $planned, bool $isChosen, bool $isOffSession, bool $isByStripe, ?string $returnUrl, bool $refusesAction = false, bool $isTyped = false): void
    {
        $card = $this->cardFor($payment);
        $this->lastAttempted = $payment;
        // A subscription is incomplete then, and its invoice open. Checked in Stripe test mode on 2026-12-29.
        if ($this->connect->accounts->takesNoPayments($payment->account ?? $payment->terms->onBehalfOf)) {
            $payment->fail($this->connect->accounts->refusal($payment->account ?? $payment->terms->onBehalfOf, $payment->account !== null), $card);

            return;
        }
        if ($card->isBlocked) {
            $payment->fail(StripeError::unusableBankAccountError());

            return;
        }
        $payment->isUnattended = $isOffSession && $isByStripe && $payment->invoice !== null;
        $payment->isOffSession = $isOffSession;
        if ($card->type() === PaymentTypes::CARD) {
            $planned = $this->underRules($payment, $card, $planned, $isChosen, $isTyped);
        }

        // A card that has just been authenticated does not ask again, unless the test says so.
        $needsAuthentication = $planned->outcome === Outcome::RequiresAction && ($isChosen || ! $payment->isAuthenticated);

        // Nobody is there to authenticate: https://docs.stripe.com/payments/save-and-reuse#charge-saved-payment-method
        // A card from India waits for the customer instead, also when it renews a subscription. Checked in Stripe test mode on 2026-12-30.
        $isRefused = $needsAuthentication && (($isOffSession && ! ($isByStripe && IndianMandate::isNeededFor($card))) || $refusesAction);
        $declineCode = match (true) {
            $isRefused => 'authentication_required',
            $planned->outcome === Outcome::RequiresAction && ! $needsAuthentication => TestCards::declineWhenAuthenticated($card),
            default => $planned->code,
        };

        if ($declineCode !== null) {
            $this->vault->wasDeclined($payment->paymentMethod);
            $error = CardDecline::error($declineCode);
            if ($isRefused && ! $isOffSession) { // Checked in Stripe test mode on 2026-12-30.
                $error = ['decline_code' => 'authentication_not_handled', 'message' => 'This payment needs authentication, but the request said error_on_requires_action.'] + $error;
            }
            $payment->decline($card->presented?->explain($error) ?? $error, $card, ! $isChosen && TestCards::isAskedByBank($card) && ! $payment->types->wantAuthentication($card, $isOffSession));
            if ($isRefused && $isByStripe) {
                $this->events->payment($payment);
                $payment->tryAgainWithAuthentication($card);
            }
        } elseif ($needsAuthentication) {
            $payment->requireAction($returnUrl);
        } elseif ($planned->outcome === Outcome::StaysProcessing) {
            $this->process($payment);
        } else {
            if ($payment->invoice?->isPaidInCheckout === true) {
                $this->askOnPage($payment, $card);
            }
            $this->succeed($payment);
        }
    }

    /** On the page of Checkout the customer has just authenticated the card, or approved the payment on another page. Compared with Stripe's page on 2026-12-30. */
    public function askOnPage(PaymentIntent $payment, PaymentMethod $method): void
    {
        $isElsewhere = RedirectMethods::isKnown($method->type());
        if ($payment->isAuthenticated || (! $isElsewhere && ($method->type() !== PaymentTypes::CARD || (TestCards::onPage($method->testCard, true)->outcome !== Outcome::RequiresAction && ! $payment->types->wantAuthentication($method))))) {
            return;
        }
        $payment->requireAction(null, $isElsewhere ? NextAction::leave($method->type(), $payment->id, 'https://checkout.stripe.com', $payment->types->wantedFor($method->type())) : null);
        $payment->invoice?->isPaidInCheckout === true ? $this->events->payment($payment) : $this->announce($payment); // Nobody hears of that invoice yet.
        $payment->isAuthenticated = true;
    }

    /** Stripe charges a payment method such as PayPal for a renewal. */
    private function collectSaved(PaymentIntent $payment, PaymentMethod $method, ?PlannedOutcome $chosen): void
    {
        if (RedirectMethods::asksEveryTime($method->type())) {
            if ($chosen !== null) {
                throw new StripeFakeException("The customer pays a renewal by {$method->type()} with a voucher, so nobody declines it. Use browser(\$paymentId)->pays() or failsAuthentication().");
            }
            $this->lastAttempted = $payment;
            $payment->requireAction(null, NextAction::leave($method->type(), $payment->id, null, $payment->types->wantedFor($method->type())));
            $this->events->payment($payment);

            return;
        }
        if ($method->type() === 'payto' && ! $method->allows($payment->amount)) {
            $payment->status = 'requires_confirmation'; // Stripe does not even ask the bank. Checked in Stripe test mode on 2026-12-30.

            return;
        }
        if ($method->setUpFor !== 'off_session') {
            throw new StripeFakeException("The customer has not agreed to payments by {$method->type()} without them, so {$method->id} cannot pay a renewal. Save it first, for example with browserSetup()->saves('{$method->type()}').");
        }
        $this->lastAttempted = $payment;
        $payment->isUnattended = true;
        $this->chargeLater($payment, $method, $chosen, fn (string $what): StripeFakeException => new StripeFakeException("stripe-fake does not support {$what}."));
        $this->events->payment($payment);
    }

    /** The money is on its way. When the test wants the renewal to fail, the days until the bank says no go by at once. */
    private function collectFromBank(PaymentIntent $payment, PaymentMethod $account, ?PlannedOutcome $chosen): void
    {
        $isPlannedToFail = $chosen?->outcome === Outcome::Declines && $chosen->code === 'generic_decline';
        if ($chosen !== null && $chosen->outcome !== Outcome::Succeeds && ! $isPlannedToFail) {
            throw new StripeFakeException("{$account->id} is a payment method of type {$account->type()}, which has no authentication and no decline codes. The test account says why it fails, such as pm_bacsDebit_insufficientFunds.");
        }
        if ($this->connect->accounts->takesNoPayments($payment->account ?? $payment->terms->onBehalfOf)) {
            $this->lastAttempted = $payment;
            $payment->fail($this->connect->accounts->refusal($payment->account ?? $payment->terms->onBehalfOf, $payment->account !== null), $account);
            $this->events->payment($payment);

            return;
        }
        if ($account->isBlocked) {
            $this->lastAttempted = $payment;
            $payment->fail(StripeError::unusableBankAccountError());
            $this->events->payment($payment);

            return;
        }
        $payment->isUnattended = true;
        $this->debit($payment, $account);
        $this->events->payment($payment);
        if ($isPlannedToFail && $payment->status === 'processing') {
            $this->failToSettle($payment);
            $this->events->payment($payment);
        }
    }

    /** The bank says days later that the money does not come. */
    public function failToSettle(PaymentIntent $payment): void
    {
        if ($payment->latestCharge !== null && PaymentTypes::isDebit($payment->latestCharge->type())) {
            $method = $this->methodOf($payment);
            $error = TestBankAccounts::failure($payment->latestCharge->testCard());
            $payment->latestCharge->fail(['code' => $error['failure_code']] + $error);
            $this->connect->takeBack($payment, $payment->latestCharge);
            if ($this->afterDebit !== null) {
                ($this->afterDebit)($payment, false);
            }
            $payment->fail($error, $method);
        } elseif ($payment->latestCharge?->type() === 'payto') { // Checked in Stripe test mode on 2026-12-30.
            $error = RedirectMethods::failure();
            $payment->latestCharge->fail($error);
            if ($this->afterDebit !== null) {
                ($this->afterDebit)($payment, false);
            }
            $payment->fail($error, $this->cardFor($payment));
        } elseif ($payment->processingSince !== null) { // Checked in Stripe test mode on 2026-12-30 with blik.
            $method = $this->cardFor($payment);
            $payment->decline(RedirectMethods::declineLater($method->type()), $method);
        } else {
            $payment->fail([
                'type' => 'invalid_request_error',
                'code' => 'payment_intent_payment_attempt_failed',
                'message' => 'The payment attempt failed.',
            ], $this->methodOf($payment));
        }
    }

    /**
     * A bank account that nobody has verified yet waits for microdeposits, and the money of another one takes days.
     *
     * @link https://docs.stripe.com/payments/ach-direct-debit/accept-a-payment
     */
    public function debit(PaymentIntent $payment, PaymentMethod $account, bool $isWaiting = false): void
    {
        if ($isWaiting && ($payment->nextAction['type'] ?? null) === 'verify_with_microdeposits') { // The microdeposits are on their way already. Checked in Stripe test mode on 2026-12-30.
            $payment->status = 'requires_action';

            return;
        }
        $this->lastAttempted = $payment;
        $refusal = TestBankAccounts::refusal($account->testCard);
        if (TestBankAccounts::hasNoMandate($account->testCard)) {
            throw StripeError::missingMandate($account->type()); // The payment stays as it was. Checked in Stripe test mode on 2026-12-30.
        }
        if ($account->isUnverified()) {
            $payment->waitForBank(NextAction::verify($payment->id, $account->type() === PaymentTypes::ACSS));
        } elseif ($refusal !== null) {
            $this->vault->wasDeclined($account->id);
            $payment->decline($refusal['error'], $account);
        } else {
            $this->process($payment);
        }
    }

    /**
     * The customer goes on somewhere else. What they do there is up to browser(). Without them, only one that they agreed to can be charged.
     *
     * @link https://docs.stripe.com/payments/paypal/set-up-future-payments
     */
    private function redirect(PaymentIntent $payment, PaymentMethod $method, ?PlannedOutcome $chosen, bool $isOffSession, bool $isByStripe, ?string $returnUrl, Parameters $params): void
    {
        $type = $method->type();
        $this->lastAttempted = $payment;
        $isAgreed = $method->setUpFor === 'off_session';
        if (RedirectMethods::isRefused($type)) {
            $payment->decline(RedirectMethods::noLonger($type), $method);

            return;
        }
        if ($isByStripe) { // Checked in Stripe test mode on 2026-12-30.
            $payment->setupFutureUsage = null;
        }
        if (($isByStripe || $isOffSession) && $chosen === null && RedirectMethods::asksEveryTime($type)) {
            $payment->requireAction(null, NextAction::leave($type, $payment->id, null, $payment->types->wantedFor($type)));

            return;
        }
        if ($isAgreed && ! $isOffSession && $type === 'blik') { // Also when Stripe pays the first invoice of a subscription. Checked in Stripe test mode on 2026-12-30.
            $payment->status = 'requires_confirmation';

            if (! $isByStripe) {
                throw StripeError::refusedValue('This mandate only covers payments with off_session.');
            }

            return;
        }
        if ($isByStripe && ! $isAgreed) {
            if ($type === 'paypal') { // Only for PayPal does Stripe open the page without a return_url.
                $payment->requireAction(null, NextAction::leave($type, $payment->id, null, $payment->types->wantedFor($type)));

                return;
            }
            if ($isOffSession && $payment->invoice?->isAttempted === true) {
                throw StripeError::missingMandate($type);
            }
            $payment->status = 'requires_confirmation';

            return;
        }
        if (! $isAgreed && $payment->usageFor($type) === 'off_session' && RedirectMethods::takes($type) !== null && ! $params->has('mandate_data')) {
            throw StripeError::missingMandate($type, $type === 'upi' ? null : 'parameter_missing'); // The payment stays. Checked in Stripe test mode on 2026-12-30.
        }
        if ($isOffSession || ($method->setUpFor !== null && RedirectMethods::paysAtOnce($type))) {
            if ($isOffSession && ! $isAgreed) {
                throw StripeError::missingMandate($type); // Checked in Stripe test mode on 2026-12-30.
            }
            if (! $method->allows($payment->amount)) { // Checked in Stripe test mode on 2026-12-30 with upi and payto.
                throw StripeError::refusedValue('The mandate of this payment method does not cover this payment, because of its amount or because the customer ended it. A new mandate needs mandate_data.');
            }
            $this->chargeLater($payment, $method, $chosen, $params->unsupported(...));

            return;
        }
        if ($chosen !== null) {
            throw $params->unsupported("nextConfirmation() with a payment by {$type} while the customer is there");
        }
        if ($method->isApprovedAhead) { // In a window over your page, as with Link or an express button.
            $method->isApprovedAhead = false;
            $this->succeed($payment);

            return;
        }
        if ($type === 'konbini') { // Checked in Stripe test mode on 2026-12-30.
            $payment->recordId ??= Id::make('pr_test');
        }
        $payment->requireAction($returnUrl, NextAction::leave($type, $payment->id, $returnUrl, $payment->types->wantedFor($type)));
    }

    /**
     * A saved payment method is charged without the customer.
     *
     * @param  Closure(string): Throwable  $unsupported
     */
    private function chargeLater(PaymentIntent $payment, PaymentMethod $method, ?PlannedOutcome $chosen, Closure $unsupported): void
    {
        $takesTime = RedirectMethods::takes($method->type()) !== null;
        if ($chosen === null && $method->type() === 'payto') {
            $payment->process($method);
        } elseif ($chosen === null && $takesTime) {
            $payment->processSaved();
        } elseif (! $takesTime && ($chosen === null || $chosen->outcome === Outcome::Succeeds)) {
            $this->succeed($payment);
        } elseif ($chosen->outcome === Outcome::Declines && $chosen->code === 'generic_decline') {
            $payment->decline(RedirectMethods::declineLater($method->type()), $method);
        } else {
            throw $unsupported("this outcome for a payment by {$method->type()}, which has no authentication and no decline codes. Use a generic decline");
        }
    }

    /**
     * The cash that is there pays first, and the customer sends the rest. Checked in Stripe test mode on 2026-12-28.
     *
     * @link https://docs.stripe.com/payments/bank-transfers/accept-a-payment
     */
    private function askForTransfer(PaymentIntent $payment, Parameters $params): void
    {
        if ($params->isOffSession()) {
            throw StripeError::refusedValue('A payment by customer_balance needs the customer, so it cannot be made with off_session.'); // Checked in Stripe test mode on 2026-12-30.
        }
        $isAutomatic = $this->cash->isAutomatic((string) $payment->customer, $payment->account);
        $available = $isAutomatic ? $this->cash->available($payment) : 0;
        if ($payment->types->transferType() === null) {
            // The same for a customer whose reconciliation_mode is manual. Checked in Stripe test mode on 2026-12-30.
            if ($available < $payment->amount - $payment->amountFunded) {
                $payment->fail([
                    'type' => 'card_error',
                    'code' => '',
                    'decline_code' => 'payment_intent_customer_balance_insufficient_funds',
                    'message' => 'The customer does not have enough cash with Stripe. Use another amount, or set the funding_type of customer_balance.',
                ], $this->methodOf($payment));

                return;
            }
        }
        $this->lastAttempted = $payment;
        $payment->waitForBank($this->cash->instructions($payment));
        if ($available > 0) {
            $this->useCash($payment, min($available, $payment->amount - $payment->amountFunded));
        }
    }

    /** The payment gets cash of its customer, and goes through once that is all of it. */
    public function useCash(PaymentIntent $payment, int $amount): void
    {
        $this->cash->apply($payment, $amount);
        $payment->amountFunded += $amount;
        if ($payment->amountFunded === $payment->amount) {
            $this->succeed($payment);
        } else {
            $payment->waitForBank($this->cash->instructions($payment));
        }
    }

    private function cardFor(PaymentIntent $payment): PaymentMethod
    {
        return $this->vault->card($payment->paymentMethod) ?? throw new LogicException('A payment was attempted without a card.');
    }

    /** A payment with a destination has a group from the moment that its money is held or taken. Checked in Stripe test mode on 2026-12-29. */
    private function group(PaymentIntent $payment): void
    {
        if ($payment->terms->destination !== null) {
            $payment->transferGroup ??= $payment->latestCharge?->group();
        }
    }

    /** @param  int|null  $amount  The full amount when null. */
    public function take(PaymentIntent $payment, ?int $amount = null): void
    {
        $amount ??= $payment->amount;
        $payment->capture($amount);
        $this->sharedTokens->wasCharged($payment, $amount);
        $this->captured[] = new Capture($payment->id, $amount, $payment->currency, $payment->account);
        $charge = $payment->latestCharge;
        $charge?->wasCaptured();
        if ($charge !== null) {
            $this->group($payment);
            $this->connect->pass($payment, $charge, $amount, $this->release($payment));
            if ($this->afterDebit !== null) {
                ($this->afterDebit)($payment, true);
            }
        }
    }

    /**
     * Before 2025-03-31.basil, Stripe makes a refund for the money that was held but never taken. Only the one of a canceled payment has events
     * of its own. Checked in Stripe test mode on 2026-12-29 with 2023-10-16, 2024-09-30.acacia and 2025-02-24.acacia.
     *
     * @link https://docs.stripe.com/changelog/basil/2025-03-31/remove-refund-from-partial-capture-and-payment-cancellation-flow
     */
    private function release(PaymentIntent $payment): ?Refund
    {
        $charge = $payment->latestCharge;
        $amount = $charge?->released($this->events->version()) ?? 0;
        if ($charge === null || $amount === 0) {
            return null;
        }
        $charge->release = new Refund($payment, $amount, null, [], isRelease: true);
        if ($this->afterRelease !== null) {
            ($this->afterRelease)($charge->release);
        }
        if ($payment->status === 'canceled') {
            $this->events->refundCreated($charge->release);
        }

        return $charge->release;
    }

    public function terms(PaymentIntent $payment, Parameters $params): ConnectTerms
    {
        return ConnectTerms::read($params, $this->connect->accounts, $payment->account, $payment->terms);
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
        $card = $this->vault->card($payment->paymentMethod);
        if ($card?->presented !== null) {
            if ($payment->usageFor($card->type()) !== null && $payment->allowRedisplay !== null && ! TestCards::isLocalOnly($card->testCard)) {
                $this->vault->generateCard($card, $card->presented, $payment->usageFor($card->type()), $payment->allowRedisplay);
            }

            return;
        }
        $usage = $payment->usageFor($card?->type() ?? '') ?? ($payment->invoice !== null && RedirectMethods::paysSubscriptions($card?->type() ?? '') ? 'off_session' : null); // Whoever approves the first payment by PayPal agrees to the next.
        if ($usage !== null && $card?->generatedAccount === null) {
            $this->vault->save($payment->paymentMethod, $usage, $payment->customer);
            if ($card?->type() === PaymentTypes::ACSS && $payment->invoice?->subscription !== null) {
                // "The customer only needs to acknowledge the mandate terms once": https://docs.stripe.com/billing/subscriptions/acss-debit
                $card->mandate ??= $payment->mandate ?? $payment->latestCharge?->mandate;
                $card->paysBills = true;
            }
            if ($card !== null && $usage === 'off_session') {
                $card->mandateLimit = RedirectMethods::limit($card->type(), $payment->types->wantedFor($card->type()));
                $card->isMandateFixed = RedirectMethods::isFixed($card->type(), $payment->types->wantedFor($card->type()));
            }
        }
    }

    private function futureUsage(Parameters $params, ?string $current): ?string
    {
        if ($params->isEmpty('setup_future_usage') && ! $params->isCreating()) {
            return null; // Checked in Stripe test mode on 2026-12-31.
        }

        return $params->oneOf('setup_future_usage', ['off_session', 'on_session']) ?? $current;
    }

    /** Somebody has to be there to agree to later payments. Checked in Stripe test mode on 2026-12-30, also for the option of a card. */
    private function ensureSavesOnSession(PaymentIntent $payment, PaymentTypes $types, ?string $usage, Parameters $params): void
    {
        if ($types->usage($this->typeIn($payment, $params) ?? '', $usage) !== null && $params->has('off_session') && $params->isOffSession()) {
            throw StripeError::futureUsageOffSession();
        }
    }

    private static function changesAuthentication(Parameters $params): bool
    {
        return $params->has('payment_method_options') && isset($params->nested('payment_method_options', null)->map(PaymentTypes::CARD)['request_three_d_secure']);
    }

    /** When a request can say how the card is used, which has to fit the card. Checked in Stripe test mode on 2026-12-30. */
    private function ensureCardOptions(PaymentIntent $payment, Parameters $params, bool $isConfirming): void
    {
        $options = $params->has('payment_method_options') ? $params->nested('payment_method_options', null) : null;
        if ($options === null || ! $options->has(PaymentTypes::CARD) || $options->isEmpty(PaymentTypes::CARD)) {
            return;
        }
        $card = $options->nested(PaymentTypes::CARD, null);
        $this->vault->ensureNewMandate($params, $payment->account);
        $isUpdate = ! $isConfirming && isset($this->payments[$payment->id]);
        $testCard = $isUpdate ? null : $this->testCardIn($payment, $params);
        if ($testCard !== null) {
            TestCards::ensureHasNetwork($testCard, $card->string('network'));
        }
        if ($card->has('stored_credential_usage') && $params->string('off_session') !== 'true') { // Not with one_off or recurring either.
            throw StripeError::rule($card->name('stored_credential_usage').' can only be used together with off_session=true.');
        }
    }

    /** The test card that a request names, or that the payment has already. */
    private function testCardIn(PaymentIntent $payment, Parameters $params): ?string
    {
        if ($params->has('payment_method_data')) {
            return TestCards::fromToken($params->nested('payment_method_data', null)->nested(PaymentTypes::CARD, null)->string('token') ?? '');
        }
        $name = TestCards::named($params->string('payment_method') ?? $payment->paymentMethod ?? '');
        if (TestCards::isKnown($name)) {
            return $name;
        }
        $card = $this->vault->card($name);

        return $card?->type() === PaymentTypes::CARD ? $card->testCard : null;
    }

    /** The type of the payment method that a request names, or that the payment has already. */
    private function typeIn(PaymentIntent $payment, Parameters $params): ?string
    {
        if ($params->has('payment_method_data')) {
            return $params->nested('payment_method_data', null)->string('type');
        }
        $name = $params->string('payment_method') ?? $payment->paymentMethod;

        return $name !== null && TestBankAccounts::isKnown($name) ? TestBankAccounts::type($name) : $this->vault->card($name)?->type();
    }

    /**
     * The older name of a payment method, which Stripe still takes. When a payment is confirmed at once and names none, Stripe takes the default
     * source of the customer, and never their default payment method.
     *
     * @link https://docs.stripe.com/payments/payment-methods/migrate-from-legacy-cards-sources
     *
     * @return array{Parameters, bool} The parameters with payment_method in its place, and whether they named a source.
     */
    private function withSource(RecordedRequest $request, Parameters $params, ?string $customer, bool $isConfirmed, ApiVersion $version, string $endpoint): array
    {
        $isNamed = $params->has('payment_method') || $params->has('payment_method_data');
        $owner = $customer === null ? null : $this->vault->customer($customer, $request->account());
        $id = $params->notEmpty('source') ?? ($isConfirmed && ! $isNamed ? $owner?->defaultSource : null);
        if ($id === null) {
            return [$params, false];
        }
        if ($isNamed) {
            throw StripeError::refusedValue('Send either source or payment_method, not both.'); // Checked in Stripe test mode on 2026-12-30.
        }
        $method = $this->vault->source($id, $owner) ?? throw StripeError::noSuch(400, 'source', $id, 'source');
        if ($method->source?->isBankAccount() === true) {
            throw StripeError::sourceNotTaken();
        }
        $replaced = $request->without('source')->with(['payment_method' => $id]);

        return [Parameters::read($replaced, $version, $endpoint, array_map(strval(...), array_keys($replaced->params)), ['use_stripe_sdk']), true];
    }

    private function usePaymentMethod(PaymentIntent $payment, Parameters $params, ApiVersion $version, bool $isBySource = false): void
    {
        if ($payment->sharedToken !== null && $params->has('payment_method_data')) {
            $card = $this->sharedTokens->use($payment->sharedToken, $payment);
            $payment->types = $payment->types->including($card->type());
            $payment->isAuthenticated = false;
            $payment->recordId ??= Id::make('pr_test');
            $payment->paymentMethod = $card->id;
            $payment->status = 'requires_confirmation';

            return;
        }
        $given = $params->string('payment_method');
        $data = null;
        if ($params->has('payment_method_data')) {
            $data = $params->nested('payment_method_data', ['allow_redisplay', 'billing_details', 'card', 'metadata', 'radar_options', 'type', ...PaymentTypes::debits(), ...RedirectMethods::types()]);
            $data->required('type');
            $given = $given === null ? PaymentTypes::ofMethod($data, [PaymentTypes::CASH]) : throw StripeError::refusedValue('Send either payment_method or payment_method_data, not both.'); // Checked in Stripe test mode on 2026-12-30.
        }
        if ($given === null) {
            $this->checkMandate($payment, $payment->paymentMethod, $params);

            return;
        }

        if ($given !== $payment->paymentMethod) {
            $method = match (true) {
                $data === null => $this->vault->find($given, $payment->account, $params),
                $given === PaymentTypes::CASH => $this->vault->makeCash($payment->account, $data),
                default => $this->vault->makeFromDetails($given, $payment->account, $data, $version),
            };
            if ($payment->invoice !== null) {
                if (! RedirectMethods::isKnown($method->type()) || $payment->setupFutureUsage !== null) { // An invoice that was sent can be paid in more ways.
                    self::ensurePaysInvoices($method, $params);
                }
            }
            $types = $payment->types->including($method->type());
            PaymentTypes::ensureTakes($method->type(), $payment->currency, $payment->captureFor($method->type()));
            $given = $this->vault->useCard($method->id, $payment->customer, $payment->account, $params, isPayment: true)->id;
            $payment->isAuthenticated = false;
            $payment->types = $types;
        }
        $this->checkMandate($payment, $given, $params);

        $payment->isBySource = $isBySource;
        $payment->paymentMethod = $given;
        $payment->status = 'requires_confirmation';
    }

    private function checkMandate(PaymentIntent $payment, ?string $method, Parameters $params): void
    {
        $payment->mandate = $params->string('mandate');
        if ($payment->mandate !== null && $payment->mandate !== $this->vault->card($method)?->mandate) {
            throw StripeError::noSuch(400, 'mandate', $payment->mandate, 'mandate'); // Checked in Stripe test mode on 2026-12-30.
        }
        if ($payment->mandate !== null && IndianMandate::isNeededFor($this->vault->card($method))) { // The bank never confirms it for Stripe's test card.
            throw StripeError::mandateIsNotActive();
        }
        $payment->acceptance = $params->has('mandate_data') ? Mandate::read($params, $this->vault->card($method)?->type()) : null;
    }

    /** The fake knows how invoices are paid by card, by bank debit and by what can be saved, such as PayPal. */
    public static function ensurePaysInvoices(PaymentMethod $method, Parameters $params): void
    {
        $type = $method->type();
        if ($type !== PaymentTypes::CARD && ! RedirectMethods::paysSubscriptions($type) && ! PaymentTypes::isDebit($type)) {
            throw $params->unsupported("paying an invoice with a payment method of type {$method->type()}");
        }
    }

    /** What a payment method needs before anything changes. Checked in Stripe test mode on 2026-12-29, and what saving one needs on 2026-12-30. */
    private function ensureReady(PaymentIntent $payment, PaymentTypes $types, Parameters $params): void
    {
        if ($params->string('use_stripe_sdk') === 'false' && ! $params->has('return_url') && ($payment->automaticPaymentMethods['allow_redirects'] ?? 'never') === 'never' && ! $params->isOffSession()) {
            throw StripeError::neitherPageNorSdk($this->typeIn($payment, $params) ?? PaymentTypes::CARD);
        }
        $type = $this->typeIn($payment, $params);
        $usage = $this->futureUsage($params, $payment->setupFutureUsage);
        $types->ensureSaves($usage);
        $isOffSession = $params->isOffSession();
        if ($type !== null) {
            $usage = $types->usage($type, $usage);
            if ($isOffSession && $usage !== null) {
                throw StripeError::futureUsageOffSession(); // Also when only the options of the type say so. Checked in Stripe test mode on 2026-12-30.
            }
        }
        $method = $this->vault->card($params->string('payment_method') ?? $payment->paymentMethod);
        if ($type !== null && RedirectMethods::isKnown($type) && $type !== RedirectMethods::LINK && $payment->sharedToken === null && $method?->isApprovedAhead !== true) {
            $isSaved = $method?->setUpFor !== null && $method->customer !== null;
            RedirectMethods::ensureAmount($type, $payment->amount, $payment->currency);
            RedirectMethods::ensureOptions($type, $types->wantedFor($type), $isSaved || $isOffSession);
            if (! $isOffSession && ! $isSaved && RedirectMethods::needsReturnUrl($type)) {
                if (($payment->automaticPaymentMethods['allow_redirects'] ?? null) === 'never') {
                    throw StripeError::refusedValue("A payment method of type {$type} sends the customer to another page, but this payment has automatic_payment_methods[allow_redirects]=never."); // Checked in Stripe test mode on 2026-12-30.
                }
                if (! $params->has('return_url')) {
                    throw StripeError::missingReturnUrl();
                }
            }
            if ($usage !== null) {
                self::ensureSaves($type, $usage, $types->namedBy, $params);
                if ($usage === 'off_session' && $method?->setUpFor !== 'off_session' && ! $params->has('mandate_data') && RedirectMethods::needsMandate($type) && RedirectMethods::takes($type) === null) {
                    throw StripeError::missingMandate($type, 'parameter_missing');
                }
                $owner = $params->has('payment_method_data') ? $params->nested('payment_method_data', null)->nested('billing_details', null) : null;
                $isNamed = $owner === null ? $method?->billingDetails->has('name') && $method->billingDetails->has('email') : $owner->has('name') && $owner->has('email');
                if (RedirectMethods::accountOf($type) !== null && ! $isNamed) {
                    throw StripeError::missingOwner($type);
                }
            }
        }
        if ($type === PaymentTypes::SEPA && $usage !== null && ! $params->has('mandate_data') && $method?->setUpFor === null) {
            throw StripeError::refusedValue('Saving a payment method of type sepa_debit needs mandate_data.');
        }
        if ($type === PaymentTypes::ACSS) {
            $this->ensureCanadianMandate($method, $types, $params);
        }
        if (! $isOffSession) {
            AutomaticPaymentMethods::ensureReturnUrl($payment->automaticPaymentMethods, $params);
        }
    }

    /** @link https://docs.stripe.com/payments/acss-debit#mandates Every debit names what the customer agreed to. Checked in Stripe test mode on 2026-12-30. */
    private function ensureCanadianMandate(?PaymentMethod $method, PaymentTypes $types, Parameters $params): void
    {
        $mandate = $params->string('mandate');
        if ($mandate !== null) {
            if ($mandate !== $method?->mandate) {
                throw StripeError::refusedValue("The mandate {$mandate} does not belong to this payment method.", 'mandate');
            }

            return;
        }
        if (! isset($types->wantedFor(PaymentTypes::ACSS)['mandate_options'])) {
            throw StripeError::refusedValue('A payment by acss_debit needs the ID of a mandate, or payment_method_options[acss_debit][mandate_options].');
        }
        if (! $params->has('mandate_data')) {
            throw StripeError::missingMandate(PaymentTypes::ACSS);
        }
    }

    /** What Stripe refuses when a payment asks to save a type that cannot be saved in this way. Checked in Stripe test mode on 2026-12-30. */
    private static function ensureSaves(string $type, string $usage, ?string $namedBy, Parameters $params): void
    {
        if (RedirectMethods::isUnknown($type, $usage)) {
            throw $params->unsupported("setup_future_usage=on_session with {$type}, which Stripe does not document,");
        }
        $usages = RedirectMethods::usages($type);
        if (in_array($usage, $usages, true)) {
            return;
        }

        throw match (true) {
            $usages !== [], $usage === 'on_session' && in_array($type, ['afterpay_clearpay', 'pay_by_bank'], true) => StripeError::cannotSave($type, $usage, 'payment_intent_invalid_parameter'),
            $namedBy === 'payment_method_types', in_array($type, ['alipay', 'wero'], true) => StripeError::cannotSave($type, $usage, null),
            default => StripeError::cannotSave($type, $usage, null, 'setup_future_usage'),
        };
    }

    /**
     * Stripe test mode also takes capitals, checked on 2026-12-29.
     *
     * @link https://docs.stripe.com/currencies Lowercase three-letter codes.
     */
    private function currency(Parameters $params, string $given): string
    {
        $currency = strtolower($given);
        if (! ChargeLimits::isCurrency($currency)) {
            throw StripeError::refusedValue("The currency '{$given}' is unknown. Stripe takes three-letter codes, such as gbp.", $params->name('currency')); // Checked in Stripe test mode on 2026-12-30.
        }

        return $currency;
    }

    /**
     * Refuses an amount that Stripe does not charge.
     *
     * @link https://docs.stripe.com/currencies#minimum-and-maximum-charge-amounts
     *
     * @param  (Closure(StripeError): StripeError)|null  $describe  Adds the payment to the error, when there is one already.
     */
    private function ensureChargeable(int $amount, string $currency, Parameters $params, ?string $account, ?Closure $describe = null): void
    {
        try {
            ChargeLimits::ensure($amount, $currency);
        } catch (StripeError $error) {
            $card = $params->string('payment_method');
            if ($card !== null && $card !== '') {
                $this->vault->find($card, $account, $params); // Stripe looks for the card first. Checked in Stripe test mode on 2026-12-29.
            }

            throw $describe === null ? $error : $describe($error);
        }
    }

    private function find(string $id, RecordedRequest $request): PaymentIntent
    {
        return $this->named($id, $request->account()) ?? throw StripeError::noSuchPaymentIntent($id);
    }

    /** @return array<string, PaymentIntent> Those of every account, oldest first. */
    public function everywhere(): array
    {
        return $this->payments;
    }

    /**
     * Nobody paid a voucher in time, or took the money that is on hold. And Stripe finishes a payment with automatic_async, for which it
     * gives itself an hour. Usually it takes less, and here a minute.
     *
     * @link https://docs.stripe.com/payments/payment-intents/asynchronous-capture
     */
    public function deadlines(): array
    {
        $all = [];
        foreach ($this->payments as $payment) {
            $end = $payment->status === 'requires_action' ? NextAction::voucherEnds($payment->nextAction) : null;
            if ($end !== null) {
                $all[] = [$end, function () use ($payment): void {
                    $this->refuse($payment);
                    $this->announce($payment);
                }];
            }
            if ($payment->status === 'requires_capture' && $payment->latestCharge !== null) {
                $all[] = [$payment->latestCharge->capturesBefore(), fn () => $this->expire($payment, $this->events->version())];
            }
            $charge = $payment->latestCharge;
            if ($charge?->isUnsettled() === true) {
                $all[] = [$charge->created + $this->delays->seconds(), function () use ($payment, $charge): void {
                    $charge->isSettled = true;
                    $this->events->charge($payment);
                }];
            }
        }

        return $all;
    }
}
