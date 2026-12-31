<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * The thin events that say what changed about an object, for which /v1 only has "updated": v1.price.deactivated next to v1.price.updated.
 *
 * Those of prices, products, tax rates, payment links, promotion codes, customers, subscriptions, invoices, schedules, portal configurations and
 * disputes come from Stripe test mode, checked on 2026-12-30. The others follow the descriptions of their types.
 *
 * @internal
 *
 * @link https://docs.stripe.com/api/v2/core/events/event-types
 */
final class ThinChanges
{
    /** What follows from a new value of a field: the event for true or for any change, and the one for false. */
    private const FIELDS = [
        'account.external_account.updated' => ['default_for_currency' => ['default_for_currency_changed']],
        'account.updated' => ['business_type' => ['business_type_changed'], 'details_submitted' => ['details_submitted', null], 'requirements' => ['requirements_changed'], 'tos_acceptance' => ['tos_acceptance_changed']],
        'billing.credit_grant.updated' => ['expires_at' => ['expires_at_changed'], 'voided_at' => ['voided']],
        'billing_portal.configuration.updated' => ['active' => ['reactivated', 'deactivated'], 'features' => ['features_changed']],
        'capability.updated' => ['requirements' => ['requirements_changed']],
        'charge.updated' => ['fraud_details' => ['fraud_details_updated']],
        'customer.discount.updated' => ['coupon' => ['source_changed'], 'source' => ['source_changed']],
        'customer.source.updated' => ['exp_month' => ['expiration_changed'], 'exp_year' => ['expiration_changed']],
        'customer.subscription.updated' => ['cancel_at' => ['cancel_at_changed'], 'cancel_at_period_end' => ['cancel_at_changed'], 'default_payment_method' => ['default_payment_method_changed'], 'trial_end' => ['trial_end_changed']],
        'customer.updated' => ['default_source' => ['default_source_changed'], 'delinquent' => ['delinquent', 'no_longer_delinquent'], 'invoice_settings' => ['invoice_settings_changed']],
        'issuing_cardholder.updated' => ['billing' => ['billing_address_changed'], 'requirements' => ['requirements_changed'], 'spending_controls' => ['spending_controls_changed']],
        'issuing_transaction.updated' => ['dispute' => ['dispute_linked']],
        'payment_link.updated' => ['active' => ['activated', 'deactivated']],
        'payment_method.updated' => ['allow_redisplay' => ['allow_redisplay_changed']],
        'person.updated' => ['address' => ['address_changed'], 'relationship' => ['relationship_changed'], 'requirements' => ['requirements_changed']],
        'price.updated' => ['active' => ['activated', 'deactivated'], 'lookup_key' => ['lookup_key_changed'], 'tax_behavior' => ['tax_behavior_changed']],
        'product.updated' => ['active' => ['activated', 'deactivated'], 'default_price' => ['default_price_changed'], 'tax_code' => ['tax_code_changed']],
        'radar.early_fraud_warning.updated' => ['actionable' => ['actionable_changed']],
        'tax_rate.updated' => ['active' => ['activated', 'deactivated']],
    ];

    /** The objects whose status is the name of an event, where that is not the status itself. */
    private const STATUSES = [
        'account.external_account' => [],
        'capability' => [],
        'charge.dispute' => [],
        'customer.subscription' => [],
        'customer.tax_id' => [],
        'issuing_authorization' => [],
        'issuing_card' => ['active' => 'activated', 'inactive' => 'deactivated'],
        'issuing_cardholder' => ['active' => 'activated', 'inactive' => 'deactivated'],
        'issuing_dispute' => [],
        'issuing_token' => ['active' => 'activated'],
        'mandate' => [],
        'payout' => [],
        'refund' => [],
        'tax.settings' => [],
        'treasury.received_debit' => [],
    ];

    /** Those that say so of a new object too. A new refund that succeeded only has its "created". */
    private const FROM_THE_START = ['charge.dispute.created', 'customer.subscription.created', 'treasury.received_debit.created'];

