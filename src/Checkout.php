<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;
use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use JonoBuilds\StripeFake\Exceptions\UnsupportedRequest;

/**
 * The Checkout Session endpoints, and what happens when a customer completes one.
 *
 * The rules, the errors and what a finished session leaves behind were checked in Stripe test mode on 2026-12-28.
 *
 * @internal
 *
 * @link https://docs.stripe.com/api/checkout/sessions
 */
final class Checkout implements Deadlines, Endpoints
{
    use CheckoutChanges, CheckoutUpdates;

    private const PATH = '/v1/checkout/sessions';

    private const DAY = 24 * 60 * 60;

    /** "It can be anywhere from 30 minutes to 24 hours after Checkout Session creation." */
    private const SHORTEST = 30 * 60;

    /** Parameters that are no field of a session. */
    private const HANDLED = [
        'customer_update', 'discounts', 'excluded_payment_method_types', 'line_items', 'payment_intent_data', 'payment_method_configuration', 'payment_method_data', 'payment_method_options', 'setup_intent_data', 'shipping_options', 'subscription_data',
    ];

    /** What the fake can pass on to the payment, the subscription and the setup. */
    private const PASSED_ON = [
        'payment_intent_data' => ['application_fee_amount', 'capture_method', 'description', 'metadata', 'on_behalf_of', 'receipt_email', 'setup_future_usage', 'shipping', 'statement_descriptor', 'statement_descriptor_suffix', 'transfer_data', 'transfer_group'],
        'subscription_data' => ['application_fee_percent', 'billing_cycle_anchor', 'billing_cycle_anchor_config', 'billing_mode', 'default_tax_rates', 'description', 'invoice_settings', 'metadata', 'on_behalf_of', 'pending_invoice_item_interval', 'proration_behavior', 'transfer_data', 'trial_end', 'trial_period_days', 'trial_settings'],
        'setup_intent_data' => ['description', 'metadata', 'on_behalf_of'],
    ];

    private const ADDRESS = ['city', 'country', 'line1', 'line2', 'postal_code', 'state'];

    /** @var array<string, Cart> By session. */
    private array $carts = [];

    /** @var array<string, Record> The sessions whose money is on its way, by payment. */
    private array $awaited = [];

    /** Whether a customer has to give a shipping address when the page asks for one. The endpoint behind Stripe's page does not insist. */
    public bool $requiresAddress = false;

    public function __construct(
        private readonly Library $library,
        private readonly Vault $vault,
        private readonly Billing $billing,
        private readonly PaymentIntents $payments,
        private readonly SetupIntents $setups,
        private readonly Subscriptions $subscriptions,
        private readonly BasketReader $reader,
        private readonly Discounts $discounts,
        private readonly ShippingRates $shipping,
        private readonly Events $events,
        private readonly Inside $inside,
        private readonly Accounts $accounts,
        private readonly CheckoutDates $dates,
        private readonly TaxRates $taxRates,
        private readonly MethodConfigurations $offers,
    ) {}

    /** @return array<string, Closure(RecordedRequest, ApiVersion, string, string): Response> */
    public function routes(): array
    {
        return [
            'GET '.self::PATH => fn (RecordedRequest $request, ApiVersion $version): Response => (new Lists($this->library))->list(
                $request, $version, 'GET '.self::PATH, 'checkout.session',
                ['customer' => 'customer', 'customer_details' => '', 'payment_intent' => 'payment_intent', 'payment_link' => 'payment_link', 'status' => 'status', 'subscription' => 'subscription'],
                fn (array $session, array $given): bool => ! is_array($given['customer_details'] ?? null) || (is_array($session['customer_details']) && ($session['customer_details']['email'] ?? null) === ($given['customer_details']['email'] ?? null)),
            ),
            'POST '.self::PATH => fn (RecordedRequest $request, ApiVersion $version): Response => new Response(200, $this->create($request, $version)->toArray($version)),
            'GET '.self::PATH.'/{id}' => $this->retrieve(...),
            'POST '.self::PATH.'/{id}' => $this->update(...),
            'POST '.self::PATH.'/{id}/expire' => $this->expire(...),
            'GET '.self::PATH.'/{id}/line_items' => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => Basket::page($this->find($id, $request), $request, $version, 'GET '.self::PATH.'/{id}/line_items'),
        ];
    }

    private function retrieve(RecordedRequest $request, ApiVersion $version, string $id): Response
    {
        Input::read($request, $version, 'GET '.self::PATH.'/{id}');

        return new Response(200, $this->find($id, $request)->toArray($version));
    }

    private function expire(RecordedRequest $request, ApiVersion $version, string $id): Response
    {
        Input::read($request, $version, 'POST '.self::PATH.'/{id}/expire');
        $session = $this->find($id, $request, 'session');
        if ($session->text('status') !== 'open') {
            throw StripeError::billingRule("Only an open Checkout Session can expire. This one is {$session->text('status')}.");
        }
        $this->runOut($id);

        return new Response(200, $session->toArray($version));
    }

    public function runOut(string $id): void
    {
        $session = $this->open($id);
        $session->values = ['status' => 'expired', 'url' => null] + $session->values;
        $this->events->record('checkout.session.expired', $session);
    }

    /** @param  array<string, mixed>  $own  What a payment link says about its sessions. */
    public function create(RecordedRequest $request, ApiVersion $version, array $own = []): Record
    {
        if (! $version->isBefore(ApiVersion::September2026) && array_key_exists('payment_method_types', $request->params)) {
            throw StripeError::refusedValue('This API version no longer accepts payment_method_types.', 'payment_method_types');
        }
        $given = Input::read($request, $version, 'POST '.self::PATH);
        $this->refuseUnsupported($given, $request, $version);
        $mode = $given['mode'] ?? null;
        $lines = is_array($given['line_items'] ?? null) ? $given['line_items'] : [];
        $this->ensureFits($given, $mode, $lines);
        self::ensureDescriptors($request);
        $customer = is_string($given['customer'] ?? null) ? $given['customer'] : null;
        $known = $customer === null ? null : $this->vault->customer($customer, $request->account());
        if ($customer !== null && ($known === null || $known->isDeleted)) {
            throw StripeError::noSuchCustomer($customer, 400, 'customer');
        }

        $terms = ConnectTerms::read(Parameters::inside($request, 'payment_intent_data'), $this->accounts, $request->account());
        $this->sharedRevenue($given['subscription_data'] ?? null, $request->account());
        $billing = BillingMode::read(Parameters::inside($request, 'subscription_data'), $version); // Refuses what the fake cannot do.
        $plan = Library::named(is_array($given['subscription_data'] ?? null) ? $given['subscription_data'] : []);
        $this->dates->ensureFit($plan, $known, $request->account());
        $basket = $this->basket($given, $lines, $request, $known);
        $this->dates->ensurePossible($basket, $plan, $known?->now() ?? Clock::now());
        CheckoutDates::ensureFitsDiscounts($basket->discounts, $plan);
        $basket = $this->dates->shorten($basket, $plan, $known?->now() ?? Clock::now(), $request->account(), $billing, $version);
        $every = is_array($plan['pending_invoice_item_interval'] ?? null) ? $plan['pending_invoice_item_interval'] : [];
        $plans = $basket->plans();
        if (is_string($every['interval'] ?? null) && $plans !== []) { // Checked in Stripe test mode on 2026-12-31.
            $days = (is_int($every['interval_count'] ?? null) ? $every['interval_count'] : 1) * (SubscriptionTerms::DAYS[$every['interval']] ?? 1);
            SubscriptionTerms::ensureOften($days, $plans, 'interval_count', 'subscription_data[pending_invoice_item_interval]');
        }
        $shipping = $this->shipping->read($given['shipping_options'] ?? null, $request->account(), $basket->currency(), isReused: isset($own['payment_link']));
        $tax = $this->automaticTax($given, $request, $basket, $shipping, $known);
        if ($mode === 'subscription') {
            ConnectTerms::ensureOwesTax(CheckoutDates::issuer($plan), $tax);
        }
        $cart = new Cart($given, ($shipping === [] ? $basket : $basket->sentWith($shipping[0]))->taxed($tax), $version, CheckoutMethods::read($given, $request, $version, $this->offers, is_string($mode) ? $mode : '', $mode === 'setup' ? null : $basket->currency()));
        if ($cart->basket->custom() === null || $cart->basket->subtotal() > 0) { // The customer still has to choose what to pay.
            ChargeLimits::ensureTotal($cart->basket->total(), $cart->basket->currency(), $mode === 'subscription');
            $cart->methods = $mode === 'payment' && $cart->basket->total() > 0 ? $cart->methods->forAmount($cart->basket->total(), $cart->basket->currency()) : $cart->methods;
            if ($terms->amount !== null && $terms->amount > $cart->basket->total()) {
                throw StripeError::rule('The transfer_data[amount] of a Checkout Session cannot be more than its total.'); // Checked in Stripe test mode on 2026-12-29.
            }
        }
        if (! isset($own['payment_link'])) { // A link was checked when it was made.
            $this->rules($request->account())->ensureSession($given, is_string($mode) ? $mode : '', $mode === 'setup' ? null : $basket->currency(), $known);
            $most = Tree::get($given, 'payment_method_options.payto.mandate_options.amount');
            if ($mode === 'subscription' && is_numeric($most) && (int) $most < $cart->basket->total()) { // Checked in Stripe test mode on 2027-01-01.
                throw StripeError::rule('The `payment_method_options[payto][mandate_options][amount]` must be greater than or equal to the total amount of the line items in subscription mode.', code: 'amount_too_large');
            }
            if ($mode === 'payment') {
                $cart->methods->types->ensurePayTo($cart->basket->total(), is_string($usage = $cart->data('payment_intent_data')['setup_future_usage'] ?? null) ? $usage : null);
            }
        }
        $behalf = $cart->data('setup_intent_data')['on_behalf_of'] ?? null;
        if (is_string($behalf)) {
            $this->accounts->ensureExists($behalf, 'on_behalf_of', 'setup_intent_data[on_behalf_of]');
        }
        $setup = $mode !== 'setup' ? null : $this->inside->make('POST /v1/setup_intents', [
            ...($customer === null ? [] : ['customer' => $customer]),
            ...array_intersect_key($cart->data('setup_intent_data'), ['description' => 1, 'metadata' => 1]),
        ], $request->account(), $version);
        if ($setup !== null) {
            $this->setups->askInCheckout($setup, $cart->methods->types, is_string($behalf) ? $behalf : null);
        }

        $id = 'cs_test_'.bin2hex(random_bytes(29));
        $session = new Record('checkout.session', $id, $request->account(), [
            ...$this->values($cart, $id, $known),
            // Checked in Stripe test mode on 2026-12-31, in three accounts.
            'adaptive_pricing' => $given['adaptive_pricing'] ?? ['enabled' => ($given['mode'] ?? null) !== 'setup'],
            'managed_payments' => ['enabled' => false],
            ...$own,
            'shipping_options' => self::shippingOptions($shipping, $basket->currency()),
            'setup_intent' => $setup,
        ]);
        $this->carts[$id] = $cart;
        $this->showBasket($session, $cart);

        $this->library->add($session);
        $this->events->thin('checkout.session.created', $session);

        return $session;
    }

