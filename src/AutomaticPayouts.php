<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * The payouts that Stripe makes by itself on the days of an account's schedule. Only for the accounts that a test names, because the money of
 * the others would be gone when a test wants to use it.
 *
 * What an automatic payout is like, its events and the minutes in between were read from one in Stripe test mode on 2026-12-30. The schedules
 * follow the documentation.
 *
 * @internal
 *
 * @link https://docs.stripe.com/payouts#payout-schedule
 * @link https://docs.stripe.com/connect/manage-payout-schedule
 */
final class AutomaticPayouts implements Deadlines
{
    private const DAY = 24 * 60 * 60;

    /** Half past midnight UTC, as in test mode. */
    private const TIME_OF_DAY = 30 * 60;

    private const WEEKDAYS = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday'];

    /** @var array<string, int> When each account was last looked at, by its ID. Your own has none. */
    private array $accounts = [];

    public function __construct(private readonly Library $library, private readonly Balance $balance, private readonly Payouts $payouts) {}

    public function begin(?string $account): void
    {
        $this->accounts[(string) $account] ??= Clock::now();
    }

    public function deadlines(): array
    {
        $all = [];
        foreach ($this->accounts as $id => $since) {
            $account = $id === '' ? null : (string) $id;
            $day = $this->amounts($account) === [] ? null : $this->next(max($since, Clock::now()), $this->schedule($account));
            if ($day !== null) {
                $all[] = [$day, fn () => $this->pay($account)];
            }
        }

        return $all;
    }

    private function pay(?string $account): void
    {
        $this->accounts[(string) $account] = Clock::now() + 1;
        foreach ($this->amounts($account) as $currency => $amount) {
            $this->payouts->payAutomatically($amount, $currency, $account);
        }
    }

    /**
     * What there is to pay out by currency, above the balance that the account wants to keep.
     *
     * @return array<string, int>
     */
    private function amounts(?string $account): array
    {
        $kept = Tree::map($this->settings($account), 'minimum_balance_by_currency');
        $amounts = [];
        foreach ($this->library->records('balance_transaction', $account) as $transaction) {
            $currency = (string) $transaction->text('currency');
            $least = $kept[$currency] ?? 0;
            $amounts[$currency] ??= $this->balance->in($currency, 'available', $account) - (is_int($least) ? $least : 0);
        }

        return array_filter($amounts, fn (int $amount): bool => $amount > 0);
    }

    /** @return array<array-key, mixed> */
    private function schedule(?string $account): array
    {
        return Tree::map($this->settings($account), 'schedule');
    }

    /** @return array<array-key, mixed> The payout settings of the account, which has them at two places. The one that was changed counts. */
    private function settings(?string $account): array
    {
        $settings = $this->library->record('balance_settings', 'balance_settings', $account);
        if ($settings !== null) {
            return Tree::map($settings->values, 'payments.payouts');
        }

        return $account === null ? [] : Tree::map($this->library->onAnyAccount('account', $account)->values ?? [], 'settings.payouts');
    }

    /**
     * @param  array<array-key, mixed>  $schedule
     * @return int|null Null when the account pays out by itself.
     */
    private function next(int $since, array $schedule): ?int
    {
        $interval = $schedule['interval'] ?? 'daily';
        if ($interval === 'manual') {
            return null;
        }
        $day = intdiv($since - self::TIME_OF_DAY + self::DAY - 1, self::DAY) * self::DAY + self::TIME_OF_DAY;
        while (! self::isPayoutDay($day, is_string($interval) ? $interval : 'daily', $schedule)) {
            $day += self::DAY;
        }

        return $day;
    }

    /** @param  array<array-key, mixed>  $schedule */
    private static function isPayoutDay(int $time, string $interval, array $schedule): bool
    {
        $anchor = $schedule['weekly_anchor'] ?? 'monday'; // How /v1/accounts names the one day.
        $weekly = Tree::words($schedule, 'weekly_payout_days');
        $dates = $schedule['monthly_payout_days'] ?? [$schedule['monthly_anchor'] ?? 1];
        $last = (int) gmdate('t', $time);

        return match ($interval) {
            // "Stripe automatically transfers your available funds every business day."
            'daily' => in_array(strtolower(gmdate('l', $time)), self::WEEKDAYS, true),
            'weekly' => in_array(strtolower(gmdate('l', $time)), $weekly === [] ? [$anchor] : $weekly, true),
            // "Payouts nominally scheduled between the 29th and 31st of the month are instead sent on the last day of a shorter month."
            default => in_array((int) gmdate('j', $time), array_map(fn (mixed $date): int => min($last, is_int($date) ? $date : 1), is_array($dates) ? $dates : []), true),
        };
    }
}
