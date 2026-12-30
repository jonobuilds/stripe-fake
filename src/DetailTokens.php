<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * What a seller typed about themselves on a page, which only Stripe sees: the server gets a token for it, and sends that when it makes or
 * changes an account or a person. It follows the documentation.
 *
 * @internal
 *
 * @link https://docs.stripe.com/connect/account-tokens
 */
final class DetailTokens
{
    /** How the ID of each kind begins. */
    public const KINDS = ['account' => 'ct', 'person' => 'cpt'];

    /** @param  array<array-key, mixed>  $given */
    public static function make(Library $library, string $kind, array $given, ?string $account): Record
    {
        return $library->add(new Record('token', Id::make(self::KINDS[$kind]), $account, ['type' => $kind, 'used' => false, '_given' => $given]));
    }

    /**
     * The parameters of a request with those of its token.
     *
     * @param  array<string, mixed>  $given
     * @return array<string, mixed>
     */
    public static function spend(Library $library, string $kind, array $given, RecordedRequest $request): array
    {
        $id = $given["{$kind}_token"] ?? null;
        unset($given["{$kind}_token"]);
        if (! is_string($id) || $id === '') {
            return $given;
        }
        $token = $library->record('token', $id, $request->account());
        if ($token === null || $token->text('type') !== $kind) {
            throw StripeError::noSuch(400, 'token', $id, "{$kind}_token");
        }
        if ($token->is('used')) {
            throw StripeError::rule("The token {$id} was used before, and works only once.", "{$kind}_token", 'token_already_used');
        }
        $token->values['used'] = true;
        $told = Library::named($token->map('_given'));
        if (($told['tos_shown_and_accepted'] ?? null) === true) {
            $told['tos_acceptance'] = ['date' => Clock::now(), 'ip' => '127.0.0.1', 'user_agent' => 'stripe-fake'];
        }
        unset($told['tos_shown_and_accepted']);

        return Library::named(Tree::merge($told, $given));
    }
}
