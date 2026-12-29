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
final class Checkout implements Endpoints
{
    private const PATH = '/v1/checkout/sessions';

    private const DAY = 24 * 60 * 60;

    /** "It can be anywhere from 30 minutes to 24 hours after Checkout Session creation." */
    private const SHORTEST = 30 * 60;

    /** Parameters that are no field of a session. */
    private const HANDLED = [
        'customer_update', 'discounts', 'line_items', 'payment_intent_data', 'setup_intent_data', 'shipping_options', 'subscription_data',
    ];

    /** What the fake can pass on to the payment, the subscription and the setup. */
    private const PASSED_ON = [
        'payment_intent_data' => ['application_fee_amount', 'capture_method', 'description', 'metadata', 'on_behalf_of', 'receipt_email', 'setup_future_usage', 'statement_descriptor_suffix', 'transfer_data', 'transfer_group'],
        'subscription_data' => ['application_fee_percent', 'billing_mode', 'default_tax_rates', 'description', 'metadata', 'on_behalf_of', 'transfer_data', 'trial_end', 'trial_period_days', 'trial_settings'],
        'setup_intent_data' => ['description', 'metadata'],
    ];

    private const ADDRESS = ['city', 'country', 'line1', 'line2', 'postal_code', 'state'];

    /** @var array<string, Cart> By session. */
    private array $carts = [];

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

    private function update(RecordedRequest $request, ApiVersion $version, string $id): Response
    {
        $given = Input::read($request, $version, 'POST '.self::PATH.'/{id}');
        $session = $this->find($id, $request, 'session');
        foreach (array_keys(array_diff_key($given, ['metadata' => true])) as $name) {
            throw UnsupportedRequest::detail($request->method, $request->path, "the {$name} parameter");
        }
        $session->values = Input::merge($session->values, $given);

        return new Response(200, $session->toArray($version));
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
        $customer = is_string($given['customer'] ?? null) ? $given['customer'] : null;
        $known = $customer === null ? null : $this->vault->customer($customer, $request->account());
        if ($customer !== null && ($known === null || $known->isDeleted)) {
            throw StripeError::noSuchCustomer($customer, 400, 'customer');
        }

        ConnectTerms::read(Parameters::inside($request, 'payment_intent_data'), $this->accounts, $request->account());
        $this->sharedRevenue($given['subscription_data'] ?? null, $request->account());
        BillingMode::read(Parameters::inside($request, 'subscription_data'), $version); // Refuses what the fake cannot do.
        $basket = $this->basket($given, $lines, $request);
        $shipping = $this->shipping->read($given['shipping_options'] ?? null, $request->account());
        $cart = new Cart($given, $basket->with($basket->discounts, $basket->rates, $shipping === [] ? 0 : ShippingRates::amount($shipping[0])), $version);
        ChargeLimits::ensureTotal($cart->basket->total(), $cart->basket->currency(), $mode === 'subscription');
        $setup = $mode !== 'setup' ? null : $this->inside->make('POST /v1/setup_intents', [
            ...($customer === null ? [] : ['customer' => $customer]),
            ...array_intersect_key($cart->data('setup_intent_data'), array_flip(self::PASSED_ON['setup_intent_data'])),
        ], $request->account(), $version);
        if ($setup !== null) {
            $this->setups->showNoMethods($setup); // Checkout shows them itself.
        }

        $id = 'cs_test_'.bin2hex(random_bytes(29));
        $session = new Record('checkout.session', $id, $request->account(), [
            ...$own,
            ...$this->values($cart, $id, $known),
            ...self::shipping($shipping),
            'setup_intent' => $setup,
        ]);
        $this->carts[$id] = $cart;
        $this->showBasket($session, $cart);

        return $this->library->add($session);
    }

