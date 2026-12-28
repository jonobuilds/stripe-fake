<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * The Customer endpoints and the rules that Stripe documents for them.
 *
 * @internal
 */
final readonly class Customers
{
    private const CREATE = 'POST /v1/customers';

    private const UPDATE = 'POST /v1/customers/{customer}';

    private const ADDRESS = ['city', 'country', 'line1', 'line2', 'postal_code', 'state'];

    private const MODELLED = ['address', 'description', 'email', 'invoice_settings', 'metadata', 'name', 'phone'];

    public function __construct(private Vault $vault, private Events $events, private Billing $billing) {}

    /** @link https://docs.stripe.com/api/customers/create */
    public function create(RecordedRequest $request, ApiVersion $version): Response
    {
        $params = Parameters::read($request, $version, self::CREATE, [...self::MODELLED, 'payment_method']);
        $customer = new Customer($request->account());
        $given = $params->string('payment_method');
        if ($given !== null) {
            $this->vault->attach($this->vault->find($given, $customer->account, $params), $customer->id, $params);
        }
        $this->change($customer, $params);
        $this->vault->addCustomer($customer);
        $this->events->record('customer.created', $customer);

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
        $params = Parameters::read($request, $version, self::UPDATE, self::MODELLED);
        $customer = $this->existing($id, $request);
        $before = clone $customer;
        $this->change($customer, $params);
        $this->events->changed('customer.updated', $before, $customer);

        return new Response(200, $customer->toArray($version));
    }

    /** @link https://docs.stripe.com/api/customers/delete */
    public function delete(RecordedRequest $request, string $id, ApiVersion $version): Response
    {
        Parameters::refuseAll($request);
        $customer = $this->existing($id, $request, statusWhenDeleted: 404);
        $this->events->record('customer.deleted', $customer); // Stripe describes it as it was.
        $this->vault->delete($customer);
        $this->billing->customerDeleted($customer);

        return new Response(200, $customer->toArray($version));
    }

    /** @param  int  $statusWhenDeleted  Stripe test mode answers 404 to a second delete and 400 to an update. Checked on 2026-12-28. */
    private function existing(string $id, RecordedRequest $request, int $statusWhenDeleted = 400): Customer
    {
        $customer = $this->vault->customer($id, $request->account());

        return $customer === null || $customer->isDeleted ? throw StripeError::noSuchCustomer($id, $customer === null ? 404 : $statusWhenDeleted) : $customer;
    }

    /** Everything is read before anything changes, so that a refused update leaves the customer as it was. */
    private function change(Customer $customer, Parameters $params): void
    {
        $address = $params->has('address') ? $this->address($params) : $customer->address;
        $default = $this->defaultPaymentMethod($customer, $params);
        $metadata = $params->metadata();
        $text = [];
        foreach (['description', 'email', 'name', 'phone'] as $name) {
            $value = $params->string($name) ?? $customer->{$name};
            $text[$name] = $value === '' ? null : $value;
        }

        [$customer->description, $customer->email, $customer->name, $customer->phone] = array_values($text);
        $customer->address = $address;
        $customer->defaultPaymentMethod = $default;
        $customer->metadata = Metadata::merge($customer->metadata, $metadata);
    }

    /**
     * The new address replaces the whole old one. Checked in Stripe test mode on 2026-12-28.
     *
     * @return array<string, string|null>|null
     */
    private function address(Parameters $params): ?array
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

        return $address;
    }

    /** @link https://docs.stripe.com/api/customers/update#update_customer-invoice_settings-default_payment_method */
    private function defaultPaymentMethod(Customer $customer, Parameters $params): ?string
    {
        $given = $params->map('invoice_settings', ['default_payment_method'])['default_payment_method'] ?? null;
        if ($given === null) {
            return $customer->defaultPaymentMethod;
        }
        if ($given === '') {
            return null;
        }
        $card = is_string($given) ? $this->vault->card($given) : null;
        if ($card === null) {
            throw $params->unsupported('invoice_settings[default_payment_method] with anything but the ID of an existing card');
        }
        if ($card->customer !== $customer->id) {
            throw $card->customer === null ? StripeError::defaultCardNotAttached($card->id) : StripeError::cardOfAnotherCustomer($card->id, 'payment_method');
        }

        return $card->id;
    }
}
