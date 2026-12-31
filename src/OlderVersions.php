<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use stdClass;

/**
 * Events for a webhook endpoint with an API version from before those that stripe-php asks for. An endpoint keeps the version that it was made
 * with, so it can be years older than the requests of the application.
 *
 * It takes what an object is in 2023-08-16, and goes back one change at a time. The changes are those that Stripe test mode showed on 2026-12-30,
 * for the same objects in every version. Before 2017-04-06 payouts were transfers, and events had other names.
 *
 * @internal
 *
 * @link https://docs.stripe.com/changelog
 */
final readonly class OlderVersions
{
    private const VERSIONS = [
        '2017-04-06', '2017-05-25', '2017-06-05', '2017-08-15', '2017-12-14', '2018-01-23', '2018-02-05', '2018-02-06', '2018-02-28', '2018-05-21', '2018-07-27', '2018-08-23', '2018-09-06', '2018-09-24',
        '2018-10-31', '2018-11-08', '2019-02-11', '2019-02-19', '2019-03-14', '2019-05-16', '2019-08-14', '2019-09-09', '2019-10-08', '2019-10-17', '2019-11-05', '2019-12-03', '2020-03-02', '2020-08-27',
        '2022-08-01', '2022-11-15',
    ];

    /** How many entries Stripe puts in a list inside an object. */
    private const MOST_IN_A_LIST = 10;

    public function __construct(private Library $library) {}

    public static function has(string $version): bool
    {
        return in_array($version, self::VERSIONS, true);
    }

    /** The oldest version that a webhook endpoint can have here. */
    public static function oldest(): string
    {
        return self::VERSIONS[0];
    }

    /** What an event was called then: https://docs.stripe.com/changelog/2020-08-27/renames-automatically-updated-event-type */
    public static function typeOf(string $type, ?string $version): string
    {
        if ($version !== null && preg_match('/^apps?\\.install\\./', $type) === 1) { // https://docs.stripe.com/stripe-apps/events
            return ($version < ApiVersion::September2026->value ? 'app' : 'apps').strstr($type, '.');
        }

        return $type === 'payment_method.automatically_updated' && $version !== null && $version < '2020-08-27' ? 'payment_method.card_automatically_updated' : $type;
    }

    /** @param  string  $payload  The event as 2023-08-16 shows it. */
    public function payload(string $payload, string $version, ?string $account): string
    {
        $event = self::map(self::read($payload));
        $data = self::map($event['data'] ?? null);
        $object = self::map($data['object'] ?? null);
        $kind = is_string($object['object'] ?? null) ? $object['object'] : '';
        $shown = ['object' => $this->back($object, $version, $account)];
        if (is_array($data['previous_attributes'] ?? null)) {
            $shown['previous_attributes'] = $this->change($kind, Library::named($data['previous_attributes']), $version, $account, false);
        }

        return json_encode([
            ...$event,
            'api_version' => $version,
            'data' => $shown,
            'type' => self::typeOf(is_string($event['type'] ?? null) ? $event['type'] : '', $version),
        ], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
    }

    /**
     * An object and all objects in it.
     *
     * @param  array<array-key, mixed>  $object
     * @return array<array-key, mixed>
     */
    private function back(array $object, string $version, ?string $account): array
    {
        $object = array_map(fn (mixed $value): mixed => is_array($value) ? $this->back($value, $version, $account) : $value, $object);

        return is_string($object['object'] ?? null) && ! isset($object['deleted']) ? $this->change($object['object'], Library::named($object), $version, $account, true) : $object;
    }

    /**
     * @param  array<string, mixed>  $object
     * @param  bool  $isWhole  False for previous_attributes, which only have what changed.
     * @return array<string, mixed>
     */
    private function change(string $kind, array $object, string $version, ?string $account, bool $isWhole): array
    {
        return match ($kind) {
            'charge' => $this->charge($object, $version, $account, $isWhole),
            'checkout.session' => self::session($object, $version, $isWhole),
            'coupon' => self::coupon($object, $version),
            'credit_note' => $this->creditNote($object, $version, $account),
            'customer' => $this->customer($object, $version, $account, $isWhole),
            'invoice' => self::invoice($object, $version, $isWhole),
            'line_item' => self::line($isWhole && ($object['type'] ?? null) === 'subscription' ? [...$object, 'plan' => $this->planOf($object, $version, $account)] : $object, $version),
            'payment_intent' => $this->payment($object, $version, $account, $isWhole),
            'plan' => $this->plan($object, $version, $account, $isWhole),
            'product' => $isWhole && $version < '2018-05-21' ? $object + ['skus' => self::listed([], '/v1/skus?product='.self::id($object).'&active=true')] : $object,
            'subscription' => self::subscription($object, $version, $isWhole),
            'subscription_item' => $isWhole ? [...$object, 'plan' => $this->planOf($object, $version, $account)] : $object,
            'subscription_schedule' => self::schedule($object, $version, $isWhole),
            default => $object,
        };
    }

    /**
     * @param  array<string, mixed>  $charge
     * @return array<string, mixed>
     */
    private function charge(array $charge, string $version, ?string $account, bool $isWhole): array
    {
        return $isWhole && $version < '2022-11-15'
            ? $charge + ['refunds' => self::listed($this->belonging('refund', 'charge', self::id($charge), $version, $account), '/v1/charges/'.self::id($charge).'/refunds')]
            : $charge;
    }

    /**
     * @param  array<string, mixed>  $payment
     * @return array<string, mixed>
     */
    private function payment(array $payment, string $version, ?string $account, bool $isWhole): array
    {
        if ($isWhole && $version < '2022-11-15') {
            $payment['charges'] = self::listed($this->belonging('charge', 'payment_intent', self::id($payment), $version, $account), '/v1/charges?payment_intent='.self::id($payment));
        }
        if ($version < '2019-02-11') {
            $payment = self::copied($payment, ['payment_method_types' => 'allowed_source_types', 'next_action' => 'next_source_action']);
            $status = $payment['status'] ?? null;
            if (is_string($status)) {
                $payment['status'] = ['requires_payment_method' => 'requires_source', 'requires_action' => 'requires_source_action'][$status] ?? $status;
            }
        }

        return $payment;
    }

    /**
     * @param  array<string, mixed>  $session
     * @return array<string, mixed>
     */
    private static function session(array $session, string $version, bool $isWhole): array
    {
        if ($version >= '2022-08-01') {
            return $session;
        }
        if ($isWhole || array_key_exists('shipping_details', $session)) {
            $session['shipping'] = $session['shipping_details'] ?? null;
        }
        if ($isWhole || array_key_exists('shipping_cost', $session)) {
            $session['shipping_rate'] = self::map($session['shipping_cost'] ?? null)['shipping_rate'] ?? null;
        }

        return array_diff_key($session, ['shipping_details' => 1, 'shipping_cost' => 1]);
    }

    /**
     * @param  array<string, mixed>  $coupon
     * @return array<string, mixed>
     */
    private static function coupon(array $coupon, string $version): array
    {
        if ($version < '2018-07-27' && array_key_exists('percent_off', $coupon)) {
            $coupon['percent_off_precise'] = $coupon['percent_off'];
            $coupon['percent_off'] = is_numeric($coupon['percent_off']) ? (int) round((float) $coupon['percent_off']) : null;
        }

        return $coupon;
    }

    /**
     * @param  array<string, mixed>  $customer
     * @return array<string, mixed>
     */
    private function customer(array $customer, string $version, ?string $account, bool $isWhole): array
    {
        if ($version < '2022-08-01') {
            $customer = self::copied($customer, ['currency' => 'default_currency']);
        }
        if ($isWhole && $version < '2020-08-27') {
            $path = '/v1/customers/'.self::id($customer);
            $isOn = fn (array $subscription): bool => ! in_array($subscription['status'] ?? null, ['canceled', 'incomplete_expired'], true);
            $customer = [
                ...$customer,
                'sources' => self::listed([], "{$path}/sources"),
                'subscriptions' => self::listed(array_values(array_filter($this->belonging('subscription', 'customer', self::id($customer), $version, $account), $isOn)), "{$path}/subscriptions"),
                'tax_ids' => self::listed($this->belonging('tax_id', 'customer', self::id($customer), $version, $account), "{$path}/tax_ids"),
            ];
        }
        if ($isWhole && $version < '2019-12-03') {
            $customer += ['tax_info' => null, 'tax_info_verification' => null];
        }

        return $version < '2019-10-17' ? self::copied($customer, ['balance' => 'account_balance']) : $customer;
    }

    /**
     * @param  array<string, mixed>  $plan
     * @return array<string, mixed>
     */
    private function plan(array $plan, string $version, ?string $account, bool $isWhole): array
    {
        if (! $isWhole) {
            return $plan;
        }
        if ($version < '2020-08-27') {
            $price = $this->library->find('price', self::id($plan), $account);
            $tiers = $price instanceof Price ? Plans::of($price)->map('tiers') : [];
            $plan['tiers'] = $tiers === [] ? null : array_map(
                fn (mixed $tier): mixed => $version < '2018-08-23' && is_array($tier) ? self::copied(Library::named($tier), ['unit_amount' => 'amount']) : $tier,
                array_values($tiers),
            );
        }
        if ($version < '2018-02-05') {
            $product = is_string($plan['product'] ?? null) ? $this->library->find('product', $plan['product'], $account) : null;
            $shown = $product === null ? [] : Library::show($product, ApiVersion::August2023);
            $plan += ['name' => $shown['name'] ?? null, 'statement_descriptor' => $shown['statement_descriptor'] ?? null];
        }

        return $plan;
    }

    /**
     * The plan next to the price of an item. The specification leaves it out.
     *
     * @param  array<string, mixed>  $object
     * @return array<string, mixed>|null
     */
    private function planOf(array $object, string $version, ?string $account): ?array
    {
        $price = $this->library->find('price', self::id(Library::named(self::map($object['price'] ?? null))), $account);

        return $price instanceof Price && $price->recurring !== null ? $this->plan(Library::named(self::shown(Plans::of($price))), $version, $account, true) : null;
    }

    /**
     * @param  array<string, mixed>  $subscription
     * @return array<string, mixed>
     */
    private static function subscription(array $subscription, string $version, bool $isWhole): array
    {
        if ($isWhole) {
            $items = self::map(self::map($subscription['items'] ?? null)['data'] ?? null);
            $only = count($items) === 1 ? self::map($items[0] ?? null) : [];
            $subscription += [
                'plan' => $only['plan'] ?? null,
                'quantity' => $only['quantity'] ?? null,
                ...($version < '2020-08-27' ? ['tax_percent' => null] : []),
                ...($version < '2019-12-03' ? ['invoice_customer_balance_settings' => ['consume_applied_balance_on_void' => true]] : []),
            ];
        }

        return $version < '2019-10-17' ? self::copied($subscription, ['collection_method' => 'billing', 'start_date' => 'start']) : $subscription;
    }

    /**
     * @param  array<string, mixed>  $schedule
     * @return array<string, mixed>
     */
    private static function schedule(array $schedule, string $version, bool $isWhole): array
    {
        if ($version < '2020-08-27' && is_array($schedule['phases'] ?? null) && array_is_list($schedule['phases'])) {
            $schedule['phases'] = array_map(fn (mixed $phase): array => array_diff_key([
                ...self::map($phase),
                'plans' => self::map($phase)['items'] ?? [],
                'prorate' => (self::map($phase)['proration_behavior'] ?? null) !== 'none',
                'tax_percent' => null,
            ], ['items' => 1]), $schedule['phases']);
        }
        if ($isWhole && $version < '2019-11-05') {
            $schedule += array_intersect_key(self::map($schedule['default_settings'] ?? null), array_flip(['billing_thresholds', 'collection_method', 'default_payment_method', 'default_source', 'invoice_settings']));
        }
        if ($version >= '2019-10-17') {
            return $schedule;
        }

        return self::copied($schedule, ['end_behavior' => 'renewal_behavior', 'collection_method' => 'billing']) + ($isWhole ? ['renewal_interval' => null] : []);
    }

    /**
     * @param  array<string, mixed>  $invoice
     * @return array<string, mixed>
     */
    private static function invoice(array $invoice, string $version, bool $isWhole): array
    {
        if ($isWhole && $version < '2020-08-27') {
            $invoice += ['tax_percent' => null];
        }
        if ($version < '2019-10-17') {
            $invoice = self::copied($invoice, ['collection_method' => 'billing']);
        }
        if ($version < '2019-03-14') {
            $invoice = array_diff_key(self::copied($invoice, ['created' => 'date', 'application_fee_amount' => 'application_fee']), ['application_fee_amount' => 1]);
            $times = self::map($invoice['status_transitions'] ?? null);
            $invoice += array_key_exists('finalized_at', $times) ? ['finalized_at' => $times['finalized_at']] : [];
        }
        if ($version < '2018-11-08') {
            $invoice += array_key_exists('auto_advance', $invoice) ? ['closed' => $invoice['auto_advance'] !== true] : [];
            $invoice += $isWhole ? ['forgiven' => ($invoice['status'] ?? null) === 'uncollectible'] : [];
        }
        if ($version < '2018-10-31' && ($invoice['billing_reason'] ?? null) === 'subscription_create') {
            $invoice['billing_reason'] = 'subscription_update';
        }

        return $invoice;
    }

    /**
     * @param  array<string, mixed>  $line
     * @return array<string, mixed>
     */
    private static function line(array $line, string $version): array
    {
        if ($version >= '2019-12-03' || ! is_string($line['type'] ?? null)) {
            return $line; // Those of a Checkout Session have no type.
        }
        $line['unique_id'] = $line['id'] ?? null;
        $line['id'] = self::oldIdOf($line, $version);
        if ($line['type'] === 'subscription') {
            $line['subscription'] = $version < '2018-05-21' ? null : $line['subscription'] ?? null;
            $line['description'] = $version < '2017-12-14' ? null : $line['description'] ?? null;
        }

        return $line;
    }

    /**
     * A line was called after what it came from.
     *
     * @link https://docs.stripe.com/changelog/2019-12-03/standardizes-invoice-line-item-ids
     *
     * @param  array<array-key, mixed>  $line
     */
    private static function oldIdOf(array $line, string $version): mixed
    {
        return match (true) {
            is_string($line['invoice_item'] ?? null) => $line['invoice_item'],
            $version < '2018-05-21' && is_string($line['subscription'] ?? null) => $line['subscription'],
            default => $line['id'] ?? null,
        };
    }

    /**
     * @param  array<string, mixed>  $note
     * @return array<string, mixed>
     */
    private function creditNote(array $note, string $version, ?string $account): array
    {
        $lines = self::map($note['lines'] ?? null);
        $invoice = is_string($note['invoice'] ?? null) ? $this->library->find('invoice', $note['invoice'], $account) : null;
        if ($version >= '2019-12-03' || $invoice === null || ! is_array($lines['data'] ?? null)) {
            return $note;
        }
        $ids = [];
        foreach (self::map(self::map(self::shown($invoice)['lines'] ?? null)['data'] ?? null) as $line) {
            $line = self::map($line);
            $ids[is_string($line['id'] ?? null) ? $line['id'] : ''] = self::oldIdOf($line, $version);
        }
        $lines['data'] = array_map(function (mixed $line) use ($ids): array {
            $line = self::map($line);
            $of = is_string($line['invoice_line_item'] ?? null) ? $line['invoice_line_item'] : null;

            return $of === null ? $line : [...$line, 'invoice_line_item' => $ids[$of] ?? $of, 'invoice_line_item_unique_id' => $of];
        }, $lines['data']);

        return [...$note, 'lines' => $lines];
    }

    /**
     * What names this object, such as the charges of a payment, the newest first.
     *
     * @return list<array<array-key, mixed>>
     */
    private function belonging(string $kind, string $field, string $id, string $version, ?string $account): array
    {
        $found = [];
        foreach (array_reverse($this->library->all($kind, $account)) as $object) {
            $shown = self::shown($object);
            if (($shown[$field] ?? null) === $id) {
                $found[] = $this->back($shown, $version, $account);
            }
        }

        return $found;
    }

    /**
     * @param  list<array<array-key, mixed>>  $all
     * @return array<string, mixed>
     */
    private static function listed(array $all, string $url): array
    {
        return ['object' => 'list', 'data' => array_slice($all, 0, self::MOST_IN_A_LIST), 'has_more' => count($all) > self::MOST_IN_A_LIST, 'total_count' => count($all), 'url' => $url];
    }

    /**
     * @param  array<string, mixed>  $object
     * @param  array<string, string>  $names  The older name of a field that has both.
     * @return array<string, mixed>
     */
    private static function copied(array $object, array $names): array
    {
        foreach ($names as $new => $old) {
            if (array_key_exists($new, $object)) {
                $object[$old] = $object[$new];
            }
        }

        return $object;
    }

    /** @return array<array-key, mixed> */
    private static function shown(object $object): array
    {
        return self::map(self::read(json_encode(Library::show($object, ApiVersion::August2023), JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION)));
    }

    /** With an object as an array, unless it is empty. An empty array would become a list. */
    private static function read(string $json): mixed
    {
        $arrays = function (mixed $value) use (&$arrays): mixed {
            if ($value instanceof stdClass && (array) $value !== []) {
                $value = (array) $value;
            }

            return is_array($value) ? array_map($arrays, $value) : $value;
        };

        return $arrays(json_decode($json, flags: JSON_THROW_ON_ERROR));
    }

    /** @return array<array-key, mixed> */
    private static function map(mixed $value): array
    {
        return is_array($value) ? $value : [];
    }

    /** @param  array<string, mixed>  $object */
    private static function id(array $object): string
    {
        return is_string($object['id'] ?? null) ? $object['id'] : '';
    }
}
