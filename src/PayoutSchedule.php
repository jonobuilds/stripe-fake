<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * When an account is paid out. Accounts and balance settings show the same schedule in two forms.
 *
 * Checked in Stripe test mode on 2026-12-31.
 *
 * @internal
 *
 * @link https://docs.stripe.com/connect/manage-payout-schedule
 */
final class PayoutSchedule
{
    private const DAYS = ['weekly' => ['weekly_payout_days', 'weekly_anchor'], 'monthly' => ['monthly_payout_days', 'monthly_anchor']];

    /**
     * What an account shows after an update. New days take the place of all the old ones, and a single day is the anchor too.
     *
     * @param  array<array-key, mixed>  $old
     * @param  array<array-key, mixed>  $given
     * @param  int  $least  The delay that `minimum` stands for.
     * @return array<string, mixed>
     */
    public static function changed(array $old, array $given, int $least): array
    {
        $delay = $given['delay_days'] ?? $old['delay_days'] ?? $least;
        $interval = $given['interval'] ?? $old['interval'] ?? null;
        $interval = is_string($interval) ? $interval : 'daily';
        $new = ['delay_days' => is_numeric($delay) ? (int) $delay : $least, 'interval' => $interval];
        [$days, $anchor] = self::DAYS[$interval] ?? [null, null];
        if ($days === null) {
            return $new;
        }
        $all = $given[$days] ?? (isset($given[$anchor]) ? [$given[$anchor]] : $old[$days] ?? [$old[$anchor] ?? ($interval === 'weekly' ? 'monday' : 1)]);
        $all = is_array($all) ? array_values(array_map(fn (mixed $day): mixed => is_numeric($day) ? (int) $day : $day, $all)) : [];

        return $new + (count($all) === 1 ? [$anchor => $all[0]] : []) + [$days => $all];
    }

    /**
     * What a connected account takes together. Checked in Stripe test mode on 2027-01-01.
     *
     * @param  array<array-key, mixed>  $given
     */
    public static function ensure(array $given, string $country): void
    {
        $param = 'settings[payouts][schedule]';
        $interval = $given['interval'] ?? null;
        foreach (self::DAYS as $name => [$days, $anchor]) {
            foreach ([$anchor, $days] as $when) {
                if (isset($given[$when]) && $interval !== $name) {
                    throw StripeError::refusedValue("Can only provide {$when} if interval is {$name}", $name === 'monthly' ? "{$param}[{$anchor}]" : "{$param}[{$when}]");
                }
            }
            if ($interval === $name && ! isset($given[$anchor]) && ! isset($given[$days])) {
                throw StripeError::refusedValue("Must provide {$anchor} or {$days} if interval is {$name}", "{$param}[interval]");
            }
        }
        $least = AccountDefaults::delay($country);
        if (is_numeric($given['delay_days'] ?? null) && (int) $given['delay_days'] < $least) {
            throw StripeError::refusedValue("You cannot lower this merchant's delay below {$least}", "{$param}[delay_days]");
        }
    }

    /**
     * What the balance settings show of it.
     *
     * @param  array<array-key, mixed>  $schedule
     * @return array<array-key, mixed>
     */
    public static function ofBalance(array $schedule): array
    {
        return array_intersect_key($schedule, ['interval' => 1, 'monthly_payout_days' => 1, 'weekly_payout_days' => 1]);
    }
}
