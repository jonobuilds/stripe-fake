<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;
use JonoBuilds\StripeFake\Exceptions\UnsupportedRequest;

/**
 * What the owner of an account sends to Stripe from the browser, so that it never reaches your server. Below /v2.
 *
 * The answers were checked in Stripe test mode on 2026-12-29. That a token works once and for an hour follows its fields "used" and "expires_at".
 *
 * @internal
 *
 * @link https://docs.stripe.com/api/v2/core/account-tokens
 * @link https://docs.stripe.com/api/v2/core/person-tokens
 */
final readonly class AccountTokens
{
    public const OF_ACCOUNT = 'v2.core.account_token';

    public const OF_PERSON = 'v2.core.account_person_token';

    private const SECONDS = 3600;

    public function __construct(private Library $library) {}

    /** @param  Closure(string): mixed  $ensureAccount  Fails when your platform cannot use the account in the path. */
    public function create(RecordedRequest $request, ApiVersion $version, string $endpoint, string $kind, ?string $of = null, ?Closure $ensureAccount = null): Response
    {
        $given = JsonInput::read($request, $version, $endpoint);
        if ($of !== null && $ensureAccount !== null) {
            $ensureAccount($of);
        }
        $token = $this->library->add(new Record($kind, Id::make($kind === self::OF_ACCOUNT ? 'accttok_test' : 'perstok_test'), $of, [
            'created' => JsonInput::moment(Clock::now()), 'expires_at' => JsonInput::moment(Clock::now() + self::SECONDS), 'used' => false, 'given' => $given,
        ]));

        return new Response(200, $token->toArray($version));
    }

    public function retrieve(RecordedRequest $request, ApiVersion $version, string $endpoint, string $kind, string $id, ?string $of = null): Response
    {
        JsonInput::read($request, $version, $endpoint);

        return new Response(200, ($this->library->record($kind, $id, $of) ?? throw StripeError::unknownIdBelowV2())->toArray($version));
    }

    /**
     * The parameters with those of the token that they name.
     *
     * @param  array<array-key, mixed>  $given
     * @return array<array-key, mixed>
     */
    public function spend(array $given, string $param, string $kind, RecordedRequest $request, ?string $of = null): array
    {
        $id = $given[$param] ?? null;
        unset($given[$param]);
        if (! is_string($id)) {
            return $given;
        }
        $token = $this->library->record($kind, $id, $of) ?? throw UnsupportedRequest::detail($request->method, $request->path, "the {$param} {$id}, which was not made in this test,");
        if ($token->is('used') || strtotime((string) $token->text('expires_at')) <= Clock::now()) {
            throw UnsupportedRequest::detail($request->method, $request->path, "the {$param} {$id}, which was used before or is too old,");
        }

        return Tree::merge(self::accepted($token->map('given')), $given);
    }

    /** After the request, because one that Stripe refuses leaves the token for the next. */
    public function use(RecordedRequest $request, string $param, string $kind): void
    {
        $id = $request->params[$param] ?? null;
        $token = is_string($id) ? $this->library->onAnyAccount($kind, $id) : null;
        if ($token !== null) {
            $token->values['used'] = true;
        }
    }

    /**
     * The owner only says that they agree. Stripe sees when and where.
     *
     * @link https://docs.stripe.com/api/v2/core/account-tokens/create
     *
     * @param  array<array-key, mixed>  $given
     * @return array<array-key, mixed>
     */
    private static function accepted(array $given): array
    {
        $proof = ['date' => JsonInput::moment(Clock::now()), 'ip' => '127.0.0.1', 'user_agent' => null];
        foreach ([
            'identity.attestations.directorship_declaration' => 'attested', 'identity.attestations.ownership_declaration' => 'attested',
            'identity.attestations.representative_declaration' => 'attested', 'identity.attestations.terms_of_service.account' => 'shown_and_accepted',
            'additional_terms_of_service.account' => 'shown_and_accepted',
        ] as $path => $word) {
            if (Tree::get($given, $path) !== null) {
                $given = Tree::set($given, $path, Tree::get($given, "{$path}.{$word}") === true ? $proof : null);
            }
        }

        return $given;
    }
}
