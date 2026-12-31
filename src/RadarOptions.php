<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * What a request tells Radar about the customer. Stripe does not show it again, so only a session that nobody has started matters.
 *
 * Checked in Stripe test mode on 2026-12-31.
 *
 * @internal
 *
 * @link https://docs.stripe.com/radar/radar-session
 */
final class RadarOptions
{
    public const SESSION = 'radar.session';

    public static function ensure(Parameters $params, Library $library, ?string $account): void
    {
        $types = Specification::parameters('POST /v1/payment_intents', $params->version())['radar_options'] ?? null;
        $given = $params->typed('radar_options', is_array($types) ? $types : null);
        $session = $given['session'] ?? null;
        if (is_string($session) && $library->record(self::SESSION, $session, $account) === null) {
            throw StripeError::noSuch(400, 'radar session', $session, $params->name('radar_options').'[session]');
        }
    }
}
