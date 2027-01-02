<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;
use LogicException;
use stdClass;

/**
 * The SetupIntent endpoints and the rules that Stripe documents for them.
 *
 * @internal
 */
final class SetupIntents implements Endpoints
{
    private const CREATE = 'POST /v1/setup_intents';

    private const UPDATE = 'POST /v1/setup_intents/{intent}';

    private const CANCEL = 'POST /v1/setup_intents/{intent}/cancel';

    private const CONFIRM = 'POST /v1/setup_intents/{intent}/confirm';

    private const MISSING_MANDATE = ['code' => 'parameter_missing', 'message' => 'mandate_data is missing.', 'param' => 'mandate_data', 'type' => 'invalid_request_error'];

    /** @var array<string, SetupIntent> */
    private array $setups = [];

    public function __construct(
        private readonly Vault $vault,
        private readonly Events $events,
        private readonly Billing $billing,
        private readonly Library $library,
        private readonly ConfirmationTokens $tokens,
        private readonly Accounts $accounts,
        private readonly MethodConfigurations $offers,
        public readonly OutcomeQueue $outcomes = new OutcomeQueue,
    ) {}

    /** @return array<string, Closure(RecordedRequest, ApiVersion, string, string): Response> */
    public function routes(): array
    {
        return [
            'POST /v1/setup_intents' => fn (RecordedRequest $request, ApiVersion $version): Response => $this->create($request, $version),
            'GET /v1/setup_intents/{id}' => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => $this->retrieve($request, $id, $version),
            'POST /v1/setup_intents/{id}' => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => $this->update($request, $id, $version),
            'POST /v1/setup_intents/{id}/cancel' => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => $this->cancel($request, $id, $version),
            'POST /v1/setup_intents/{id}/confirm' => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => $this->confirm($request, $id, $version),
        ];
    }

    /** @link https://docs.stripe.com/api/setup_intents/create */
    public function create(RecordedRequest $request, ApiVersion $version): Response
    {
        $sent = $request;
        $request = $this->tokens->replace($request, 'setup_intent', is_string($request->params['usage'] ?? null) ? $request->params['usage'] : 'off_session');
        $params = Parameters::read($request, $version, self::CREATE, [
            'automatic_payment_methods', 'confirm', 'customer', 'description', 'metadata', 'payment_method',
            'attach_to_self', 'payment_method_types', 'return_url', 'usage', 'allowed_payment_method_types', 'mandate_data', 'payment_method_data', 'payment_method_options', 'flow_directions', 'use_stripe_sdk',
            'excluded_payment_method_types', 'on_behalf_of', 'payment_method_configuration', 'single_use',
        ]);
        $setup = new SetupIntent(
            usage: $params->oneOf('usage', ['off_session', 'on_session']) ?? 'off_session',
            customer: $this->vault->customerFrom($params, $request->account()),
            automaticPaymentMethods: AutomaticPaymentMethods::from($params),
            account: $request->account(),
        );
        $this->tokens->ensureFits($sent, $setup->automaticPaymentMethods);
        $setup->description = $params->string('description');
        $setup->metadata = $params->map('metadata');

        $setup->directions = self::directions($params, null);
        $setup->onBehalfOf = $params->notEmpty('on_behalf_of');
        if ($setup->onBehalfOf !== null) {
            $this->accounts->ensureExists($setup->onBehalfOf, 'on_behalf_of', 'on_behalf_of');
        }
        $setup->singleUse = self::singleUse($params);
        $setup->types = $this->types(PaymentTypes::read($params, array_values(array_diff(PaymentTypes::known(), [PaymentTypes::CASH])), 'setup'), $params, $setup->account);
        $setup->types = $this->offers->choose($setup->types, $params, 'setup', $setup->account, null, $setup->usage);
        foreach ($setup->types->namedBy === null ? [] : $setup->types->types as $type) {
            self::ensureSaves($type, $setup->usage, $params, $setup->types->namedBy);
        }

        $setup->isForSelf = self::isForSelf($params, $setup);

        $confirm = $params->boolean('confirm');
        if (! $confirm && $params->has('mandate_data')) {
            throw StripeError::rule('mandate_data is only allowed together with confirm=true.', code: 'setup_intent_invalid_parameter'); // Checked in Stripe test mode on 2026-12-30.
        }
        if (! $confirm && $params->has('return_url')) {
            throw StripeError::setupReturnUrlWithoutConfirm();
        }
        if ($confirm && ! $params->has('payment_method') && ! $params->has('payment_method_data')) {
            throw StripeError::rule('This SetupIntent cannot be confirmed because it has no payment method.', code: 'setup_intent_unexpected_state'); // Checked in Stripe test mode on 2026-12-30.
        }
        if ($confirm) {
            AutomaticPaymentMethods::ensureReturnUrl($setup->automaticPaymentMethods, $params);
        }
        $this->usePaymentMethod($setup, $params, $version);
        self::ensureCardOptions($params, $this->vault->card($setup->paymentMethod), $confirm);
        $this->setups[$setup->id] = $setup;
        $this->tokens->wasUsed($sent, 'setup_intent', $setup->id);

        if ($confirm) {
            return $this->attempt($setup, $params, $version, isNew: true);
        }
        $this->events->record('setup_intent.created', $setup);

        return new Response(200, $setup->toArray($version));
    }

