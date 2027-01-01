<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;

/**
 * What an application passes to Stripe's code in the browser or in a mobile app, and what it gets back from there.
 *
 * Checked in Stripe test mode on 2026-12-28.
 *
 * @internal
 *
 * @link https://docs.stripe.com/api/customer_sessions
 * @link https://docs.stripe.com/api/ephemeral_keys
 * @link https://docs.stripe.com/api/tokens
 */
final readonly class BrowserKeys implements Endpoints
{
    private const SESSIONS = 'POST /v1/customer_sessions';

    private const KEYS = '/v1/ephemeral_keys';

    private const TOKENS = '/v1/tokens';

    private const HOUR = 3600;

    /** The parts of Stripe's pages that a session can switch on. */
    private const COMPONENTS = ['active_entitlements', 'buy_button', 'customer_portal', 'customer_sheet', 'mobile_payment_element', 'payment_element', 'pricing_table'];

    /** What these parts do when a request does not say. Checked in Stripe test mode on 2027-01-01. */
    private const FEATURES = [
        'customer_sheet' => ['payment_method_allow_redisplay_filters' => ['always'], 'payment_method_remove' => 'disabled'],
        'mobile_payment_element' => [
            'payment_method_allow_redisplay_filters' => ['always'], 'payment_method_redisplay' => 'disabled', 'payment_method_remove' => 'disabled', 'payment_method_save' => 'disabled',
            'payment_method_save_allow_redisplay_override' => null,
        ],
        'payment_element' => [
            'payment_method_allow_redisplay_filters' => ['always'], 'payment_method_redisplay' => 'disabled', 'payment_method_redisplay_limit' => null,
            'payment_method_remove' => 'disabled', 'payment_method_save' => 'disabled', 'payment_method_save_usage' => null,
        ],
    ];

    /** The features that only mean something for saved payment methods that are shown again. */
    private const OF_REDISPLAY = [
        'customer_sheet' => [],
        'mobile_payment_element' => ['payment_method_allow_redisplay_filters'],
        'payment_element' => ['payment_method_allow_redisplay_filters', 'payment_method_redisplay_limit', 'payment_method_remove'],
    ];

    public function __construct(private Library $library, private Vault $vault) {}

    /** @return array<string, Closure(RecordedRequest, ApiVersion, string, string): Response> */
    public function routes(): array
    {
        return [
            self::SESSIONS => $this->startSession(...),
            'POST '.self::KEYS => $this->createKey(...),
            'DELETE '.self::KEYS.'/{id}' => $this->deleteKey(...),
            'POST '.self::TOKENS => $this->createToken(...),
            'GET '.self::TOKENS.'/{id}' => $this->retrieveToken(...),
        ];
    }

    private function startSession(RecordedRequest $request, ApiVersion $version): Response
    {
        $given = Input::read($request, $version, self::SESSIONS);
        $customer = $this->customer($given['customer'] ?? null, $request);
        $wanted = is_array($given['components'] ?? null) && $given['components'] !== [] ? $given['components'] : throw StripeError::missingParameter('components');
        $components = [];
        foreach (self::COMPONENTS as $name) {
            $component = is_array($wanted[$name] ?? null) ? $wanted[$name] : ['enabled' => false];
            $components[$name] = isset(self::FEATURES[$name]) ? self::withFeatures($name, $component) : $component;
        }
        if (! in_array(true, array_column($components, 'enabled'), true)) { // Stripe says so, but takes two. Checked in Stripe test mode on 2027-01-01.
            throw StripeError::rule('Exactly one component must be enabled.', 'components');
        }

        $session = [
            'client_secret' => 'cuss_secret_'.bin2hex(random_bytes(16)),
            'components' => $components,
            'customer' => $customer,
            'expires_at' => Clock::now() + self::HOUR,
        ];
        $this->library->add(new Record('customer_session', Id::make('cuss'), $request->account(), $session)); // For the Payment Element.

        return new Response(200, Specification::complete('customer_session', ['object' => 'customer_session', 'created' => Clock::now()] + $session, $version));
    }

    /**
     * A part that is switched off has no features. Checked in Stripe test mode on 2027-01-01.
     *
     * @link https://docs.stripe.com/api/customer_sessions/create#create_customer_session-components
     *
     * @param  'customer_sheet'|'mobile_payment_element'|'payment_element'  $name
     * @param  array<array-key, mixed>  $component
     * @return array<array-key, mixed>
     */
    private static function withFeatures(string $name, array $component): array
    {
        $given = is_array($component['features'] ?? null) ? $component['features'] : [];
        if (is_int($given['payment_method_redisplay_limit'] ?? null)) {
            StripeError::ensureWithin($given['payment_method_redisplay_limit'], [1, 10], "components[{$name}][features][payment_method_redisplay_limit]");
        }
        if (isset($given['payment_method_save_usage']) && ($given['payment_method_save'] ?? null) !== 'enabled') {
            throw StripeError::rule("When components[{$name}][feature][payment_method_save] is disabled, do not provide components[{$name}][feature][payment_method_save_usage] because it has no purpose.");
        }
        $shows = ($given['payment_method_redisplay'] ?? null) === 'enabled';
        foreach ($shows ? [] : array_intersect(self::OF_REDISPLAY[$name], array_keys($given)) as $feature) {
            throw StripeError::rule("You cannot set `{$feature}` when payment_method_redisplay is disabled.", 'components');
        }
        if (($component['enabled'] ?? null) !== true) {
            return ['enabled' => false, 'features' => null];
        }
        $features = array_replace(self::FEATURES[$name], $given);
        if ($name === 'payment_element' && $shows) {
            $features['payment_method_redisplay_limit'] ??= 3;
        }

        return ['enabled' => true, 'features' => $features];
    }

    private function createKey(RecordedRequest $request, ApiVersion $version): Response
    {
        $given = Input::read($request, $version, 'POST '.self::KEYS);
        $secret = 'ek_test_'.bin2hex(random_bytes(24));
        $key = $this->library->add(new Record('ephemeral_key', Id::make('ephkey'), $request->account(), $this->ownerOf($given, $request) + ['expires' => Clock::now() + self::HOUR, '_secret' => $secret]));

        return new Response(200, ['secret' => $secret] + $this->shown($key, $version));
    }

    private function deleteKey(RecordedRequest $request, ApiVersion $version, string $id): Response
    {
        Input::read($request, $version, 'DELETE '.self::KEYS.'/{id}');
        $key = $this->library->record('ephemeral_key', $id, $request->account()) ?? throw StripeError::noSuch(404, 'ephemeral_key', $id, 'key');
        $this->library->forget($key);
        $key->values['expires'] = Clock::now();

        return new Response(200, $this->shown($key, $version));
    }

    /**
     * What the key is for. Those for an issued card or a verification session follow the documentation.
     *
     * @link https://docs.stripe.com/issuing/elements#create-a-secure-endpoint
     *
     * @param  array<string, mixed>  $given
     * @return array<string, string|null>
     */
    private function ownerOf(array $given, RecordedRequest $request): array
    {
        foreach (['issuing_card' => 'issuing.card', 'verification_session' => Identity::SESSION] as $name => $kind) {
            $id = $given[$name] ?? null;
            if (! is_string($id)) {
                continue;
            }
            if (isset($given['customer'])) {
                throw StripeError::rule('An ephemeral key is for one thing only.', code: 'parameters_exclusive');
            }
            $nonce = $given['nonce'] ?? null;
            if ($name === 'issuing_card' && ! is_string($nonce)) {
                throw StripeError::missingParameter('nonce');
            }

            return $this->library->record($kind, $id, $request->account()) === null
                ? throw StripeError::noSuch(400, $name, $id, $name)
                : ["_{$name}" => $id, '_nonce' => is_string($nonce) ? $nonce : null];
        }

        return ['customer' => $this->customer($given['customer'] ?? null, $request)];
    }

    /**
     * Stripe also says whose key it is, which its specification leaves out.
     *
     * @return array<string, mixed>
     */
    private function shown(Record $key, ApiVersion $version): array
    {
        foreach (['customer' => 'customer', '_issuing_card' => 'issuing.card', '_verification_session' => Identity::SESSION] as $field => $type) {
            if ($key->text($field) !== null) {
                return $key->toArray($version) + ['associated_objects' => [['id' => $key->text($field), 'type' => $type]]];
            }
        }

        return $key->toArray($version);
    }

    /** The errors come from Stripe test mode, checked on 2026-12-31. */
    private function createToken(RecordedRequest $request, ApiVersion $version): Response
    {
        $given = Input::read($request, $version, 'POST '.self::TOKENS);
        if (is_array($given['bank_account'] ?? null)) {
            return new Response(200, $this->bankToken($request)->toArray($version));
        }
        if (isset($given['customer'])) {
            throw $request->account() === null
                ? StripeError::rule('Only a request for a connected account can turn a card or a customer of your platform into a token.', 'customer')
                : Exceptions\UnsupportedRequest::detail($request->method, $request->path, 'the customer parameter (share a payment method with payment_methods->create instead)');
        }
        if (isset($given['card'])) {
            return new Response(200, $this->cardToken($request)->toArray($version));
        }
        foreach (array_keys(DetailTokens::KINDS) as $kind) {
            if (is_array($given[$kind] ?? null)) {
                return new Response(200, DetailTokens::make($this->library, $kind, $given[$kind], $request->account())->toArray($version));
            }
        }
        [$prefix, $type] = match (true) {
            isset($given['cvc_update']) => ['cvctok', 'cvc_update'],
            isset($given['pii']) => ['pii', 'pii'],
            default => throw StripeError::rule('A token needs something to stand for, such as cvc_update.', code: 'parameter_missing'),
        };
        $token = $this->library->add(new Record('token', Id::make($prefix), $request->account(), ['type' => $type, 'used' => false]));

        return new Response(200, $token->toArray($version));
    }

    /** A card by its number, for accounts that may handle those. */
    private function cardToken(RecordedRequest $request): Record
    {
        if (! is_array($request->params['card'] ?? null)) {
            throw StripeError::rule('A token for a card needs the details of the card.');
        }
        $method = $this->vault->makeFromDetails(PaymentTypes::CARD, $request->account(), Parameters::of($request, ['card' => array_intersect_key($request->params['card'], array_flip(['cvc', 'exp_month', 'exp_year', 'number']))]), ApiVersion::newest());

        return $this->library->add($this->tokenOf($method, $request, ['name' => $request->params['card']['name'] ?? null]));
    }

    /** @param  array<string, mixed>  $about */
    private function tokenOf(PaymentMethod $method, RecordedRequest $request, array $about = []): Record
    {
        [$brand, $last4, $funding, $country] = TestCards::details($method->testCard);

        return new Record('token', Id::make('tok'), $request->account(), [
            'card' => new Record('card', Id::make('card'), $request->account(), [
                'brand' => PayoutCards::BRANDS[$brand] ?? ucfirst($brand),
                'country' => $country,
                'currency' => 'usd',
                'cvc_check' => 'unchecked',
                'exp_month' => $method->expiryMonth,
                'exp_year' => $method->expiryYear,
                'fingerprint' => $method->fingerprint(),
                'funding' => $funding,
                'last4' => $method->renewedAs ?? $last4,
                'metadata' => [],
                'networks' => ['preferred' => null],
                'regulated_status' => 'unregulated',
                ...$about,
            ]),
            'type' => 'card',
            'used' => false,
            '_method' => $method->id,
        ]);
    }

    /**
     * A bank account by its number, as an external account of a connected account. It is used once.
     *
     * @link https://docs.stripe.com/api/tokens/create_bank_account
     */
    private function bankToken(RecordedRequest $request): Record
    {
        $given = is_array($request->params['bank_account'] ?? null) ? $request->params['bank_account'] : [];
        $country = is_string($given['country'] ?? null) ? strtoupper($given['country']) : throw StripeError::missingParameter('bank_account[country]');
        $given = ['country' => $country] + $given + ['currency' => Accounts::currencyOf($country)];

        return $this->library->add(new Record('token', Id::make('btok'), $request->account(), [
            'bank_account' => ['id' => Id::make('ba'), 'object' => 'bank_account'] + ExternalAccounts::ofDetails($given, $request, 'bank_account'),
            'type' => 'bank_account',
            'used' => false,
        ]));
    }

    /** One of Stripe's test tokens for a bank account. Checked in Stripe test mode on 2026-12-30. */
    private function testBankToken(string $id, ?string $account): ?Record
    {
        return ! ExternalAccounts::isTestToken($id) ? null : new Record('token', Id::make('btok'), $account, [
            'bank_account' => ['id' => Id::make('ba'), 'object' => 'bank_account', 'account_type' => null] + array_diff_key(ExternalAccounts::ofTestToken($id), ['available_payout_methods' => 1]), 'type' => 'bank_account', 'used' => false,
        ]);
    }

    private function retrieveToken(RecordedRequest $request, ApiVersion $version, string $id): Response
    {
        Input::read($request, $version, 'GET '.self::TOKENS.'/{id}');
        $token = $this->library->record('token', $id, $request->account()) ?? $this->testBankToken($id, $request->account());
        $card = str_starts_with($id, 'tok_') ? 'pm_card_'.substr($id, 4) : '';
        if ($token === null && TestCards::isKnown($card)) {
            $token = $this->tokenOf(new PaymentMethod($card, $request->account()), $request);
        }

        return new Response(200, ($token ?? throw StripeError::noSuch(400, 'token', $id, 'token'))->toArray($version));
    }

    private function customer(mixed $id, RecordedRequest $request): string
    {
        $id = is_string($id) ? $id : throw StripeError::missingParameter('customer');
        $customer = $this->vault->customer($id, $request->account());

        return $customer === null || $customer->isDeleted ? throw StripeError::noSuchCustomer($id, 400, 'customer') : $id;
    }
}
