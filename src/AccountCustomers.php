<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * The customer of /v1 that an account below /v2 is too, once it is configured as one. What changes on one side changes on the other.
 *
 * Checked in Stripe test mode on 2026-12-30.
 *
 * @internal
 *
 * @link https://docs.stripe.com/connect/use-accounts-as-customers
 */
final class AccountCustomers
{
    private const CONFIGURATION = 'configuration.customer';

    /** The endpoints that take the account of a customer in place of the customer. */
    private const TAKE_ACCOUNTS = '#^/v1/(billing/credit_(balance_summary|balance_transactions|grants)|billing_portal/sessions|checkout/sessions|credit_notes|customer_sessions|invoiceitems|invoices|invoices/create_preview|(payment_intents|quotes|setup_intents)(/[^/]+)?|payment_methods|payment_methods/[^/]+/attach|promotion_codes|subscription_schedules|subscriptions)$#';

    /** @var array<string, Customer> By the ID of the account. */
    private array $customers = [];

    /** Whether the change comes from the account, so that it need not go back there. */
    private bool $isPushing = false;

    public function __construct(private readonly Library $library, private readonly Vault $vault, private readonly Events $events, private readonly Customers $all, private readonly Tax $tax, private readonly CoreAccounts $accounts)
    {
        $events->afterCustomer = function (string $type, Customer $customer): void {
            $id = CustomerAccounts::of($customer);
            $account = $id === null || $this->isPushing ? null : $this->library->onAnyAccount(CoreAccounts::KIND, $id);
            match (true) {
                $account === null => null,
                $type === 'customer.updated' => $this->accounts->follow($account, fn () => $this->pull($account, $customer), false),
                $type === 'customer.deleted' => $this->ends($account),
                default => null,
            };
        };
    }

    /** A request to /v1 deletes the customer, which closes the account. */
    private function ends(Record $account): void
    {
        unset($this->customers[$account->id]);
        $this->accounts->end($account);
    }

    public function of(Record $account): ?Customer
    {
        return $this->customers[$account->id] ?? null;
    }

    /** What the account says about the customer now. */
    public function push(Record $account): void
    {
        $customer = $this->of($account);
        $isOne = ! $account->is('closed') && in_array('customer', CoreAccounts::applied($account), true);
        $this->isPushing = true;
        try {
            if (! $isOne) {
                unset($this->customers[$account->id]);
                $customer === null || $customer->isDeleted ? null : $this->all->remove($customer);
            } elseif ($customer === null) {
                $clock = Tree::get($account->values, self::CONFIGURATION.'.test_clock');
                $customer = $this->customers[$account->id] = $this->all->make(null, is_string($clock) ? $this->clock($clock) : null);
                CustomerAccounts::join($customer, $account);
                $this->fill($customer, $account);
                $this->vault->addCustomer($customer);
                $this->events->record('customer.created', $customer);
            } else {
                $before = clone $customer;
                $this->fill($customer, $account);
                $this->events->changed('customer.updated', $before, $customer);
            }
        } finally {
            $this->isPushing = false;
        }
    }

    private function fill(Customer $customer, Record $account): void
    {
        $own = Tree::map($account->values, self::CONFIGURATION);
        $lives = $this->lives($account);
        $shipping = Tree::map($own, 'shipping');
        $text = fn (mixed $value): ?string => is_string($value) ? $value : null;

        $customer->name = $account->text('display_name');
        $customer->email = $account->text('contact_email');
        $customer->phone = $text($lives['phone'] ?? null);
        $customer->address = self::address($lives['address'] ?? null);
        $customer->shipping = $shipping === [] ? null : ['address' => self::address($shipping['address'] ?? null), 'name' => $text($shipping['name'] ?? null), 'phone' => $text($shipping['phone'] ?? null)];
        $customer->metadata = $account->map('metadata');
        $customer->locales = Tree::words($account->values, 'defaults.locales');
        $customer->taxExempt = $text(Tree::get($own, 'automatic_indirect_tax.exempt')) ?? 'none';
        $customer->ipAddress = $text(Tree::get($own, 'automatic_indirect_tax.ip_address'));
        $customer->defaultPaymentMethod = $text(Tree::get($own, 'billing.default_payment_method'));
        $customer->invoiceSettings = [
            'custom_fields' => self::customFields(Tree::map($own, 'billing.invoice.custom_fields')),
            'footer' => $text(Tree::get($own, 'billing.invoice.footer')),
            'rendering_options' => Tree::map($own, 'billing.invoice.rendering') === [] ? null : ['amount_tax_display' => $text(Tree::get($own, 'billing.invoice.rendering.amount_tax_display')), 'template' => $text(Tree::get($own, 'billing.invoice.rendering.template'))],
        ];
        $customer->invoicePrefix = $text(Tree::get($account->values, 'asked_prefix')) ?? $customer->invoicePrefix;
        $next = Tree::get($account->values, 'asked_sequence');
        $customer->invoices = is_int($next) ? $next - 1 : $customer->invoices;
        unset($account->values['asked_prefix'], $account->values['asked_sequence']);
    }

