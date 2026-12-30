<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;

/**
 * What an account sets up once: where payment methods may be shown, and which, the payouts, alerts and stored secrets.
 *
 * Checked in Stripe test mode on 2026-12-28, except for domains, payment method configurations and changes of the
 * balance settings, which would have changed the account that the fake is compared with.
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

    private const SECRETS = '/v1/apps/secrets';

    private const ALERTS = '/v1/billing/alerts';

    private const TEMPLATES = '/v1/invoice_rendering_templates';

    /** What a new account offers. Everything else is off. */
    private const METHODS_ON = ['apple_pay', 'card', 'google_pay', 'link'];

    public function __construct(private Library $library, private Events $events) {}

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
        $methods = array_fill_keys(['amazon_pay', 'apple_pay', 'google_pay', 'klarna', 'link', 'paypal'], ['status' => 'active']);

        return [
            ...(new Resource(
                $this->library, $this->events, 'payment_method_domain', self::DOMAINS, 'pmd', 'id',
                create: fn (array $given): array => ['enabled' => true, ...$given, ...$methods],
                filters: ['domain_name' => 'domain_name', 'enabled' => 'enabled'],
                called: 'payment_method_domain',
            ))->routes(),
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

    /** @return array<string, Closure(RecordedRequest, ApiVersion, string, string): Response> */
    private function configurations(): array
    {
        $routes = (new Resource(
            $this->library, $this->events, 'payment_method_configuration', self::CONFIGURATIONS, 'pmc', 'configuration',
            create: fn (array $given, RecordedRequest $request, ApiVersion $version): array => ['active' => true, 'application' => null, 'is_default' => false, 'parent' => null, 'name' => 'Configuration', ...self::methods($given, [], $version)],
            update: fn (array $given, Record $configuration, RecordedRequest $request, ApiVersion $version): array => self::methods($given, $configuration->values, $version),
            filters: ['active' => 'active', 'application' => 'application'],
        ))->routes();

        // Every account has one from the beginning.
        return array_map(fn (Closure $route): Closure => function (RecordedRequest $request, ApiVersion $version, string $id = '', string $second = '') use ($route): Response {
            if ($this->library->records('payment_method_configuration', $request->account()) === []) {
                $this->library->add(new Record('payment_method_configuration', Id::make('pmc'), $request->account(), [
                    'active' => true, 'application' => null, 'is_default' => true, 'name' => 'Default', 'parent' => null, ...self::methods([], [], $version),
                ]));
            }

            return $route($request, $version, $id, $second);
        }, $routes);
    }

    /**
     * Whether each payment method is offered, given what a request prefers.
     *
     * @param  array<string, mixed>  $given
     * @param  array<string, mixed>  $values  As it was.
     * @return array<string, mixed>
     */
    private static function methods(array $given, array $values, ApiVersion $version): array
    {
        foreach (array_keys(Specification::parameters('POST '.self::CONFIGURATIONS, $version) ?? []) as $name) {
            if (! Specification::has('payment_method_configuration', $name, $version) || in_array($name, ['active', 'expand', 'name', 'parent'], true)) {
                continue;
            }
            $old = is_array($values[$name] ?? null) && is_array($values[$name]['display_preference'] ?? null) ? $values[$name]['display_preference']['preference'] ?? null : null;
            $new = is_array($given[$name] ?? null) && is_array($given[$name]['display_preference'] ?? null) ? $given[$name]['display_preference']['preference'] ?? null : null;
            $preference = $new ?? $old ?? (in_array($name, self::METHODS_ON, true) ? 'on' : 'off');
            $isOn = $preference === 'on' || ($preference === 'none' && in_array($name, self::METHODS_ON, true));
            $given[$name] = ['available' => $isOn, 'display_preference' => ['overridable' => null, 'preference' => $preference, 'value' => $isOn ? 'on' : 'off']];
        }

        return $given + $values;
    }

    private function balance(?string $account): Record
    {
        return $this->library->record('balance_settings', 'balance_settings', $account) ?? $this->library->add(new Record('balance_settings', 'balance_settings', $account, ['payments' => [
            'debit_negative_balances' => true,
            'default_settlement_currency' => Settlement::currency(),
            'payouts' => ['automatic_transfer_rules_by_currency' => null, 'minimum_balance_by_currency' => null, 'schedule' => ['interval' => 'daily'], 'statement_descriptor' => null, 'status' => 'enabled'],
            'settlement_currencies' => null,
            'settlement_timing' => ['delay_days' => 2, 'start_of_day' => null],
        ]]));
    }

    /** @link https://docs.stripe.com/api/balance-settings/update */
    private function changeBalance(RecordedRequest $request, ApiVersion $version): Response
    {
        $given = Input::read($request, $version, 'POST '.self::BALANCE);
        $settings = $this->balance($request->account());
        $payments = is_array($given['payments'] ?? null) ? Library::named($given['payments']) : [];
        $changed = Input::merge(Library::named($settings->map('payments')), $payments);
        $payouts = is_array($payments['payouts'] ?? null) ? $payments['payouts'] : [];
        if (is_array($changed['payouts']) && isset($payouts['schedule'])) {
            $changed['payouts']['schedule'] = $payouts['schedule'];
        }
        if (is_array($changed['payouts']) && is_array($payouts['minimum_balance_by_currency'] ?? null)) { // Its names are free, so nothing said that these are numbers.
            $changed['payouts']['minimum_balance_by_currency'] = array_map(fn (mixed $amount): ?int => is_numeric($amount) ? (int) $amount : null, $payouts['minimum_balance_by_currency']);
        }
        if (is_array($changed['settlement_timing']) && isset($changed['settlement_timing']['delay_days_override'])) {
            $changed['settlement_timing']['delay_days'] = $changed['settlement_timing']['delay_days_override'];
        }
        $settings->values['payments'] = $changed;

        return new Response(200, $settings->toArray($version));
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
     * Stripe says when a customer has used a certain amount. The fake keeps the alerts, and does not send that event.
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