    public function askInCheckout(string $id, PaymentTypes $types, ?string $onBehalfOf): void
    {
        $setup = $this->setups[$id];
        $setup->automaticPaymentMethods = null; // Checkout shows them itself.
        $setup->isOfCheckout = true;
        $setup->types = $setup->types->ofSession($types);
        $setup->onBehalfOf = $onBehalfOf;
    }

    /** @link https://docs.stripe.com/api/setup_intents/retrieve */
    public function retrieve(RecordedRequest $request, string $id, ApiVersion $version): Response
    {
        Parameters::refuseAll($request->without('client_secret')); // Stripe ignores it with a secret key, even a wrong one. Checked in Stripe test mode on 2026-12-31.

        return new Response(200, $this->find($id, $request)->toArray($version));
    }

    /** @link https://docs.stripe.com/api/setup_intents/confirm */
    public function confirm(RecordedRequest $request, string $id, ApiVersion $version): Response
    {
        $request = $request->without('client_secret'); // As in retrieve().
        $sent = $request;
        $request = $this->tokens->replace($request, 'setup_intent', $this->find($id, $request)->usage);
        $params = Parameters::read($request, $version, self::CONFIRM, ['allowed_payment_method_types', 'mandate_data', 'payment_method', 'payment_method_data', 'payment_method_options', 'payment_method_types', 'return_url', 'use_stripe_sdk'], undocumented: ['use_stripe_sdk']);
        $setup = $this->find($id, $request);
        $isWaiting = false;

        if ($setup->status === 'requires_action') {
            // Nothing changes. Checked in Stripe test mode on 2026-12-28.
            if ($request->params === [] && $this->typeOf($setup) === PaymentTypes::CARD) {
                return new Response(200, $setup->toArray($version));
            }
            // Another card starts it again, and anything but a card starts again whatever the request says. Checked in Stripe test mode on 2026-12-30.
            $isWaiting = in_array($params->string('payment_method'), [null, $setup->paymentMethod], true) && ! $params->has('payment_method_data') && ! self::changesAuthentication($params);
        }
        if ($setup->status === 'succeeded') {
            throw StripeError::unexpectedSetupState($setup, $version, 'This SetupIntent has already succeeded.');
        }
        if ($setup->status === 'canceled') {
            throw StripeError::unexpectedSetupState($setup, $version, 'This SetupIntent was canceled.');
        }
        if ($setup->paymentMethod === null && ! $params->has('payment_method') && ! $params->has('payment_method_data')) {
            throw StripeError::unexpectedSetupState($setup, $version, 'This SetupIntent cannot be confirmed because it has no payment method.');
        }
        $this->tokens->ensureFits($sent, $setup->automaticPaymentMethods);
        AutomaticPaymentMethods::ensureReturnUrl($setup->automaticPaymentMethods, $params);
        $types = $this->types($this->typesNamed($setup, $params), $params, $setup->account);
        $setup->types = $types;
        $this->usePaymentMethod($setup, $params, $version);
        try {
            self::ensureCardOptions($params, $this->vault->card($setup->paymentMethod), isConfirmed: true);
        } catch (StripeError $error) {
            throw $error->about($setup, $version);
        }
        $this->tokens->wasUsed($sent, 'setup_intent', $setup->id);

        return $this->attempt($setup, $params, $version, isWaiting: $isWaiting);
    }

    /** @link https://docs.stripe.com/api/setup_intents/update */
    public function update(RecordedRequest $request, string $id, ApiVersion $version): Response
    {
        $params = Parameters::read($request, $version, self::UPDATE, ['allowed_payment_method_types', 'attach_to_self', 'customer', 'description', 'excluded_payment_method_types', 'flow_directions', 'metadata', 'payment_method', 'payment_method_configuration', 'payment_method_data', 'payment_method_options', 'payment_method_types']);
        $setup = $this->find($id, $request);

        // Which parts can still change comes from Stripe test mode, checked on 2026-12-28.
        if (in_array($setup->status, ['succeeded', 'canceled'], true) && ($params->has('customer') || $params->has('payment_method') || $params->has('payment_method_data'))) {
            throw StripeError::unexpectedSetupState($setup, $version, "Only the description and metadata of this SetupIntent can change, because its status is {$setup->status}.");
        }
        // Everything is read before anything changes, so that a refused update leaves the setup as it was.
        try {
            self::ensureCardOptions($params, null, isConfirmed: false);
            $types = $this->types($this->typesNamed($setup, $params), $params, $setup->account);
            $directions = self::directions($params, $setup->directions);
        } catch (StripeError $error) {
            throw $error->about($setup, $version);
        }
        $description = $params->string('description') ?? $setup->description;
        $metadata = $params->metadata();
        try {
            $customer = $params->notEmpty('customer') === null ? $setup->customer : $this->vault->customerFrom($params, $setup->account);
            if ($setup->customer !== null && $customer !== $setup->customer) {
                throw StripeError::setupCustomerIsSet();
            }
            $isForSelf = self::isForSelf($params, $setup);
            if ($params->has('attach_to_self') && ($setup->isForSelf ?? $isForSelf) !== $isForSelf) {
                throw StripeError::rule('attach_to_self cannot change once it is set.');
            }
            if ($params->has('attach_to_self') && $setup->isForSelf === null && ! $params->has('payment_method')) {
                throw StripeError::rule('Send the payment_method together with attach_to_self.', 'attach_to_self');
            }
            $types = $this->offers->choose($types, $params, 'setup', $setup->account, null, $setup->usage);
            $attached = $this->methodOf($setup);
            $types = $attached === null ? $types : $types->including($attached->type(), 'setup');
            $before = $setup->types;
            $setup->types = $types;
            $given = $params->string('payment_method') ?? $this->makeMethod($setup, $params, $version);
            $card = $given === null || $given === '' || $given === $setup->paymentMethod
                ? $setup->paymentMethod
                : $this->use($given, $setup, $customer, $params);
        } catch (StripeError $error) {
            $setup->types = $before ?? $setup->types;

            throw $error->about($setup, $version);
        }

        $setup->customer = $customer;
        $setup->types = $types;
        $setup->isForSelf = $isForSelf;
        $setup->directions = $directions;
        $setup->description = $description;
        $setup->metadata = Metadata::merge($setup->metadata, $metadata);
        if ($given !== null) {
            $setup->paymentMethod = $given === '' ? null : $card;
            $setup->status = $given === '' ? 'requires_payment_method' : 'requires_confirmation';
            $setup->nextAction = null;
        }

        return new Response(200, $setup->toArray($version));
    }