    /**
     * @param  array<array-key, mixed>  $given
     * @return list<array{name: string, value: string}>|null
     */
    private static function customFields(array $given): ?array
    {
        $fields = [];
        foreach ($given as $field) {
            if (is_array($field) && is_string($field['name'] ?? null) && is_string($field['value'] ?? null)) {
                $fields[] = ['name' => $field['name'], 'value' => $field['value']];
            }
        }

        return $fields === [] ? null : $fields;
    }

    /** What a request to /v1 changed. */
    private function pull(Record $account, Customer $customer): void
    {
        $values = ['display_name' => $customer->name, 'contact_email' => $customer->email, 'metadata' => $customer->metadata] + $account->values;
        foreach ([
            'defaults.locales' => $customer->locales,
            self::CONFIGURATION.'.automatic_indirect_tax' => ['exempt' => $customer->taxExempt, 'ip_address' => $customer->ipAddress],
            self::CONFIGURATION.'.billing.default_payment_method' => $customer->defaultPaymentMethod,
            self::CONFIGURATION.'.billing.invoice.custom_fields' => $customer->invoiceSettings['custom_fields'] ?? [],
            self::CONFIGURATION.'.billing.invoice.footer' => $customer->invoiceSettings['footer'],
            self::CONFIGURATION.'.billing.invoice.rendering' => $customer->invoiceSettings['rendering_options'],
            self::CONFIGURATION.'.shipping' => $customer->shipping,
        ] as $path => $value) {
            $values = Tree::set($values, $path, $value);
        }
        $account->values = Library::named($values);
        $lives = $this->lives($account);
        $changed = array_filter(
            ['address' => $customer->address, 'phone' => $customer->phone],
            fn (mixed $value, string $name): bool => ($name === 'address' ? self::address($lives[$name] ?? null) : $lives[$name] ?? null) !== $value, ARRAY_FILTER_USE_BOTH,
        );
        if ($changed !== []) {
            $this->accounts->moves($account, $changed);
        }
    }

    /** @return array<array-key, mixed> Where the address and the phone number are: of a person, or else of a business. */
    private function lives(Record $account): array
    {
        return self::isBusiness($account) ? Tree::map($account->values, 'identity.business_details') : CorePersons::representativeOf($this->library, $account)->values ?? [];
    }

    public static function isBusiness(Record $account): bool
    {
        return ! in_array(Tree::get($account->values, 'identity.entity_type'), [null, 'individual'], true);
    }

    /** @return array<string, string|null>|null */
    private static function address(mixed $given): ?array
    {
        if (! is_array($given)) {
            return null;
        }
        $address = [];
        foreach (['city', 'country', 'line1', 'line2', 'postal_code', 'state'] as $line) {
            $address[$line] = is_string($given[$line] ?? null) ? ($line === 'country' ? strtoupper($given[$line]) : $given[$line]) : null;
        }

        return array_filter($address) === [] ? null : $address;
    }

    private function clock(string $id): ?Record
    {
        return $this->library->record('test_helpers.test_clock', $id, null);
    }

    /**
     * Fails before anything changes.
     *
     * @param  array<array-key, mixed>  $given
     */
    public function ensureValid(Record $account, array $given): void
    {
        $own = Tree::map($given, self::CONFIGURATION);
        $customer = $this->of($account);
        $invoice = Tree::map($own, 'billing.invoice');
        $prefix = $invoice['prefix'] ?? null;
        $problems = array_filter([
            'billing.invoice.prefix' => ! is_string($prefix) ? null : (strlen($prefix) < 3 ? 'String can not be less than length 3' : (preg_match('/^[A-Z0-9]{1,12}$/D', $prefix) !== 1 ? 'prefix must be 1–12 uppercase letters or numbers' : null)),
            'billing.invoice.next_sequence' => is_int($invoice['next_sequence'] ?? null) && $invoice['next_sequence'] < 1 ? 'Value must be greater than 0' : null,
            'billing.invoice.custom_fields' => count(Tree::map($invoice, 'custom_fields')) > 4 ? 'Field must have at most 4 elements' : null,
            'test_clock' => isset($own['test_clock']) && $customer !== null ? 'A test clock cannot be set on an existing customer configuration. The test clock must be set when the configuration is first applied - please create a new testmode v2 account and set `configuration.customer.test_clock`' : null,
        ]);
        if ($problems !== []) {
            throw StripeError::invalidFields(array_combine(array_map(fn (string $name): string => self::CONFIGURATION.".{$name}", array_keys($problems)), $problems));
        }
        if (is_string($own['test_clock'] ?? null) && $this->clock($own['test_clock']) === null) {
            throw StripeError::belowV2(400, 'test_clock_invalid', "No such test clock / invalid test clock {$own['test_clock']}");
        }
        $template = Tree::get($invoice, 'rendering.template');
        if (is_string($template)) { // Only the Dashboard makes them.
            throw StripeError::belowV2(400, 'invoice_rendering_template_invalid', "No such invoice template / invalid invoice template {$template}");
        }
        $method = Tree::get($own, 'billing.default_payment_method');
        if (is_string($method) && ($customer === null || $this->vault->card($method)?->customer !== $customer->id)) {
            throw StripeError::belowV2(400, 'default_payment_method_invalid', "No such payment method / invalid payment method {$method}");
        }
        $address = Tree::get($own, 'automatic_indirect_tax.ip_address');
        if (is_string($address) && filter_var($address, FILTER_VALIDATE_IP) === false) {
            throw StripeError::belowV2(400, 'ip_address_invalid', 'Invalid IP Address. Must be a valid IPv4 or IPv6 address.', ['param' => self::CONFIGURATION.'.automatic_indirect_tax.ip_address']);
        }
    }

