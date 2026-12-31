<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;

/**
 * The Customer endpoints and the rules that Stripe documents for them.
 *
 * @internal
 */
final readonly class Customers implements Endpoints
{
    private const CREATE = 'POST /v1/customers';

    private const UPDATE = 'POST /v1/customers/{customer}';

    private const ADDRESS = ['city', 'country', 'line1', 'line2', 'postal_code', 'state'];

    private const INVOICES = ['custom_fields', 'default_payment_method', 'footer', 'rendering_options'];

    private const MODELLED = ['balance', 'address', 'coupon', 'description', 'email', 'invoice_prefix', 'invoice_settings', 'metadata', 'name', 'next_invoice_sequence', 'phone', 'preferred_locales', 'promotion_code', 'shipping', 'tax', 'tax_exempt'];

    public function __construct(private Vault $vault, private Events $events, private Billing $billing, private Discounts $discounts, private Library $library, private TaxIds $taxIds, private CashBalances $cash, private Tax $tax, private Credits $credits, private CustomerSources $sources) {}

    /** @return array<string, Closure(RecordedRequest, ApiVersion, string, string): Response> */
    public function routes(): array
    {
        return [
            'POST /v1/customers' => fn (RecordedRequest $request, ApiVersion $version): Response => $this->create($request, $version),
            'GET /v1/customers/{id}' => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => $this->retrieve($request, $id, $version),
            'POST /v1/customers/{id}' => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => $this->update($request, $id, $version),
            'DELETE /v1/customers/{id}' => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => $this->delete($request, $id, $version),
        ];
    }

    public function make(?string $account, ?Record $clock): Customer
    {
        $customer = new Customer($account, $clock);
        $customer->taxIds = fn (): array => $this->taxIds->of($customer->id, $customer->account);
        $customer->tax = $this->tax->of(...);
        $customer->credits = $this->credits;
        $customer->sources = fn (): array => array_values(array_filter(array_map(fn (PaymentMethod $method): ?Source => $method->source, $this->vault->sources($customer))));

        return $customer;
    }

    /** @link https://docs.stripe.com/api/customers/create */
    public function create(RecordedRequest $request, ApiVersion $version): Response
    {
        $params = Parameters::read($request, $version, self::CREATE, [...self::MODELLED, 'cash_balance', 'payment_method', 'source', 'tax_id_data', 'test_clock']);
        if ($params->has('source') && $params->has('payment_method')) {
            throw StripeError::refusedValue('Send either source or payment_method, not both.', 'source'); // Checked in Stripe test mode on 2026-12-30.
        }
        $customer = $this->make($request->account(), TestClocks::named($params->string('test_clock'), $this->library, $params, $request->account()));
        $given = $params->string('payment_method');
        $attached = [];
        if ($given !== null) {
            $card = $this->vault->find($given, $customer->account, $params);
            $this->vault->attach($card, $customer->id, $params);
            $attached = [$given => $card->id];
        }
        $mode = $this->reconciliationMode($params);
        $source = $params->has('source') ? $this->sources->ofToken($request->params['source'], $request) : null;
        $this->change($customer, $params, $version, $attached);
        if ($source !== null) {
            $this->vault->addSource($source, $customer);
        }
        $taxIds = array_map(
            fn (Parameters $given): Record => $this->taxIds->draw($given->required('type'), $given->required('value'), $customer->id, $customer->account, param: 'tax_id_data[0][value]'),
            $params->has('tax_id_data') ? $params->each('tax_id_data', ['type', 'value']) : [],
        );
        $this->vault->addCustomer($customer);
        $this->cash->reconcile($customer->id, $customer->account, $mode);
        $this->events->record('customer.created', $customer);
        foreach ($taxIds as $taxId) {
            $this->taxIds->announce('created', $this->library->add($taxId));
        }
        $this->discounts->replace([], $customer->discounts(), $customer->created);

        return new Response(200, $customer->toArray($version));
    }

    /** @link https://docs.stripe.com/api/customers/retrieve */
    public function retrieve(RecordedRequest $request, string $id, ApiVersion $version): Response
    {
        Parameters::refuseAll($request);
        $customer = $this->vault->customer($id, $request->account()) ?? throw StripeError::noSuchCustomer($id);

        return new Response(200, $customer->toArray($version));
    }

    /** @link https://docs.stripe.com/api/customers/update */
    public function update(RecordedRequest $request, string $id, ApiVersion $version): Response
    {
        $params = Parameters::read($request, $version, self::UPDATE, [...self::MODELLED, 'cash_balance', 'default_source', 'source']);
        $customer = $this->existing($id, $request);
        $source = $params->has('source') ? $this->sources->ofToken($request->params['source'], $request) : null;
        $defaultSource = $this->defaultSource($customer, $params, $source !== null);
        $before = clone $customer;
        $mode = $this->reconciliationMode($params);
        $this->change($customer, $params, $version);
        $this->useSource($customer, $source, $defaultSource);
        $this->cash->reconcile($customer->id, $customer->account, $mode);
        $this->discounts->replace($before->discounts(), $customer->discounts(), Clock::now(), isSwapped: true);
        $before->discount = $customer->discount; // That has events of its own. Checked in Stripe test mode on 2026-12-28.
        $this->events->changed('customer.updated', $before, $customer);

        return new Response(200, $customer->toArray($version));
    }

    /** @link https://docs.stripe.com/api/customers/delete */
    public function delete(RecordedRequest $request, string $id, ApiVersion $version): Response
    {
        Parameters::refuseAll($request);
        $customer = $this->existing($id, $request, statusWhenDeleted: 404);
        if ($this->cash->hasMoney($id, $customer->account)) {
            throw StripeError::refusedValue('This customer still has cash with Stripe, so it cannot be deleted. Refund it or use it first.'); // Checked in Stripe test mode on 2026-12-28.
        }
        $this->remove($customer);

        return new Response(200, $customer->toArray($version));
    }

    public function remove(Customer $customer): void
    {
        $this->events->record('customer.deleted', $customer); // Stripe describes it as it was.
        $this->vault->delete($customer);
        $this->billing->customerDeleted($customer);
    }

    /** @link https://docs.stripe.com/api/customers/create#create_customer-cash_balance */
    private function reconciliationMode(Parameters $params): ?string
    {
        return $params->nested('cash_balance', ['settings'])->nested('settings', ['reconciliation_mode'])->oneOf('reconciliation_mode', ['automatic', 'manual', 'merchant_default']);
    }

    /** @param  int  $statusWhenDeleted  Stripe test mode answers 404 to a second delete and 400 to an update. Checked on 2026-12-28. */
    private function existing(string $id, RecordedRequest $request, int $statusWhenDeleted = 400): Customer
    {
        $customer = $this->vault->customer($id, $request->account());

        return $customer === null || $customer->isDeleted ? throw StripeError::noSuchCustomer($id, $customer === null ? 404 : $statusWhenDeleted) : $customer;
    }

    /**
     * The source that becomes the default. Checked in Stripe test mode on 2026-12-30, like the method below.
     *
     * @link https://docs.stripe.com/api/customers/update#update_customer-default_source
     */
    private function defaultSource(Customer $customer, Parameters $params, bool $isReplaced): ?string
    {
        $id = $params->notEmpty('default_source');
        if ($id === null) {
            return null;
        }
        if ($this->vault->source($id, $customer) === null) {
            throw StripeError::noSuch(400, 'source', $id, 'source');
        }

        return $isReplaced && $id === $customer->defaultSource ? throw StripeError::refusedValue("The new source takes the place of {$id}, so that cannot be the default.", 'source') : $id;
    }

    /** A new source takes the place of the default one, which is gone then. Only the customer has an event about it. */
    private function useSource(Customer $customer, ?PaymentMethod $source, ?string $default): void
    {
        if ($source !== null) {
            $old = $customer->defaultSource === null ? null : $this->vault->source($customer->defaultSource, $customer);
            if ($old !== null) {
                $customer->defaultPaymentMethod = $customer->defaultPaymentMethod === $old->id ? null : $customer->defaultPaymentMethod;
                $old->detach();
                $this->billing->cardDetached($old);
            }
            $customer->defaultSource = null;
            $this->vault->addSource($source, $customer);
        }
        $customer->defaultSource = $default ?? $customer->defaultSource;
    }

    /**
     * Everything is read before anything changes, so that a refused update leaves the customer as it was.
     *
     * @param  array<string, string>  $attached  The ID of the card that the name of a test card has just made.
     */
    private function change(Customer $customer, Parameters $params, ApiVersion $version, array $attached = []): void
    {
        $current = $customer->discounts();
        $discounts = $version->isBefore(ApiVersion::March2025) ? $this->discounts->readFor($params, new Purchase($customer->id, $customer->account, $customer->currency, null, Clock::now()), $version, $current) : $current;
        $address = $params->has('address') ? self::address($params) : $customer->address;
        $shipping = self::shipping($customer, $params);
        $default = $this->defaultPaymentMethod($customer, $params, $attached);
        $ipAddress = $this->taxDetails($customer, $params, $address, $shipping, $default);
        $metadata = $params->metadata();
        $invoicing = $this->invoicing($customer, $params);
        $text = [];
        foreach (['description', 'email', 'name', 'phone'] as $name) {
            $value = $params->string($name) ?? $customer->{$name};
            $text[$name] = $value === '' ? null : $value;
        }

        $balance = $params->string('balance');
        if ($balance !== null && preg_match('/^-?[0-9]{1,12}$/', $balance) !== 1) {
            throw StripeError::notAnInteger('balance');
        }
        if ($balance !== null && (int) $balance !== $customer->balance) {
            $customer->addToBalance((int) $balance - $customer->balance, $customer->currency ?? Settlement::currency(), 'adjustment');
        }

        [$customer->description, $customer->email, $customer->name, $customer->phone] = array_values($text);
        $customer->address = $address;
        $customer->shipping = $shipping;
        $customer->ipAddress = $ipAddress;
        $customer->locales = $params->has('preferred_locales') ? ($params->isEmpty('preferred_locales') ? [] : $params->strings('preferred_locales')) : $customer->locales;
        $customer->taxExempt = $params->oneOf('tax_exempt', ['exempt', 'none', 'reverse']) ?? $customer->taxExempt;
        $customer->discount = $discounts[0] ?? null;
        $customer->defaultPaymentMethod = $default;
        $customer->metadata = Metadata::merge($customer->metadata, $metadata);
        [$customer->prefix, $customer->invoices, $customer->customFields, $customer->footer, $customer->rendering] = $invoicing;
    }

    /**
     * A customer whose subscription has automatic tax cannot lose the address that it needs, unless the request says that it may.
     *
     * Checked in Stripe test mode on 2026-12-29.
     *
     * @link https://docs.stripe.com/api/customers/update#update_customer-tax-validate_location
     *
     * @param  array<string, string|null>|null  $address
     * @param  array<array-key, mixed>|null  $shipping
     * @return string|null The IP address of the customer.
     */
    private function taxDetails(Customer $customer, Parameters $params, ?array $address, ?array $shipping, ?string $default): ?string
    {
        $tax = $params->nested('tax', ['ip_address', 'validate_location']);
        $ipAddress = $tax->string('ip_address') ?? $customer->ipAddress;
        $ipAddress = $ipAddress === '' ? null : $ipAddress;
        $when = $tax->oneOf('validate_location', ['auto', 'deferred', 'immediately']) ?? 'auto';
        $isMoved = $address !== $customer->address || $shipping !== $customer->shipping || $default !== $customer->defaultPaymentMethod;
        $taxed = $isMoved && $when === 'auto' ? array_filter($this->billing->running($customer->id), fn (Subscription $subscription): bool => $subscription->automaticTax !== null) : [];
        if ($when !== 'immediately' && $taxed === []) {
            return $ipAddress;
        }
        $moved = clone $customer;
        [$moved->address, $moved->shipping, $moved->defaultPaymentMethod, $moved->ipAddress] = [$address, $shipping, $default, $ipAddress];
        foreach ($taxed === [] ? [null] : array_column($taxed, 'defaultPaymentMethod') as $card) {
            if ($this->tax->locate($moved, $card) === null) {
                throw StripeError::unknownTaxLocation();
            }
        }

        return $ipAddress;
    }

    /**
     * What their invoices look like, and how they are numbered. The errors were checked in Stripe test mode on 2026-12-30.
     *
     * @link https://docs.stripe.com/api/customers/create#create_customer-invoice_settings
     *
     * @return array{string|null, int, list<mixed>|null, string|null, array<array-key, mixed>|null}
     */
    private function invoicing(Customer $customer, Parameters $params): array
    {
        $prefix = $params->string('invoice_prefix') ?? $customer->prefix;
        if ($params->has('invoice_prefix')) {
            if (preg_match('/^[A-Z0-9]{3,12}$/D', (string) $prefix) !== 1) {
                throw StripeError::rule('Invoice number prefix must be 1–12 uppercase letters or numbers.');
            }
            foreach ($this->vault->customers($customer->account) as $other) {
                if ($other !== $customer && ! $other->isDeleted && $other->invoicePrefix() === $prefix) {
                    throw StripeError::rule("This invoice number prefix is taken by customer: {$other->id}. Please enter a different prefix.", 'invoice_prefix');
                }
            }
        }
        $next = $params->string('next_invoice_sequence');
        if ($next !== null && preg_match('/^\d{1,9}$/D', $next) !== 1) {
            throw StripeError::notAnInteger('next_invoice_sequence');
        }
        if ($next !== null && (int) $next < 1) {
            throw StripeError::rule('This value must be greater than or equal to 1.', 'next_invoice_sequence', 'parameter_invalid_integer');
        }

        $settings = $params->nested('invoice_settings', self::INVOICES);
        $fields = $customer->customFields;
        if ($settings->has('custom_fields')) {
            $fields = $settings->isEmpty('custom_fields') ? [] : array_map(fn (Parameters $one): array => ['name' => $this->atMost($one, 'name', 40), 'value' => $this->atMost($one, 'value', 140)], $settings->each('custom_fields', ['name', 'value']));
            if (count($fields) > 4) {
                throw StripeError::rule('Array invoice_settings[custom_fields] exceeded maximum 4 allowed elements.', 'invoice_settings[custom_fields]');
            }
        }
        $footer = $settings->has('footer') ? ($settings->isEmpty('footer') ? null : $this->atMost($settings, 'footer', 5000)) : $customer->footer;
        $rendering = $customer->rendering;
        if ($settings->has('rendering_options')) {
            $options = $settings->isEmpty('rendering_options') ? null : $settings->nested('rendering_options', ['amount_tax_display', 'template']);
            if ($options?->notEmpty('template') !== null) { // Only the Dashboard makes them.
                throw StripeError::noSuch(400, 'invoice rendering template', (string) $options->string('template'), 'invoice_settings[rendering_options][template]');
            }
            $rendering = $options === null ? null : ['amount_tax_display' => $options->isEmpty('amount_tax_display') ? null : $options->oneOf('amount_tax_display', ['exclude_tax', 'include_inclusive_tax']), 'template' => null];
        }

        return [$prefix, $next === null ? $customer->invoices : (int) $next - 1, $fields, $footer, $rendering];
    }

    private function atMost(Parameters $params, string $name, int $most): string
    {
        $value = $params->required($name);

        return mb_strlen($value) <= $most ? $value : throw StripeError::rule('Invalid string: '.mb_substr($value, 0, 4).'...'.mb_substr($value, -4)."; must be at most {$most} characters", $params->name($name));
    }

    /**
     * The new address replaces the whole old one. Checked in Stripe test mode on 2026-12-28.
     *
     * @return array<string, string|null>|null
     */
    public static function address(Parameters $params): ?array
    {
        if ($params->isEmpty('address')) {
            return null;
        }
        $given = $params->map('address', self::ADDRESS);
        $address = [];
        foreach (self::ADDRESS as $line) {
            $value = $given[$line] ?? '';
            $address[$line] = is_string($value) ? ($value === '' ? null : $value) : throw $params->unsupported("a nested value for address[{$line}]");
        }

        $address['country'] = preg_match('/^[a-z]{2}$/', $address['country'] ?? '') === 1 ? strtoupper($address['country']) : $address['country']; // Checked in Stripe test mode on 2026-12-30.

        return $address;
    }

    /**
     * @link https://docs.stripe.com/api/customers/create#create_customer-shipping
     *
     * @return array<array-key, mixed>|null
     */
    public static function shipping(Customer $customer, Parameters $params): ?array
    {
        if (! $params->has('shipping')) {
            return $customer->shipping;
        }
        if ($params->isEmpty('shipping')) {
            return null;
        }
        $given = $params->nested('shipping', ['address', 'name', 'phone']);
        $given->required('name');

        return ['address' => self::address($given) ?? throw StripeError::missingParameter('shipping[address]'), 'name' => $given->string('name'), 'phone' => $given->string('phone')];
    }

    /**
     * @link https://docs.stripe.com/api/customers/update#update_customer-invoice_settings-default_payment_method
     *
     * @param  array<string, string>  $attached
     */
    private function defaultPaymentMethod(Customer $customer, Parameters $params, array $attached): ?string
    {
        $given = $params->map('invoice_settings', self::INVOICES)['default_payment_method'] ?? null;
        if ($given === null) {
            return $customer->defaultPaymentMethod;
        }
        if ($given === '') {
            return null;
        }
        // The same name twice in one request means the same card. Checked in Stripe test mode on 2026-12-28.
        $id = is_string($given) ? $given : throw $params->unsupported('a nested value for invoice_settings[default_payment_method]');
        // A test card is a new one, which no customer has yet. Checked in Stripe test mode on 2026-12-30.
        $card = $this->vault->card($attached[$id] ?? $id) ?? (TestCards::isKnown($id) || TestBankAccounts::isNamed($id) ? $this->vault->makeCard($id, $customer->account) : null);
        if ($card === null) {
            throw StripeError::noSuchPaymentMethod($id, param: 'invoice_settings[default_payment_method]');
        }
        PaymentIntents::ensurePaysInvoices($card, $params);
        if ($card->customer !== $customer->id) {
            throw $card->customer === null ? StripeError::defaultCardNotAttached($card->id) : StripeError::cardOfAnotherCustomer($card->id, 'payment_method');
        }

        return $card->id;
    }
}