    /** @link https://docs.stripe.com/api/setup_intents/cancel */
    public function cancel(RecordedRequest $request, string $id, ApiVersion $version): Response
    {
        $params = Parameters::read($request, $version, self::CANCEL, ['cancellation_reason']);
        $reason = $params->oneOf('cancellation_reason', ['abandoned', 'duplicate', 'requested_by_customer']);
        $setup = $this->find($id, $request);
        if (in_array($setup->status, ['succeeded', 'canceled'], true)) {
            throw StripeError::unexpectedSetupState($setup, $version, "This SetupIntent cannot be canceled because its status is {$setup->status}.");
        }
        if ($setup->isOfCheckout) { // Checked in Stripe test mode on 2026-12-31.
            throw StripeError::rule('You cannot cancel SetupIntents created by Checkout. Try expiring the Checkout Session instead if it is still eligible for expiry. See https://stripe.com/docs/api/checkout/sessions/expire for more details.');
        }
        $setup->cancel($reason);
        $this->vault->wasGivenUp($setup->paymentMethod);
        $this->events->setup($setup);

        return new Response(200, $setup->toArray($version));
    }

    /** Sends the event about what happened to a setup, and lets the subscription that it is for use the card. */
    public function announce(SetupIntent $setup): void
    {
        $status = ['requires_action' => 'requires_action', 'succeeded' => 'succeeded'][$setup->status] ?? 'failed';
        $this->note($setup, $status, $this->vault->card($setup->paymentMethod));
        $this->events->setup($setup);
        $this->billing->setupChanged($setup);
    }

    /**
     * The customer turned it down on the page of the bank or the provider.
     *
     * @param  array<string, mixed>  $error
     */
    public function refuse(SetupIntent $setup, array $error): void
    {
        $method = $this->vault->card($setup->paymentMethod);
        $setup->fail($error, $method);
        $this->note($setup, 'failed', $method);
        $this->agreed($setup, $method);
        $this->events->setup($setup);
        $this->billing->setupChanged($setup);
    }

    /**
     * The setup of the card that will pay for a subscription later. Checked in Stripe test mode on 2026-12-28.
     *
     * @return array{SetupIntent|null, bool} The setup, unless a bank account needs none, and whether the response is lost.
     */
    public function forSubscription(Subscription $subscription, ?PaymentMethod $card, bool $isConfirmed): array
    {
        $setup = new SetupIntent('off_session', $subscription->customer, null, $subscription->account);
        $setup->subscription = $subscription;
        $setup->types = $setup->types->withCardOfInvoice(IndianMandate::options($subscription->cardOptions ?? [], $subscription, $card, isSetup: true));
        $this->setups[$setup->id] = $setup;
        // Stripe asks for no setup of a SEPA account that is attached. For the others it waits for a mandate, although such an account can
        // pay already. Checked in Stripe test mode on 2026-12-29.
        if ($card !== null && $isConfirmed && $card->type() === PaymentTypes::SEPA) {
            unset($this->setups[$setup->id]);

            return [null, false];
        }
        if ($card !== null && $isConfirmed && RedirectMethods::isKnown($card->type())) {
            return [$this->askAgain($setup, $card), false];
        }
        if ($card === null || ! $isConfirmed || PaymentTypes::isDebit($card->type())) {
            if ($card !== null) {
                $setup->types = $setup->types->including($card->type());
            }
            $setup->paymentMethod = $card?->id;
            $setup->status = $card === null ? 'requires_payment_method' : 'requires_confirmation';
            $this->events->record('setup_intent.created', $setup);

            return [$setup, false];
        }

        $setup->paymentMethod = $card->id;
        $planned = $this->outcomes->take() ?? ($setup->types->wantAuthentication($card) ? new PlannedOutcome(Outcome::RequiresAction) : TestCards::setup($card, $setup->usage));
        if ($planned->code !== null) {
            $setup->status = 'requires_confirmation'; // The subscription starts all the same. Checked in Stripe test mode on 2027-01-02.
            $this->events->record('setup_intent.created', $setup);
            $this->vault->wasDeclined($card->id);
            $setup->start();
            $setup->fail(CardDecline::error($planned->code));
            $this->note($setup, 'failed', $card);
            $this->events->setup($setup);

            return [$setup, false];
        }
        $card->isUsed = true;
        $setup->start();
        if ($planned->outcome === Outcome::RequiresAction) {
            $setup->requireAction(null);
        } else {
            $this->succeed($setup);
        }
        $this->events->record('setup_intent.created', $setup);
        $this->events->setup($setup);

        return [$setup, $planned->outcome === Outcome::SucceedsButLosesResponse];
    }

