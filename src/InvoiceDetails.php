<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * What an invoice says beside its lines: its number, extra fields, shipping, who issues it, and how its PDF looks.
 *
 * Customers and subscriptions have some of it for the invoices to come. Checked in Stripe test mode on 2026-12-30.
 *
 * @internal
 *
 * @link https://docs.stripe.com/invoicing/customize
 */
final readonly class InvoiceDetails
{
    /** What a request for an invoice can name. */
    public const PARAMETERS = ['account_tax_ids', 'automatically_finalizes_at', 'custom_fields', 'effective_at', 'issuer', 'number', 'rendering', 'shipping_cost', 'shipping_details'];

    /** What the error calls it when the invoice is final, where that is another name. */
    public const NAMES_WHEN_FINAL = ['account_tax_ids' => 'merchant_tax_ids', 'number' => 'unique_number_param', 'shipping_cost' => 'shipping_cost_param', 'shipping_details' => 'shipping_details_param'];

    private const MOST_FIELDS = 4;

    private const LONGEST_NAME = 40;

    private const LONGEST_VALUE = 140;

    private const LONGEST_NUMBER = 26;

    private const LONGEST_FOOTER = 5000;

    private const YEAR = 365 * 24 * 60 * 60;

    public function __construct(private Library $library, private Accounts $accounts, private Billing $billing, private ShippingRates $rates) {}

    /** @param  bool  $isNew  Something empty then leaves what the customer or the subscription says. */
    public function change(Invoice $invoice, Parameters $params, ?string $account, bool $isNew): void
    {
        if ($params->has('number')) {
            $invoice->chosenNumber = $this->number($invoice, $params, $isNew);
        }
        if ($params->has('custom_fields') && ! ($isNew && $params->isEmpty('custom_fields'))) {
            $invoice->customFields = self::customFields($params);
        }
        if ($params->has('rendering')) {
            $invoice->rendering = $this->rendering($params, $invoice->rendering, $account);
        }
        if ($params->has('effective_at')) {
            $invoice->effectiveAt = $this->effectiveAt($invoice, $params, $isNew);
        }
        if ($params->has('account_tax_ids')) {
            $invoice->accountTaxIds = $this->taxIds($params, $account);
        }
        if ($params->has('issuer')) {
            $invoice->issuer = $this->issuer($params);
        }
        if ($params->has('shipping_details')) {
            $invoice->shippingDetails = self::shippingDetails($params);
        }
        if ($params->has('shipping_cost')) {
            $this->ship($invoice, $params, $account);
        }
    }

    /** It only counts while Stripe goes on by itself, so auto_advance is read first. */
    public function finalizeLater(Invoice $invoice, Parameters $params): void
    {
        if (! $params->has('automatically_finalizes_at')) {
            return;
        }
        $time = self::time($params, 'automatically_finalizes_at');
        if (! $invoice->isCollecting) {
            throw StripeError::refusedValue('automatically_finalizes_at needs auto_advance=true.', 'automatically_finalizes_at');
        }
        $invoice->finalizesAt = $time;
    }

    /**
     * What a subscription says about its invoices, after a request that only names what it changes.
     *
     * @link https://docs.stripe.com/api/subscriptions/update#update_subscription-invoice_settings
     */
    public function changeSettings(Subscription $subscription, Parameters $params): void
    {
        $given = $params->nested('invoice_settings', ['account_tax_ids', 'custom_fields', 'description', 'footer', 'issuer']);
        $subscription->invoiceSettings = $this->settings($given, $subscription->invoiceSettings, $subscription->account);
        $subscription->issuer = $given->has('issuer') ? $this->issuer($given) : $subscription->issuer;
    }

    /**
     * @param  array{account_tax_ids: list<string>|null, custom_fields: list<array{name: string, value: string}>|null, description: string|null, footer: string|null}  $settings
     * @return array{account_tax_ids: list<string>|null, custom_fields: list<array{name: string, value: string}>|null, description: string|null, footer: string|null}
     */
    public function settings(Parameters $given, array $settings, ?string $account): array
    {
        if ($given->has('account_tax_ids')) {
            $settings['account_tax_ids'] = $given->isEmpty('account_tax_ids') ? null : $this->taxIds($given, $account);
        }
        if ($given->has('custom_fields')) {
            $settings['custom_fields'] = self::customFields($given);
        }
        foreach (['description', 'footer'] as $name) {
            if ($given->has($name)) {
                $settings[$name] = $given->isEmpty($name) ? null : self::text($given, $name, self::LONGEST_FOOTER);
            }
        }

        return $settings;
    }

    /**
     * @link https://docs.stripe.com/api/customers/update#update_customer-invoice_settings
     *
     * @return array{custom_fields: list<array{name: string, value: string}>|null, footer: string|null, rendering_options: array{amount_tax_display: string|null, template: string|null}|null}
     */
    public function ofCustomer(Customer $customer, Parameters $params): array
    {
        $given = $params->nested('invoice_settings', ['custom_fields', 'default_payment_method', 'footer', 'rendering_options']);
        $settings = $customer->invoiceSettings;
        if ($given->has('custom_fields')) {
            $settings['custom_fields'] = self::customFields($given) ?? [];
        }
        if ($given->has('footer')) {
            $settings['footer'] = $given->isEmpty('footer') ? null : self::text($given, 'footer', self::LONGEST_FOOTER);
        }
        if ($given->isEmpty('rendering_options')) {
            $settings['rendering_options'] = null;
        } elseif ($given->has('rendering_options')) {
            $options = $given->nested('rendering_options', ['amount_tax_display', 'template']);
            $old = $settings['rendering_options'];
            $settings['rendering_options'] = [
                'amount_tax_display' => $options->has('amount_tax_display') ? self::taxDisplay($options) : $old['amount_tax_display'] ?? null,
                'template' => $options->has('template') ? $this->template($options, $customer->account) : $old['template'] ?? null,
            ];
        }

        return $settings;
    }

    /**
     * @link https://docs.stripe.com/api/invoices/create#create_invoice-issuer
     *
     * @return array{type: string, account?: string}
     */
    public function issuer(Parameters $params): array
    {
        $given = $params->nested('issuer', ['account', 'type']);
        $type = $given->required('type');
        if (! in_array($type, ['account', 'self'], true)) {
            throw StripeError::refusedValue("{$given->name('type')} is account or self.", $given->name('type'));
        }
        if ($type === 'self') {
            return ['type' => 'self'];
        }
        $account = $given->notEmpty('account') ?? throw StripeError::refusedValue('Must provide `account` if you provide `type=account`', $given->name('account'));
        $this->accounts->ensureExists($account, 'account', $given->name('account'));

        return ['type' => 'account', 'account' => $account];
    }

    /** @return list<array{name: string, value: string}>|null */
    private static function customFields(Parameters $params): ?array
    {
        if ($params->isEmpty('custom_fields')) {
            return null;
        }
        $fields = $params->each('custom_fields', ['name', 'value']);
        if (count($fields) > self::MOST_FIELDS) {
            throw StripeError::refusedValue("Array {$params->name('custom_fields')} exceeded maximum ".self::MOST_FIELDS.' allowed elements.', $params->name('custom_fields'));
        }

        return array_map(function (Parameters $field): array {
            $field->required('name');
            $field->required('value');

            return ['name' => self::text($field, 'name', self::LONGEST_NAME), 'value' => self::text($field, 'value', self::LONGEST_VALUE)];
        }, $fields);
    }

    public static function text(Parameters $params, string $name, int $longest): string
    {
        $text = (string) $params->notEmpty($name);

        return mb_strlen($text) > $longest ? throw StripeError::refusedValue("{$params->name($name)} must be at most {$longest} characters.", $params->name($name)) : $text;
    }

    private function number(Invoice $invoice, Parameters $params, bool $isNew): ?string
    {
        if ($params->isEmpty('number') && ! $isNew) {
            return null;
        }
        $number = self::text($params, 'number', self::LONGEST_NUMBER);
        foreach ($this->billing->invoices($invoice->account) as $other) {
            if ($other->id !== $invoice->id && ($other->number === $number || $other->chosenNumber === $number)) {
                throw StripeError::refusedValue("Another invoice has the number {$number} already.");
            }
        }

        return $number;
    }

    /** @link https://docs.stripe.com/api/invoices/create#create_invoice-effective_at */
    private function effectiveAt(Invoice $invoice, Parameters $params, bool $isNew): ?int
    {
        if ($params->isEmpty('effective_at') && ! $isNew) {
            return null;
        }
        $time = self::time($params, 'effective_at');
        if ($time > $invoice->now() || $time < $invoice->now() - 5 * self::YEAR) {
            throw StripeError::refusedValue('effective_at has to be in the past, and not more than five years ago.');
        }

        return $time;
    }

    private static function time(Parameters $params, string $name): int
    {
        $time = $params->string($name) ?? '';

        return preg_match('/^[0-9]{1,12}$/', $time) === 1 ? (int) $time : throw StripeError::notAnInteger($params->name($name));
    }

    /**
     * Those of your own account. Stripe names no param for one that does not exist.
     *
     * @return list<string>
     */
    private function taxIds(Parameters $params, ?string $account): array
    {
        if ($params->isEmpty('account_tax_ids')) {
            return [];
        }
        $ids = $params->strings('account_tax_ids');
        if (count(array_unique($ids)) < count($ids)) {
            throw StripeError::refusedValue('account_tax_ids names every tax ID once.', $params->name('account_tax_ids'));
        }
        foreach ($ids as $id) {
            $known = $this->library->record('tax_id', $id, $account);
            if ($known === null || $known->text('customer') !== null) {
                throw StripeError::noSuch(400, 'tax ID', $id, null);
            }
        }

        return $ids;
    }

    /** @return array{address: array<string, string|null>, name: string, phone: string|null}|null */
    private static function shippingDetails(Parameters $params): ?array
    {
        if ($params->isEmpty('shipping_details')) {
            return null;
        }
        $given = $params->nested('shipping_details', ['address', 'name', 'phone']);
        $name = $given->required('name');
        $address = $given->has('address') ? Customers::address($given) : null;
        $phone = $given->string('phone');

        return ['address' => $address ?? throw StripeError::missingParameter('shipping_details[address]'), 'name' => $name, 'phone' => $phone === '' ? null : $phone];
    }

    /** @link https://docs.stripe.com/api/invoices/create#create_invoice-shipping_cost */
    private function ship(Invoice $invoice, Parameters $params, ?string $account): void
    {
        $given = $params->isEmpty('shipping_cost') ? null : $params->nested('shipping_cost', ['shipping_rate', 'shipping_rate_data']);
        if ($given === null || $given->isEmpty('shipping_rate')) {
            [$invoice->shippingCost, $invoice->shippingRate] = [null, null];

            return;
        }
        $rate = $this->rates->ofInvoice($given, $account, $invoice->currency);
        $amount = ShippingRates::amount($rate, $invoice->currency) ?? 0;
        $invoice->shippingRate = $rate;
        $invoice->shippingCost = ['amount_subtotal' => $amount, 'amount_tax' => 0, 'amount_total' => $amount, 'shipping_rate' => $rate->id];
    }

    /**
     * @link https://docs.stripe.com/api/invoices/create#create_invoice-rendering
     *
     * @param  array{amount_tax_display: string|null, pdf: array{page_size: string}|null, template: string|null, template_version: int|null}|null  $current
     * @return array{amount_tax_display: string|null, pdf: array{page_size: string}|null, template: string|null, template_version: int|null}
     */
    private function rendering(Parameters $params, ?array $current, ?string $account): array
    {
        if ($params->isEmpty('rendering')) {
            throw StripeError::emptyParameter('rendering');
        }
        $given = $params->nested('rendering', ['amount_tax_display', 'pdf', 'template', 'template_version']);
        $rendering = $current ?? ['amount_tax_display' => null, 'pdf' => ['page_size' => 'auto'], 'template' => null, 'template_version' => null];
        if ($given->has('amount_tax_display')) {
            $rendering['amount_tax_display'] = self::taxDisplay($given);
        }
        if ($given->has('pdf')) {
            $pdf = $given->nested('pdf', ['page_size']);
            $size = $pdf->string('page_size') ?? 'auto';
            $rendering['pdf'] = ['page_size' => in_array($size, ['a4', 'auto', 'letter'], true) ? $size : throw StripeError::refusedValue('page_size is a4, auto or letter.', $pdf->name('page_size'))];
        }
        if ($given->has('template')) {
            $rendering['template'] = $this->template($given, $account);
        }
        if ($given->has('template_version') && ! $given->isEmpty('template_version')) {
            throw StripeError::refusedValue('template_version needs a template.');
        }

        return $rendering;
    }

    private static function taxDisplay(Parameters $params): ?string
    {
        $display = $params->string('amount_tax_display');

        return match ($display) {
            '', null => null,
            'exclude_tax', 'include_inclusive_tax' => $display,
            default => throw StripeError::refusedValue('amount_tax_display is exclude_tax or include_inclusive_tax.', $params->name('amount_tax_display')),
        };
    }

    /** Templates are only made in the Dashboard, so there are none in a test. */
    private function template(Parameters $params, ?string $account): ?string
    {
        $id = $params->string('template');

        return $id === null || $id === '' || $this->library->record('invoice_rendering_template', $id, $account) !== null
            ? ($id === '' ? null : $id)
            : throw StripeError::noSuch(400, 'invoice rendering template', $id, $params->name('template'));
    }
}