    public function rules(?string $account): CheckoutRules
    {
        return new CheckoutRules($this->library, $this->accounts, $account, fn (string $price): ?bool => $this->reader->isRecurring($price, $account));
    }

    /** @link https://docs.stripe.com/connect/subscriptions */
    private function sharedRevenue(mixed $data, ?string $account): SharedRevenue
    {
        return SharedRevenue::read(array_intersect_key(is_array($data) ? $data : [], ['application_fee_percent' => 1, 'on_behalf_of' => 1, 'transfer_data' => 1]), $this->accounts, $account, isCheckout: true);
    }

    /** @param  array<string, mixed>  $given */
    private function refuseUnsupported(array $given, RecordedRequest $request, ApiVersion $version): void
    {
        $refuse = fn (string $what): UnsupportedRequest => UnsupportedRequest::detail($request->method, $request->path, $what);
        foreach ($given as $name => $value) {
            if (! in_array($name, self::HANDLED, true) && ! Specification::has('checkout.session', $name, $version)) {
                throw $refuse("the {$name} parameter");
            }
            foreach (is_array($value) && isset(self::PASSED_ON[$name]) ? array_keys($value) : [] as $inner) {
                if (! in_array($inner, self::PASSED_ON[$name], true)) {
                    throw $refuse("the {$name}[{$inner}] parameter");
                }
            }
        }
    }

    /**
     * Stripe wants to know that it can find the customer, and what the prices mean. It looks for the address on the page unless the customer has one that stays.
     *
     * Checked in Stripe test mode on 2026-12-29.
     *
     * @link https://docs.stripe.com/tax/checkout
     *
     * @param  array<string, mixed>  $given
     * @param  list<Record>  $shipping
     */
    private function automaticTax(array $given, RecordedRequest $request, Basket $basket, array $shipping, ?Customer $customer): ?AutomaticTax
    {
        $tax = $this->taxRates->automaticIn($given, $request);
        if ($tax === null) {
            return null;
        }
        if ($given['mode'] === 'setup') {
            throw StripeError::refusedValue('A Checkout Session with mode=setup takes no automatic_tax.');
        }
        $tax->ensureFits($basket->items(), $basket->rates);
        $tax->ensureFitsShipping($shipping, $basket->currency());
        if ($customer === null) {
            return $tax;
        }
        $new = array_filter(is_array($given['customer_update'] ?? null) ? $given['customer_update'] : [], fn (mixed $when): bool => $when === 'auto');
        if (isset($given['shipping_address_collection']) && ! isset($new['shipping'])) {
            throw StripeError::refusedValue('Automatic tax uses the shipping address, so a session that asks for one has to save it to the customer. Set customer_update[shipping] to auto.');
        }
        $known = $tax->entered(is_array($customer->shipping['address'] ?? null) ? $customer->shipping['address'] : null, $customer->address, $customer->taxExempt);
        if (isset($new['address']) || isset($new['shipping'])) {
            return $tax->entered(null, null, $customer->taxExempt);
        }

        return $known->isLocated() ? $known : throw StripeError::unknownTaxLocation();
    }

    /**
     * What the customer entered says where they are. The page asks for an address when it needs one.
     *
     * @param  array<string, mixed>  $details
     */
    private function findForTax(Record $session, Cart $cart, array $details): void
    {
        $tax = $cart->tax;
        if ($tax === null) {
            return;
        }
        if ($tax->isLocated()) {
            $cart->taxedAt = $this->vault->customer($session->text('customer') ?? '', $session->account)?->address; // Checked in Stripe test mode on 2026-12-29.
        } else {
            $tax = $this->taxFor($session, $cart, $cart->sentTo['address'] ?? null, is_array($details['address'] ?? null) ? $details['address'] : null);
        }
        if (! $tax->isLocated()) {
            throw new StripeFakeException("The Checkout Session {$session->id} has automatic tax, so its page asks where the customer is. Give completes() the detail 'address' with a country, and a postal code where the country needs one.");
        }
        $cart->basket = $cart->basket->taxed($tax);
        $this->showBasket($session, $cart);
    }

    /**
     * @param  array<string, mixed>  $given
     * @param  array<array-key, mixed>  $lines
     */
    private function ensureFits(array $given, mixed $mode, array $lines): void
    {
        if (! is_string($mode)) {
            throw StripeError::refusedValue('A Checkout Session needs a mode: payment, subscription or setup.');
        }
        if (($lines === []) !== ($mode === 'setup')) {
            throw StripeError::refusedValue($mode === 'setup' ? 'A Checkout Session with mode=setup takes no line_items.' : "A Checkout Session with mode={$mode} needs line_items.");
        }
        foreach (['payment_intent_data' => 'payment', 'subscription_data' => 'subscription', 'setup_intent_data' => 'setup', 'invoice_creation' => 'payment'] as $name => $of) {
            if (isset($given[$name]) && $mode !== $of) {
                throw StripeError::refusedValue("{$name} belongs to mode={$of}.");
            }
        }
        if (isset($given['shipping_options']) && $mode !== 'payment') { // Checked in Stripe test mode on 2026-12-29.
            throw StripeError::refusedValue('shipping_options belong to mode=payment.');
        }
        foreach (['payment_method_types', 'allowed_payment_method_types'] as $name) { // Checked in Stripe test mode on 2026-12-30.
            $types = is_array($given[$name] ?? null) ? array_filter($given[$name], is_string(...)) : [];
            $off = array_values(array_filter($types, PaymentTypes::isSwitchedOff(...)));
            if ($off !== [] && $mode !== 'setup' && count($off) === count($types)) {
                throw StripeError::refusedValue("None of the types in {$name} is switched on in your Stripe account.");
            }
            if ($off !== [] && ($name === 'payment_method_types' || count($off) === count($types))) {
                throw $name === 'payment_method_types' ? StripeError::typeNotBilled($off[0], $name) : StripeError::allTypesSwitchedOff($name);
            }
        }
        $isInside = ! in_array($given['ui_mode'] ?? null, ['hosted', 'hosted_page', null], true);
        if (! $isInside && ! isset($given['success_url'])) {
            throw StripeError::missingParameter('success_url');
        }
        if (is_array($given['permissions'] ?? null)) { // Checked in Stripe test mode on 2026-12-30.
            $page = is_string($given['ui_mode'] ?? null) ? $given['ui_mode'] : 'hosted';
            if (str_starts_with($page, 'hosted')) {
                throw StripeError::refusedValue("permissions are for a page of your own, not for Stripe's.");
            }
            if (isset($given['permissions']['update_shipping_details'])) {
                if (str_starts_with($page, 'embedded')) {
                    throw StripeError::refusedValue('Stripe no longer takes permissions[update_shipping_details] for embedded Checkout.', 'permissions[update_shipping_details]');
                }
                if ($given['permissions']['update_shipping_details'] === 'server_only' && ! isset($given['shipping_address_collection'])) {
                    throw StripeError::refusedValue('permissions[update_shipping_details]=server_only needs shipping_address_collection.');
                }
            }
        }
        if (isset($given['customer'], $given['customer_email'])) {
            throw StripeError::refusedValue('A Checkout Session takes a customer or a customer_email, not both.', 'customer');
        }
        if (isset($given['discounts'], $given['allow_promotion_codes'])) {
            throw StripeError::refusedValue('A Checkout Session takes discounts or allow_promotion_codes, not both.', 'allow_promotion_codes');
        }
        if (isset($given['shipping_address_collection']) && is_array($given['payment_intent_data'] ?? null) && isset($given['payment_intent_data']['shipping'])) {
            throw StripeError::refusedValue('A Checkout Session asks for a shipping address or has one in payment_intent_data, not both.');
        }
        $end = $given['expires_at'] ?? null;
        if (is_int($end) && ($end < Clock::now() + self::SHORTEST || $end > Clock::now() + self::DAY + 60)) {
            throw StripeError::refusedValue('A Checkout Session expires between 30 minutes and 24 hours after it is made.');
        }
    }

