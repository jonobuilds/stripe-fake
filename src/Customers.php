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

    /** The older names mean the same. Checked in Stripe test mode on 2026-12-31, like those of a token. */
    private const DEFAULTS = ['default_source', 'default_card', 'default_bank_account', 'default_alipay_account'];

    private const MODELLED = ['balance', 'address', 'business_name', 'coupon', 'description', 'email', 'individual_name', 'invoice_prefix', 'invoice_settings', 'metadata', 'name', 'next_invoice_sequence', 'phone', 'preferred_locales', 'promotion_code', 'shipping', 'tax', 'tax_exempt'];

    public function __construct(private Vault $vault, private Events $events, private Billing $billing, private Discounts $discounts, private Library $library, private TaxIds $taxIds, private CashBalances $cash, private Tax $tax, private Credits $credits, private InvoiceDetails $details, private CustomerSources $sources) {}

    /** @link https://docs.stripe.com/api/customers/create#create_customer-business_name "up to *150 characters*" */
    private const LONGEST_NAME = 150;

    private const LARGEST_SEQUENCE = 1_000_000_000;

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
        $this->change($customer, $params, $version, $attached, isKnown: false);
        if ($source !== null) {
            $this->vault->addSource($source, $customer);
        }
        if (count($params->map('tax_id_data')) > TaxIds::MOST) {
            throw StripeError::refusedValue('A customer can have '.TaxIds::MOST.' tax IDs at most.', 'tax_id_data');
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
        $params = Parameters::read($request, $version, self::UPDATE, [...self::MODELLED, 'cash_balance', 'source', ...CustomerSources::OLDER_NAMES, ...self::DEFAULTS]);
        $customer = $this->existing($id, $request);
        $name = array_key_first($params->given('source', ...CustomerSources::OLDER_NAMES));
        $source = $name === null ? null : $this->sources->ofToken($request->params[$name] ?? null, $request, $name);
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
        $id = $params->notEmpty(array_key_first($params->given(...self::DEFAULTS)) ?? 'default_source');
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
    private function change(Customer $customer, Parameters $params, ApiVersion $version, array $attached = [], bool $isKnown = true): void
    {
        $current = $customer->discounts();
        $discounts = $version->isBefore(ApiVersion::March2025) ? $this->discounts->readFor($params, new Purchase($customer->id, $customer->account, $customer->currency, null, Clock::now()), $version, $current) : $current;
        $address = $params->has('address') ? self::address($params) : $customer->address;
        $shipping = self::shipping($customer, $params);
        $default = $this->defaultPaymentMethod($customer, $params, $attached);
        $ipAddress = $this->taxDetails($customer, $params, $address, $shipping, $default);
        $metadata = $params->metadata();
        $text = [];
        foreach (['description', 'email', 'name', 'phone'] as $name) {
            $value = $params->string($name) ?? $customer->{$name};
            $text[$name] = $value === '' ? null : $value;
        }
        [$businessName, $individualName] = [self::ownName($params, 'business_name', $customer->businessName), self::ownName($params, 'individual_name', $customer->individualName)];
        $settings = $this->details->ofCustomer($customer, $params);
        $prefix = $this->invoicePrefix($customer, $params);
        $invoices = $this->invoicesBefore($customer, $params);
        if (! $isKnown && ! $params->has('name')) { // Only a new customer gets their name from it. Checked in Stripe test mode on 2026-12-30.
            $text['name'] = $businessName ?? $individualName;
        }

        $balance = $params->string('balance');
        if ($balance !== null && preg_match('/^-?[0-9]{1,12}$/', $balance) !== 1) {
            throw StripeError::notAnInteger('balance');
        }
        if ($balance !== null && (int) $balance !== $customer->balance) {
            $customer->addToBalance((int) $balance - $customer->balance, $customer->currency ?? AccountSettings::current()->settlement->currency(), $isKnown ? 'adjustment' : 'initial');
        }

        [$customer->description, $customer->email, $customer->name, $customer->phone] = array_values($text);
        [$customer->businessName, $customer->individualName] = [$businessName, $individualName];
        [$customer->invoiceSettings, $customer->invoicePrefix, $customer->invoices] = [$settings, $prefix, $invoices];
        $customer->address = $address;
        $customer->shipping = $shipping;
        $customer->ipAddress = $ipAddress;
        $customer->locales = $params->has('preferred_locales') ? ($params->isEmpty('preferred_locales') ? [] : $params->strings('preferred_locales')) : $customer->locales;
        $customer->taxExempt = $params->isEmpty('tax_exempt') ? $customer->taxExempt : $params->oneOf('tax_exempt', ['exempt', 'none', 'reverse']) ?? $customer->taxExempt;
        $customer->discount = $discounts[0] ?? null;
        $customer->defaultPaymentMethod = $default;
        $customer->metadata = Metadata::merge($customer->metadata, $metadata);
    }

    private static function ownName(Parameters $params, string $name, ?string $current): ?string
    {
        return ! $params->has($name) ? $current : ($params->isEmpty($name) ? null : InvoiceDetails::text($params, $name, self::LONGEST_NAME));
    }

    /** @link https://docs.stripe.com/api/customers/update#update_customer-invoice_prefix */
    private function invoicePrefix(Customer $customer, Parameters $params): ?string
    {
        $prefix = $params->notEmpty('invoice_prefix');
        if ($prefix === null) {
            return $customer->invoicePrefix;
        }
        if (preg_match('/^[A-Z0-9]{1,12}$/', $prefix) !== 1) {
            throw StripeError::refusedValue('Invoice number prefix must be 1–12 uppercase letters or numbers.');
        }
        foreach ($this->vault->customers($customer->account) as $other) {
            if ($other->id !== $customer->id && ! $other->isDeleted && $other->invoicePrefix() === $prefix) {
                throw StripeError::refusedValue("This invoice number prefix is taken by customer: {$other->id}. Please enter a different prefix.", 'invoice_prefix');
            }
        }

        return $prefix;
    }

    /**
     * The number of their last invoice, so that the next one gets the one that the request names.
     *
     * @link https://docs.stripe.com/api/customers/update#update_customer-next_invoice_sequence
     */
    private function invoicesBefore(Customer $customer, Parameters $params): int
    {
        if (! $params->has('next_invoice_sequence')) {
            return $customer->invoices;
        }
        $next = $params->string('next_invoice_sequence') ?? '';
        if ($next === '0') {
            throw StripeError::rule('This value must be greater than or equal to 1.', 'next_invoice_sequence', 'parameter_invalid_integer');
        }
        if (preg_match('/^[0-9]{1,12}$/', $next) !== 1 || (int) $next > self::LARGEST_SEQUENCE) {
            throw StripeError::notAnInteger('next_invoice_sequence');
        }
        $last = 0;
        foreach ($this->billing->invoices($customer->account) as $invoice) {
            if ($invoice->customer->id === $customer->id && $invoice->number !== null && str_starts_with($invoice->number, "{$customer->invoicePrefix()}-")) {
                $last = max($last, (int) substr($invoice->number, strlen($customer->invoicePrefix()) + 1));
            }
        }

        return (int) $next > $last ? (int) $next - 1 : throw StripeError::refusedValue("The last invoice of this customer has the number {$last}, so the next one needs a higher one.", 'next_invoice_sequence');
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
        if (! $given->has('address')) { // Checked in Stripe test mode on 2027-01-01.
            throw StripeError::missingParameter('shipping[address]');
        }

        return ['address' => self::address($given) ?? throw StripeError::missingParameter('shipping[address]'), 'name' => $given->string('name'), 'phone' => $given->string('phone')];
    }

    /**
     * @link https://docs.stripe.com/api/customers/update#update_customer-invoice_settings-default_payment_method
     *
     * @param  array<string, string>  $attached
     */
    private function defaultPaymentMethod(Customer $customer, Parameters $params, array $attached): ?string
    {
        $given = $params->map('invoice_settings')['default_payment_method'] ?? null;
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