    /**
     * What Stripe adds to the configuration.
     *
     * @return array<string, mixed>
     */
    public function shown(Record $account): array
    {
        $customer = $this->of($account);
        if ($customer === null) {
            return [];
        }
        $isTaxed = $this->isTaxed($account);
        $place = $isTaxed ? $this->tax->locate($customer) : null;

        return ['billing' => ['invoice' => ['next_sequence' => $customer->invoices + 1, 'prefix' => $customer->invoicePrefix()]]] + ($place === null ? [] : [
            'automatic_indirect_tax' => [
                'location' => ['country' => $place['country'], 'state' => $place['state']],
                'location_source' => ['billing_address' => 'identity_address', 'shipping_destination' => 'shipping_address'][$place['source']] ?? $place['source'],
            ],
        ]);
    }

    /**
     * Automatic tax needs to know where the customer is.
     *
     * @return array{status: string, status_details: list<array{code: string, resolution: string}>}
     */
    public function status(Record $account): array
    {
        return $this->needed($account) === null
            ? ['status' => 'active', 'status_details' => []]
            : ['status' => 'restricted', 'status_details' => [['code' => 'requirements_past_due', 'resolution' => 'provide_info']]];
    }

    /** What is missing for the capability that the account wants. */
    public function needed(Record $account): ?string
    {
        $customer = $this->of($account);
        if ($customer === null || ! $this->isTaxed($account) || $this->tax->locate($customer) !== null) {
            return null;
        }

        return self::CONFIGURATION.'.shipping.address.'.($this->tax->hasCountry($customer) ? 'postal_code' : 'country');
    }

    private function isTaxed(Record $account): bool
    {
        return in_array('automatic_indirect_tax', Tree::words($account->values, 'wanted.customer'), true);
    }

    /** A request that names the account of a customer, as one that names the customer. */
    public function translate(RecordedRequest $request, ApiVersion $version): RecordedRequest
    {
        $path = $request->path;
        $params = $request->params;
        if (preg_match('#^/v1/customers/(acct_[^/]+)(/.*)?$#', $path, $parts) === 1) {
            $path = "/v1/customers/{$this->named($parts[1], 'id', 404)}".($parts[2] ?? '');
        }
        if (! $version->isBefore(ApiVersion::December2025)) {
            if (preg_match(self::TAKE_ACCOUNTS, $path) === 1) {
                $params = $this->translated($params, '');
            }
            if ($path === '/v1/tax_ids' && is_array($params['owner'] ?? null)) {
                $params['owner'] = $this->translated($params['owner'], 'owner');
            }
        }

        return $path === $request->path && $params === $request->params ? $request : $request->translated($path, $params);
    }

    /**
     * @param  array<array-key, mixed>  $params
     * @return array<array-key, mixed>
     */
    private function translated(array $params, string $in): array
    {
        $name = fn (string $param): string => $in === '' ? $param : "{$in}[{$param}]";
        $customer = $params['customer'] ?? null;
        $account = $params['customer_account'] ?? null;
        if (is_string($customer) && $this->library->onAnyAccount(CoreAccounts::KIND, $customer) !== null) {
            throw StripeError::accountIsCustomer($name('customer'));
        }
        if (! is_string($account)) {
            return $params;
        }
        if ($customer !== null) {
            throw StripeError::customerNamedTwice($name('customer'));
        }
        unset($params['customer_account']);

        return ['customer' => $this->named($account, $name('customer_account'), 400)] + $params;
    }

    /** The ID of the customer that an account is. A deleted one is still found. */
    private function named(string $id, string $param, int $status): string
    {
        $account = $this->library->onAnyAccount(CoreAccounts::KIND, $id) ?? throw StripeError::noSuchCustomer($id, $status, $param);
        $customer = $this->of($account)->id ?? null;
        if ($customer === null && $param === 'id') {
            foreach ($this->vault->customers(null) as $former) {
                $customer = CustomerAccounts::of($former) === $id ? $former->id : $customer;
            }
        }

        return $customer ?? throw StripeError::accountIsNoCustomer($param);
    }
}