    /**
     * @param  array<string, mixed>  $given
     * @param  array<array-key, mixed>  $lines
     */
    private function basket(array $given, array $lines, RecordedRequest $request, ?Customer $customer): Basket
    {
        $data = is_array($given['subscription_data'] ?? null) ? $given['subscription_data'] : [];
        $isPlan = ($given['mode'] ?? null) === 'subscription';
        $wanted = is_string($given['currency'] ?? null) ? strtolower($given['currency']) : null;
        if ($isPlan && $customer?->currency !== null) {
            $this->ensureOwnCurrency($customer->currency, $wanted, $lines, $request->account());
            $wanted = $customer->currency;
        }
        $basket = $this->reader->read($lines, $request->account(), isset($data['trial_period_days']) || isset($data['trial_end']), wanted: $wanted);
        $this->ensureSellable($basket, $isPlan);
        foreach ($basket->custom() === null ? [] : ['discounts', 'allow_promotion_codes'] as $name) {
            if (isset($given[$name]) && $given[$name] !== false && $given[$name] !== []) { // Checked in Stripe test mode on 2026-12-29.
                throw StripeError::refusedValue("A price whose amount the customer chooses takes no {$name}.", $name);
            }
        }
        $discounts = $this->discounts->read(Parameters::ofPage($request), new Purchase($customer->id ?? '', $request->account(), $basket->currency(), $basket->subtotal(), Clock::now()));
        $rates = $this->reader->rates($data['default_tax_rates'] ?? null, $request->account(), 'subscription_data[default_tax_rates]');

        return $basket->with(array_map(fn (Discount $discount): Discount => $discount->estimated(), $discounts), $rates, 0);
    }

    /** Whether the prices fit the mode. */
    private function ensureSellable(Basket $basket, bool $isPlan): void
    {
        foreach ($basket->items() as $place => $item) {
            if (! $isPlan && $item->price->recurring !== null) {
                throw StripeError::refusedValue('mode=payment takes prices for one payment only. Use mode=subscription for a recurring price.', "line_items[{$place}]");
            }
        }
        if ($isPlan && ! $basket->isRecurring()) {
            throw StripeError::refusedValue('mode=subscription needs a recurring price.');
        }
        if ($basket->hasOtherIntervals()) { // Checked in Stripe test mode on 2026-12-30.
            throw StripeError::refusedValue('Checkout takes recurring prices with the same interval and interval_count only.');
        }
    }

    /**
     * A customer with a currency subscribes in that one only, in every line. A single payment can have another one.
     *
     * Checked in Stripe test mode on 2026-12-29, on 2023-08-16, 2025-08-27.basil and 2026-12-16.endive.
     *
     * @link https://docs.stripe.com/payments/currencies/localize-prices/manual-currency-prices
     *
     * @param  string|null  $wanted  The currency that the request names.
     * @param  array<array-key, mixed>  $lines
     */
    private function ensureOwnCurrency(string $own, ?string $wanted, array $lines, ?string $account): void
    {
        $isPossible = $wanted === null || $wanted === $own;
        foreach ($lines as $line) {
            $isPossible = $isPossible && (! is_array($line) || $this->reader->isSoldIn($line, $own, $account));
        }
        if (! $isPossible) {
            throw StripeError::refusedValue("The currency of the customer is {$own}, so a subscription in Checkout has to be in that. Use prices that have it.");
        }
    }

    /** @return array<string, mixed> */
    private function values(Cart $cart, string $id, ?Customer $customer): array
    {
        $given = $cart->given;
        $isOlder = $cart->version->isBefore(ApiVersion::March2026);
        $mode = $given['mode'] ?? '';
        $page = is_string($given['ui_mode'] ?? null) ? $given['ui_mode'] : ($isOlder ? 'hosted' : 'hosted_page');
        $isInside = ! str_starts_with($page, 'hosted');
        $email = is_string($given['customer_email'] ?? null) ? $given['customer_email'] : $customer?->email;
        $creation = $given['customer_creation'] ?? ($mode === 'subscription' ? 'always' : 'if_required');

        return [
            ...array_diff_key($given, array_flip([...self::HANDLED, 'custom_fields', 'tax_id_collection', 'after_expiration'])),
            'ui_mode' => $page,
            'automatic_tax' => AutomaticTax::show($cart->basket->automaticTax),
            'client_secret' => $isInside ? "{$id}_secret_".bin2hex(random_bytes(12)) : null,
            'currency' => $cart->basket->currency() === '' ? $given['currency'] ?? null : $cart->basket->currency(),
            'branding_settings' => PageSettings::branding($given['branding_settings'] ?? null, $page),
            'consent_collection' => PageSettings::consent($given['consent_collection'] ?? null),
            'custom_fields' => PageSettings::fields($given['custom_fields'] ?? null, ['value' => null]),
            'custom_text' => (is_array($given['custom_text'] ?? null) ? $given['custom_text'] : []) + ['submit' => null],
            'customer_creation' => $customer === null ? $creation : null,
            'customer_details' => $email === null && $customer === null ? null : ['email' => $email, 'tax_exempt' => $mode === 'setup' ? null : $customer->taxExempt ?? 'none'],
            'collected_information' => $email === null && $customer === null ? null : ['shipping_details' => null],
            'expires_at' => $given['expires_at'] ?? Clock::now() + self::DAY,
            'invoice_creation' => $mode !== 'payment' ? null : self::invoiceCreation($cart),
            'metadata' => $given['metadata'] ?? [],
            ...(isset($given['name_collection']) ? ['name_collection' => PageSettings::names($given['name_collection'])] : []),
            'payment_method_collection' => $given['payment_method_collection'] ?? ($mode === 'payment' ? 'if_required' : 'always'),
            ...($cart->methods->types->excluded === null ? [] : ['excluded_payment_method_types' => $given['excluded_payment_method_types'] ?? []]),
            'payment_method_configuration_details' => $cart->methods->types->configurationDetails(),
            'payment_method_options' => $cart->methods->shown(),
            'payment_method_types' => $cart->methods->types->types,
            'payment_status' => $mode === 'setup' ? 'no_payment_required' : 'unpaid',
            'phone_number_collection' => $given['phone_number_collection'] ?? ['enabled' => false],
            'status' => 'open',
            'url' => $isInside ? null : "https://checkout.stripe.com/c/pay/{$id}",
            ...(str_starts_with(is_string($given['ui_mode'] ?? null) ? $given['ui_mode'] : '', 'embedded') ? ['redirect_on_completion' => $given['redirect_on_completion'] ?? 'always'] : []),
            ...($mode !== 'setup' && ($customer !== null || $creation === 'always') ? ['saved_payment_method_options' => (is_array($given['saved_payment_method_options'] ?? null) ? $given['saved_payment_method_options'] : []) + ['allow_redisplay_filters' => ['always'], 'payment_method_remove' => 'disabled']] : []),
            ...(is_array($given['tax_id_collection'] ?? null) && $given['tax_id_collection']['enabled'] === true ? ['tax_id_collection' => $given['tax_id_collection'] + ['required' => 'never']] : []),
            ...(is_array($given['after_expiration'] ?? null) && is_array($given['after_expiration']['recovery'] ?? null)
                ? ['after_expiration' => ['recovery' => $given['after_expiration']['recovery'] + ['allow_promotion_codes' => false]]]
                : []),
        ];
    }

    /** @return array<string, mixed> */
    private static function invoiceCreation(Cart $cart): array
    {
        $given = $cart->data('invoice_creation');
        $isOn = ($given['enabled'] ?? false) === true;
        $data = is_array($given['invoice_data'] ?? null) ? $given['invoice_data'] : [];

        return ['enabled' => $isOn, 'invoice_data' => $data + ['metadata' => []] + ($isOn ? ['issuer' => ConnectTerms::issuer(self::merchant($cart))] : [])];
    }

    private static function merchant(Cart $cart): ?string
    {
        $id = $cart->data('payment_intent_data')['on_behalf_of'] ?? null;

        return is_string($id) ? $id : null;
    }

    private function showBasket(Record $session, Cart $cart): void
    {
        $basket = $cart->basket;
        if ($basket->lines === []) {
            return;
        }
        $session->values = [
            'amount_subtotal' => $basket->subtotal(),
            'amount_total' => $basket->total(),
            'automatic_tax' => AutomaticTax::show($basket->automaticTax),
            'discounts' => array_map(fn (Discount $discount): array => $discount->code === null
                ? ['coupon' => $discount->coupon->id, 'promotion_code' => null]
                : ['coupon' => null, 'promotion_code' => $discount->code->id], $basket->discounts),
            'line_items' => $basket->list($this->library, self::PATH."/{$session->id}/line_items"),
            'shipping_cost' => $basket->shippingCost(),
            'shipping_cost.taxes' => $basket->shippingTaxes(),
            'total_details' => $basket->details(),
            'total_details.breakdown' => $basket->breakdown(),
        ] + $session->values;
    }