    /**
     * Stripe asks for a setup of a payment method such as PayPal, also when the customer agreed to it already. The subscription can be paid
     * without it then. Checked in Stripe test mode on 2026-12-30: PayPal stays, and for the others Stripe tries and misses the mandate.
     */
    private function askAgain(SetupIntent $setup, PaymentMethod $method): SetupIntent
    {
        $setup->types = $setup->types->including($method->type());
        $setup->paymentMethod = $method->id;
        $setup->status = 'requires_confirmation';
        if ($method->type() === 'payto') { // Its event is earlier than the attempt. Checked in Stripe test mode on 2026-12-30.
            $this->events->record('setup_intent.created', $setup);
        }
        if ($method->type() !== 'paypal') {
            $setup->start();
            $setup->fail(self::MISSING_MANDATE, $method);
        }
        if ($method->type() !== 'payto') {
            $this->events->record('setup_intent.created', $setup);
        }
        if ($method->type() !== 'paypal') {
            $this->note($setup, 'failed', $method);
            $this->events->setup($setup);
        }

        return $setup;
    }

    /** The subscription has another card now. */
    public function giveUp(SetupIntent $setup, ?string $reason = null): void
    {
        $setup->cancel($reason);
        $this->events->setup($setup);
    }

    /** Each account sees only its own setups. */
    public function named(string $id, ?string $account): ?SetupIntent
    {
        $setup = $this->setups[$id] ?? null;

        return $setup?->account === $account ? $setup : null;
    }

    /** The setup that a test means, whichever account it belongs to. */
    public function onAnyAccount(string $id): ?SetupIntent
    {
        return $this->setups[$id] ?? null;
    }

    /** @return array<string, SetupIntent> By ID, oldest first. */
    public function all(?string $account): array
    {
        return array_filter($this->setups, fn (SetupIntent $setup): bool => $setup->account === $account);
    }

    /**
     * How the last attempt goes, for the list of attempts.
     *
     * @link https://docs.stripe.com/api/setup_attempts/object
     *
     * @param  'failed'|'requires_action'|'succeeded'  $status
     */
    private function note(SetupIntent $setup, string $status, ?PaymentMethod $card): void
    {
        if ($setup->latestAttempt === null) {
            return;
        }
        $type = $card?->type() ?? PaymentTypes::CARD;
        $isFailed = $status === 'failed'; // Stripe test mode says nothing about the card then, nor while it waits. Checked on 2026-12-28 and 2026-12-30.
        if ($card?->presented !== null) {
            $details = $card->presented->inSetupAttempt() + ($isFailed ? [] : ['emv_auth_data' => '8A023030']);
        } else {
            $details = $card === null || $status !== 'succeeded' || $type !== PaymentTypes::CARD ? [] : $card->inSetupAttempt($setup->hadSavedCard ? 'unchecked' : 'pass');
        }
        $this->library->add(new Record('setup_attempt', $setup->latestAttempt, $setup->account, [
            ...($setup->isForSelf === null ? [] : ['attach_to_self' => $setup->isForSelf]),
            'customer' => $setup->customer,
            'flow_directions' => $setup->directions,
            'payment_method' => $card->id ?? $setup->paymentMethod,
            'payment_method_details' => match (true) {
                $type === PaymentTypes::PRESENT => [$type => $details, 'type' => $type],
                PaymentTypes::isDebit($type) => [$type => new stdClass, 'type' => $type],
                RedirectMethods::isKnown($type) => [$type => $card === null ? new stdClass : RedirectMethods::inSetupAttempt($card, $status === 'succeeded'), 'type' => $type],
                default => ['card' => $details + ['three_d_secure' => $setup->authentication] + array_fill_keys(['brand', 'checks', 'country', 'exp_month', 'exp_year', 'fingerprint', 'funding', 'last4', 'network', 'three_d_secure', 'wallet'], null), 'type' => 'card'],
            },
            'setup_error' => $isFailed ? $setup->lastError(ApiVersion::newest()) : null, // Shown in the version of each request.
            'setup_intent' => $setup->id,
            'status' => $status,
            'usage' => $setup->usage,
        ]));
    }

    /**
     * The customer held a card against a reader to save it. Checked in Stripe test mode on 2026-12-29.
     *
     * @link https://docs.stripe.com/terminal/features/saving-payment-details/save-directly
     */
    public function present(SetupIntent $setup, string $testCard, PresentedCard $presented, string $allowRedisplay): void
    {
        $card = $this->vault->makeCard($testCard, $setup->account, $presented);
        $setup->types = $setup->types->including($card->type());
        $card->isUsed = $card->isSpent = true;
        $setup->start();
        $presented->setupAttempt = $setup->latestAttempt;
        $generated = $this->vault->generateCard($card, $presented, $setup->usage, $allowRedisplay);
        $code = $presented->declineCode ?? TestCards::decline($testCard);
        if ($code !== null) {
            $setup->fail(CardDecline::error($code), $card);
            $this->note($setup, 'failed', $card);
            $this->events->setup($setup);

            return;
        }
        $setup->paymentMethod = $card->id;
        $setup->mandate = Id::make('mandate');
        $setup->succeed();
        $this->vault->save($generated->id, $setup->usage, $setup->customer);
        $this->announce($setup);
    }

