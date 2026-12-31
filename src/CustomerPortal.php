<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;

/**
 * The endpoints of the customer portal.
 *
 * What new settings look like, the events and the errors were checked in Stripe test mode on 2026-12-28.
 *
 * @internal
 *
 * @link https://docs.stripe.com/api/customer_portal
 */
final readonly class CustomerPortal implements Endpoints
{
    /** What a customer can say when they cancel. */
    private const REASONS = ['too_expensive', 'missing_features', 'switched_service', 'unused', 'other'];

    private const FEATURES = [
        'browser_binding' => ['enabled' => false],
        'customer_update' => ['allowed_updates' => [], 'enabled' => false],
        'invoice_history' => ['enabled' => false],
        'payment_method_update' => ['enabled' => false],
        'subscription_cancel' => ['cancellation_reason' => ['enabled' => false, 'options' => self::REASONS, 'feedback_options' => []], 'enabled' => false, 'mode' => 'at_period_end', 'proration_behavior' => 'none'],
        'subscription_pause' => ['duration' => ['interval_options' => [['interval' => 'month', 'interval_count' => 1]], 'type' => 'interval_options'], 'enabled' => false],
        'subscription_update' => [
            'billing_cycle_anchor' => 'unchanged', 'default_allowed_updates' => [], 'enabled' => false, 'proration_behavior' => 'none', 'schedule_at_period_end' => ['conditions' => []],
            'trial_update_behavior' => 'end_trial',
        ],
    ];

    private Resource $configurations;

    private Resource $sessions;

    private PortalFlows $flows;

    public function __construct(private Library $library, Events $events, private Vault $vault, Billing $billing)
    {
        $this->flows = new PortalFlows($library, $billing);
        $this->configurations = new Resource(
            $library, $events, 'billing_portal.configuration', '/v1/billing_portal/configurations', 'bpc', 'configuration',
            create: $this->configuration(...),
            update: function (array $given, Record $before): array {
                if (($given['active'] ?? null) === false && $before->is('is_default')) {
                    throw StripeError::billingRule('The default settings of the customer portal stay active.');
                }

                return ['updated' => Clock::now()] + self::changed($before->values, $given);
            },
            filters: ['active' => 'active', 'is_default' => 'is_default'],
            announced: ['created', 'updated'],
            called: 'configuration',
        );
        $this->sessions = new Resource(
            $library, $events, 'billing_portal.session', '/v1/billing_portal/sessions', 'bps', 'session',
            create: $this->session(...), handled: ['flow_data'], announced: ['created'],
        );
    }

    /** @return array<string, Closure(RecordedRequest, ApiVersion, string, string): Response> */
    public function routes(): array
    {
        return [...$this->configurations->routes(), ...$this->sessions->routes()];
    }

    /**
     * @param  array<string, mixed>  $given
     * @return array<string, mixed>
     */
    private function configuration(array $given, RecordedRequest $request): array
    {
        return self::changed([
            'active' => true,
            'business_profile' => [],
            'features' => self::FEATURES,
            'is_default' => $this->library->records('billing_portal.configuration', $request->account()) === [], // Checked in Stripe test mode on 2026-12-28.
            'login_page' => ['enabled' => false],
            'metadata' => [],
            'updated' => Clock::now(),
        ], $given);
    }

    /**
     * Settings inside settings stay when a request does not name them.
     *
     * @param  array<string, mixed>  $values
     * @param  array<string, mixed>  $given
     * @return array<string, mixed>
     */
    private static function changed(array $values, array $given): array
    {
        $new = Input::merge($values, array_diff_key($given, ['features' => 1, 'login_page' => 1]));
        $features = is_array($values['features'] ?? null) ? $values['features'] : [];
        self::ensureDurations(Tree::map($given, 'features.subscription_pause.duration'));
        foreach (is_array($given['features'] ?? null) ? $given['features'] : [] as $name => $feature) {
            $features[$name] = array_replace(is_array($features[$name] ?? null) ? $features[$name] : [], is_array($feature) ? $feature : []);
        }
        $reason = is_array($features['subscription_cancel'] ?? null) ? $features['subscription_cancel']['cancellation_reason'] ?? null : null;
        if (is_array($reason)) {
            $features['subscription_cancel']['cancellation_reason'] = $reason + self::FEATURES['subscription_cancel']['cancellation_reason'];
        }
        if (Tree::get($features, 'subscription_update.enabled') === true && Tree::get($features, 'payment_method_update.enabled') !== true) { // Checked in Stripe test mode on 2026-12-30.
            throw StripeError::billingRule('Cannot enable subscription updates while payment method update is disabled.');
        }
        if (is_array($features['subscription_pause'] ?? null) && is_array($features['subscription_pause']['duration'] ?? null)) {
            $options = Tree::map($features, 'subscription_pause.duration.interval_options');
            $features['subscription_pause']['duration']['interval_options'] = array_map(fn (mixed $one): array => (is_array($one) ? $one : []) + ['interval_count' => 1], $options);
        }
        if (is_array($features['subscription_update'] ?? null) && is_array($features['subscription_update']['products'] ?? null)) {
            $features['subscription_update']['products'] = self::products($features['subscription_update']['products']);
        }
        $new['features'] = $features;
        $new['features.subscription_update.products'] = is_array($features['subscription_update'] ?? null) ? $features['subscription_update']['products'] ?? null : null; // Only shown when expanded.
        if (is_array($given['login_page'] ?? null)) {
            $isOn = ($given['login_page']['enabled'] ?? false) === true;
            $new['login_page'] = ['enabled' => $isOn, 'url' => $isOn ? 'https://billing.stripe.com/p/login/test_'.bin2hex(random_bytes(9)) : null];
        }

        return $new;
    }

    /**
     * Without a rule, a customer may choose any quantity. Checked in Stripe test mode on 2026-12-31.
     *
     * @param  array<array-key, mixed>  $products
     * @return list<array<array-key, mixed>>
     */
    private static function products(array $products): array
    {
        $all = [];
        foreach (array_values(array_filter($products, is_array(...))) as $place => $product) {
            $rule = (is_array($product['adjustable_quantity'] ?? null) ? $product['adjustable_quantity'] : ['enabled' => true]) + ['maximum' => null, 'minimum' => 1];
            $param = "features[subscription_update][products][{$place}][adjustable_quantity]";
            foreach (['minimum', 'maximum'] as $limit) {
                if ($rule[$limit] !== null && (! is_int($rule[$limit]) || $rule[$limit] < 1)) {
                    throw StripeError::rule('This value must be greater than or equal to 1.', "{$param}[{$limit}]", 'parameter_invalid_integer');
                }
            }
            if ($rule['maximum'] !== null && $rule['maximum'] <= $rule['minimum']) {
                throw StripeError::billingRule("A product's maximum quantity ({$rule['maximum']}) must be greater than its minimum ({$rule['minimum']}). If a minimum quantity is unspecified, the maximum must be greater than 1.", $param);
            }
            $all[] = ['adjustable_quantity' => $rule] + $product;
        }

        return $all;
    }

    /**
     * How long a customer may pause. Checked in Stripe test mode on 2026-12-30.
     *
     * @link https://docs.stripe.com/customer-management/pause-subscriptions
     *
     * @param  array<array-key, mixed>  $duration
     */
    private static function ensureDurations(array $duration): void
    {
        if ($duration === []) {
            return;
        }
        $param = 'features[subscription_pause][duration][interval_options]';
        $seen = [];
        foreach (array_values(array_filter(Tree::map($duration, 'interval_options'), is_array(...))) as $place => $one) {
            $interval = is_string($one['interval'] ?? null) ? $one['interval'] : '';
            $count = $one['interval_count'] ?? 1;
            if (! is_int($count) || $count < 1) {
                throw StripeError::notAnInteger("{$param}[{$place}][interval_count]");
            }
            if ($count > (['day' => 3 * 365, 'week' => 3 * 52, 'month' => 36, 'year' => 3][$interval] ?? 0)) {
                throw StripeError::rule('A pause takes three years at most.', "{$param}[{$place}][interval_count]");
            }
            $seen[] = "{$count} {$interval}";
        }
        if (($duration['type'] ?? null) === 'interval_options' && $seen === []) {
            throw StripeError::rule('Name at least one duration.', $param);
        }
        if (count($seen) > 5 || $seen !== array_unique($seen)) {
            throw StripeError::rule('Name five different durations at most.', $param);
        }
    }

    /**
     * @link https://docs.stripe.com/api/customer_portal/sessions/create
     *
     * @param  array<string, mixed>  $given
     * @return array<string, mixed>
     */
    private function session(array $given, RecordedRequest $request): array
    {
        $id = $given['customer'] ?? null;
        if (! is_string($id)) {
            throw StripeError::rule('A portal session needs a customer.', code: 'parameter_missing');
        }
        $customer = $this->vault->customer($id, $request->account());
        if ($customer === null || $customer->isDeleted) {
            throw StripeError::noSuchCustomer($id, 400, 'customer');
        }
        $configuration = $given['configuration'] ?? null;
        if (is_string($configuration) && $this->library->record('billing_portal.configuration', $configuration, $request->account()) === null) {
            throw StripeError::noSuch(400, 'configuration', $configuration, 'configuration');
        }

        $configuration = is_string($configuration) ? $configuration : $this->usual($request);
        $this->flows->ensure($given, $configuration, $request);

        return [
            ...array_diff_key($given, ['flow_data' => 1]),
            'configuration' => $configuration,
            'flow' => self::flow($given['flow_data'] ?? null),
            'url' => 'https://billing.stripe.com/p/session/test_'.bin2hex(random_bytes(24)),
        ];
    }

    /** The settings from the Dashboard, which a session uses when it names none. */
    private function usual(RecordedRequest $request): string
    {
        foreach ($this->library->records('billing_portal.configuration', $request->account()) as $one) {
            if ($one->is('is_default')) {
                return $one->id;
            }
        }

        return $this->library->add(new Record('billing_portal.configuration', Id::make('bpc'), $request->account(), ['is_default' => true] + $this->configuration([
            'features' => ['invoice_history' => ['enabled' => true], 'payment_method_update' => ['enabled' => true]],
        ], $request)))->id;
    }

    /** @return array<array-key, mixed>|null */
    private static function flow(mixed $given): ?array
    {
        if (! is_array($given)) {
            return null;
        }
        $after = is_array($given['after_completion'] ?? null) ? $given['after_completion'] : ['type' => 'hosted_confirmation', 'hosted_confirmation' => ['custom_message' => null]];

        return ['after_completion' => $after] + $given;
    }
}
