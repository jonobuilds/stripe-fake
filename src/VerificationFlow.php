<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use JonoBuilds\StripeFake\Exceptions\StripeFakeException;

/**
 * A verification flow, which people make in the dashboard. It says what a session checks.
 *
 * @internal
 *
 * @link https://docs.stripe.com/identity/verification-flows
 */
final class VerificationFlow
{
    /** Each check with the options that it can have. */
    private const CHECKS = [
        'document' => ['allowed_types', 'require_id_number', 'require_live_capture', 'require_matching_selfie'],
        'email' => ['require_verification'],
        'id_number' => [],
        'phone' => ['require_verification'],
    ];

    /** @param  array<array-key, mixed>  $checks */
    public static function make(array $checks): Record
    {
        if ($checks === []) {
            throw new StripeFakeException('A verification flow checks something: '.implode(', ', array_keys(self::CHECKS)).'.');
        }
        foreach ($checks as $check => $options) {
            $known = self::CHECKS[$check] ?? throw new StripeFakeException("A verification flow cannot check {$check}. It can check: ".implode(', ', array_keys(self::CHECKS)).'.');
            $unknown = array_diff(array_keys(is_array($options) ? $options : []), $known);
            if ($unknown !== []) {
                throw new StripeFakeException("The check of the {$check} has no option ".implode(', ', $unknown).'.'.($known === [] ? '' : ' It has: '.implode(', ', $known).'.'));
            }
        }

        return new Record('identity.verification_flow', Id::make('vf'), null, ['checks' => $checks]);
    }
}