    public function methodOf(SetupIntent $setup): ?PaymentMethod
    {
        return $this->vault->card($setup->paymentMethod);
    }

    /**
     * Someone types in the card of a customer who orders by phone or by mail.
     *
     * @link https://docs.stripe.com/terminal/features/mail-telephone-orders/save-directly
     */
    public function saveTyped(SetupIntent $setup, string $testCard, int $month, int $year, string $allowRedisplay): void
    {
        $card = $this->vault->makeTyped($testCard, $setup->account, $month, $year, $allowRedisplay);
        $card->isSpent = true;
        $setup->start();
        $code = TestCards::decline($testCard);
        if ($code !== null) {
            $setup->fail(CardDecline::error($code));
            $this->note($setup, 'failed', $card);
            $this->events->setup($setup);

            return;
        }
        $setup->paymentMethod = $card->id;
        $setup->succeed();
        $this->vault->save($card->id, $setup->usage, $setup->customer);
        $this->announce($setup);
    }

    public function typeOf(SetupIntent $setup): string
    {
        return $setup->types->of($this->methodOf($setup));
    }

    /**
     * The customer chose a card, a bank account or another payment method in the browser.
     *
     * @param  string|null  $method  The name of a test card or a test account, or a type such as paypal.
     */
    public function start(SetupIntent $setup, ?string $method = null): void
    {
        if ($method !== null) {
            $type = RedirectMethods::isKnown($method) ? $method : (TestBankAccounts::isKnown($method) ? TestBankAccounts::type($method) : PaymentTypes::CARD);
            if (RedirectMethods::isKnown($type) && ! in_array($setup->usage, RedirectMethods::usages($type), true)) {
                throw StripeError::cannotSave($type, $setup->usage, 'setup_intent_invalid_parameter');
            }
            self::ensureStays($setup, $type);
            $setup->types = $setup->types->including($type);
        }
        $setup->start();
        if ($setup->paymentMethod === null || $method !== null) {
            $card = $this->vault->makeCard($method ?? 'pm_card_visa', $setup->account);
            $card->billingDetails = RedirectMethods::details($card->type(), $card->billingDetails);
            $card->isUsed = true;
            $setup->paymentMethod = $card->id;
        }
        $type = $this->vault->card($setup->paymentMethod)?->type() ?? PaymentTypes::CARD;
        $setup->mandate = PaymentTypes::isCard($type) || ! RedirectMethods::hasMandate($type) ? null : Id::make('mandate');
    }

    /** The customer agrees to the mandate on the page of Checkout. */
    public function saveAccount(string $id, PaymentMethod $account): void
    {
        $setup = $this->setups[$id];
        $setup->types = $setup->types->including($account->type());
        $setup->start();
        $setup->paymentMethod = $account->id;
        $setup->mandate = RedirectMethods::hasMandate($account->type()) ? Id::make('mandate') : null;
        $account->isUnverified() ? $setup->waitForMicrodeposits($account->type() === PaymentTypes::ACSS) : $this->succeed($setup);
        $this->announce($setup);
    }

    /** The customer authenticated. The bank turns two of Stripe's test cards down even then. */
    public function authenticated(SetupIntent $setup): void
    {
        $card = $this->vault->card($setup->paymentMethod);
        $code = null;
        if ($card !== null && $card->type() === PaymentTypes::CARD) {
            $usual = TestCards::setup($card, $setup->usage);
            $code = $usual->outcome !== Outcome::RequiresAction ? $usual->code : (TestCards::declineAfterwards($card->testCard) === 'generic_decline' ? 'generic_decline' : null);
            $code ??= $card->hasExpired() ? 'expired_card' : null;
        }
        if ($card !== null && $code !== null) {
            $this->vault->wasDeclined($card->id);
            $setup->fail(CardDecline::error($code));
            $this->note($setup, 'failed', $card);
            $this->events->setup($setup);
            $this->billing->setupChanged($setup);

            return;
        }
        $this->succeed($setup);
        $this->agreed($setup, $card);
        $this->announce($setup);
    }

    private static function unasked(SetupIntent $setup, PaymentMethod $card): PlannedOutcome
    {
        $planned = TestCards::setup($card, $setup->usage);

        return $planned->outcome === Outcome::RequiresAction && $setup->types->authenticatedElsewhere() !== null ? TestCards::unlessExpired($card, new PlannedOutcome(Outcome::Succeeds)) : $planned;
    }

    private function agreed(SetupIntent $setup, ?PaymentMethod $method): void
    {
        if ($method?->type() === 'payto' && $setup->mandate !== null) {
            $this->events->mandateChanged($setup->mandate, 'pending');
        }
    }

