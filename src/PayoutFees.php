<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use JonoBuilds\StripeFake\Exceptions\StripeFakeException;

/**
 * What Stripe charges for a payout, as the test says. The real fees depend on the contract of an account.
 *
 * @internal
 *
 * @phpstan-import-type PayoutPlan from OutboundPayments
 *
 * @link https://docs.stripe.com/api/v2/money-management/payout-intents/object
 */
final class PayoutFees
{
    private const TYPES = ['cross_border_fee', 'foreign_exchange_fee', 'instant_card_payout_fee', 'network_fee', 'next_day_payout_fee', 'real_time_payout_fee', 'standard_payout_fee', 'wire_payout_fee'];

    /** @var array<string, array<string, mixed>> The amount of each type. */
    private array $fees = [];

    public function set(int $amount, string $currency, string $type): void
    {
        if (! in_array($type, self::TYPES, true)) {
            throw new StripeFakeException("Stripe has no fee {$type} for a payout. It has ".implode(', ', self::TYPES).'.');
        }
        if ($amount < 0) {
            throw new StripeFakeException('A fee cannot be less than 0.');
        }
        $this->fees[$type] = MoneyObjects::amount($amount, strtolower($currency));
    }

    /**
     * The fees that a payout has.
     *
     * @param  PayoutPlan  $plan
     * @param  string|null  $network  The one that it goes by, such as ach.
     * @return list<array<string, mixed>>
     */
    public function of(array $plan, ?string $network): array
    {
        $fits = [
            'cross_border_fee' => $plan['method']->text('type') === 'bank_account' && $plan['method']->text('country') !== $plan['source']->text('country'),
            'foreign_exchange_fee' => $plan['rate'] !== null,
            'instant_card_payout_fee' => $network === 'cards',
            'network_fee' => $network !== null && $network !== 'cards',
            'next_day_payout_fee' => $network === 'ach',
            'real_time_payout_fee' => in_array($network, ['rtp', 'fps', 'sepa_instant'], true),
            'standard_payout_fee' => true,
            'wire_payout_fee' => in_array($network, ['fedwire', 'swift'], true),
        ];
        $all = [];
        foreach ($this->fees as $type => $amount) {
            if ($fits[$type] ?? false) {
                $all[] = ['amount' => $amount, 'type' => $type] + ($type !== 'network_fee' ? [] : [
                    'network_fee_details' => ['network' => $network, 'network_options' => $network === 'ach' ? ['ach' => ['submission' => 'next_day']] : (object) []],
                ]);
            }
        }

        return $all;
    }
}
