<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * Which payment methods your settings offer, and which of them a request leaves out.
 *
 * Checked in Stripe test mode on 2026-12-30.
 *
 * @internal
 *
 * @link https://docs.stripe.com/payments/payment-method-configurations
 */
final readonly class MethodConfigurations
{
    private const KIND = 'payment_method_configuration';

    private const EXCLUDED = 'excluded_payment_method_types';

    /** What names the types when a request chooses a configuration. */
    public const NAMED = 'payment_method_configuration';

    public function __construct(private Library $library) {}

    /** Every account has one from the beginning. */
    public function default(?string $account): Record
    {
        foreach ($this->library->records(self::KIND, $account) as $configuration) {
            if ($configuration->is('is_default')) {
                return $configuration;
            }
        }

        return $this->library->add(new Record(self::KIND, Id::make('pmc'), $account, [
            'active' => true, 'application' => null, 'is_default' => true, 'name' => 'Default', 'parent' => null, ...Settings::methods([], [], ApiVersion::newest()),
        ]));
    }

    /**
     * What a payment, a setup or a session can be paid with, after payment_method_configuration and excluded_payment_method_types.
     *
     * @param  'payment'|'session'|'setup'  $kind
     * @param  string|null  $currency  Null for a setup.
     * @param  string|null  $usage  For what a setup saves it.
     */
    public function choose(PaymentTypes $types, Parameters $params, string $kind, ?string $account, ?string $currency, ?string $usage = null): PaymentTypes
    {
        $isNamed = ! in_array($types->namedBy, [null, self::NAMED], true);
        $id = $params->notEmpty(self::NAMED);
        if ($isNamed) {
            if ($id !== null) {
                throw StripeError::refusedValue("Send either payment_method_configuration or {$types->namedBy}, not both.", $types->namedBy);
            }
            if ($params->has(self::EXCLUDED) && ! $params->isEmpty(self::EXCLUDED)) {
                throw StripeError::refusedValue("Send either excluded_payment_method_types or {$types->namedBy}, not both.", $kind === 'payment' ? null : $types->namedBy);
            }

            return $types;
        }
        if ($id !== null) {
            $configuration = $this->library->record(self::KIND, $id, $account) ?? throw StripeError::noSuch(400, 'payment_method_configuration', $id, $kind === 'session' ? 'payment_method_configuration' : null);
            $types = $types->offered($id, $configuration->is('is_default') ? null : self::offeredBy($configuration, $currency, $usage));
        } elseif ($types->configuration === null) {
            $types = $types->offered($this->default($account)->id, null);
        }
        if (! $params->has(self::EXCLUDED)) {
            return $types;
        }
        $excluded = $params->isEmpty(self::EXCLUDED) ? [] : $params->strings(self::EXCLUDED);
        foreach ($excluded as $place => $type) {
            if ($type !== 'giropay' && ($type === RedirectMethods::LINK || ! in_array($type, PaymentTypes::known(), true) || PaymentTypes::isPresent($type))) { // Giropay has ended, but can still be named. Checked in Stripe test mode on 2027-01-01.
                throw StripeError::refusedValue("There is no payment method type '{$type}' to leave out.", self::EXCLUDED."[{$place}]");
            }
        }

        return $types->without(array_values(array_unique($excluded)));
    }

    /** @return list<string> */
    private static function offeredBy(Record $configuration, ?string $currency, ?string $usage): array
    {
        $offered = array_filter(PaymentTypes::known(), function (string $type) use ($configuration, $currency, $usage): bool {
            $isOn = ($configuration->map($type)['available'] ?? null) === true && ! PaymentTypes::isSwitchedOff($type);

            return $isOn && match (true) {
                $currency !== null => PaymentTypes::isTaken($type, $currency),
                RedirectMethods::isKnown($type) => in_array($usage, RedirectMethods::usages($type), true),
                default => $type !== PaymentTypes::CASH,
            };
        });

        return array_values($offered);
    }
}