    /** "The SetupIntent's payment method will be attached to the Customer on successful setup." */
    public function succeed(SetupIntent $setup): void
    {
        $this->vault->ensureUsable($setup->paymentMethod);
        $setup->succeed();
        $method = $this->vault->card($setup->paymentMethod);
        $account = $method === null ? null : RedirectMethods::accountOf($method->type());
        if ($method !== null && $account !== null) { // Stripe saves the bank account behind it, and not the payment method itself.
            $method->isSpent = $method->isApproved = true;
            $this->vault->saveAccountOf($method, $account, $setup->usage, $setup->customer)->generatedFrom = ['setup_attempt' => (string) $setup->latestAttempt];

            return;
        }
        if ($method !== null) {
            if ($this->vault->agree($method, $setup->types)) {
                $setup->mandate = Id::make('mandate');
            }
            $method->isApproved = true;
            $method->mandate = $setup->mandate;
            $method->mandateSince = Clock::now();
            $method->mandateLimit = RedirectMethods::limit($method->type(), $setup->types->wantedFor($method->type()));
            $method->isMandateFixed = RedirectMethods::isFixed($method->type(), $setup->types->wantedFor($method->type()));
        }
        $this->vault->save($setup->paymentMethod, $setup->usage, $setup->customer);
        if ($method !== null && $setup->isForSelf === true) {
            $this->vault->keepForSelf($method);
        }
    }

    /** @param  bool  $isNew  Its setup_intent.created event already shows the attempt. Checked in Stripe test mode on 2026-12-28. */
    private function attempt(SetupIntent $setup, Parameters $params, ApiVersion $version, bool $isNew = false, bool $isWaiting = false): Response
    {
        $card = $this->vault->card($setup->paymentMethod) ?? throw new LogicException('A setup was attempted without a card.');
        // A new card can still be set up for a deleted customer. Checked in Stripe test mode on 2026-12-28.
        if ($card->isDetached || $card->isOrphaned) {
            throw StripeError::detachedCardInSetup($setup, $version);
        }
        if ($card->isBlocked) {
            throw StripeError::unusableBankAccount()->about($setup, $version);
        }
        if ($setup->isForSelf === true && $card->type() !== 'us_bank_account') {
            throw StripeError::rule("A payment method of the type {$card->type()} cannot be attached to your own account.", code: 'payment_method_unsupported_type');
        }
        if ($setup->singleUse !== null && ! PaymentTypes::isDebit($card->type())) { // Checked in Stripe test mode on 2026-12-31 with a card.
            throw StripeError::rule("A setup with single_use cannot save a payment method of type {$card->type()}.", code: 'setup_intent_invalid_parameter');
        }
        if ($this->accounts->takesNoPayments($setup->account)) {
            $setup->start();
            $setup->fail(StripeError::chargesDisabledError(), $card);
            if ($isNew) {
                $this->events->record('setup_intent.created', $setup);
            }
            $this->note($setup, 'failed', $card);
            $this->events->setup($setup);

            throw StripeError::chargesDisabled($setup, $version);
        }
        if (PaymentTypes::isDebit($card->type()) || RedirectMethods::isKnown($card->type())) {
            return $this->attemptWithMandate($setup, $card, $params, $version, $isNew, $isWaiting);
        }
        $planned = $this->outcomes->take() ?? ($isWaiting || $setup->types->wantAuthentication($card) ? new PlannedOutcome(Outcome::RequiresAction) : self::unasked($setup, $card));
        $setup->types = $setup->types->afterAttempt();

        $setup->start();
        $setup->hadSavedCard = $card->customer !== null;
        if ($planned->code !== null) {
            $this->vault->wasDeclined($card->id);
            $error = CardDecline::error($planned->code);
            if ($isNew) {
                $setup->lastSetupError = $error;
                $this->events->record('setup_intent.created', $setup);
            }
            $setup->fail($error, $card);
            $this->note($setup, 'failed', $card);
            $this->events->setup($setup);

            throw StripeError::setupDeclined($setup, $version);
        }
        if ($planned->outcome === Outcome::RequiresAction) {
            $setup->requireAction(NextAction::returnUrl($params, $params->string('return_url')));
        } else {
            $this->succeed($setup);
        }
        if ($isNew) {
            $this->events->record('setup_intent.created', $setup);
        }
        $this->announce($setup);

        return new Response(200, $setup->toArray($version), isLost: $planned->outcome === Outcome::SucceedsButLosesResponse);
    }

    /** Refuses what sends the customer to another page when the application does not want that. Checked in Stripe test mode on 2026-12-31. */
    private static function ensureStays(SetupIntent $setup, string $type): void
    {
        if (($setup->automaticPaymentMethods['allow_redirects'] ?? null) === 'never' && RedirectMethods::isKnown($type) && $type !== RedirectMethods::LINK && RedirectMethods::needsReturnUrl($type)) {
            throw StripeError::rule("The PaymentMethod provided ({$type}) is not allowed for this SetupIntent, because it sends the customer to another page and automatic_payment_methods[allow_redirects] is never.", code: 'setup_intent_invalid_parameter');
        }
    }

