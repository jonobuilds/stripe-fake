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
        'after_expiration', 'allow_promotion_codes', 'billing_address_collection', 'consent_collection', 'custom_fields', 'custom_text', 'name_collection', 'phone_number_collection',
        'shipping_address_collection', 'submit_type',
    ];

    private Resource $links;

    public function __construct(private Library $library, Events $events, private BasketReader $reader, private ShippingRates $shipping, private Checkout $checkout, private TaxRates $taxRates, private Accounts $accounts)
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
                $lines[] = ['price' => $line->values['price']->id, 'quantity' => $line->number('quantity'), ...($line->map('adjustable_quantity') === [] ? [] : ['adjustable_quantity' => $line->map('adjustable_quantity')])];
            }
        }
        $invoicing = $link->map('invoice_creation');
        $offered = array_values(array_filter($link->map('optional_items'), is_array(...)));
        $given = [
            'mode' => $link->is('_isPlan') ? 'subscription' : 'payment',
            'line_items' => $lines,
            'currency' => $link->text('currency'),
            'metadata' => $link->map('metadata'),
            ...($offered === [] ? [] : ['optional_items' => $offered]),
            ...($link->map('payment_method_types') === [] ? [] : [$version->isBefore(ApiVersion::September2026) ? 'payment_method_types' : 'allowed_payment_method_types' => $link->map('payment_method_types')]),
            ...(($link->map('automatic_tax')['enabled'] ?? false) === true ? ['automatic_tax' => ['enabled' => true]] : []),
            // Compared with Stripe's page on 2026-12-30.
            'success_url' => self::nextOf($link),
            'cancel_url' => 'https://stripe.com',
            'locale' => 'auto',
            ...array_filter(array_intersect_key($link->values, array_flip(self::SHARED)), fn (mixed $value): bool => $value !== null && $value !== [] && $value !== false),
            ...(($link->map('tax_id_collection')['enabled'] ?? false) === true ? ['tax_id_collection' => ['enabled' => true]] : []),
            ...$this->withTerms($link, 'subscription_data', self::invoicesOf($link) + array_intersect_key($link->map('subscription_data'), ['description' => 1, 'metadata' => 1] + (isset($link->map('subscription_data')['trial_period_days']) ? ['trial_period_days' => 1, 'trial_settings' => 1] : []))),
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
     * What a link says about the invoices of its subscriptions, where that is not what they say anyway.
     *
     * @return array<string, array<array-key, mixed>>
     */
    private static function invoicesOf(Record $link): array
    {
        $settings = Tree::map($link->map('subscription_data'), 'invoice_settings');
        if (Tree::get($settings, 'issuer.type') !== 'account') {
            unset($settings['issuer']);
        }

        return $settings === [] ? [] : ['invoice_settings' => $settings];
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
        $this->checkout->rules($request->account())->ensureLink($given, $basket->isRecurring(), $basket->currency());
        $tax = $this->taxRates->automaticIn($given, $request);
        $tax?->ensureFits($basket->items(), []); // Checked in Stripe test mode on 2026-12-29.
        $shipping = $this->shipping->read($given['shipping_options'] ?? null, $request->account(), $basket->currency());
        $tax?->ensureFitsShipping($shipping, $basket->currency());
        $this->ensureShares($given, $basket, $request->account());
        if ($basket->isRecurring()) {
            ConnectTerms::ensureOwesTax(ConnectTerms::issuer(is_string($given['on_behalf_of'] ?? null) ? $given['on_behalf_of'] : null), $tax);
        }
        ChargeLimits::ensureLink($basket->total(), $basket->currency()); // Also for a subscription, unlike in Checkout. Checked in Stripe test mode on 2026-12-29.

        return [
            ...$given,
            'id' => $id,
            'active' => true,
            'after_completion' => self::after($given['after_completion'] ?? null),
            'allow_promotion_codes' => $given['allow_promotion_codes'] ?? false,
            'automatic_tax' => AutomaticTax::show($tax),
            'billing_address_collection' => $given['billing_address_collection'] ?? 'auto',
            'currency' => $basket->currency(),
            'managed_payments' => ['enabled' => false],
            'consent_collection' => PageSettings::consent($given['consent_collection'] ?? null),
            'custom_fields' => PageSettings::fields($given['custom_fields'] ?? null),
            'custom_text' => (is_array($given['custom_text'] ?? null) ? $given['custom_text'] : []) + ['submit' => null],
            'customer_creation' => $given['customer_creation'] ?? 'if_required',
            'invoice_creation' => self::invoiceCreation($given['invoice_creation'] ?? null),
            'line_items' => $basket->list($this->library, self::PATH."/{$id}/line_items"),
            'metadata' => $given['metadata'] ?? [],
            ...(is_array($given['optional_items'] ?? null) ? ['optional_items' => array_map(self::offer(...), array_values($given['optional_items']))] : []),
            'payment_intent_data' => self::paymentData($given),
            ...(isset($given['name_collection']) ? ['name_collection' => PageSettings::names($given['name_collection'])] : []),
            'payment_method_collection' => $given['payment_method_collection'] ?? ($basket->isRecurring() ? 'always' : 'if_required'),
            'phone_number_collection' => $given['phone_number_collection'] ?? ['enabled' => false],
            'restrictions' => self::restrictions($given['restrictions'] ?? null),
            'shipping_options' => self::shippingOptions($shipping, $basket->currency()),
            'submit_type' => $given['submit_type'] ?? 'auto',
            'subscription_data' => self::subscriptionData($given['subscription_data'] ?? null, $basket->isRecurring(), of: is_string($given['on_behalf_of'] ?? null) ? $given['on_behalf_of'] : null),
            'tax_id_collection' => self::taxIds($given['tax_id_collection'] ?? null),
            'url' => 'https://buy.stripe.com/test_'.bin2hex(random_bytes(9)),
            '_isPlan' => $basket->isRecurring(),
        ];
    }

    /** What a customer can add to the order. Checked in Stripe test mode on 2026-12-31. */
    private static function offer(mixed $item): mixed
    {
        return is_array($item) && is_array($item['adjustable_quantity'] ?? null) ? ['adjustable_quantity' => Basket::adjustment($item['adjustable_quantity'])] + $item : $item;
    }

    /**
     * @param  array<string, mixed>  $given
     * @return array<string, mixed>
     */
    private function change(array $given, Record $link, RecordedRequest $request): array
    {
        if (isset($given['automatic_tax'])) {
            $given['automatic_tax'] = AutomaticTax::show($this->taxRates->automaticIn($given, $request));
        }
        $isPlan = $link->is('_isPlan');
        $this->checkout->rules($request->account())->ensureLink($given, $isPlan, (string) $link->text('currency'));
        $new = [];
        foreach ($given as $name => $value) { // What Stripe merges in its own way, or fills in. Checked in Stripe test mode on 2026-12-30.
            $old = $link->map($name);
            $new += match ($name) {
                'after_completion' => [$name => self::after($value)], // One thing or the other.
                'consent_collection' => [$name => PageSettings::consent($value, $old)],
                'custom_fields' => [$name => PageSettings::fields($value)],
                'invoice_creation' => [$name => self::invoiceCreation($value, $old)],
                'line_items' => [$name => $this->otherLines(is_array($value) ? array_values($value) : [], $link)],
                'name_collection' => [$name => PageSettings::names($value, $old)],
                'payment_intent_data' => [$name => Input::mergeInside($old, is_array($value) ? $value : [])],
                'restrictions' => [$name => self::restrictions($value, $old)],
                'shipping_options' => [$name => $this->newShipping($value, $link, $request)],
                'subscription_data' => [$name => self::subscriptionData($value, $isPlan, $old)],
                'tax_id_collection' => [$name => self::taxIds($value, $old)],
                default => [],
            };
        }

        $values = [...Input::merge($link->values, array_diff_key($given, $new)), ...$new];

        return isset($values['name_collection']) ? $values : array_diff_key($values, ['name_collection' => 1]); // Stripe shows no null for it.
    }

    /**
     * The lines that a request names, with what it changes about them. Those that it leaves out are gone. Checked in Stripe test mode on 2026-12-31.
     *
     * @link https://docs.stripe.com/api/payment-link/update#update_payment_link-line_items
     *
     * @param  list<mixed>  $given
     * @return array<string, mixed>
     */
    private function otherLines(array $given, Record $link): array
    {
        $old = $link->map('line_items')['data'] ?? null;
        $old = array_column(array_filter(is_array($old) ? $old : [], fn (mixed $line): bool => $line instanceof Record), null, 'id');
        $lines = $ids = [];
        foreach ($given as $place => $one) {
            $one = is_array($one) ? $one : [];
            $id = is_string($one['id'] ?? null) ? $one['id'] : '';
            $line = $old[$id] ?? throw StripeError::noSuch(400, 'line_items[id]', $id, "line_items[{$place}][id]");
            if (in_array('il_'.substr($id, 3), $ids, true)) {
                throw StripeError::refusedValue("The request names the line {$id} more than once.");
            }
            $quantity = is_int($one['quantity'] ?? null) ? $one['quantity'] : $line->number('quantity');
            if ($quantity < 1) {
                throw StripeError::outOfRange("line_items[{$place}][quantity]", 1, PHP_INT_MAX);
            }
            $adjustable = is_array($one['adjustable_quantity'] ?? null) ? $one['adjustable_quantity'] : $line->map('adjustable_quantity');
            if (is_int($adjustable['maximum'] ?? null) && $adjustable['maximum'] < $quantity) {
                throw StripeError::refusedValue('The maximum of adjustable_quantity cannot be less than the quantity.', "line_items[{$place}][adjustable_quantity][maximum]");
            }
            $price = $line->values['price'] ?? null;
            $lines[] = ['price' => $price instanceof Price ? $price->id : '', 'quantity' => $quantity, 'adjustable_quantity' => $adjustable];
            $ids[] = 'il_'.substr($id, 3);
        }
        $basket = $this->reader->read($lines, $link->account, for: BasketKind::PaymentLink, metadata: null, ids: $ids, wanted: $link->text('currency'));
        ChargeLimits::ensureLink($basket->total(), $basket->currency());

        return $basket->list($this->library, self::PATH."/{$link->id}/line_items");
    }

    /** @return array<array-key, mixed> */
    private static function after(mixed $given): array
    {
        $given = is_array($given) ? $given : ['type' => 'hosted_confirmation'];

        return $given + (($given['type'] ?? null) === 'hosted_confirmation' ? ['hosted_confirmation' => ['custom_message' => null]] : []);
    }

    /**
     * How often customers can pay with the link.
     *
     * @param  array<array-key, mixed>  $before
     * @return array<string, mixed>|null
     */
    private static function restrictions(mixed $given, array $before = []): ?array
    {
        $sessions = is_array($given) && is_array($given['completed_sessions'] ?? null) ? $given['completed_sessions'] : null;
        if ($sessions === null) {
            return null;
        }
        if (is_int($sessions['limit'] ?? null) && $sessions['limit'] < 1) {
            throw StripeError::rule('A link has to take one payment or more.', 'restrictions[completed_sessions][limit]', 'parameter_invalid_integer');
        }

        return ['completed_sessions' => $sessions + (is_array($before['completed_sessions'] ?? null) ? $before['completed_sessions'] : []) + ['count' => 0]];
    }

    /**
     * @param  list<Record>  $rates
     * @return list<array{shipping_amount: int, shipping_rate: string}>
     */
    private static function shippingOptions(array $rates, string $currency): array
    {
        return array_map(fn (Record $rate): array => ['shipping_amount' => ShippingRates::amount($rate, $currency) ?? 0, 'shipping_rate' => $rate->id], $rates);
    }

    /** @return list<array{shipping_amount: int, shipping_rate: string}> */
    private function newShipping(mixed $given, Record $link, RecordedRequest $request): array
    {
        $currency = (string) $link->text('currency');

        return self::shippingOptions($this->shipping->read($given, $request->account(), $currency), $currency);
    }

    /**
     * @param  array<array-key, mixed>  $before
     * @return array<array-key, mixed>
     */
    private static function taxIds(mixed $given, array $before = []): array
    {
        $given = is_array($given) ? $given : ['enabled' => false];

        return $given + ($given['enabled'] === true ? $before : []) + ['required' => 'never'];
    }

    /**
     * Without invoices, Stripe forgets what they would say.
     *
     * @param  array<array-key, mixed>  $before
     * @return array<string, mixed>
     */
    private static function invoiceCreation(mixed $given, array $before = []): array
    {
        $given = is_array($given) ? $given : [];
        $isOn = ($given['enabled'] ?? false) === true;
        $data = is_array($given['invoice_data'] ?? null) ? $given['invoice_data'] : null;
        $old = $isOn && is_array($before['invoice_data'] ?? null) ? $before['invoice_data'] : [];
        // A new link with invoice_data but without metadata shows null for it.
        $data = Input::mergeInside($old + ['issuer' => null, 'metadata' => $data === null || $before !== [] ? [] : null], $data ?? []);

        return ['enabled' => $isOn, 'invoice_data' => ($isOn && $data['issuer'] === null ? ['issuer' => ['type' => 'self']] : []) + $data];
    }

    /**
     * @param  array<array-key, mixed>  $before
     * @return array<array-key, mixed>|null
     */
    private static function subscriptionData(mixed $given, bool $isPlan, array $before = [], ?string $of = null): ?array
    {
        if (! $isPlan) {
            return $given === null ? null : throw StripeError::rule('Only a link with a recurring price takes subscription_data.', 'subscription_data');
        }
        $given = is_array($given) ? $given : [];
        if (is_int($given['trial_period_days'] ?? null) && $given['trial_period_days'] < 1) {
            throw StripeError::rule('A trial takes a day or more.', 'subscription_data[trial_period_days]');
        }

        return Input::mergeInside($before === [] ? [
            'description' => null,
            'invoice_settings' => ['issuer' => ConnectTerms::issuer($of)],
            'metadata' => [],
            'trial_period_days' => null,
            'trial_settings' => ['end_behavior' => ['missing_payment_method' => 'create_invoice']],
        ] : $before, $given);
    }

    /**
     * Null, unless the link says something about the payment or passes its money on. Checked in Stripe test mode on 2026-12-30.
     *
     * @param  array<string, mixed>  $given
     * @return array<array-key, mixed>|null
     */
    private static function paymentData(array $given): ?array
    {
        $data = is_array($given['payment_intent_data'] ?? null) ? $given['payment_intent_data'] : null;

        return $data === null && ! isset($given['transfer_data']) ? null : ($data ?? []) + ['description' => null, 'metadata' => []];
    }

    /**
     * Checked in Stripe test mode on 2026-12-30.
     *
     * @link https://docs.stripe.com/api/payment-link/create#create_payment_link-application_fee_amount
     *
     * @param  array<string, mixed>  $given
     */
    private function ensureShares(array $given, Basket $basket, ?string $account): void
    {
        $passedOn = is_array($given['transfer_data'] ?? null) ? $given['transfer_data'] : [];
        [$right, $wrong] = $basket->isRecurring() ? ['application_fee_percent', 'application_fee_amount'] : ['application_fee_amount', 'application_fee_percent'];
        if (isset($given[$wrong])) {
            throw StripeError::refusedValue("This link takes {$right} instead of {$wrong}.", $wrong);
        }
        if (isset($passedOn['amount']) && $basket->isRecurring()) {
            throw StripeError::refusedValue('A link with a recurring price takes application_fee_percent instead of transfer_data[amount].', 'transfer_data[amount]');
        }
        if (isset($given[$right], $passedOn['amount'])) {
            throw StripeError::refusedValue('A link takes a fee or transfer_data[amount], not both.');
        }
        if (isset($given[$right]) && $account === null && ! isset($passedOn['destination'])) {
            throw StripeError::refusedValue("{$right} needs a connected account: send transfer_data[destination].", 'transfer_data');
        }
        if (is_int($given['application_fee_amount'] ?? null) && $given['application_fee_amount'] < 0) {
            throw StripeError::rule('application_fee_amount has to be positive.', code: 'invalid_positive_amount');
        }
        SharedRevenue::percent($given['application_fee_percent'] ?? null, 'application_fee_percent');
        foreach (['transfer_data[destination]' => $passedOn['destination'] ?? null, 'on_behalf_of' => $given['on_behalf_of'] ?? null] as $param => $id) {
            if (is_string($id)) {
                $this->accounts->ensureExists($id, $param === 'on_behalf_of' ? $param : 'destination', $param);
            }
        }
        if (is_int($passedOn['amount'] ?? null) && $passedOn['amount'] > $basket->total()) {
            throw StripeError::rule('transfer_data[amount] cannot be more than the total of the link.');
        }
    }
}