    /**
     * Compared in Stripe test mode on 2026-12-29, in the way in which the contract tests fill in the page.
     *
     * @link https://docs.stripe.com/payments/checkout/discounts#promotion-codes
     */
    public function enterPromotionCode(string $id, string $code): void
    {
        $session = $this->open($id);
        $cart = $this->carts[$id];
        if (! $session->is('allow_promotion_codes')) {
            throw new StripeFakeException("The page of the Checkout Session {$id} has no field for a promotion code. Create the session with allow_promotion_codes.");
        }
        if ($session->text('mode') === 'subscription' && self::startsUnpaid($cart) && ($cart->subscription ?? $cart->payment) !== null) {
            throw new StripeFakeException("The customer cannot use a promotion code for the Checkout Session {$id} after the first payment was declined, because in this API version the invoice of the subscription is final by then.");
        }
        try {
            $discount = $this->discounts->typed($code, $this->purchase($session, $cart))->estimated();
        } catch (StripeError $error) {
            throw new StripeFakeException("The customer cannot use the promotion code {$code}: {$error->getMessage()}");
        }
        $basket = $cart->basket->with([$discount], $cart->basket->rates, $cart->basket->shipping);
        try {
            CheckoutDates::ensureFitsDiscounts([$discount], $cart->data('subscription_data'));
        } catch (StripeError $error) {
            throw new StripeFakeException("The customer cannot use the promotion code {$code}: {$error->getMessage()}");
        }
        if (array_filter($basket->items(), fn (InvoiceItem $item): bool => $discount->appliesTo($item->price->product)) === []) {
            throw new StripeFakeException("The customer cannot use the promotion code {$code}: its coupon is for other products than those in the Checkout Session {$id}.");
        }
        if ($session->text('mode') === 'payment' && $basket->total() > 0 && ChargeLimits::isTooSmall($basket->total(), $basket->currency())) {
            throw new StripeFakeException("The customer cannot use the promotion code {$code}: what is left to pay is too small to charge.");
        }
        if ($session->text('mode') === 'subscription' && self::startsUnpaid($cart) && $basket->total() > 0 && ChargeLimits::isTooSmall($basket->total(), $basket->currency())) {
            throw new StripeFakeException("stripe-fake does not support a promotion code that leaves so little to pay for the Checkout Session {$id} in this API version.");
        }
        $cart->basket = $this->shorten($session, $cart, $basket);
        if ($session->text('mode') === 'subscription' && $cart->version->isBefore(ApiVersion::March2025)) {
            // The page shows what is left to pay, and the session only once it is paid. Checked in Stripe test mode on 2026-12-29.
            $session->values['discounts'] = [['coupon' => null, 'promotion_code' => $discount->code?->id]];

            return;
        }
        $this->showBasket($session, $cart);
    }

    /** Only an application with a form of its own has a button for it. */
    public function removePromotionCode(string $id): void
    {
        $session = $this->open($id);
        $cart = $this->carts[$id];
        if (! $session->is('allow_promotion_codes') || $cart->subscription !== null) {
            throw new StripeFakeException("The customer has no promotion code to take off the Checkout Session {$id}.");
        }
        $cart->basket = $this->shorten($session, $cart, $cart->basket->with([], $cart->basket->rates, $cart->basket->shipping));
        $this->showBasket($session, $cart);
    }

    /** With what a subscription costs until its first full period. */
    private function shorten(Record $session, Cart $cart, Basket $basket): Basket
    {
        return $this->dates->shorten($basket, $cart->data('subscription_data'), $this->vault->customer($session->text('customer') ?? '', $session->account)?->now() ?? Clock::now(), $session->account, $cart->mode(), $cart->version);
    }

    /** The shipping counts for a minimum amount, and tax does not. Checked in Stripe test mode on 2026-12-29. */
    private function purchase(Record $session, Cart $cart): Purchase
    {
        return new Purchase($session->text('customer') ?? '', $session->account, $cart->basket->currency(), $cart->basket->subtotal() + $cart->basket->shipping, Clock::now());
    }

    /** Somebody else can have used a coupon or a code since the session got it. Stripe then takes it off the page. Checked in Stripe test mode on 2026-12-29. */
    private function ensureStillValid(Record $session, Cart $cart): void
    {
        foreach ($cart->subscription === null ? $cart->basket->discounts : [] as $discount) { // The subscription has them already.
            try {
                $this->discounts->ensureStillValid($discount, $this->purchase($session, $cart));
            } catch (StripeError $error) {
                $cart->basket = $cart->basket->with([], $cart->basket->rates, $cart->basket->shipping);
                $this->showBasket($session, $cart);

                throw new StripeFakeException("The customer cannot pay, because the discount is gone: {$error->getMessage()} The page now shows the full price, and completes() pays that.");
            }
        }
    }

    /** @link https://docs.stripe.com/payments/during-payment/charge-shipping */
    public function chooseShipping(string $id, string $rate): void
    {
        $session = $this->open($id);
        $cart = $this->carts[$id];
        foreach ($session->map('shipping_options') as $option) {
            $chosen = is_array($option) && is_string($option['shipping_rate'] ?? null) ? $this->library->record('shipping_rate', $option['shipping_rate'], $session->account) : null;
            if ($chosen !== null && ($chosen->id === $rate || $chosen->text('display_name') === $rate)) {
                $cart->basket = $cart->basket->sentWith($chosen);
                $this->showBasket($session, $cart);

                return;
            }
        }

        throw new StripeFakeException("The Checkout Session {$id} has no shipping option '{$rate}'. Give the ID or the display name of one of its shipping_options.");
    }

    /** @link https://docs.stripe.com/payments/checkout/pay-what-you-want */
    public function chooseAmount(string $id, int $amount): void
    {
        $session = $this->open($id);
        $cart = $this->carts[$id];
        $custom = $cart->basket->custom() ?? throw new StripeFakeException("The customer cannot choose what to pay for the Checkout Session {$id}. That takes a price with custom_unit_amount.");
        $currency = $cart->basket->currency();
        $least = $custom['minimum'] ?? 0;
        $most = $custom['maximum'] ?? Catalogue::MOST_CHOSEN;
        if ($amount < $least || $amount > $most || ChargeLimits::isTooSmall($amount, $currency)) {
            throw new StripeFakeException("The customer cannot choose to pay {$amount}: the price takes ".($least === 0 ? 'the smallest amount that can be charged' : $least)." to {$most} ({$currency}).");
        }
        $cart->basket = $cart->basket->costing($amount);
        $this->showBasket($session, $cart);
    }

    private function ensureChosen(Record $session, Cart $cart): void
    {
        if ($cart->basket->custom() !== null && $cart->basket->subtotal() === 0) {
            throw new StripeFakeException("The price of the Checkout Session {$session->id} has no preset amount, so the customer has to choose one. Call choosesAmount() first.");
        }
    }

    /**
     * @link https://docs.stripe.com/payments/collect-addresses
     *
     * @param  array<string, mixed>  $details
     * @return array{name: string, address: array<string, string>}|null
     */
    private function sentTo(Record $session, array $details): ?array
    {
        if (! isset($details['shipping'])) {
            if ($this->requiresAddress && $this->carts[$session->id]->sentTo === null && $session->map('shipping_address_collection') !== []) {
                throw new StripeFakeException("The page of the Checkout Session {$session->id} asks for a shipping address, so the customer cannot complete it without one. Give completes() the detail 'shipping'.");
            }

            return null;
        }
        $given = is_array($details['shipping']) ? $details['shipping'] : [];
        $address = array_filter(Library::named(is_array($given['address'] ?? null) ? $given['address'] : []), is_string(...));
        $countries = $session->map('shipping_address_collection')['allowed_countries'] ?? null;
        if (! is_array($countries)) {
            throw new StripeFakeException("The page of the Checkout Session {$session->id} does not ask for a shipping address. Create the session with shipping_address_collection.");
        }
        $name = $given['name'] ?? $details['name'] ?? null;
        $unknown = [...array_diff(array_keys($given), ['name', 'address']), ...array_diff(array_keys($address), self::ADDRESS)];
        if (! is_string($name) || ! isset($address['country']) || $unknown !== []) {
            throw new StripeFakeException('The shipping details take a name and an address with a country'.($unknown === [] ? '.' : ', and not '.implode(', ', $unknown).'.'));
        }
        if (! in_array($address['country'], $countries, true)) {
            throw new StripeFakeException("The customer cannot have it sent to {$address['country']}. The Checkout Session {$session->id} allows ".implode(', ', array_filter($countries, is_string(...))).'.');
        }

        return ['name' => $name, 'address' => $address];
    }