    /** @link https://docs.stripe.com/connect/subscriptions */
    private function sharedRevenue(mixed $data, ?string $account): SharedRevenue
    {
        return SharedRevenue::read(array_intersect_key(is_array($data) ? $data : [], ['application_fee_percent' => 1, 'on_behalf_of' => 1, 'transfer_data' => 1]), $this->accounts, $account);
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
        if (is_array($given['automatic_tax'] ?? null) && $given['automatic_tax']['enabled'] === true) {
            throw $refuse('automatic_tax');
        }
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
        $isInside = ! in_array($given['ui_mode'] ?? null, ['hosted', 'hosted_page', null], true);
        if (! $isInside && ! isset($given['success_url'])) {
            throw StripeError::missingParameter('success_url');
        }
        if (isset($given['customer'], $given['customer_email'])) {
            throw StripeError::refusedValue('A Checkout Session takes a customer or a customer_email, not both.', 'customer');
        }
        if (isset($given['discounts'], $given['allow_promotion_codes'])) {
            throw StripeError::refusedValue('A Checkout Session takes discounts or allow_promotion_codes, not both.', 'allow_promotion_codes');
        }
        $end = $given['expires_at'] ?? null;
        if (is_int($end) && ($end < time() + self::SHORTEST || $end > time() + self::DAY + 60)) {
            throw StripeError::refusedValue('A Checkout Session expires between 30 minutes and 24 hours after it is made.');
        }
    }

