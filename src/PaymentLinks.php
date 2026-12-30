<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;
use JonoBuilds\StripeFake\Exceptions\StripeFakeException;

/**
 * The payment link endpoints. Each customer who opens a link gets a Checkout Session of their own.
 *
 * What a new link looks like, its events and its errors were checked in Stripe test mode on 2026-12-28.
 *
 * @internal
 *
 * @link https://docs.stripe.com/api/payment-link
 */
final readonly class PaymentLinks implements Endpoints
{
    private const PATH = '/v1/payment_links';

    /** What a link says about its sessions in the same words. */
    private const SHARED = [
        'after_expiration', 'allow_promotion_codes', 'billing_address_collection', 'consent_collection', 'custom_fields', 'custom_text', 'phone_number_collection',
        'shipping_address_collection', 'submit_type',
    ];

    private Resource $links;

    public function __construct(private Library $library, Events $events, private BasketReader $reader, private ShippingRates $shipping, private Checkout $checkout, private TaxRates $taxRates)
    {
        $this->links = new Resource(
            $library, $events, 'payment_link', self::PATH, 'plink', 'payment_link',
            create: $this->link(...), update: $this->change(...), filters: ['active' => 'active'], announced: ['created', 'updated'],
        );
    }

    /** @return array<string, Closure(RecordedRequest, ApiVersion, string, string): Response> */
    public function routes(): array
    {
        return [
            ...$this->links->routes(),
            'GET '.self::PATH.'/{id}/line_items' => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => Basket::page(
                $this->library->record('payment_link', $id, $request->account()) ?? throw StripeError::noSuch(404, 'payment link', $id, 'payment_link'),
                $request, $version, 'GET '.self::PATH.'/{id}/line_items',
            ),
        ];
    }

    /** The one whose address ends like this. The server has another address in front. */
    private function at(string $url): ?Record
    {
        $end = (string) strrchr((string) strtok($url, '?'), '/');
        foreach (strlen($end) < 2 ? [] : $this->library->everywhere('payment_link') as $link) {
            if (str_ends_with((string) $link->text('url'), $end)) {
                return $link;
            }
        }

        return null;
    }

    /**
     * A customer opens the link. Stripe sends no event about that.
     *
     * @link https://docs.stripe.com/payment-links/post-payment
     */
    public function open(string $id, ApiVersion $version): string
    {
        $link = $this->library->onAnyAccount('payment_link', $id) ?? $this->at($id)
            ?? throw new StripeFakeException("There is no payment link '{$id}' in this test. Create it through stripe-php first.");
        if (! $link->is('active')) {
            throw new StripeFakeException("The payment link {$id} is not active, so a customer cannot open it.");
        }
        $lines = [];
        foreach (is_array($link->map('line_items')['data'] ?? null) ? $link->map('line_items')['data'] : [] as $line) {
            if ($line instanceof Record && $line->values['price'] instanceof Price) {
                $lines[] = ['price' => $line->values['price']->id, 'quantity' => $line->number('quantity')];
            }
        }
        $invoicing = $link->map('invoice_creation');
        $given = [
            'mode' => $link->is('_isPlan') ? 'subscription' : 'payment',
            'line_items' => $lines,
            'currency' => $link->text('currency'),
            'metadata' => $link->map('metadata'),
            ...(($link->map('automatic_tax')['enabled'] ?? false) === true ? ['automatic_tax' => ['enabled' => true]] : []),
            // Compared with Stripe's page on 2026-12-30.
            'success_url' => self::nextOf($link),
            'cancel_url' => 'https://stripe.com',
            'locale' => 'auto',
            ...array_filter(array_intersect_key($link->values, array_flip(self::SHARED)), fn (mixed $value): bool => $value !== null && $value !== [] && $value !== false),
            ...(($link->map('tax_id_collection')['enabled'] ?? false) === true ? ['tax_id_collection' => ['enabled' => true]] : []),
            ...$this->withTerms($link, 'subscription_data', array_intersect_key($link->map('subscription_data'), ['description' => 1, 'metadata' => 1, 'trial_period_days' => 1, 'trial_settings' => 1])),
            ...($link->is('_isPlan') ? ['payment_method_collection' => $link->text('payment_method_collection')] : ['customer_creation' => $link->text('customer_creation')]),
            ...$this->withTerms($link, 'payment_intent_data', $link->map('payment_intent_data')),
            ...(($invoicing['enabled'] ?? false) === true ? ['invoice_creation' => $invoicing] : []),
            ...($link->map('shipping_options') === [] ? [] : ['shipping_options' => array_map(fn (mixed $option): array => ['shipping_rate' => is_array($option) ? $option['shipping_rate'] : ''], $link->map('shipping_options'))]),
        ];
        $request = RecordedRequest::fromStripePhp('POST', '/v1/checkout/sessions', $link->account === null ? [] : ["Stripe-Account: {$link->account}"], self::sent($given), 0);

        return $this->checkout->create($request, $version, ['payment_link' => $id, 'allow_promotion_codes' => $link->is('allow_promotion_codes'), ...($link->is('_isPlan') ? ['customer_creation' => 'if_required'] : [])])->id;
    }

    private static function nextOf(Record $link): string
    {
        $next = $link->map('after_completion')['redirect'] ?? null;

        return is_array($next) && is_string($next['url'] ?? null) ? $next['url'] : 'https://stripe.com';
    }

    /**
     * Without the fields that the link shows as null, which no request can send.
     *
     * @param  array<array-key, mixed>  $values
     * @return array<array-key, mixed>
     */
    private static function sent(array $values): array
    {
        $sent = [];
        foreach ($values as $name => $value) {
            $value = match (true) {
                is_array($value) => self::sent($value),
                is_bool($value) => $value ? 'true' : 'false', // As stripe-php writes it.
                default => $value,
            };
            if ($value !== null && $value !== []) {
                $sent[$name] = $value;
            }
        }

        return $sent;
    }

    /**
     * What a link says about connected accounts belongs to the payment or the subscription of its sessions.
     *
     * @param  array<array-key, mixed>  $data
     * @return array<string, array<array-key, mixed>>
     */
    private function withTerms(Record $link, string $name, array $data): array
    {
        if ($link->is('_isPlan') === ($name === 'subscription_data')) {
            $data += array_filter([
                ($link->is('_isPlan') ? 'application_fee_percent' : 'application_fee_amount') => $link->values[$link->is('_isPlan') ? 'application_fee_percent' : 'application_fee_amount'] ?? null,
                'on_behalf_of' => $link->text('on_behalf_of'),
                'transfer_data' => array_filter($link->map('transfer_data'), fn (mixed $value): bool => $value !== null),
            ], fn (mixed $value): bool => $value !== null && $value !== []);
        }

        return $data === [] ? [] : [$name => $data];
    }

    /**
     * @link https://docs.stripe.com/api/payment-link/create
     *
     * @param  array<string, mixed>  $given
     * @return array<string, mixed>
     */
    private function link(array $given, RecordedRequest $request): array
    {
        $id = Id::make('plink');
        $lines = is_array($given['line_items'] ?? null) ? $given['line_items'] : [];
        $basket = $this->reader->read($lines, $request->account(), for: BasketKind::PaymentLink, metadata: null, wanted: is_string($given['currency'] ?? null) ? strtolower($given['currency']) : null);

        if ($basket->custom() !== null && ($given['allow_promotion_codes'] ?? false) === true) { // Checked in Stripe test mode on 2026-12-29.
            throw StripeError::refusedValue('A price whose amount the customer chooses takes no promotion codes.', 'allow_promotion_codes');
        }
        if ($basket->hasOtherIntervals()) { // Checked in Stripe test mode on 2026-12-30.
            throw StripeError::refusedValue('A payment link takes recurring prices with the same interval and interval_count only.', 'line_items');
        }
        $tax = $this->taxRates->automaticIn($given, $request);
        $tax?->ensureFits($basket->items(), []); // Checked in Stripe test mode on 2026-12-29.
        $shipping = $this->shipping->read($given['shipping_options'] ?? null, $request->account(), $basket->currency());
        $tax?->ensureFitsShipping($shipping, $basket->currency());
        ChargeLimits::ensureLink($basket->total(), $basket->currency()); // Also for a subscription, unlike in Checkout. Checked in Stripe test mode on 2026-12-29.

        return [
            ...$given,
            'id' => $id,
            'active' => true,
            'after_completion' => $given['after_completion'] ?? ['type' => 'hosted_confirmation', 'hosted_confirmation' => ['custom_message' => null]],
            'allow_promotion_codes' => $given['allow_promotion_codes'] ?? false,
            'automatic_tax' => AutomaticTax::show($tax),
            'billing_address_collection' => $given['billing_address_collection'] ?? 'auto',
            'currency' => $basket->currency(),
            'custom_fields' => array_map(fn (mixed $field): array => (is_array($field) ? $field : []) + ['optional' => false], array_values(is_array($given['custom_fields'] ?? null) ? $given['custom_fields'] : [])),
            'custom_text' => (is_array($given['custom_text'] ?? null) ? $given['custom_text'] : []) + ['submit' => null],
            'customer_creation' => $given['customer_creation'] ?? 'if_required',
            'invoice_creation' => self::invoiceCreation($given['invoice_creation'] ?? null),
            'line_items' => $basket->list($this->library, self::PATH."/{$id}/line_items"),
            'metadata' => $given['metadata'] ?? [],
            'payment_method_collection' => $given['payment_method_collection'] ?? ($basket->isRecurring() ? 'always' : 'if_required'),
            'phone_number_collection' => $given['phone_number_collection'] ?? ['enabled' => false],
            'shipping_options' => array_map(
                fn (Record $rate): array => ['shipping_amount' => ShippingRates::amount($rate, $basket->currency()), 'shipping_rate' => $rate->id],
                $shipping,
            ),
            'submit_type' => $given['submit_type'] ?? 'auto',
            'subscription_data' => self::subscriptionData($given['subscription_data'] ?? null, $basket->isRecurring()),
            'tax_id_collection' => (is_array($given['tax_id_collection'] ?? null) ? $given['tax_id_collection'] : ['enabled' => false]) + ['required' => 'never'],
            'url' => 'https://buy.stripe.com/test_'.bin2hex(random_bytes(9)),
            '_isPlan' => $basket->isRecurring(),
        ];
    }

    /**
     * @param  array<string, mixed>  $given
     * @return array<string, mixed>
     */
    private function change(array $given, Record $link, RecordedRequest $request): array
    {
        if (isset($given['line_items'])) {
            throw Exceptions\UnsupportedRequest::detail($request->method, $request->path, 'the line_items parameter');
        }
        if (isset($given['automatic_tax'])) {
            $given['automatic_tax'] = AutomaticTax::show($this->taxRates->automaticIn($given, $request));
        }
        // What comes after the payment is one thing or the other.
        $after = isset($given['after_completion']) ? ['after_completion' => $given['after_completion']] : [];

        return [...Input::merge($link->values, $given), ...$after];
    }

    /** @return array<string, mixed> */
    private static function invoiceCreation(mixed $given): array
    {
        $given = is_array($given) ? $given : [];

        return ['enabled' => $given['enabled'] ?? false, 'invoice_data' => (is_array($given['invoice_data'] ?? null) ? $given['invoice_data'] : []) + ['metadata' => []]];
    }

    /** @return array<array-key, mixed>|null */
    private static function subscriptionData(mixed $given, bool $isPlan): ?array
    {
        if (! is_array($given) || ! $isPlan) {
            return null;
        }

        return $given + [
            'invoice_settings' => ['issuer' => ['type' => 'self']],
            'trial_settings' => isset($given['trial_period_days']) ? ['end_behavior' => ['missing_payment_method' => 'create_invoice']] : null,
        ];
    }
}