    /** @param  array<string, mixed>  $details */
    public function complete(string $id, ?string $card, array $details): void
    {
        $session = $this->open($id);
        $cart = $this->carts[$id];
        $this->see($id);
        if ($card !== null) {
            $this->ensureOffered($card, $session, $cart);
        }
        if ($card === null && $this->needsCard($session, $cart)) {
            throw new StripeFakeException("The Checkout Session {$id} asks for a card, so the customer cannot complete it without one.");
        }
        $payer = $session->account ?? (is_string($behalf = $cart->data('payment_intent_data')['on_behalf_of'] ?? $cart->data('subscription_data')['on_behalf_of'] ?? null) ? $behalf : null);
        if ($card !== null && $this->accounts->takesNoPayments($payer)) {
            throw new StripeFakeException("The account {$payer} cannot take payments yet, because Stripe still needs information about it. Call connectedAccount('{$payer}')->finishesOnboarding() first.");
        }
        $this->ensureChosen($session, $cart);
        $this->ensureTakesTaxId($session, $details);
        $billing = $this->billingDetails($session, $details);
        $cart->sentTo = $this->sentTo($session, $details) ?? $cart->sentTo;
        $this->findForTax($session, $cart, $details);
        $this->ensureStillValid($session, $cart);
        $this->ensureCanCharge($session, $cart);
        $isFree = $session->text('mode') === 'payment' && $cart->basket->total() === 0;
        $method = $card === null || $isFree ? null : $this->newCard($card, $billing, $session, $details);
        if ($method !== null && is_string($details['wallet'] ?? null)) { // From a button of the elements.
            $method->wallet = $details['wallet'];
        }
        if ($card !== null && $method !== null && $this->isStopped($session, $cart, $method)) { // The page says that the card was declined, and stays open.
            $this->attempt($id, $card, $details, $this->payments->blockOnPage(...));

            return;
        }
        $customer = $this->customer($session, $cart, $billing, $details);

        $done = match ($session->text('mode')) {
            'setup' => $this->save($session, $cart, $method),
            'subscription' => $this->subscribe($session, $cart, $method, $customer),
            default => $this->pay($session, $cart, $method, $customer),
        };
        $session->values = [
            ...$done,
            'status' => 'complete',
            '_completed' => Clock::now(),
            'url' => null,
            'client_secret' => null,
            'customer' => $customer?->id,
            'customer_details' => [
                ...$billing->toArray($cart->version),
                ...self::names($details, $cart),
                // Nobody asks for an address then. Checked in Stripe test mode on 2026-12-28.
                ...($card === null || $session->text('mode') === 'setup' ? ['address' => null] : []),
                ...($cart->taxedAt === null ? [] : ['address' => $cart->taxedAt]),
                'tax_exempt' => $session->text('mode') === 'setup' ? null : $customer->taxExempt ?? 'none',
                'tax_ids' => is_array($details['tax_id'] ?? null) ? [$details['tax_id']] : [],
            ],
            ...($session->text('customer') === null && $customer !== null ? ['collected_information' => ['shipping_details' => null]] : []),
            ...self::shownShipping($cart, self::names($details, $cart)),
            ...(isset($details['consent']) ? ['consent' => $details['consent']] : []), // Only the page of the local server asks for it.
            'custom_fields' => self::filledIn($session->map('custom_fields'), is_array($details['custom_fields'] ?? null) ? $details['custom_fields'] : []),
        ] + $session->values;
        if ($method !== null && $customer !== null && ($details['save'] ?? false) === true) { // Only the page asks for it.
            $method->allowRedisplay = 'always';
            if ($method->customer === null) {
                $this->inside->call('POST /v1/payment_methods/{id}/attach', ['customer' => $customer->id], $session->account, $cart->version, $method->id);
            }
        }
        $this->events->record('checkout.session.completed', $session);
        $this->countForLink($session);
        $invoice = $cart->subscription?->latestInvoice;
        if ($invoice?->isAwaited === true && ! $invoice->isAttempted) { // Checked in Stripe test mode on 2026-12-29.
            $before = clone $invoice;
            $invoice->isAttempted = true;
            $this->events->changed('invoice.updated', $before, $invoice);
        }
    }

    /** Whether a rule of Radar stops the payment, or the first one of a subscription. */
    private function isStopped(Record $session, Cart $cart, PaymentMethod $method): bool
    {
        if ($session->text('mode') === 'setup' || $cart->basket->total() === 0) {
            return false;
        }
        $payment = $cart->payment === null ? new PaymentIntent($cart->basket->total(), $cart->basket->currency(), 'automatic', 'automatic', null, $session->account) : clone $cart->payment;
        $data = $cart->data('payment_intent_data');
        $payment->isFromCheckout = true;
        $payment->customer = $session->text('customer');
        $payment->metadata = is_array($data['metadata'] ?? null) ? $data['metadata'] : [];
        $payment->description = is_string($data['description'] ?? null) ? $data['description'] : null;
        $payment->shipping = $cart->sentTo === null ? null : ShippingDetails::entered($cart->sentTo);

        return $this->payments->wouldBlock($payment, $method);
    }

    /** A payment link with a limit counts its sessions, and the last one switches it off. Checked in Stripe test mode on 2026-12-30. */
    private function countForLink(Record $session): void
    {
        $link = $this->library->record('payment_link', $session->text('payment_link') ?? '', $session->account);
        $sessions = $link?->map('restrictions')['completed_sessions'] ?? null;
        if ($link === null || ! is_array($sessions)) {
            return;
        }
        $before = clone $link;
        $count = (is_int($sessions['count'] ?? null) ? $sessions['count'] : 0) + 1;
        $link->values['restrictions'] = ['completed_sessions' => ['count' => $count] + $sessions];
        if ($count >= $sessions['limit']) {
            $before->values['restrictions'] = $link->values['restrictions']; // Stripe only says that it is not active any more.
            $link->values['active'] = false;
            $this->events->changed('payment_link.updated', $before, $link);
        }
    }

    /** Whether the page has this way to pay. When the session names no types, the fake cannot know which ones the account has, and takes every one. */
    private function ensureOffered(string $name, Record $session, Cart $cart): void
    {
        $saved = $this->savedCard($name, $session);
        $card = $saved->testCard ?? $name;
        if (TestCards::isKnown($card) && TestCards::refusal($card, $this->takesMoney($session->id)) !== null) {
            throw new StripeFakeException("Banks or Stripe always decline {$card}. Use declines() for that, or complete the session with another card.");
        }
        $refusal = TestCards::isKnown($card) ? $cart->methods->refusal($card) : null;
        if ($refusal !== null) {
            throw new StripeFakeException("The page of the Checkout Session {$session->id} does not take {$card}, because {$refusal}.");
        }
        if ($saved !== null) {
            return;
        }
        $isAccount = TestBankAccounts::isNamed($name);
        if (TestCards::isKnown($name) && ! $isAccount) {
            $type = PaymentTypes::CARD;
        } elseif ($isAccount || RedirectMethods::isKnown($name)) {
            $type = $isAccount ? TestBankAccounts::type($name) : $name;
        } else {
            throw new StripeFakeException("completes() takes the name of a test card, such as pm_card_visa, of a test bank account, such as pm_bacsDebit_success, or a type such as klarna, not '{$name}'.");
        }
        if (PaymentTypes::isSwitchedOff($type)) {
            throw new StripeFakeException("The page of the Checkout Session {$session->id} does not have the payment method type {$type}, because the test switched it off.");
        }
        $limit = $session->text('mode') === 'payment' ? RedirectMethods::outsideLimits($type, $cart->basket->total(), $cart->basket->currency()) : null;
        if ($limit !== null) {
            throw new StripeFakeException("The page of the Checkout Session {$session->id} does not offer {$type}: {$limit->getMessage()}");
        }
        if (! $cart->methods->offer($type)) {
            throw new StripeFakeException("The page of the Checkout Session {$session->id} does not have the payment method type {$type}. It has ".implode(', ', $cart->methods->types->types).'.');
        }
        if ($type === PaymentTypes::CARD) {
            return;
        }
        $mode = $session->text('mode');
        $isInvoiced = ($cart->data('invoice_creation')['enabled'] ?? false) === true;
        $usage = $mode === 'payment' ? $cart->data('payment_intent_data')['setup_future_usage'] ?? null : 'off_session';
        $usage = $cart->methods->types->usage($type, is_string($usage) ? $usage : null);
        if (! $isAccount && $usage !== null && ! RedirectMethods::isUnknown($type, $usage) && (! in_array($usage, RedirectMethods::usages($type), true) || ($mode === 'subscription' && ! RedirectMethods::paysSubscriptions($type)))) {
            throw new StripeFakeException("The page of the Checkout Session {$session->id} does not have the payment method type {$type}, because it cannot be saved for later payments ".($mode === 'subscription' ? 'by subscriptions.' : "with {$usage}."));
        }
        $problem = match (true) {
            $isAccount && $mode === 'subscription' && TestBankAccounts::isUnverified($name) => 'an account that waits for microdeposits',
            $type === PaymentTypes::ACSS => 'payment_method_options for its mandate',
            ! $isAccount && $usage !== null && RedirectMethods::isUnknown($type, $usage) => 'setup_future_usage=on_session, which Stripe does not document,',
            RedirectMethods::isRefused($type) => 'a payment method that Stripe has discontinued',
            $isAccount && $isInvoiced => 'invoice_creation',
            default => null,
        };
        if ($problem !== null) {
            throw new StripeFakeException("stripe-fake does not support completing a Checkout Session by {$type} with {$problem}.");
        }
        if ($mode !== 'setup') {
            try {
                PaymentTypes::ensureTakes($type, $cart->basket->currency(), $cart->methods->types->captureMethod($type, ($cart->data('payment_intent_data')['capture_method'] ?? null) === 'manual' ? 'manual' : 'automatic'));
            } catch (StripeError $error) {
                throw new StripeFakeException("The page of the Checkout Session {$session->id} does not have the payment method type {$type}. {$error->getMessage()}");
            }
        }
    }

    /**
     * Days later the money of a bank debit has arrived, or not. Checked in Stripe test mode on 2026-12-29.
     *
     * @link https://docs.stripe.com/payments/checkout/fulfill-orders#delayed-notification
     */
    public function paymentEnded(PaymentIntent $payment): void
    {
        $session = $this->awaited[$payment->id] ?? null;
        if ($session === null) {
            return;
        }
        unset($this->awaited[$payment->id]);
        if ($payment->status === 'succeeded') {
            $session->values = ['payment_status' => 'paid'] + $session->values;
        }
        $this->events->record('checkout.session.async_payment_'.($payment->status === 'succeeded' ? 'succeeded' : 'failed'), $session);
    }

    /**
     * Older API versions have it in a field of its own.
     *
     * @param  array<string, string|null>  $names
     * @return array<string, mixed>
     */
    private static function shownShipping(Cart $cart, array $names = []): array
    {
        if ($cart->sentTo === null) {
            return array_filter($names) === [] ? [] : ['collected_information' => ['shipping_details' => null] + $names];
        }
        $shown = ShippingDetails::entered($cart->sentTo);

        return ['collected_information' => ['shipping_details' => $shown] + $names, 'shipping_details' => $shown];
    }