    /**
     * A bank account, or a payment method such as PayPal. Checked in Stripe test mode on 2026-12-28 and 2026-12-30.
     *
     * @link https://docs.stripe.com/payments/ach-direct-debit/set-up-payment
     * @link https://docs.stripe.com/payments/paypal/set-up-future-payments
     */
    private function attemptWithMandate(SetupIntent $setup, PaymentMethod $account, Parameters $params, ApiVersion $version, bool $isNew, bool $isWaiting): Response
    {
        if ($isWaiting && $account->isUnverified()) { // The microdeposits are on their way already.
            $setup->status = 'requires_action';

            return new Response(200, $setup->toArray($version));
        }
        if ($this->outcomes->take() !== null) {
            throw $params->unsupported("nextSetup() with a payment method of type {$account->type()}");
        }
        $type = $account->type();
        $leaves = RedirectMethods::isKnown($type);
        if ($leaves && ! $account->isApprovedAhead && RedirectMethods::needsReturnUrl($type) && ! $params->has('return_url')) {
            throw StripeError::missingReturnUrl();
        }
        self::ensureStays($setup, $type);
        if ($type === PaymentTypes::ACSS && ! isset($setup->types->wantedFor($type)['mandate_options'])) {
            throw StripeError::refusedValue('Saving an account for acss_debit needs payment_method_options[acss_debit][mandate_options].');
        }
        $setup->start();
        $refused = match (true) {
            ! $params->has('mandate_data') && (! $leaves || RedirectMethods::needsMandate($type)) => StripeError::missingParameter('mandate_data'),
            RedirectMethods::accountOf($type) !== null && ! ($account->billingDetails->has('name') && $account->billingDetails->has('email')) => StripeError::missingOwner($type),
            $type === 'klarna' && ! in_array($setup->types->wantedFor($type)['currency'] ?? null, RedirectMethods::currencies($type) ?? [], true) => StripeError::missingKlarnaCurrency(),
            default => null,
        };
        if ($refused !== null) {
            if ($isNew) {
                $this->events->record('setup_intent.created', $setup);
            }
            $setup->fail($refused->error, $account);
            $this->announce($setup);

            throw $refused->about($setup, $version);
        }
        $setup->mandate = RedirectMethods::hasMandate($type) ? Id::make('mandate') : null;
        if ($leaves && ($account->isApprovedAhead || RedirectMethods::asksEveryTime($type))) {
            $account->isApprovedAhead = false;
            $this->succeed($setup);
        } elseif ($leaves) {
            $setup->requireAction(null, NextAction::leave($type, $setup->id, $params->string('return_url')));
        } elseif ($account->isUnverified()) {
            $setup->waitForMicrodeposits($type === PaymentTypes::ACSS);
        } else {
            $this->succeed($setup);
        }
        if ($isNew) {
            $this->events->record('setup_intent.created', $setup);
        }
        $this->announce($setup);

        return new Response(200, $setup->toArray($version));
    }

    private static function changesAuthentication(Parameters $params): bool
    {
        return $params->has('payment_method_options') && isset($params->nested('payment_method_options', null)->map(PaymentTypes::CARD)['request_three_d_secure']);
    }

    /** Checked in Stripe test mode on 2026-12-30. */
    private static function ensureCardOptions(Parameters $params, ?PaymentMethod $card, bool $isConfirmed): void
    {
        $options = $params->has('payment_method_options') ? $params->nested('payment_method_options', null) : null;
        $network = $options?->has(PaymentTypes::CARD) === true ? $options->nested(PaymentTypes::CARD, null)->string('network') : null;
        if ($network !== null && ! $isConfirmed) {
            throw StripeError::onlyWhenConfirming('payment_method_options[card][network]');
        }
        if ($card?->type() === PaymentTypes::CARD) {
            TestCards::ensureHasNetwork($card->testCard, $network);
        }
    }

    /** Only the card and bank options of a payment have a meaning here that the fake knows. */
    private function types(PaymentTypes $types, Parameters $params, ?string $account): PaymentTypes
    {
        foreach (['setup_future_usage', 'stored_credential_usage'] as $name) { // These belong to a payment. Checked in Stripe test mode on 2026-12-30.
            if (isset($types->wantedFor(PaymentTypes::CARD)[$name])) {
                throw StripeError::unknownParameter("payment_method_options[card][{$name}]");
            }
        }
        $mandate = $types->wantedFor(PaymentTypes::CARD)['mandate_options'] ?? null;
        if (is_array($mandate) && ! isset($mandate['currency'])) {
            throw StripeError::missingParameter('payment_method_options[card][mandate_options][currency]');
        }
        $this->vault->ensureNewMandate($params, $account);
        $canadian = $types->wantedFor(PaymentTypes::ACSS);
        if ($canadian !== [] && ! isset($canadian['currency'])) { // Checked in Stripe test mode on 2026-12-30.
            throw StripeError::missingParameter('payment_method_options[acss_debit][currency]');
        }

        return $types->mayIncrease() ? throw StripeError::unknownParameter('payment_method_options[card][request_incremental_authorization]') : $types; // Checked in Stripe test mode on 2026-12-30.
    }

    /**
     * Checked in Stripe test mode on 2026-12-30.
     *
     * @param  string|null  $namedBy  The parameter that named the types when the setup is made, or null for the payment method of a later request.
     */
    private static function ensureSaves(string $type, string $usage, Parameters $params, ?string $namedBy = null): void
    {
        $usages = RedirectMethods::usages($type);
        if (! RedirectMethods::isKnown($type) || in_array($usage, $usages, true)) {
            return;
        }
        if (RedirectMethods::isUnknown($type, $usage)) {
            throw $params->unsupported("usage=on_session with a payment method of type {$type}, which Stripe does not document,");
        }
        $isNamed = $usages === [] && ! in_array($type, ['alipay', 'wero'], true) && $namedBy !== 'allowed_payment_method_types';
        $hasCode = match ($namedBy) {
            null => true,
            'allowed_payment_method_types' => $params->boolean('confirm'),
            default => $isNamed && $type !== 'oxxo',
        };

        throw StripeError::cannotSave($type, $usage, $hasCode ? 'setup_intent_invalid_parameter' : null, $isNamed ? 'payment_method_types' : null);
    }