    private const SHIPPING = ['delivered' => 'card_delivered', 'failure' => 'card_delivery_failed', 'returned' => 'card_returned', 'shipped' => 'card_shipped'];

    private const REFRESHED = ['balance' => 'balance_refresh', 'inferred_balances' => 'inferred_balances_refresh', 'ownership' => 'ownership_refresh', 'transactions' => 'transactions_refresh'];

    /** @var array<string, int>|null */
    private static ?array $known = null;

    /**
     * @param  array<array-key, mixed>  $object
     * @param  array<array-key, mixed>  $before  The values that changed, as they were.
     * @return list<string> Without the v1. in front.
     */
    public static function of(string $type, array $object, array $before): array
    {
        $kind = substr($type, 0, (int) strrpos($type, '.'));
        $names = [];
        foreach (self::FIELDS[$type] ?? [] as $field => $events) {
            if (array_key_exists($field, $before)) {
                $names[] = ($object[$field] ?? null) === true || ! array_key_exists(1, $events) ? $events[0] : $events[1];
            }
        }
        $names = [...$names, ...self::ofStatus($kind, $type, $object, $before), ...match ($type) {
            'customer.updated' => array_key_exists('tax_exempt', $before) ? [match ($object['tax_exempt'] ?? null) {
                'exempt' => 'tax_exempt',
                'reverse' => 'tax_exempt_reverse',
                default => 'no_longer_tax_exempt',
            }] : [],
            'customer.subscription.updated' => self::ofItems(Tree::map($before, 'items.data'), Tree::map($object, 'items.data'), 'item', ['price' => 'price_changed', 'quantity' => 'quantity_changed', 'tax_rates' => 'tax_rates_changed'], isset($before['items'])),
            'invoice.updated' => [
                ...self::ofItems(Tree::map($before, 'lines.data'), Tree::map($object, 'lines.data'), 'line_item', ['amount' => 'pricing_changed', 'quantity' => 'quantity_changed'], isset($before['lines'])),
                ...self::ofDiscounts($before, $object),
            ],
            'promotion_code.updated' => array_key_exists('times_redeemed', $before) && ($object['times_redeemed'] ?? null) === ($object['max_redemptions'] ?? null) ? ['fully_redeemed'] : [],
            'subscription_schedule.updated' => self::ofPhases($before, $object),
            'review.closed' => ($object['reason'] ?? null) === 'approved' ? ['approved'] : [],
            'issuing_card.updated' => is_string($status = Tree::get($object, 'shipping.status')) && $status !== Tree::get($before, 'shipping.status') && Tree::get($before, 'shipping.status') !== null ? [self::SHIPPING[$status] ?? ''] : [],
            'entitlements.active_entitlement_summary.updated' => isset($before['entitlements']) ? self::ofItems(Tree::map($before, 'entitlements.data'), Tree::map($object, 'entitlements.data'), 'entitlement', []) : [],
            default => str_starts_with($type, 'financial_connections.account.refreshed_') ? self::ofRefresh(substr($type, strlen('financial_connections.account.refreshed_')), $object) : [],
        }];

        // The list of types decides, so that nothing here can be an event that Stripe does not have.
        return array_values(array_filter(array_map(fn (?string $name): string => "{$kind}.{$name}", array_unique($names)), fn (string $name): bool => $name !== $type && isset(self::known()["v1.{$name}"])));
    }

    /**
     * @param  array<array-key, mixed>  $object
     * @param  array<array-key, mixed>  $before
     * @return list<string>
     */
    private static function ofStatus(string $kind, string $type, array $object, array $before): array
    {
        $path = $kind === 'customer.tax_id' ? 'verification.status' : 'status';
        $status = Tree::get($object, $path);
        $isNew = in_array($type, self::FROM_THE_START, true) || $type === 'charge.dispute.closed';
        if (! isset(self::STATUSES[$kind]) || ! is_string($status) || (! $isNew && ! Tree::has($before, $path))) {
            return [];
        }

        // A subscription that begins with a trial says both. Checked in Stripe test mode on 2026-12-30.
        return $type === 'customer.subscription.created' && $status === 'trialing' ? ['active', 'trialing'] : [self::STATUSES[$kind][$status] ?? $status];
    }