    /** Another shipping option can leave too little to charge after a promotion code. The page then refuses every card. Checked in Stripe test mode on 2026-12-29. */
    private function ensureCanCharge(Record $session, Cart $cart): void
    {
        try {
            ChargeLimits::ensureTotal($cart->basket->total(), $cart->basket->currency(), $session->text('mode') === 'subscription');
        } catch (StripeError $error) {
            throw new StripeFakeException("The customer cannot pay for the Checkout Session {$session->id}: {$error->getMessage()}");
        }
    }

    /**
     * The bank turned the card down, and the page stays open.
     *
     * @param  array<string, mixed>  $details  What the customer has filled in, when there is a page.
     */
    public function decline(string $id, string $declineCode, array $details = []): void
    {
        $this->attempt($id, 'pm_card_visa', $details, function (PaymentIntent $payment) use ($declineCode): void {
            $card = $this->vault->card($payment->paymentMethod);
            if ($card !== null && $payment->types->wantAuthentication($card)) { // Its bank acknowledges that first. Checked in Stripe test mode on 2026-12-30.
                $this->payments->askOnPage($payment, $card);
            }
            $this->payments->decline($payment, $declineCode);
        });
    }

    /**
     * The customer did not authenticate the card, or did not approve the payment on the page of a method such as klarna. The page stays open.
     *
     * It follows the documentation.
     *
     * @link https://docs.stripe.com/error-codes#payment-intent-authentication-failure
     *
     * @param  array<string, mixed>  $details
     */
    public function refuse(string $id, string $method, array $details): void
    {
        $this->attempt($id, $method, $details, function (PaymentIntent $payment) use ($method): void {
            $payment->types = $payment->types->including(RedirectMethods::isKnown($method) ? $method : PaymentTypes::CARD);
            $payment->requireAction(null, RedirectMethods::isKnown($method) ? NextAction::leave($method, $payment->id, null, $payment->types->wantedFor($method)) : null);
            $this->payments->announce($payment);
            RedirectMethods::isKnown($method) ? $this->payments->refuse($payment) : $payment->fail([
                'type' => 'invalid_request_error',
                'code' => 'payment_intent_authentication_failure',
                'message' => 'The provided PaymentMethod has failed authentication. You can provide payment_method_data or a new PaymentMethod to attempt to fulfill this PaymentIntent again.',
            ], $this->vault->card($payment->paymentMethod));
        });
    }

    /**
     * @param  array<string, mixed>  $details
     * @param  Closure(PaymentIntent): mixed  $fail
     */
    private function attempt(string $id, string $method, array $details, Closure $fail): void
    {
        $session = $this->open($id);
        $cart = $this->carts[$id];
        $this->see($id);
        $this->ensureChosen($session, $cart);
        if ($session->text('mode') === 'setup' || $cart->basket->total() === 0) {
            throw new StripeFakeException("stripe-fake does not support declines() for the Checkout Session {$id}, which takes no payment.");
        }
        if (isset($details['address'])) {
            $this->findForTax($session, $cart, $details);
        }
        if ($cart->basket->automaticTax?->isLocated() === false) {
            throw new StripeFakeException("stripe-fake does not support declines() for the Checkout Session {$id}, which has automatic tax and no address yet. Use a customer who has one.");
        }
        $this->ensureCanCharge($session, $cart);
        $customer = $this->vault->customer($session->text('customer') ?? '', $session->account);
        $isPlan = $session->text('mode') === 'subscription';
        $payment = $isPlan && $customer !== null && self::startsUnpaid($cart)
            ? $this->unpaidStart($session, $cart, $customer)
            : $cart->payment ?? $this->newPayment($session, $cart, $customer?->id);
        $payment->paymentMethod = $this->newCard($method, $this->billingDetails($session, $details), $session, $details)->id;
        $fail($payment);
        $this->payments->announce($payment);
        if ($cart->subscription !== null) {
            $session->values = ['subscription' => $cart->subscription->id, 'invoice' => $cart->subscription->latestInvoice?->id] + $session->values;

            return;
        }
        $cart->payment = $payment;
        if (! $isPlan) {
            $session->values['payment_intent'] = $payment->id;
        } elseif ($customer !== null) {
            $this->billing->useCurrency($customer, $cart->basket->currency());
        }
    }

    /** Whether the page asks for a way to pay now. A promotion code can change that. */
    public function asksForCard(string $id): bool
    {
        return $this->takesMoney($id) || $this->needsCard($this->open($id), $this->carts[$id]);
    }

    /** Whether money is taken as soon as the customer has filled in the page. */
    public function takesMoney(string $id): bool
    {
        $session = $this->open($id);

        $basket = $this->carts[$id]->basket;

        return $session->text('mode') !== 'setup' && ($basket->total() > 0 || ($basket->custom() !== null && $basket->subtotal() === 0)); // Still to be chosen.
    }

    /** Whether the bank asks the customer who they are because the session wants it. Another card passes without a question. Checked in Stripe test mode on 2026-12-30. */
    public function wantsAnswer(string $id, string $testCard): bool
    {
        return $this->carts[$id]->methods->types->asksToAuthenticate() && TestCards::isEnrolled($testCard);
    }

    /** @return list<string> The types of payment method that the page offers and the fake can complete it with. When the session names none, only the most common. */
    public function waysToPay(string $id): array
    {
        $session = $this->open($id);

        $cart = $this->carts[$id];
        $isNamed = $cart->methods->types->namedBy !== null;

        return array_values(array_filter([PaymentTypes::CARD, ...PaymentTypes::debits(), ...($isNamed ? RedirectMethods::types() : RedirectMethods::COMMON)], function (string $type) use ($session, $id): bool {
            try {
                $this->ensureOffered($type === PaymentTypes::CARD ? 'pm_card_visa' : TestBankAccounts::SUCCESS[$type] ?? $type, $session, $this->carts[$id]);

                return true;
            } catch (StripeFakeException) {
                return false;
            }
        }));
    }

    /** What the page shows, which older API versions keep out of the session until it is paid. */
    public function basketOf(string $id): Basket
    {
        return $this->carts[$id]->basket;
    }

    /** @return array<array-key, mixed> What the session said about its subscription, such as a trial. */
    public function subscriptionDataOf(string $id): array
    {
        return $this->carts[$id]->data('subscription_data');
    }

    private function needsCard(Record $session, Cart $cart): bool
    {
        return match ($session->text('mode')) {
            'payment' => $cart->basket->total() > 0,
            'subscription' => $cart->basket->total() > 0 || $session->text('payment_method_collection') === 'always' || CheckoutDates::areFree($cart->data('subscription_data')),
            default => true,
        };
    }

    /** @param  array<string, mixed>  $details */
    private function billingDetails(Record $session, array $details): BillingDetails
    {
        $email = $details['email'] ?? $session->map('customer_details')['email'] ?? 'customer@example.com';
        $contact = array_filter(['email' => $email, 'name' => $details['name'] ?? null, 'phone' => $details['phone'] ?? null], is_string(...));
        $address = is_array($details['address'] ?? null) ? array_intersect_key($details['address'], array_flip(self::ADDRESS)) : [];

        return new BillingDetails($contact, array_filter(Library::named($address), is_string(...)));
    }

    /** @param  array<string, mixed>  $details */
    private function newCard(string $name, BillingDetails $billing, Record $session, array $details): PaymentMethod
    {
        $saved = $this->savedCard($name, $session);
        if ($saved !== null) {
            return $saved;
        }
        $card = $this->vault->makeCard($name, $session->account);
        if (is_array($typed = $details['expiry'] ?? null) && is_int($typed[0] ?? null) && is_int($typed[1] ?? null)) {
            [$card->expiryMonth, $card->expiryYear] = $typed;
        }
        $card->billingDetails = RedirectMethods::details($card->type(), $billing);
        $wanted = $this->carts[$session->id]->data('payment_method_data')['allow_redisplay'] ?? null;
        $card->allowRedisplay = is_string($wanted) ? $wanted : ($session->text('mode') === 'setup' ? 'always' : 'limited'); // Checked in Stripe test mode on 2026-12-30.
        $card->bank = $card->type() === 'fpx' ? 'maybank2u' : null;

        return $card;
    }

    /**
     * An existing customer stays as they are, unless customer_update says otherwise.
     *
     * @link https://docs.stripe.com/payments/existing-customers
     *
     * @param  array<string, mixed>  $details
     */
    private function customer(Record $session, Cart $cart, BillingDetails $billing, array $details): ?Customer
    {
        $id = $session->text('customer');
        $filled = $billing->toArray($cart->version);
        $filled = array_filter(array_intersect_key($filled, ['address' => 1, 'email' => 1, 'name' => 1, 'phone' => 1]), fn (mixed $value): bool => $value !== null);
        if (! isset($details['address'])) {
            unset($filled['address']);
        }
        if ($id !== null) {
            $new = array_intersect_key($filled + ['shipping' => $cart->sentTo], array_filter($cart->data('customer_update'), fn (mixed $when): bool => $when === 'auto'));
            if (array_filter($new) !== []) {
                $this->inside->call('POST /v1/customers/{id}', self::sent(array_filter($new)), $session->account, $cart->version, $id);
            }
        } elseif ($session->text('mode') === 'subscription' || ($session->text('mode') === 'payment' && $session->text('customer_creation') === 'always')) {
            $id = $this->inside->make('POST /v1/customers', self::sent($filled), $session->account, $cart->version);
            if ($cart->sentTo !== null) { // As a change of its own. Checked in Stripe test mode on 2026-12-29.
                $this->inside->call('POST /v1/customers/{id}', self::sent(['shipping' => $cart->sentTo]), $session->account, $cart->version, $id);
            }
        }

        $this->saveTaxId($details, $session, $cart, $id);

        return $id === null ? null : $this->vault->customer($id, $session->account);
    }

