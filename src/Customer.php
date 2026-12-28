<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/** @internal */
final class Customer
{
    public readonly string $id;

    public readonly int $created;

    public bool $isDeleted = false;

    public ?string $email = null;

    public ?string $name = null;

    public ?string $phone = null;

    public ?string $description = null;

    /** @var array<string, string|null>|null */
    public ?array $address = null;

    /** @var array<array-key, mixed> */
    public array $metadata = [];

    public ?string $defaultPaymentMethod = null;

    /** The currency of their last subscription. */
    public ?string $currency = null;

    /** Whether they failed to pay an invoice that was left to them. */
    public bool $isDelinquent = false;

    public int $invoices = 0;

    public function __construct(public readonly ?string $account)
    {
        $this->id = Id::make('cus');
        $this->created = time();
    }

    public function nextInvoiceNumber(): string
    {
        return sprintf('%s-%04d', $this->invoicePrefix(), ++$this->invoices);
    }

    private function invoicePrefix(): string
    {
        return strtoupper(substr(hash('sha256', $this->id), 0, 8));
    }

    /**
     * @link https://docs.stripe.com/api/customers/object
     * @link https://docs.stripe.com/api/customers/delete "deleted customers can still be retrieved"
     *
     * @return array<string, mixed>
     */
    public function toArray(ApiVersion $version): array
    {
        if ($this->isDeleted) {
            return ['id' => $this->id, 'object' => 'customer', 'deleted' => true];
        }

        return [
            'id' => $this->id,
            'object' => 'customer',
            'address' => $this->address,
            'balance' => 0,
            'created' => $this->created,
            'currency' => $this->currency,
            'default_source' => null,
            'delinquent' => $this->isDelinquent,
            'description' => $this->description,
            'discount' => null,
            'email' => $this->email,
            'invoice_prefix' => $this->invoicePrefix(),
            'invoice_settings' => [
                'custom_fields' => null,
                'default_payment_method' => $this->defaultPaymentMethod,
                'footer' => null,
                'rendering_options' => null,
            ],
            'livemode' => false,
            'metadata' => (object) $this->metadata,
            'name' => $this->name,
            'phone' => $this->phone,
            'preferred_locales' => [],
            'shipping' => null,
            'tax_exempt' => 'none',
            'test_clock' => null,
            ...$version->ownCustomerFields(),
        ];
    }
}
