<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * What a customer reads on the statement of their bank.
 *
 * Checked in Stripe test mode on 2026-12-30.
 *
 * @internal
 *
 * @link https://docs.stripe.com/get-started/account/statement-descriptors#requirements
 */
final class StatementDescriptor
{
    private const LONGEST = 22;

    /** The descriptor or the suffix after a request. An empty one takes it away. */
    public static function read(Parameters $params, string $name, ?string $before = null): ?string
    {
        $given = $params->string($name);
        if ($given === null) {
            return $before;
        }
        if ($given === '') {
            return null;
        }
        $fault = match (true) {
            preg_match('/[<>]/', $given) === 1 => 'cannot have < or >',
            mb_strlen($given) > self::LONGEST => 'has at most '.self::LONGEST.' characters',
            preg_match('/\p{Latin}/u', $given) !== 1 => 'needs at least one Latin letter',
            default => null,
        };

        return $fault === null ? $given : throw StripeError::refusedValue("{$params->name($name)} {$fault}.", $params->name($name));
    }

    /** "For card charges, use statement_descriptor_suffix instead." Only a capture and Checkout take one for a card. */
    public static function ensureNoCard(Parameters $params, PaymentTypes $types): void
    {
        if (! $params->isEmpty('statement_descriptor') && $params->has('statement_descriptor') && in_array(PaymentTypes::CARD, $types->types, true)) {
            throw StripeError::refusedValue('A payment that takes cards has no statement_descriptor of its own. Use statement_descriptor_suffix.');
        }
    }
}