    /**
     * What a request sends for these, without the lines of an address that are empty.
     *
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private static function sent(array $values): array
    {
        return array_map(fn (mixed $value): mixed => is_array($value) ? array_filter(self::sent(Library::named($value)), fn (mixed $line): bool => $line !== null) : $value, $values);
    }

    /** @return array<string, mixed> What the session then shows. */
    private function pay(Record $session, Cart $cart, ?PaymentMethod $card, ?Customer $customer): array
    {
        $this->giveDiscounts($session, $cart, $customer);
        if ($card === null) {
            if ($cart->payment !== null) { // Of an attempt that failed, before a promotion code for all of it. Checked in Stripe test mode on 2026-12-29.
                $cart->payment->cancel('automatic');
                $this->payments->announce($cart->payment);
            }

            return ['payment_intent' => null, 'payment_status' => 'paid'];
        }
        $invoice = null;
        if ($cart->data('invoice_creation')['enabled'] ?? false) {
            $invoice = $this->invoice($session, $cart, $customer ?? throw new StripeFakeException('stripe-fake supports invoice_creation only for a session with a customer, or with customer_creation=always.'), $card->billingDetails);
        }
        $payment = $cart->payment ?? $this->newPayment($session, $cart, $customer?->id);
        if ($cart->payment !== null) { // What the customer changed after an attempt that failed.
            $payment->amount = $cart->basket->total();
            $payment->amountDetails = self::amountDetails($payment, $cart);
            $payment->shipping = $cart->sentTo === null ? $payment->shipping : ShippingDetails::entered($cart->sentTo);
        }
        $payment->paymentMethod = $card->id;
        $payment->types = $payment->types->including($card->type());
        $this->payments->lastAttempted = $payment;
        $this->charge($payment, $card, $session);
        if ($invoice !== null) {
            $payment->invoice = $invoice;
            $invoice->payment = $payment;
            $invoice->pay();
            foreach (['created', 'finalized', 'paid', 'payment_succeeded', 'sent'] as $what) {
                $this->events->record("invoice.{$what}", $invoice);
            }
        }

        return ['payment_intent' => $payment->id, 'payment_status' => $payment->status === 'succeeded' ? 'paid' : 'unpaid', 'invoice' => $invoice?->id];
    }

    /** By card and on another page the money is there at once, and from a bank account it takes days. */
    private function charge(PaymentIntent $payment, PaymentMethod $method, Record $session): void
    {
        if (PaymentTypes::isDebit($method->type())) {
            $this->payments->debit($payment, $method);
            $this->awaited[$payment->id] = $session;
        } else {
            $this->payments->askOnPage($payment, $method);
            $this->payments->succeed($payment);
        }
        $this->payments->announce($payment);
    }

    private function newPayment(Record $session, Cart $cart, ?string $customer): PaymentIntent
    {
        $isPlan = $session->text('mode') === 'subscription';
        $data = $cart->data('payment_intent_data');
        if (is_array($data['transfer_data'] ?? null) && is_int($data['transfer_data']['amount'] ?? null)) {
            // What the customer chose can cost less than the session did when it was made. Stripe does not document what is passed on then.
            $data['transfer_data']['amount'] = min($data['transfer_data']['amount'], $cart->basket->total());
        }
        $id = $this->inside->make('POST /v1/payment_intents', [
            'amount' => $cart->basket->total(),
            'currency' => $cart->basket->currency(),
            ...($customer === null ? [] : ['customer' => $customer]),
            ...array_diff_key($data, ['statement_descriptor' => 1]),
            ...($cart->sentTo === null ? [] : ['shipping' => $cart->sentTo]),
            ...($isPlan ? ['capture_method' => 'automatic', 'description' => 'Subscription creation', 'setup_future_usage' => 'off_session'] : []), // Checked in Stripe test mode on 2026-12-29.
        ], $session->account, $cart->version);
        $payment = $this->payments->onAnyAccount($id) ?? throw new StripeFakeException("The payment {$id} is gone.");
        $payment->isFromCheckout = true;
        $payment->automaticPaymentMethods = null; // Checkout shows the methods itself.
        $payment->types = $payment->types->ofSession($cart->methods->types);
        $payment->statementDescriptor = is_string($data['statement_descriptor'] ?? null) ? $data['statement_descriptor'] : null;
        $payment->amountDetails = $isPlan ? [] : self::amountDetails($payment, $cart);

        return $payment;
    }

    /** @return array<string, mixed> */
    private static function amountDetails(PaymentIntent $payment, Cart $cart): array
    {
        return $payment->captureFor(PaymentTypes::CARD) === 'manual' ? [] : [
            'shipping' => ['amount' => $cart->basket->shipping, 'from_postal_code' => null, 'to_postal_code' => null],
            'tax' => ['total_tax_amount' => $cart->basket->details()['amount_tax']],
        ];
    }

    /** @link https://docs.stripe.com/payments/checkout/receipts#paid-invoices */
    private function invoice(Record $session, Cart $cart, Customer $customer, BillingDetails $billing): Invoice
    {
        $data = $cart->data('invoice_creation')['invoice_data'] ?? null;
        $data = is_array($data) ? $data : [];
        $lines = array_map(fn (InvoiceItem $item): InvoiceLine => InvoiceLine::ofItem($item), $this->itemsFor($cart, $customer));
        $invoice = Invoice::manual($customer, $cart->basket->currency(), $lines, null, $this->billing->nextToRenew($customer));
        $invoice->discounts = $cart->basket->discounts;
        $invoice->description = is_string($data['description'] ?? null) ? $data['description'] : null;
        $invoice->footer = is_string($data['footer'] ?? null) ? $data['footer'] : null;
        $invoice->metadata = is_array($data['metadata'] ?? null) ? $data['metadata'] : [];
        $shared = $cart->data('payment_intent_data'); // Shown before 2025-03-31.basil. Checked in Stripe test mode on 2026-12-31.
        $to = is_array($shared['transfer_data'] ?? null) ? $shared['transfer_data'] : [];
        $invoice->terms = new ConnectTerms(
            is_int($shared['application_fee_amount'] ?? null) ? $shared['application_fee_amount'] : null,
            self::merchant($cart),
            is_string($to['destination'] ?? null) ? $to['destination'] : null,
            is_int($to['amount'] ?? null) ? $to['amount'] : null,
        );
        $invoice->issuer = ConnectTerms::issuer(self::merchant($cart));
        $invoice->collectionMethod = 'send_invoice';
        $invoice->dueDate = Clock::now();
        $cost = $session->map('shipping_cost');
        $invoice->shippingCost = $cost === [] ? null : $cost;
        $invoice->shippingRate = $cart->basket->shippingRate;
        $invoice->automaticTax = $cart->basket->automaticTax;
        $invoice->shippingDetails = $cart->sentTo === null ? null : array_diff_key(ShippingDetails::entered($cart->sentTo), ['carrier' => 1, 'tracking_number' => 1]);
        $invoice->finalize();
        $address = $cart->taxedAt ?? $billing->toArray($cart->version)['address'];
        $invoice->billTo(is_array($address) ? $address : null);
        $this->billing->addInvoice($invoice);

        return $invoice;
    }

    /** @return list<InvoiceItem> The same for this customer. */
    private function itemsFor(Cart $cart, Customer $customer): array
    {
        return array_map(function (InvoiceItem $item) use ($customer): InvoiceItem {
            $new = new InvoiceItem($customer->id, $item->price, $item->quantity, $item->amount, $item->account);
            $new->description = $item->description;
            $new->taxRates = $item->taxRates;

            return $new;
        }, $cart->basket->items());
    }

    /** @return array<string, mixed> */
    private function subscribe(Record $session, Cart $cart, ?PaymentMethod $card, ?Customer $customer): array
    {
        assert($customer !== null);
        if ($card !== null) {
            if (RedirectMethods::isKnown($card->type())) { // The customer agrees to it on the page of the provider.
                $card->isApproved = true;
                $card->mandate = RedirectMethods::hasMandate($card->type()) ? Id::make('mandate') : null;
                $card->setUpFor = 'off_session';
            }
            $this->inside->call('POST /v1/payment_methods/{id}/attach', ['customer' => $customer->id], $session->account, $cart->version, $card->id);
        }
        if (self::startsUnpaid($cart)) {
            $payment = $this->unpaidStart($session, $cart, $customer);
            if ($card !== null) {
                $this->payments->useForInvoice($payment, $card);
                $this->charge($payment, $card, $session);
            }
        } else {
            $this->start($session, $cart, $customer, $card);
        }

        $invoice = $cart->subscription?->latestInvoice;
        if ($invoice?->isAwaited === true && $invoice->payment !== null) {
            $this->awaited[$invoice->payment->id] = $session;
        }

        // Without an invoice, as for usage alone in newer API versions, it stays unpaid. Checked in Stripe test mode on 2026-12-29.
        return ['subscription' => $cart->subscription?->id, 'invoice' => $invoice?->id, 'payment_status' => match (true) {
            CheckoutDates::areFree($cart->data('subscription_data')) => 'no_payment_required',
            $invoice === null, $invoice->isAwaited => 'unpaid',
            default => 'paid',
        }];
    }