    private function use(string $id, SetupIntent $setup, ?string $customer, Parameters $params): string
    {
        $method = $this->vault->find($id, $setup->account, $params);
        self::ensureSaves($method->type(), $setup->usage, $params);
        $setup->types = $setup->types->including($method->type(), 'setup');

        return $this->vault->useCard($method->id, $customer, $setup->account, $params)->id;
    }

    /**
     * Checked in Stripe test mode on 2026-12-30.
     *
     * @link https://docs.stripe.com/api/setup_intents/create#create_setup_intent-attach_to_self
     */
    private static function isForSelf(Parameters $params, SetupIntent $setup): ?bool
    {
        $isForSelf = $params->has('attach_to_self') ? $params->boolean('attach_to_self') : $setup->isForSelf;
        if ($isForSelf === true && ($setup->customer !== null || $params->has('customer'))) {
            throw StripeError::rule('A payment method belongs either to a customer or to your own account, so send no customer together with attach_to_self.');
        }

        return $isForSelf;
    }

    private function usePaymentMethod(SetupIntent $setup, Parameters $params, ApiVersion $version): void
    {
        $given = $this->makeMethod($setup, $params, $version) ?? $params->string('payment_method');
        if ($given !== null) {
            if ($given !== $setup->paymentMethod) {
                $setup->paymentMethod = $this->use($given, $setup, $setup->customer, $params);
            }
            $setup->status = 'requires_confirmation';
        }
        if ($params->has('mandate_data')) {
            $setup->acceptance = Mandate::read($params, $this->vault->card($setup->paymentMethod)?->type());
        }
    }

    /** The payment method that a request describes instead of naming one. */
    private function makeMethod(SetupIntent $setup, Parameters $params, ApiVersion $version): ?string
    {
        if (! $params->has('payment_method_data')) {
            return null;
        }
        $data = $params->nested('payment_method_data', ['allow_redisplay', 'billing_details', 'card', 'metadata', 'radar_options', 'type', ...PaymentTypes::debits(), ...RedirectMethods::types()]);
        $data->required('type');
        $type = $params->has('payment_method') ? throw StripeError::refusedValue('Send either payment_method or payment_method_data, not both.') : (string) PaymentTypes::ofMethod($data); // Checked in Stripe test mode on 2026-12-30.
        self::ensureSaves($type, $setup->usage, $params);

        return $this->vault->makeFromDetails($type, $setup->account, $data, $version)->id;
    }

    /** With the types and options that a later request names. Checked in Stripe test mode on 2026-12-31. */
    private function typesNamed(SetupIntent $setup, Parameters $params): PaymentTypes
    {
        $name = PaymentTypes::parameter($params);
        if ($name === null) {
            return $setup->types->with($params, 'setup');
        }
        if ($setup->types->namedBy === null || $setup->types->namedBy === MethodConfigurations::NAMED) {
            throw StripeError::refusedValue("The payment methods of this SetupIntent come from your settings, so {$name} cannot name them.");
        }
        $types = PaymentTypes::read($params, array_values(array_diff(PaymentTypes::known(), [PaymentTypes::CASH])), 'setup')->remembering($setup->types)->with($params, 'setup');
        foreach ($types->types as $type) {
            self::ensureSaves($type, $setup->usage, $params, $types->namedBy);
        }
        $method = $params->has('payment_method') || $params->has('payment_method_data') ? null : $this->methodOf($setup)?->type();
        if ($method !== null && ! in_array($method, $types->types, true)) {
            throw StripeError::refusedValue("The payment method of this SetupIntent is of type {$method}, which {$name} does not have.");
        }

        return $types;
    }

    /**
     * @param  list<string>|null  $current
     * @return list<string>|null
     */
    private static function directions(Parameters $params, ?array $current): ?array
    {
        if ($params->isEmpty('flow_directions')) {
            throw StripeError::emptyParameter('flow_directions'); // Checked in Stripe test mode on 2026-12-31.
        }
        $directions = $params->has('flow_directions') ? $params->strings('flow_directions') : $current;
        foreach ($directions ?? [] as $place => $direction) {
            if (! in_array($direction, ['inbound', 'outbound'], true)) {
                throw StripeError::rule('A direction is inbound or outbound.', "flow_directions[{$place}]"); // Checked in Stripe test mode on 2026-12-29.
            }
        }

        return $directions;
    }

    /**
     * For one payment only, whose amount the mandate names. Checked in Stripe test mode on 2026-12-31.
     *
     * @link https://docs.stripe.com/api/setup_intents/create#create_setup_intent-single_use
     *
     * @return array{amount: int, currency: string}|null
     */
    private static function singleUse(Parameters $params): ?array
    {
        if (! $params->has('single_use')) {
            return null;
        }
        $given = $params->nested('single_use', ['amount', 'currency']);

        return ['amount' => $given->amount('amount', $given->required('amount')), 'currency' => strtolower($given->required('currency'))];
    }

    private function find(string $id, RecordedRequest $request): SetupIntent
    {
        return $this->named($id, $request->account()) ?? throw StripeError::noSuchSetupIntent($id);
    }
}
