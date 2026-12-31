<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;

/**
 * What an account sets up once: where payment methods may be shown, and which, the payouts, alerts and stored secrets.
 *
 * Checked in Stripe test mode on 2026-12-28, and domains, payment method configurations and balance settings on 2026-12-30.
 *
 * @internal
 *
 * @link https://docs.stripe.com/api/payment_method_domains
 * @link https://docs.stripe.com/api/payment_method_configurations
 */
final readonly class Settings implements Endpoints
{
    private const DOMAINS = '/v1/payment_method_domains';

    private const CONFIGURATIONS = '/v1/payment_method_configurations';

    private const BALANCE = '/v1/balance_settings';

    /** The days until the money of a payment can be paid out. */
    private const DELAY = 2;

    private const SECRETS = '/v1/apps/secrets';

    private const ALERTS = '/v1/billing/alerts';

    private const TEMPLATES = '/v1/invoice_rendering_templates';

    /** What a new account offers. Everything else is off. */
    private const METHODS_ON = ['apple_pay', 'card', 'google_pay', 'link'];

    /** What another configuration offers without a preference. */
    private const METHODS_OF_OTHERS = ['apple_pay', 'card', 'google_pay'];

    private const NOT_A_DOMAIN = 'The domain_name has to be a bare domain, such as example.com, without a port, a path or a query.';

    public function __construct(private Library $library, private Events $events, private MethodConfigurations $offers) {}

    /** @return array<string, Closure(RecordedRequest, ApiVersion, string, string): Response> */
    public function routes(): array
    {
        return [
            ...$this->domains(),
            ...$this->configurations(),
            ...$this->secrets(),
            ...$this->alerts(),
            'GET '.self::BALANCE => function (RecordedRequest $request, ApiVersion $version): Response {
                Input::read($request, $version, 'GET '.self::BALANCE);

                return new Response(200, $this->balance($request->account())->toArray($version));
            },
            'POST '.self::BALANCE => $this->changeBalance(...),
            // They are only made in the Dashboard, so there are none in a test.
            'GET '.self::TEMPLATES => fn (RecordedRequest $request, ApiVersion $version): Response => (new Lists($this->library))->list($request, $version, 'GET '.self::TEMPLATES, 'invoice_rendering_template', ['status' => 'status']),
            ...array_fill_keys(
                ['GET '.self::TEMPLATES.'/{id}', 'POST '.self::TEMPLATES.'/{id}/archive', 'POST '.self::TEMPLATES.'/{id}/unarchive'],
                fn (RecordedRequest $request, ApiVersion $version, string $id): Response => throw StripeError::noSuch(404, 'invoice rendering template', $id, 'template'),
            ),
        ];
    }

    /** @return array<string, Closure(RecordedRequest, ApiVersion, string, string): Response> */
    private function domains(): array
    {
        $create = function (RecordedRequest $request, ApiVersion $version): Response {
            $given = Input::read($request, $version, 'POST '.self::DOMAINS);
            $name = self::domain(is_string($given['domain_name'] ?? null) ? $given['domain_name'] : '');
            foreach ($this->library->records('payment_method_domain', $request->account()) as $domain) {
                if ($domain->text('domain_name') === $name) { // The same one again, on unless the request says otherwise.
                    $domain->values['enabled'] = $given['enabled'] ?? true;

                    return new Response(200, $domain->toArray($version));
                }
            }
            $isOn = ($given['enabled'] ?? true) !== false;
            $methods = array_fill_keys(['amazon_pay', 'apple_pay', 'google_pay', 'klarna', 'link', 'paypal'], ['status' => 'active']);
            $methods['apple_pay'] = str_contains($name, '.') ? ['status' => $isOn ? 'active' : 'inactive'] : ['status' => 'inactive', 'status_details' => ['error_message' => self::NOT_A_DOMAIN]];

            return new Response(200, $this->library->add(new Record('payment_method_domain', Id::make('pmd'), $request->account(), ['domain_name' => $name, 'enabled' => $isOn, ...$methods]))->toArray($version));
        };

        return [
            ...(new Resource(
                $this->library, $this->events, 'payment_method_domain', self::DOMAINS, 'pmd', 'id',
                create: fn (array $given): array => $given,
                filters: ['domain_name' => 'domain_name', 'enabled' => 'enabled'],
                called: 'payment_method_domain',
            ))->routes(),
            'POST '.self::DOMAINS => $create,
            'POST '.self::DOMAINS.'/{id}/validate' => function (RecordedRequest $request, ApiVersion $version, string $id): Response {
                Input::read($request, $version, 'POST '.self::DOMAINS.'/{id}/validate');

                return new Response(200, $this->find('payment_method_domain', $id, $request, 'id')->toArray($version));
            },
            ...(new Resource(
                $this->library, $this->events, 'apple_pay_domain', '/v1/apple_pay/domains', 'apwc', 'domain',
                create: fn (array $given): array => $given,
                filters: ['domain_name' => 'domain_name'],
            ))->routes(),
        ];
    }

    /** A scheme is left out, and a path is refused. */
    private static function domain(string $name): string
    {
        $bare = (string) preg_replace('#^https?://#i', '', $name);

        return preg_match('#^[^\s/?\#:]+$#', $bare) === 1 ? $bare : throw StripeError::rule(self::NOT_A_DOMAIN, 'domain_name');
    }

    /** @return array<string, Closure(RecordedRequest, ApiVersion, string, string): Response> */
    private function configurations(): array
    {
        $routes = (new Resource(
            $this->library, $this->events, 'payment_method_configuration', self::CONFIGURATIONS, 'pmc', 'configuration',
            create: function (array $given, RecordedRequest $request, ApiVersion $version): array {
                if (isset($given['parent'])) {
                    throw StripeError::rule('Only the platform that owns a configuration can make one below it.');
                }
                if (! isset($given['name'])) {
                    throw StripeError::rule('A new configuration needs a name.');
                }

                return ['active' => true, 'application' => null, 'is_default' => false, 'parent' => null, ...self::methods($given, [], $version, self::METHODS_OF_OTHERS)];
            },
            update: function (array $given, Record $configuration, RecordedRequest $request, ApiVersion $version): array {
                if (($given['active'] ?? null) === false && $configuration->is('is_default')) {
                    throw StripeError::rule('The default configuration has to stay active.');
                }

                return self::methods($given, $configuration->values, $version, self::METHODS_OF_OTHERS);
            },
            filters: ['active' => 'active', 'application' => 'application'],
        ))->routes();

        // Every account has one from the beginning.
        return array_map(fn (Closure $route): Closure => function (RecordedRequest $request, ApiVersion $version, string $id = '', string $second = '') use ($route): Response {
            $this->offers->default($request->account());

            // Stripe takes these and shows nothing about them. Checked in Stripe test mode on 2026-12-31.
            return $route($request->without('apple_pay_later')->without('fr_meal_voucher_conecs'), $version, $id, $second);
        }, $routes);
    }

    /**
     * Whether each payment method is offered, given what a request prefers.
     *
     * @param  array<string, mixed>  $given
     * @param  array<string, mixed>  $values  As it was.
     * @param  list<string>  $on  What is on without a preference.
     * @return array<string, mixed>
     */
    public static function methods(array $given, array $values, ApiVersion $version, array $on = self::METHODS_ON): array
    {
        foreach (array_keys(Specification::parameters('POST '.self::CONFIGURATIONS, $version) ?? []) as $name) {
            if (! Specification::has('payment_method_configuration', $name, $version) || in_array($name, ['active', 'expand', 'name', 'parent'], true)) {
                continue;
            }
            $old = is_array($values[$name] ?? null) && is_array($values[$name]['display_preference'] ?? null) ? $values[$name]['display_preference']['preference'] ?? null : null;
            $new = is_array($given[$name] ?? null) && is_array($given[$name]['display_preference'] ?? null) ? $given[$name]['display_preference']['preference'] ?? null : null;
            if ($new === 'none') { // It means that the parent decides.
                throw StripeError::rule("The preference of {$name} can only be none in a configuration that has a parent.");
            }
            $preference = $new ?? $old ?? (in_array($name, $on, true) ? 'on' : 'off');
            $isOn = $preference === 'on';
            $given[$name] = ['available' => $isOn, 'display_preference' => ['overridable' => null, 'preference' => $preference, 'value' => $isOn ? 'on' : 'off']];
        }

        return $given + $values;
    }

    private function balance(?string $account): Record
    {
        $own = $account === null ? [] : Tree::map($this->library->onAnyAccount('account', $account)->values ?? [], 'settings.payouts');
        $schedule = Tree::map($own, 'schedule');

        return $this->library->record('balance_settings', 'balance_settings', $account) ?? $this->library->add(new Record('balance_settings', 'balance_settings', $account, ['payments' => [
            'debit_negative_balances' => true,
            'default_settlement_currency' => AccountSettings::current()->settlement->currency(),
            'payouts' => ['automatic_transfer_rules_by_currency' => null, 'minimum_balance_by_currency' => null, 'schedule' => $schedule === [] ? ['interval' => 'daily'] : PayoutSchedule::ofBalance($schedule), 'statement_descriptor' => $own['statement_descriptor'] ?? null, 'status' => 'enabled'],
            'settlement_currencies' => ['cad' => 'disabled', 'eur' => 'disabled', 'gbp' => 'disabled', 'usd' => 'enabled'],
            'settlement_timing' => ['delay_days' => $schedule['delay_days'] ?? self::DELAY, 'start_of_day' => self::startOfDay(null)],
        ]]));
    }

    /** @link https://docs.stripe.com/api/balance-settings/update */
    private function changeBalance(RecordedRequest $request, ApiVersion $version): Response
    {
        $given = Input::read($request, $version, 'POST '.self::BALANCE);
        $settings = $this->balance($request->account());
        $before = clone $settings;
        $payments = is_array($given['payments'] ?? null) ? Library::named($given['payments']) : [];
        $changed = Input::merge(Library::named($settings->map('payments')), $payments);
        $payouts = is_array($payments['payouts'] ?? null) ? $payments['payouts'] : [];
        self::ensurePayouts($payouts);
        if (is_array($changed['payouts']) && isset($payouts['schedule'])) {
            $changed['payouts']['schedule'] = $payouts['schedule'];
        }
        if (is_array($changed['payouts']) && is_array($payouts['minimum_balance_by_currency'] ?? null)) { // Its names are free, so nothing said that these are numbers.
            $changed['payouts']['minimum_balance_by_currency'] = array_map(fn (mixed $amount): ?int => is_numeric($amount) ? (int) $amount : null, $payouts['minimum_balance_by_currency']);
        }
        $timing = is_array($payments['settlement_timing'] ?? null) ? $payments['settlement_timing'] : [];
        if (is_array($changed['settlement_timing']) && array_key_exists('start_of_day', $timing)) {
            $changed['settlement_timing']['start_of_day'] = self::startOfDay($timing['start_of_day']);
        }
        if (is_array($changed['settlement_timing']) && array_key_exists('delay_days_override', $timing)) {
            $days = $timing['delay_days_override'];
            if (is_int($days) && $days > 31) {
                throw StripeError::outOfRange('payments[settlement_timing][delay_days_override]', 0, 31);
            }
            if (is_int($days) && $days < self::DELAY) {
                throw StripeError::rule('This account waits at least '.self::DELAY.' days.', 'payments[settlement_timing][delay_days]');
            }
            $changed['settlement_timing']['delay_days'] = $days ?? self::DELAY;
            if ($days === null) {
                unset($changed['settlement_timing']['delay_days_override']);
            }
        }
        $settings->values['payments'] = $changed;
        $this->tellAccount($request->account(), $changed);
        $this->events->changed('balance_settings.updated', $before, $settings);

        return new Response(200, $settings->toArray($version));
    }

    /**
     * The settings of the account show the same schedule. Checked in Stripe test mode on 2026-12-31.
     *
     * @param  array<array-key, mixed>  $payments
     */
    private function tellAccount(?string $id, array $payments): void
    {
        $account = $id === null ? null : $this->library->onAnyAccount('account', $id);
        if ($account === null) {
            return;
        }
        $payouts = Tree::map($account->values, 'settings.payouts');
        $delay = Tree::map($payments, 'settlement_timing')['delay_days'] ?? self::DELAY;
        $payouts['schedule'] = PayoutSchedule::changed([], ['delay_days' => $delay] + Tree::map($payments, 'payouts.schedule'), self::DELAY);
        $payouts['statement_descriptor'] = Tree::map($payments, 'payouts')['statement_descriptor'] ?? null;
        $account->values = Library::named(Tree::set($account->values, 'settings.payouts', $payouts));
    }

    /**
     * Which time zones and hours Stripe takes depends on the country of the account, which the fake does not know. Checked in Stripe test
     * mode on 2026-12-30.
     *
     * @return array{hour: mixed, minutes: mixed, timezone: mixed}
     */
    private static function startOfDay(mixed $given): array
    {
        if (! is_array($given)) {
            return ['hour' => 0, 'minutes' => 0, 'timezone' => 'Etc/UTC'];
        }
        $name = 'payments[settlement_timing][start_of_day]';
        foreach (['timezone', 'hour', 'minutes'] as $part) {
            if (! isset($given[$part])) {
                throw StripeError::rule('A start of the day needs a timezone, an hour and minutes.', "{$name}[{$part}]");
            }
        }
        if (! in_array($given['minutes'], [0, 30], true)) {
            throw StripeError::rule('The day can start at 0 or 30 minutes past the hour.', "{$name}[minutes]");
        }

        return ['hour' => $given['hour'], 'minutes' => $given['minutes'], 'timezone' => $given['timezone']];
    }

    /**
     * Checked in Stripe test mode on 2026-12-30.
     *
     * @param  array<array-key, mixed>  $payouts
     */
    private static function ensurePayouts(array $payouts): void
    {
        $name = 'payments[payouts]';
        $schedule = is_array($payouts['schedule'] ?? null) ? $payouts['schedule'] : [];
        $interval = $schedule['interval'] ?? null;
        foreach (['weekly', 'monthly'] as $kind) {
            $days = $schedule["{$kind}_payout_days"] ?? null;
            if ($days !== null && $interval !== $kind) {
                throw StripeError::rule("{$kind}_payout_days is only for the interval {$kind}.", $interval === null ? "{$name}[schedule][{$kind}_payout_days]" : "{$name}[schedule][monthly_anchor]");
            }
            if ($days === null && $interval === $kind) {
                throw StripeError::rule("The interval {$kind} needs {$kind}_payout_days.", "{$name}[schedule][interval]");
            }
        }
        foreach (is_array($schedule['monthly_payout_days'] ?? null) ? array_values($schedule['monthly_payout_days']) : [] as $position => $day) {
            if (is_numeric($day) && ($day < 1 || $day > 31)) {
                throw StripeError::outOfRange("{$name}[schedule][monthly_payout_days][{$position}]", 1, 31);
            }
        }
        foreach (is_array($payouts['minimum_balance_by_currency'] ?? null) ? $payouts['minimum_balance_by_currency'] : [] as $currency => $amount) {
            if (is_numeric($amount) && $amount < 0) {
                throw StripeError::rule('The minimum balance cannot be less than nothing.', "{$name}[minimum_balance_by_currency][{$currency}]");
            }
        }
        if (is_string($payouts['statement_descriptor'] ?? null) && strlen($payouts['statement_descriptor']) > 22) {
            throw StripeError::rule('The statement descriptor can have 22 characters.', "{$name}[statement_descriptor]");
        }
    }

    /**
     * Secrets that a Stripe app keeps at Stripe. A new one takes the place of another with the same name and scope.
     *
     * @link https://docs.stripe.com/api/secret_management
     *
     * @return array<string, Closure(RecordedRequest, ApiVersion, string, string): Response>
     */
    private function secrets(): array
    {
        $find = function (array $given, RecordedRequest $request): ?Record {
            foreach ($this->library->records('apps.secret', $request->account()) as $secret) {
                if ($secret->text('name') === $given['name'] && $secret->map('scope') === $given['scope']) {
                    return $secret;
                }
            }

            return null;
        };
        $missing = fn (array $given): StripeError => StripeError::noSuch(404, 'secret', is_string($given['name'] ?? null) ? $given['name'] : '', null);

        return [
            'POST '.self::SECRETS => function (RecordedRequest $request, ApiVersion $version) use ($find): Response {
                $given = Input::read($request, $version, 'POST '.self::SECRETS);
                $old = $find($given, $request);
                if ($old !== null) {
                    $this->library->forget($old);
                }

                return new Response(200, $this->library->add(new Record('apps.secret', Id::make('secret_test'), $request->account(), ['expires_at' => null, ...$given]))->toArray($version));
            },
            'GET '.self::SECRETS => fn (RecordedRequest $request, ApiVersion $version): Response => (new Lists($this->library))->list($request, $version, 'GET '.self::SECRETS, 'apps.secret', ['scope' => 'scope']),
            'GET '.self::SECRETS.'/find' => function (RecordedRequest $request, ApiVersion $version) use ($find, $missing): Response {
                $given = Input::read($request, $version, 'GET '.self::SECRETS.'/find');

                return new Response(200, ($find($given, $request) ?? throw $missing($given))->toArray($version));
            },
            'POST '.self::SECRETS.'/delete' => function (RecordedRequest $request, ApiVersion $version) use ($find, $missing): Response {
                $given = Input::read($request, $version, 'POST '.self::SECRETS.'/delete');
                $secret = $find($given, $request) ?? throw $missing($given);
                $this->library->forget($secret);

                return new Response(200, ['deleted' => true] + $secret->toArray($version));
            },
        ];
    }

    /**
     * UsageAlerts says when a customer has used that much.
     *
     * @link https://docs.stripe.com/billing/subscriptions/usage-based/alerts
     *
     * @return array<string, Closure(RecordedRequest, ApiVersion, string, string): Response>
     */
    private function alerts(): array
    {
        $find = fn (string $id, RecordedRequest $request): Record => $this->library->record('billing.alert', $id, $request->account()) ?? throw StripeError::gone("The alert {$id} was not found.");
        $routes = (new Resource(
            $this->library, $this->events, 'billing.alert', self::ALERTS, 'alrt_test', 'id',
            create: fn (array $given, RecordedRequest $request): array => ['status' => 'active', ...$this->withMeter($given, $request)],
            filters: ['alert_type' => 'alert_type', 'meter' => ''],
            without: ['retrieve'],
            isListed: fn (array $alert, array $given): bool => ! isset($given['meter']) || in_array($given['meter'], array_column([$alert['usage_threshold'] ?? null, $alert['usage_threshold_config'] ?? null], 'meter'), true),
        ))->routes();
        $routes['GET '.self::ALERTS.'/{id}'] = function (RecordedRequest $request, ApiVersion $version, string $id) use ($find): Response {
            Input::read($request, $version, 'GET '.self::ALERTS.'/{id}');

            return new Response(200, $find($id, $request)->toArray($version));
        };
        foreach (['activate' => 'active', 'archive' => 'archived', 'deactivate' => 'inactive'] as $action => $status) {
            $routes['POST '.self::ALERTS."/{id}/{$action}"] = function (RecordedRequest $request, ApiVersion $version, string $id) use ($find, $action, $status): Response {
                Input::read($request, $version, 'POST '.self::ALERTS."/{id}/{$action}");
                $alert = $find($id, $request);
                $alert->values['status'] = $status;
                if ($status === 'archived') {
                    $this->library->forget($alert); // It cannot be found any more.
                }

                return new Response(200, $alert->toArray($version));
            };
        }

        return $routes;
    }

    /**
     * @param  array<string, mixed>  $given
     * @return array<string, mixed>
     */
    private function withMeter(array $given, RecordedRequest $request): array
    {
        $name = $this->events->version()->isBefore(ApiVersion::September2024) ? 'usage_threshold_config' : 'usage_threshold'; // https://docs.stripe.com/changelog/acacia/2024-09-30/billing-alerts-contextualizing-filters
        $threshold = is_array($given[$name] ?? null) ? $given[$name] : throw StripeError::missingParameter($name);
        $meter = is_string($threshold['meter'] ?? null) ? $threshold['meter'] : '';
        $this->find('billing.meter', $meter, $request, "{$name}[meter]", 400);

        return ['usage_threshold' => $threshold, 'usage_threshold_config' => $threshold] + $given;
    }

    private function find(string $kind, string $id, RecordedRequest $request, string $param, int $status = 404): Record
    {
        return $this->library->record($kind, $id, $request->account()) ?? throw StripeError::noSuch($status, $kind, $id, $param);
    }
}