    /**
     * @param  array<string, mixed>  $given
     * @param  array<array-key, mixed>  $lines
     */
    private function basket(array $given, array $lines, RecordedRequest $request): Basket
    {
        $data = is_array($given['subscription_data'] ?? null) ? $given['subscription_data'] : [];
        $isPlan = ($given['mode'] ?? null) === 'subscription';
        $basket = $this->reader->read($lines, $request->account(), isset($data['trial_period_days']) || isset($data['trial_end']));
        foreach ($basket->items() as $place => $item) {
            if (! $isPlan && $item->price->recurring !== null) {
                throw StripeError::refusedValue('mode=payment takes prices for one payment only. Use mode=subscription for a recurring price.', "line_items[{$place}]");
            }
        }
        if ($isPlan && ! $basket->isRecurring()) {
            throw StripeError::refusedValue('mode=subscription needs a recurring price.');
        }
        $customer = is_string($given['customer'] ?? null) ? $given['customer'] : '';
        $discounts = $this->discounts->read(Parameters::ofPage($request), new Purchase($customer, $request->account(), $basket->currency(), $basket->subtotal(), time()));
        $rates = $this->reader->rates($data['default_tax_rates'] ?? null, $request->account(), 'subscription_data[default_tax_rates]');

        return $basket->with(array_map(fn (Discount $discount): Discount => $discount->estimated(), $discounts), $rates, 0);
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
            'automatic_tax' => ['enabled' => false],
            'client_secret' => $isInside ? "{$id}_secret_".bin2hex(random_bytes(12)) : null,
            'currency' => $cart->basket->currency() === '' ? $given['currency'] ?? null : $cart->basket->currency(),
            'custom_fields' => self::fields($given),
            'custom_text' => (is_array($given['custom_text'] ?? null) ? $given['custom_text'] : []) + ['submit' => null],
            'customer_creation' => $customer === null ? $creation : null,
            'customer_details' => $email === null && $customer === null ? null : ['email' => $email, 'tax_exempt' => $mode === 'setup' ? null : 'none'],
            'collected_information' => $email === null && $customer === null ? null : ['shipping_details' => null],
            'expires_at' => $given['expires_at'] ?? time() + self::DAY,
            'invoice_creation' => $mode !== 'payment' ? null : self::invoiceCreation($cart),
            'metadata' => $given['metadata'] ?? [],
            'payment_method_collection' => $given['payment_method_collection'] ?? ($mode === 'payment' ? 'if_required' : 'always'),
            'payment_method_types' => $given['payment_method_types'] ?? ['card'],
            'payment_status' => $mode === 'setup' ? 'no_payment_required' : 'unpaid',
            'phone_number_collection' => $given['phone_number_collection'] ?? ['enabled' => false],
            'status' => 'open',
            'url' => $isInside ? null : "https://checkout.stripe.com/c/pay/{$id}",
            ...($isInside ? ['redirect_on_completion' => $given['redirect_on_completion'] ?? 'always'] : []),
            ...($mode !== 'setup' && ($customer !== null || $creation === 'always') ? ['saved_payment_method_options' => ['allow_redisplay_filters' => ['always'], 'payment_method_remove' => 'disabled']] : []),
            ...(is_array($given['tax_id_collection'] ?? null) ? ['tax_id_collection' => $given['tax_id_collection'] + ['required' => 'never']] : []),
            ...(is_array($given['after_expiration'] ?? null) && is_array($given['after_expiration']['recovery'] ?? null)
                ? ['after_expiration' => ['recovery' => $given['after_expiration']['recovery'] + ['allow_promotion_codes' => false]]]
                : []),
        ];
    }

    /**
     * The first option is chosen until the customer takes another one.
     *
     * @param  list<Record>  $rates
     * @return array<string, mixed>
     */
    private static function shipping(array $rates): array
    {
        if ($rates === []) {
            return [];
        }
        $amount = ShippingRates::amount($rates[0]);

        return [
            'shipping_cost' => ['amount_subtotal' => $amount, 'amount_tax' => 0, 'amount_total' => $amount, 'shipping_rate' => $rates[0]->id],
            'shipping_options' => array_map(fn (Record $rate): array => ['shipping_amount' => ShippingRates::amount($rate), 'shipping_rate' => $rate->id], $rates),
        ];
    }

    /**
     * @param  array<string, mixed>  $given
     * @return list<array<array-key, mixed>>
     */
    private static function fields(array $given): array
    {
        $fields = [];
        foreach (is_array($given['custom_fields'] ?? null) ? $given['custom_fields'] : [] as $field) {
            $field = is_array($field) ? $field : [];
            $type = is_string($field['type'] ?? null) ? $field['type'] : 'text';
            $fields[] = [...$field, 'optional' => $field['optional'] ?? false, $type => ['value' => null] + (is_array($field[$type] ?? null) ? $field[$type] : [])];
        }

        return $fields;
    }

    /** @return array<string, mixed> */
    private static function invoiceCreation(Cart $cart): array
    {
        $given = $cart->data('invoice_creation');
        $isOn = ($given['enabled'] ?? false) === true;
        $data = is_array($given['invoice_data'] ?? null) ? $given['invoice_data'] : [];

        return ['enabled' => $isOn, 'invoice_data' => $data + ['metadata' => []] + ($isOn ? ['issuer' => ['type' => 'self']] : [])];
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
            'discounts' => array_map(fn (Discount $discount): array => $discount->code === null
                ? ['coupon' => $discount->coupon->id, 'promotion_code' => null]
                : ['coupon' => null, 'promotion_code' => $discount->code->id], $basket->discounts),
            'line_items' => $basket->list($this->library, self::PATH."/{$session->id}/line_items"),
            'total_details' => $basket->details(),
            'total_details.breakdown' => $basket->breakdown(),
        ] + $session->values;
    }

    /** @param  array<string, mixed>  $details */
    public function complete(string $id, ?string $card, array $details): void
    {
        $session = $this->open($id);
        $cart = $this->carts[$id];
        if ($card !== null && (! TestCards::isKnown($card) || TestCards::decline($card) !== null)) {
            throw new StripeFakeException(TestCards::isKnown($card)
                ? "Banks always decline {$card}. Use declines() for that, or complete the session with another card."
                : "completes() takes the name of a test card, such as pm_card_visa, not '{$card}'.");
        }
        if ($card === null && $this->needsCard($session, $cart)) {
            throw new StripeFakeException("The Checkout Session {$id} asks for a card, so the customer cannot complete it without one.");
        }
        $billing = $this->billingDetails($session, $details);
        $isFree = $session->text('mode') === 'payment' && $cart->basket->total() === 0;
        $method = $card === null || $isFree ? null : $this->newCard($card, $billing, $session);
        $customer = $this->customer($session, $cart, $billing, $details);

        $done = match ($session->text('mode')) {
            'setup' => $this->save($session, $cart, $method),
            'subscription' => $this->subscribe($session, $cart, $method, $customer),
            default => $this->pay($session, $cart, $method, $customer),
        };
        $session->values = [
            ...$done,
            'status' => 'complete',
            'url' => null,
            'client_secret' => null,
            'customer' => $customer?->id,
            'customer_details' => [
                ...$billing->toArray($cart->version),
                // Nobody asks for an address then. Checked in Stripe test mode on 2026-12-28.
                ...($card === null || $session->text('mode') === 'setup' ? ['address' => null] : []),
                'tax_exempt' => $session->text('mode') === 'setup' ? null : 'none',
                'tax_ids' => [],
            ],
            'custom_fields' => self::filledIn($session->map('custom_fields'), is_array($details['custom_fields'] ?? null) ? $details['custom_fields'] : []),
        ] + $session->values;
        $this->events->record('checkout.session.completed', $session);
    }

    /** The bank turned the card down, and the page stays open. */
    public function decline(string $id, string $declineCode): void
    {
        $session = $this->open($id);
        $cart = $this->carts[$id];
        if ($session->text('mode') === 'setup' || $cart->basket->total() === 0) {
            throw new StripeFakeException("stripe-fake does not support declines() for the Checkout Session {$id}, which takes no payment.");
        }
        $customer = $this->vault->customer($session->text('customer') ?? '', $session->account);
        $isPlan = $session->text('mode') === 'subscription';
        $payment = $isPlan && $customer !== null && self::startsUnpaid($cart)
            ? $this->unpaidStart($session, $cart, $customer)
            : $cart->payment ?? $this->newPayment($session, $cart, $customer?->id);
        $payment->paymentMethod = $this->newCard('pm_card_visa', $this->billingDetails($session, []), $session)->id;
        $this->payments->decline($payment, $declineCode);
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

    private function needsCard(Record $session, Cart $cart): bool
    {
        return match ($session->text('mode')) {
            'payment' => $cart->basket->total() > 0,
            'subscription' => $cart->basket->total() > 0 || $session->text('payment_method_collection') === 'always',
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

    private function newCard(string $name, BillingDetails $billing, Record $session): PaymentMethod
    {
        $card = $this->vault->makeCard($name, $session->account);
        $card->billingDetails = $billing;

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
            $new = array_intersect_key($filled, array_filter($cart->data('customer_update'), fn (mixed $when): bool => $when === 'auto'));
            if ($new !== []) {
                $this->inside->call('POST /v1/customers/{id}', self::sent($new), $session->account, $cart->version, $id);
            }
        } elseif ($session->text('mode') === 'subscription' || ($session->text('mode') === 'payment' && $session->text('customer_creation') === 'always')) {
            $id = $this->inside->make('POST /v1/customers', self::sent($filled), $session->account, $cart->version);
        }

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
        return array_map(fn (mixed $value): mixed => is_array($value) ? array_filter($value, is_string(...)) : $value, $values);
    }

    /** @return array<string, mixed> What the session then shows. */
    private function pay(Record $session, Cart $cart, ?PaymentMethod $card, ?Customer $customer): array
    {
        $this->giveDiscounts($session, $cart, $customer);
        if ($card === null) {
            return ['payment_status' => 'paid'];
        }
        $invoice = null;
        if ($cart->data('invoice_creation')['enabled'] ?? false) {
            $invoice = $this->invoice($cart, $customer ?? throw new StripeFakeException('stripe-fake supports invoice_creation only for a session with a customer, or with customer_creation=always.'), $card->billingDetails);
        }
        $payment = $cart->payment ?? $this->newPayment($session, $cart, $customer?->id);
        $payment->paymentMethod = $card->id;
        $this->payments->succeed($payment);
        $this->payments->announce($payment);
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

    private function newPayment(Record $session, Cart $cart, ?string $customer): PaymentIntent
    {
        $id = $this->inside->make('POST /v1/payment_intents', [
            'amount' => $cart->basket->total(),
            'currency' => $cart->basket->currency(),
            ...($customer === null ? [] : ['customer' => $customer]),
            ...$cart->data('payment_intent_data'),
            ...($session->text('mode') === 'subscription' ? ['description' => 'Subscription creation', 'setup_future_usage' => 'off_session'] : []),
        ], $session->account, $cart->version);
        $payment = $this->payments->onAnyAccount($id) ?? throw new StripeFakeException("The payment {$id} is gone.");
        $payment->automaticPaymentMethods = null; // Checkout shows the methods itself.
        if ($payment->captureMethod !== 'manual') {
            $payment->amountDetails = [
                'shipping' => ['amount' => $cart->basket->shipping, 'from_postal_code' => null, 'to_postal_code' => null],
                'tax' => ['total_tax_amount' => $cart->basket->details()['amount_tax']],
            ];
        }

        return $payment;
    }

    /** @link https://docs.stripe.com/payments/checkout/receipts#paid-invoices */
    private function invoice(Cart $cart, Customer $customer, BillingDetails $billing): Invoice
    {
        $data = $cart->data('invoice_creation')['invoice_data'] ?? null;
        $data = is_array($data) ? $data : [];
        $lines = array_map(fn (InvoiceItem $item): InvoiceLine => InvoiceLine::ofItem($item), $this->itemsFor($cart, $customer));
        $invoice = Invoice::manual($customer, $cart->basket->currency(), $lines, null);
        $invoice->discounts = $cart->basket->discounts;
        $invoice->description = is_string($data['description'] ?? null) ? $data['description'] : null;
        $invoice->footer = is_string($data['footer'] ?? null) ? $data['footer'] : null;
        $invoice->metadata = is_array($data['metadata'] ?? null) ? $data['metadata'] : [];
        $invoice->collectionMethod = 'send_invoice';
        $invoice->dueDate = time();
        $invoice->finalize($customer->nextInvoiceNumber());
        $address = $billing->toArray($cart->version)['address'];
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
            $this->inside->call('POST /v1/payment_methods/{id}/attach', ['customer' => $customer->id], $session->account, $cart->version, $card->id);
        }
        if (self::startsUnpaid($cart)) {
            $payment = $this->unpaidStart($session, $cart, $customer);
            $payment->paymentMethod = $card?->id;
            $this->payments->succeed($payment);
            $this->payments->announce($payment);
        } else {
            $this->start($session, $cart, $customer, $card);
        }

        $invoice = $cart->subscription?->latestInvoice;

        // Without an invoice, as for usage alone in newer API versions, it stays unpaid. Checked in Stripe test mode on 2026-12-29.
        return ['subscription' => $cart->subscription?->id, 'invoice' => $invoice?->id, 'payment_status' => $invoice === null ? 'unpaid' : 'paid'];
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
        $plans = $fees = [];
        foreach ($this->itemsFor($cart, $customer) as $item) {
            if ($item->price->recurring === null) {
                $fees[] = $item;
            } else {
                $plans[] = new SubscriptionItem($item->price, $item->quantity, [], taxRates: $item->taxRates);
            }
        }
        assert($plans !== []);
        $subscription = new Subscription($customer->id, $cart->basket->currency(), $plans, $customer->now(), is_int($end) ? $end : null, $session->account, $cart->mode());
        $subscription->followClock($customer);
        $subscription->description = is_string($data['description'] ?? null) ? $data['description'] : null;
        $subscription->metadata = is_array($data['metadata'] ?? null) ? $data['metadata'] : [];
        $subscription->defaultPaymentMethod = $card?->id;
        $subscription->shared = $this->sharedRevenue($data, $session->account);
        $subscription->keepsCard = true;
        $subscription->taxRates = $cart->basket->rates;
        $subscription->discounts = $this->discountsOf($cart, $customer);
        $ending = is_array($data['trial_settings'] ?? null) && is_array($data['trial_settings']['end_behavior'] ?? null) ? $data['trial_settings']['end_behavior']['missing_payment_method'] ?? null : null;
        if (in_array($ending, ['cancel', 'create_invoice', 'pause'], true)) {
            $subscription->whenTrialEndsWithoutCard = $ending;
        }
        $discounts = $subscription->discounts; // It loses those for one invoice.
        $this->subscriptions->startInCheckout($subscription, $customer, $fees, self::startsUnpaid($cart), $cart->payment, $cart->version);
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
        $this->setups->outcomes->instead(new PlannedOutcome(Outcome::Succeeds), fn (): array => $this->inside->call(
            'POST /v1/setup_intents/{id}/confirm', ['payment_method' => $card->id ?? '', 'return_url' => 'https://checkout.stripe.com'], $session->account, $cart->version, $session->text('setup_intent') ?? '',
        ));

        return [];
    }

    private function giveDiscounts(Record $session, Cart $cart, ?Customer $customer): void
    {
        if ($cart->basket->discounts === []) {
            return;
        }
        $discounts = $this->discountsOf($cart, $customer);
        $this->discounts->replace([], $discounts, time());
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
}
