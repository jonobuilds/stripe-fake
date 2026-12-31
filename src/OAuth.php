<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use SensitiveParameter;

/**
 * Connects accounts that exist already, and gives Stripe Apps their access tokens. These endpoints are at connect.stripe.com, and their errors look
 * different from all others.
 *
 * @internal
 *
 * @link https://docs.stripe.com/connect/oauth-reference
 * @link https://docs.stripe.com/stripe-apps/api-authentication/oauth
 */
final readonly class OAuth implements Endpoints
{
    /** "Authorization codes can only be used once and expire in 5 minutes." */
    private const CODE_LASTS = 5 * 60;

    /** "Access tokens expire in 1 hour." Those of Stripe Apps only. */
    private const APP_TOKEN_LASTS = 60 * 60;

    /** "Refresh tokens expire after 1 year." Those of Stripe Apps only. */
    private const APP_REFRESH_LASTS = 365 * 24 * 60 * 60;

    public function __construct(private Library $library, private Accounts $accounts) {}

    public function routes(): array
    {
        return [
            'POST /oauth/token' => $this->token(...),
            'POST /v1/oauth/token' => $this->token(...),
            'POST /oauth/deauthorize' => $this->deauthorize(...),
        ];
    }

    /**
     * What the owner of an account did on the page behind the link to connect it. It becomes connected once your platform uses the code.
     *
     * @return string Where Stripe sends the browser.
     */
    public function answer(string $url, bool $agrees, ?string $account = null, string $country = 'US', ?string $returnUrl = null, ?string $code = null): string
    {
        $path = parse_url($url, PHP_URL_PATH) ?: '';
        parse_str((string) parse_url($url, PHP_URL_QUERY), $asked);
        $text = fn (string $name): string => is_string($asked[$name] ?? null) ? $asked[$name] : '';
        if (preg_match('#/oauth/(v2/)?authorize$#', $path) !== 1) {
            throw new StripeFakeException("'{$url}' is no link that connects an account. It is like https://connect.stripe.com/oauth/authorize?response_type=code&client_id=ca_...");
        }
        if (! str_starts_with($text('client_id'), 'ca_')) {
            throw new StripeFakeException('The link needs the client_id of your platform, which begins with ca_.');
        }
        if (! in_array($text('response_type'), ['code', ''], true)) {
            throw new StripeFakeException('The link needs response_type=code.');
        }
        $back = $text('redirect_uri') !== '' ? $text('redirect_uri') : $returnUrl ?? throw new StripeFakeException('The link has no redirect_uri, so Stripe goes to the first one in the settings of your platform. Name it with returnUrl.');
        $state = isset($asked['state']) ? ['state' => $text('state')] : [];
        if (! $agrees) {
            return self::with($back, ['error' => 'access_denied', 'error_description' => 'The user denied your request'] + $state);
        }
        if ($account !== null && preg_match('/^acct_\w+$/', $account) !== 1) {
            throw new StripeFakeException("'{$account}' is not the ID of an account. It has to begin with acct_.");
        }
        $scope = $text('scope') !== '' ? $text('scope') : 'read_only';
        $user = is_array($asked['stripe_user'] ?? null) ? $asked['stripe_user'] : [];
        $code = $this->code([
            'client_id' => $text('client_id'),
            'account' => $account,
            'country' => is_string($user['country'] ?? null) && $user['country'] !== '' ? $user['country'] : $country,
            'email' => is_string($user['email'] ?? null) && $user['email'] !== '' ? $user['email'] : null,
            'scope' => $scope,
            'type' => str_starts_with($path, '/express/') ? 'express' : 'standard',
        ], $code);

        return self::with($back, ['scope' => $scope, 'code' => $code] + $state);
    }

    /** @param  array<string, mixed>  $values */
    public function code(array $values, ?string $code = null): string
    {
        return $this->library->add(new Record('oauth_code', $code ?? Id::make('ac'), null, $values + ['expires_at' => Clock::now() + self::CODE_LASTS]))->id;
    }

    /** @param  array<string, string>  $params */
    public static function with(string $url, array $params): string
    {
        $fragment = (string) strstr($url, '#');
        $url = substr($url, 0, strlen($url) - strlen($fragment));

        return $url.(str_contains($url, '?') ? '&' : '?').http_build_query($params).$fragment;
    }

    public function isToken(#[SensitiveParameter] string $key): bool
    {
        return $this->library->onAnyAccount('oauth_token', $key) !== null;
    }

    /**
     * The account that an access token is the key of, or null for any other key.
     */
    public function accountOf(#[SensitiveParameter] string $key): ?string
    {
        $token = $this->library->onAnyAccount('oauth_token', $key);
        if ($token === null) {
            return null;
        }
        $account = (string) $token->text('account');
        if ($token->is('is_revoked') || ($this->library->onAnyAccount('account', $account) === null && $account !== $this->accounts->ownId())) {
            throw StripeError::noAccessTo($account);
        }
        if (isset($token->values['expires_at']) && Clock::now() >= $token->number('expires_at')) {
            throw StripeError::expiredKey(ApiKey::from($key)->redacted);
        }

        return $account;
    }

    /** The tokens of an app that was uninstalled, or of a connection that ended, are worth nothing. */
    public function revoke(string $account, ?string $client = null): void
    {
        foreach (['oauth_token', 'oauth_refresh_token'] as $kind) {
            foreach ($this->library->records($kind, null) as $token) {
                if ($token->text('account') === $account && ($client === null || $token->text('client_id') === $client)) {
                    $token->values['is_revoked'] = true;
                }
            }
        }
    }

    /**
     * The errors come from Stripe test mode, checked on 2026-12-30. The answer follows the documentation, because only a person can agree.
     *
     * @link https://docs.stripe.com/connect/oauth-reference#post-token
     */
    private function token(RecordedRequest $request, ApiVersion $version): Response
    {
        $given = fn (string $name): ?string => is_string($request->params[$name] ?? null) && $request->params[$name] !== '' ? $request->params[$name] : null;

        return match ($given('grant_type')) {
            null => throw StripeError::oauth(400, 'invalid_request', 'No grant type specified'),
            'authorization_code' => $this->spend($given('code') ?? throw StripeError::oauth(400, 'invalid_request', 'No authorization code provided'), $given('code_verifier')),
            'refresh_token' => $this->refresh($given('refresh_token') ?? throw StripeError::oauth(400, 'invalid_request', 'No refresh token provided'), $given('scope')),
            default => throw StripeError::oauth(400, 'unsupported_grant_type'),
        };
    }

    private function spend(string $name, ?string $verifier): Response
    {
        $code = $this->library->onAnyAccount('oauth_code', $name) ?? throw StripeError::oauth(400, 'invalid_grant', "Authorization code does not exist: {$name}");
        if ($code->is('is_used')) {
            // "If the code is used more than once, the connection is revoked."
            $this->revoke((string) $code->text('account'), $code->text('client_id'));
            $account = $code->is('is_app') ? null : $this->library->onAnyAccount('account', (string) $code->text('account'));
            if ($account !== null) {
                $this->accounts->disconnect($account);
            }
            throw StripeError::oauth(400, 'invalid_grant', 'This authorization code has already been used. All tokens issued with this code have been revoked.');
        }
        if (Clock::now() >= $code->number('expires_at')) {
            throw StripeError::oauth(400, 'invalid_grant', "Authorization code expired: {$name}");
        }
        $challenge = $code->text('code_challenge');
        if ($challenge !== null && ! hash_equals($challenge, rtrim(strtr(base64_encode(hash('sha256', (string) $verifier, true)), '+/', '-_'), '='))) { // https://datatracker.ietf.org/doc/html/rfc7636#section-4.6
            throw StripeError::oauth(400, 'invalid_grant', 'The code_verifier does not match the code_challenge.');
        }
        $code->values['is_used'] = true;
        if (! $code->is('is_app')) {
            $code->values['account'] = $this->accounts->agree($code);
        }

        return $this->give($code);
    }

    private function refresh(string $name, ?string $scope): Response
    {
        $token = $this->library->onAnyAccount('oauth_refresh_token', $name);
        if ($token === null || $token->is('is_revoked') || $this->isExpired($token)) {
            throw StripeError::oauth(400, 'invalid_grant', "Refresh token does not exist: {$name}");
        }
        if ($scope !== null && $scope !== $token->text('scope')) {
            // "Can be any scope that has equal or fewer permissions than the refresh token."
            if ($token->text('scope') !== 'read_write' || $scope !== 'read_only') {
                throw StripeError::oauth(400, 'invalid_scope', "Requested scope '{$scope}' is not available for this refresh token.");
            }
            $token = clone $token;
            $token->values['scope'] = $scope;
        }
        if ($token->is('is_app')) {
            $token->values['is_revoked'] = true; // It rolls with every exchange.
        }

        return $this->give($token, $token->is('is_app') ? null : $token->id);
    }

    private function isExpired(Record $token): bool
    {
        return isset($token->values['expires_at']) && Clock::now() >= $token->number('expires_at');
    }

    /** The keys end alike, as the local server expects of a pair. */
    private function give(Record $of, ?string $refresh = null): Response
    {
        $isApp = $of->is('is_app');
        $ending = substr(Id::make(''), 1);
        $values = array_intersect_key($of->values, ['account' => 1, 'client_id' => 1, 'is_app' => 1, 'scope' => 1]);
        $this->library->add(new Record('oauth_token', "sk_test_{$ending}", null, $values + ($isApp ? ['expires_at' => Clock::now() + self::APP_TOKEN_LASTS] : [])));
        $refresh ??= $this->library->add(new Record('oauth_refresh_token', Id::make('rt'), null, $values + ($isApp ? ['expires_at' => Clock::now() + self::APP_REFRESH_LASTS] : [])))->id;

        return new Response(200, [
            'access_token' => "sk_test_{$ending}",
            'livemode' => false,
            'refresh_token' => $refresh,
            'scope' => $of->text('scope'),
            'stripe_publishable_key' => "pk_test_{$ending}",
            'stripe_user_id' => $of->text('account'),
            'token_type' => 'bearer',
        ]);
    }

    /**
     * Checked in Stripe test mode on 2026-12-30.
     *
     * @link https://docs.stripe.com/connect/oauth-reference#post-deauthorize
     */
    private function deauthorize(RecordedRequest $request, ApiVersion $version): Response
    {
        $given = fn (string $name): string => is_string($request->params[$name] ?? null) && $request->params[$name] !== ''
            ? $request->params[$name]
            : throw StripeError::oauth(400, 'invalid_request', "{$name} failed validation: Required field");
        [$client, $id] = [$given('client_id'), $given('stripe_user_id')];
        if (! str_starts_with($client, 'ca_')) {
            throw StripeError::oauth(401, 'invalid_client', "No such application: '{$client}'");
        }
        $account = $this->library->onAnyAccount('account', $id) ?? throw StripeError::oauth(401, 'invalid_client', "No such user: '{$id}'");
        if (Tree::get($account->values, 'controller.losses.payments') === 'application') {
            throw StripeError::oauth(401, 'invalid_client', "You cannot call deauthorize on {$id} because you're responsible for negative balances on this account.");
        }
        $this->revoke($id);
        $this->accounts->disconnect($account, $client);

        return new Response(200, ['stripe_user_id' => $id]);
    }
}