    /**
     * What was added to a list, removed from it, and changed in it.
     *
     * @param  array<array-key, mixed>  $before
     * @param  array<array-key, mixed>  $after
     * @param  array<string, string>  $fields
     * @return list<string>
     */
    private static function ofItems(array $before, array $after, string $name, array $fields, bool $isChanged = true): array
    {
        if (! $isChanged) {
            return [];
        }
        // An event only has the fields of an item that changed, all of them where another item was in its place, and null where there was none.
        $before = array_filter(array_values($before), fn (mixed $item): bool => $item !== null);
        $before = array_map(fn (mixed $item, int $place): array => (is_array($item) ? $item : []) + (is_array($after[$place] ?? null) ? $after[$place] : []), $before, array_keys($before));
        [$old, $new] = [array_column($before, null, 'id'), array_column($after, null, 'id')];
        $names = [
            ...(array_diff_key($new, $old) === [] ? [] : ["{$name}_added"]),
            ...(array_diff_key($old, $new) === [] ? [] : ["{$name}_removed"]),
        ];
        foreach (array_intersect_key($new, $old) as $id => $item) {
            foreach ($fields as $field => $change) {
                if (self::plain($item, $field) !== self::plain($old[$id], $field)) {
                    $names[] = "{$name}_{$change}";
                }
            }
        }

        return $names;
    }

    private static function plain(mixed $item, string $field): string
    {
        $value = is_array($item) ? $item[$field] ?? null : null;

        return (string) json_encode(is_array($value) && isset($value['id']) ? $value['id'] : $value);
    }

    /**
     * @param  array<array-key, mixed>  $before
     * @param  array<array-key, mixed>  $object
     * @return list<string>
     */
    private static function ofDiscounts(array $before, array $object): array
    {
        if (! isset($before['discounts'])) {
            return [];
        }
        $all = fn (array $of): array => array_map(json_encode(...), Tree::map($of, 'discounts'));

        return [...(array_diff($all($object), $all($before)) === [] ? [] : ['discount_added']), ...(array_diff($all($before), $all($object)) === [] ? [] : ['discount_removed'])];
    }

    /**
     * @param  array<array-key, mixed>  $before
     * @param  array<array-key, mixed>  $object
     * @return list<string>
     */
    private static function ofPhases(array $before, array $object): array
    {
        $names = Tree::has($before, 'current_phase') && Tree::get($object, 'current_phase') !== null && ($before['current_phase'] === null || Tree::has($before, 'current_phase.start_date')) ? ['phase_started'] : [];
        if (! isset($before['phases'])) {
            return $names;
        }
        // A phase has no ID, so it is known by its start.
        $byStart = fn (array $of): array => array_map(fn (mixed $phase): ?array => is_array($phase) ? $phase + (isset($phase['start_date']) ? ['id' => $phase['start_date']] : []) : null, Tree::map($of, 'phases'));

        return [...$names, ...self::ofItems($byStart($before), $byStart($object), 'phase', ['default_tax_rates' => 'default_tax_rates_changed', 'end_date' => 'end_date_changed', 'trial_end' => 'trial_end_changed'])];
    }

    /**
     * @param  array<array-key, mixed>  $object
     * @return list<string>
     */
    private static function ofRefresh(string $what, array $object): array
    {
        $status = Tree::get($object, "{$what}_refresh.status");

        return isset(self::REFRESHED[$what]) && is_string($status) ? [self::REFRESHED[$what]."_{$status}"] : [];
    }

    /** @return array<string, int> */
    private static function known(): array
    {
        if (self::$known === null) {
            /** @var array{thin: list<string>, snapshot: list<string>} $types */
            $types = require __DIR__.'/event-types.php';
            self::$known = array_flip($types['thin']);
        }

        return self::$known;
    }
}