    /** In the older API version the subscription is there before the customer has paid. Checked in Stripe test mode on 2026-12-28. */
    private static function startsUnpaid(Cart $cart): bool
    {
        return $cart->version->isBefore(ApiVersion::March2025) && $cart->basket->total() > 0;
    }

    private function unpaidStart(Record $session, Cart $cart, Customer $customer): PaymentIntent
    {
        $subscription = $cart->subscription ?? $this->start($session, $cart, $customer, null);

        // The page of Stripe test mode had an error of its own then, checked on 2026-12-29 with 2023-08-16.
        return $subscription->latestInvoice->payment ?? throw new StripeFakeException("stripe-fake does not support completing the Checkout Session {$session->id} on this API version yet: the first invoice of its subscription is too small to charge.");
    }

    private function start(Record $session, Cart $cart, Customer $customer, ?PaymentMethod $card): Subscription
    {
        $data = $cart->data('subscription_data');
        $days = $data['trial_period_days'] ?? null;
        $end = is_int($days) ? $customer->now() + $days * self::DAY : $data['trial_end'] ?? null;
        $fees = [];
        foreach ($this->itemsFor($cart, $customer) as $item) {
            if ($item->price->recurring === null) {
                $fees[] = $item;
            }
        }
        $plans = $cart->basket->plans();
        assert($plans !== []);
        $subscription = new Subscription($customer->id, $cart->basket->currency(), $plans, $customer->now(), is_int($end) ? $end : null, $session->account, $cart->mode());
        $subscription->followClock($customer);
        $this->dates->begin($subscription, $data, $cart->version);
        $cart->basket = $this->dates->shorten($cart->basket, $data, $customer->now(), $session->account, $cart->mode(), $cart->version);
        $subscription->description = is_string($data['description'] ?? null) ? $data['description'] : null;
        $subscription->metadata = is_array($data['metadata'] ?? null) ? $data['metadata'] : [];
        $subscription->defaultPaymentMethod = $card?->id;
        $subscription->shared = $this->sharedRevenue($data, $session->account);
        $subscription->keepsCard = true;
        $every = is_array($data['pending_invoice_item_interval'] ?? null) ? $data['pending_invoice_item_interval'] : [];
        if (is_string($every['interval'] ?? null)) {
            $subscription->billItemsEvery(['interval' => $every['interval'], 'interval_count' => is_int($every['interval_count'] ?? null) ? $every['interval_count'] : 1]);
        }
        $subscription->cardOptions = array_intersect_key($cart->methods->types->wantedFor(PaymentTypes::CARD), ['request_three_d_secure' => 1]) ?: null;
        $subscription->taxRates = $cart->basket->rates;
        $subscription->automaticTax = $cart->basket->automaticTax;
        $subscription->discounts = $this->discountsOf($cart, $customer);
        $ending = is_array($data['trial_settings'] ?? null) && is_array($data['trial_settings']['end_behavior'] ?? null) ? $data['trial_settings']['end_behavior']['missing_payment_method'] ?? null : null;
        if (in_array($ending, ['cancel', 'create_invoice', 'pause'], true)) {
            $subscription->whenTrialEndsWithoutCard = $ending;
        }
        foreach ($cart->version->isBefore(ApiVersion::March2025) && $cart->basket->total() === 0 ? $subscription->discounts : [] as $discount) {
            $discount->isCountedSilently = true; // Checked in Stripe test mode on 2026-12-29.
        }
        $discounts = $subscription->discounts; // It loses those for one invoice.
        foreach (($subscription->trialEnd === null && ! CheckoutDates::areFree($data)) || $cart->version->isBefore(ApiVersion::March2025) ? [] : $discounts as $discount) { // Newer API versions tell of it twice then, first without the subscription. Checked in test mode on 2026-12-29.
            $this->events->record('customer.discount.created', $discount);
        }
        $this->subscriptions->startInCheckout($subscription, $customer, $fees, self::startsUnpaid($cart), $cart->payment, $cart->version, ! CheckoutDates::areFree($data));
        // Newer API versions name the page instead of the invoice then. Checked in Stripe test mode on 2026-12-29.
        foreach ($customer->balanceTransactions as $transaction) {
            if ($transaction->type === 'invoice_too_small' && $transaction->invoice !== null && $transaction->invoice === $subscription->latestInvoice?->id) {
                $transaction->checkoutSession = $session->id;
            }
        }
        $cart->subscription = $subscription;
        $cart->basket = $cart->basket->with($discounts, $cart->basket->rates, 0);
        $this->showBasket($session, $cart);

        return $subscription;
    }

    /** @return array<string, mixed> */
    private function save(Record $session, Cart $cart, ?PaymentMethod $card): array
    {
        if ($card !== null && $card->type() !== PaymentTypes::CARD) { // The page asks for the mandate itself.
            $this->setups->saveAccount($session->text('setup_intent') ?? '', $card);

            return [];
        }
        $asks = $card !== null && ($cart->methods->types->wantAuthentication($card) || TestCards::onPage($card->testCard, false)->outcome === Outcome::RequiresAction);
        $this->trySetup($session, $cart, $card, new PlannedOutcome($asks ? Outcome::RequiresAction : Outcome::Succeeds));
        if ($asks) {
            (new BrowserSetup($this->setups, $session->text('setup_intent') ?? ''))->completesAuthentication();
        }

        return [];
    }

    private function trySetup(Record $session, Cart $cart, ?PaymentMethod $card, PlannedOutcome $outcome): void
    {
        $this->setups->outcomes->instead($outcome, fn (): array => $this->inside->call(
            'POST /v1/setup_intents/{id}/confirm', ['payment_method' => $card->id ?? '', 'return_url' => 'https://checkout.stripe.com'], $session->account, $cart->version, $session->text('setup_intent') ?? '',
        ));
    }

    /**
     * The bank turned down saving the card, or the customer did not authenticate it. The page stays open. Compared with Stripe's page on 2026-12-30.
     *
     * @param  string|null  $declineCode  Null when the customer did not authenticate it.
     * @param  array<string, mixed>  $details
     */
    public function failToSave(string $id, string $method, ?string $declineCode, array $details): void
    {
        $session = $this->open($id);
        $this->see($id);
        $setup = new BrowserSetup($this->setups, $session->text('setup_intent') ?? '');
        if (RedirectMethods::isKnown($method)) {
            $setup->leaves($method);
        } else {
            $card = $this->newCard($method, $this->billingDetails($session, $details), $session, $details);
            try {
                $this->trySetup($session, $this->carts[$id], $card, $declineCode === null ? new PlannedOutcome(Outcome::RequiresAction) : new PlannedOutcome(Outcome::Declines, $declineCode));
            } catch (StripeError) {
                return; // The page shows it.
            }
        }
        $setup->failsAuthentication();
    }

    private function giveDiscounts(Record $session, Cart $cart, ?Customer $customer): void
    {
        if ($cart->basket->discounts === []) {
            return;
        }
        $discounts = $this->discountsOf($cart, $customer);
        foreach ($discounts as $discount) {
            $discount->checkoutSession = $session->id;
        }
        $this->discounts->replace([], $discounts, Clock::now());
        $cart->basket = $cart->basket->with($discounts, $cart->basket->rates, $cart->basket->shipping);
        $this->showBasket($session, $cart);
    }

    /** @return list<Discount> */
    private function discountsOf(Cart $cart, ?Customer $customer): array
    {
        return array_map(fn (Discount $discount): Discount => $discount->for($customer->id ?? ''), $cart->basket->discounts);
    }

    /**
     * @param  array<array-key, mixed>  $fields
     * @param  array<array-key, mixed>  $answers  By key.
     * @return list<array<array-key, mixed>>
     */
    private static function filledIn(array $fields, array $answers): array
    {
        $filled = [];
        foreach ($fields as $field) {
            $field = is_array($field) ? $field : [];
            $type = is_string($field['type'] ?? null) ? $field['type'] : 'text';
            $answer = $answers[is_string($field['key'] ?? null) ? $field['key'] : ''] ?? null;
            $filled[] = [...$field, $type => ['value' => $answer] + (is_array($field[$type] ?? null) ? $field[$type] : [])];
        }

        return $filled;
    }

    private function find(string $id, RecordedRequest $request, ?string $param = null): Record
    {
        return $this->library->record('checkout.session', $id, $request->account())
            ?? throw StripeError::noSuch(404, 'checkout.session', $id, $param);
    }

    /** The ID of a session, for a test that only has the address of its page. The server has another address, with the same end. */
    public static function idIn(string $idOrUrl): string
    {
        return preg_match('#^https?://[^/]+/c/pay/([^/?\#]+)#', $idOrUrl, $match) === 1 ? $match[1] : $idOrUrl;
    }

    /** The session that a test means, whichever account it belongs to. */
    private function open(string $id): Record
    {
        $session = $this->library->onAnyAccount('checkout.session', $id)
            ?? throw new StripeFakeException("There is no Checkout Session '{$id}' in this test. Create it through stripe-php first.");
        if ($session->text('status') !== 'open') {
            throw new StripeFakeException("The Checkout Session {$id} is {$session->text('status')}, so the customer can do nothing with it.");
        }

        return $session;
    }

    /** Nobody paid in time. */
    public function deadlines(): array
    {
        return array_values(array_map(
            fn (Record $session): array => [$session->number('expires_at'), fn () => $this->runOut($session->id)],
            array_filter($this->library->everywhere('checkout.session'), fn (Record $session): bool => $session->text('status') === 'open'),
        ));
    }
}
