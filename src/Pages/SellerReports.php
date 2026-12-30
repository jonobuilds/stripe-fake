<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Pages;

use DateTimeImmutable;
use DateTimeZone;
use JonoBuilds\StripeFake\Balance;
use JonoBuilds\StripeFake\ChargeLimits;
use JonoBuilds\StripeFake\Clock;
use JonoBuilds\StripeFake\ExchangeRates;
use JonoBuilds\StripeFake\Library;
use JonoBuilds\StripeFake\Record;
use JonoBuilds\StripeFake\Server\Answer;

/**
 * What a connected account earned: two reports, a chart and the bills for the fees of Stripe. All of it is added up from the balance
 * transactions of the fake, so the numbers fit those of the API.
 *
 * @internal
 *
 * @link https://docs.stripe.com/connect/supported-embedded-components/balance-report
 * @link https://docs.stripe.com/connect/supported-embedded-components/payout-reconciliation-report
 * @link https://docs.stripe.com/connect/supported-embedded-components/reporting-chart
 * @link https://docs.stripe.com/connect/supported-embedded-components/documents
 */
final readonly class SellerReports
{
    public const COMPONENTS = ['balance-report', 'payout-reconciliation-report', 'reporting-chart', 'documents'];

    private const DAY = 86400;

    /** More bars than this cannot be told apart, so the chart takes longer periods. */
    private const MOST_BARS = 120;

    private const GROUPS = [
        'charge' => 'Charges', 'refund' => 'Refunds', 'refund_failure' => 'Refunds', 'partial_capture_reversal' => 'Refunds',
        'dispute' => 'Disputes', 'dispute_reversal' => 'Disputes', 'fee' => 'Fees', 'network_cost' => 'Fees',
    ];

    private const PAYOUTS = ['payout', 'payout_reversal'];

    public function __construct(private Library $library, private ExchangeRates $rates) {}

    /**
     * @param  array<array-key, mixed>  $form
     * @return array{string, string}
     */
    public function act(Seller $seller, string $component, array $form): array
    {
        throw new Refused('stripe-fake does not know this button.');
    }

    public function show(Seller $seller, string $component): string|Answer
    {
        return match ($component) {
            'documents' => $this->documents($seller),
            'reporting-chart' => $this->chart($seller),
            'payout-reconciliation-report' => $this->reconciliation($seller),
            default => $this->balance($seller),
        };
    }

    private function balance(Seller $seller): string|Answer
    {
        [$from, $until, $zone] = $this->range($seller);
        $all = $this->transactions($seller);
        [$currency, $currencies] = self::currency($seller, $all);
        $all = array_filter($all, fn (Record $one): bool => $one->text('currency') === $currency);
        $within = array_filter($all, fn (Record $one): bool => $one->created >= $from && $one->created < $until);
        $payouts = array_filter($within, self::isPayout(...));
        $activity = array_filter($within, fn (Record $one): bool => ! self::isPayout($one));
        $file = $this->file($seller, ['balance-summary' => $within, 'activity' => $activity, 'payouts' => $payouts], $currency, $zone, [
            'balance-summary' => $summary = self::summary($all, $activity, $payouts, $from, $until),
        ]);

        return $file ?? self::filters($seller, $from, $until, $zone, $currency, $currencies, true)
            .self::table($seller, 'Balance summary', 'balance-summary', self::rows($summary, $currency))
            .self::table($seller, 'Balance change from activity', 'activity', $this->categories($activity, $currency))
            .self::table($seller, 'Payouts', 'payouts', '<dl>'.Html::row('Number of payouts', (string) count(array_filter($payouts, fn (Record $one): bool => $one->text('reporting_category') === 'payout'))).Html::row('Total', Html::money(self::sum($payouts, 'net'), $currency), true).'</dl>');
    }

    /** Only automatic payouts say which transactions are in them. */
    private function reconciliation(Seller $seller): string|Answer
    {
        $isAvailable = Html::text($seller->account->values, 'settings.payouts.schedule.interval') !== 'manual';
        $told = Seller::call('OnReportAvailabilityLoaded', ['isReportAvailable' => $isAvailable]);
        if (! $isAvailable) {
            return $told.Seller::tell(['event' => 'nothing']);
        }
        [$from, $until, $zone] = $this->range($seller);
        $all = $this->transactions($seller);
        [$currency, $currencies] = self::currency($seller, $all);
        $all = array_filter($all, fn (Record $one): bool => $one->text('currency') === $currency);
        $made = [];
        foreach ($this->library->records('payout', $seller->account->id) as $payout) {
            if ($payout->is('automatic')) {
                $made[$payout->id] = $payout->created;
            }
        }
        $isWithin = fn (Record $one): bool => $one->created >= $from && $one->created < $until;
        $paidOut = array_filter($all, fn (Record $one): bool => ! self::isPayout($one) && ($made[$one->text('payout') ?? ''] ?? -1) >= $from && $made[$one->text('payout')] < $until);
        $waiting = array_filter($all, fn (Record $one): bool => ! self::isPayout($one) && $one->created < $until && ($made[$one->text('payout') ?? ''] ?? PHP_INT_MAX) >= $until);
        $activity = array_filter($all, fn (Record $one): bool => $isWithin($one) && ! self::isPayout($one));
        $payouts = array_filter($all, fn (Record $one): bool => $isWithin($one) && self::isPayout($one));
        $file = $this->file($seller, ['balance-summary' => [...$activity, ...$payouts], 'payout-reconciliation' => $paidOut, 'ending-balance' => $waiting], $currency, $zone, [
            'balance-summary' => $summary = self::summary($all, $activity, $payouts, $from, $until),
        ]);

        return $file ?? $told.self::filters($seller, $from, $until, $zone, $currency, $currencies, false)
            .self::table($seller, 'Balance summary', 'balance-summary', self::rows($summary, $currency))
            .self::table($seller, 'Payout reconciliation', 'payout-reconciliation', $this->categories($paidOut, $currency))
            .self::table($seller, 'Ending balance reconciliation', 'ending-balance', $this->categories($waiting, $currency));
    }

    /** @return list<Record> The balance for payments only, the oldest first. */
    private function transactions(Seller $seller): array
    {
        $all = array_values(array_filter($this->library->records('balance_transaction', $seller->account->id), fn (Record $one): bool => $one->text('balance_type') === Balance::PAYMENTS));
        usort($all, fn (Record $a, Record $b): int => [$a->created, $a->madeAt] <=> [$b->created, $b->madeAt]);

        return $all;
    }

    private static function isPayout(Record $transaction): bool
    {
        return in_array($transaction->text('reporting_category'), self::PAYOUTS, true);
    }

    /** @param  array<array-key, Record>  $of */
    private static function sum(array $of, string $what): int
    {
        return array_sum(array_map(fn (Record $one): int => $one->number($what), $of));
    }

    /**
     * @param  array<array-key, Record>  $all
     * @param  array<array-key, Record>  $activity
     * @param  array<array-key, Record>  $payouts
     * @return array<string, int>
     */
    private static function summary(array $all, array $activity, array $payouts, int $from, int $until): array
    {
        return [
            'Starting balance' => self::sum(array_filter($all, fn (Record $one): bool => $one->created < $from), 'net'),
            'Activity' => self::sum($activity, 'net'),
            'Payouts' => self::sum($payouts, 'net'),
            'Ending balance' => self::sum(array_filter($all, fn (Record $one): bool => $one->created < $until), 'net'),
        ];
    }

    /** @param  array<string, int>  $sums */
    private static function rows(array $sums, string $currency): string
    {
        $written = '';
        foreach ($sums as $name => $sum) {
            $written .= Html::row($name, Html::money($sum, $currency), $name === 'Ending balance');
        }

        return "<dl>{$written}</dl>";
    }

    /**
     * @param  array<array-key, Record>  $of
     * @return array<string, list<Record>>
     */
    private static function grouped(array $of): array
    {
        $groups = [];
        foreach ($of as $one) {
            $groups[self::GROUPS[$one->text('reporting_category') ?? ''] ?? 'Other adjustments'][] = $one;
        }

        return array_filter(array_replace(['Charges' => [], 'Refunds' => [], 'Disputes' => [], 'Other adjustments' => [], 'Fees' => []], $groups));
    }

    /** @param  array<array-key, Record>  $of */
    private function categories(array $of, string $currency): string
    {
        if ($of === []) {
            return '<p>'.Html::in('There is nothing in this period.').'</p>';
        }
        $written = '';
        foreach (self::grouped($of) + ['Total' => $of] as $name => $some) {
            $written .= Html::row(Words::in($name).' ('.count($some).')', Words::in('{amount}, fees {fees}, net {net}', array_combine(['amount', 'fees', 'net'], array_map(fn (string $what): string => Html::money(self::sum($some, $what), $currency), ['amount', 'fee', 'net']))), $name === 'Total');
        }

        return "<dl>{$written}</dl>";
    }

    /** @return array{int, int, string} The first moment, the one after the last, and the time zone in which the days begin. */
    private function range(Seller $seller): array
    {
        $zone = in_array($seller->told('zone'), DateTimeZone::listIdentifiers(), true) ? $seller->told('zone') : 'UTC';
        $day = function (string $text) use ($zone): ?int {
            $day = preg_match('/^\d{4}-\d\d-\d\d$/D', $text) === 1 ? DateTimeImmutable::createFromFormat('!Y-m-d', $text, new DateTimeZone($zone)) : false;

            return $day === false ? null : $day->getTimestamp();
        };
        $today = (int) $day((new DateTimeImmutable('@'.Clock::now()))->setTimezone(new DateTimeZone($zone))->format('Y-m-d'));
        $last = $day($seller->told('until')) ?? $today;

        return [$day($seller->told('from')) ?? $last - 29 * self::DAY, $last + self::DAY, $zone];
    }

    /**
     * @param  list<Record>  $all
     * @return array{string, list<string>}
     */
    private static function currency(Seller $seller, array $all): array
    {
        $default = strtolower(Html::text($seller->account->values, 'default_currency')) ?: 'usd';
        $currencies = array_values(array_unique([$default, ...array_map(fn (Record $one): string => (string) $one->text('currency'), $all)]));

        return [in_array($seller->told('currency'), $currencies, true) ? $seller->told('currency') : $default, $currencies];
    }

    /** @param  list<string>  $currencies */
    private static function filters(Seller $seller, int $from, int $until, string $zone, string $currency, array $currencies, bool $hasZone): string
    {
        $day = fn (int $time): string => (new DateTimeImmutable("@{$time}"))->setTimezone(new DateTimeZone($zone))->format('Y-m-d');
        $zones = DateTimeZone::listIdentifiers();

        return '<form method="get" class="filters">'.Html::hidden(array_diff_key($seller->query, array_flip(['from', 'until', 'currency', 'zone', 'file'])))
            .Html::field('From', 'from', $day($from), ['type' => 'date']).Html::field('Until', 'until', $day($until - 1), ['type' => 'date'])
            .Html::select('Currency', 'currency', array_combine($currencies, array_map(strtoupper(...), $currencies)), $currency)
            .($hasZone ? Html::select('Time zone', 'zone', array_combine($zones, $zones), $zone) : '').'<button>'.Html::in('Show').'</button></form>';
    }

    private static function table(Seller $seller, string $title, string $name, string $body): string
    {
        return '<div class="box"><h2>'.Html::in($title)."</h2>{$body}<p class=\"soft\">".$seller->link('Download the summary (CSV)', 'file', "{$name}-summary").' &middot; '.$seller->link('Download every transaction (CSV)', 'file', "{$name}-itemized").'</p></div>';
    }

    /**
     * What a link to a file gives, or null for the page.
     *
     * @param  array<string, array<array-key, Record>>  $parts
     * @param  array<string, array<string, int>>  $sums  The parts with a summary of their own.
     */
    private function file(Seller $seller, array $parts, string $currency, string $zone, array $sums): ?Answer
    {
        if (preg_match('/^([a-z-]+)-(summary|itemized)$/D', $seller->told('file'), $match) !== 1 || ! isset($parts[$match[1]])) {
            return null;
        }
        [, $name, $kind] = $match;
        $at = fn (int $time): string => (new DateTimeImmutable("@{$time}"))->setTimezone(new DateTimeZone($zone))->format('Y-m-d H:i:s');
        $money = fn (int $amount): string => number_format($amount / 10 ** ChargeLimits::places($currency), ChargeLimits::places($currency), '.', '');
        if ($kind === 'itemized') {
            $rows = [['balance_transaction_id', 'created', 'available_on', 'currency', 'gross', 'fee', 'net', 'reporting_category', 'source_id', 'description', 'automatic_payout_id']];
            foreach ($parts[$name] as $one) {
                $rows[] = [$one->id, $at($one->created), $at($one->number('available_on')), $currency, $money($one->number('amount')), $money($one->number('fee')), $money($one->number('net')), $one->text('reporting_category') ?? '', $one->text('source') ?? '', $one->text('description') ?? '', $one->text('payout') ?? ''];
            }
        } elseif (isset($sums[$name])) {
            $rows = [['category', 'currency', 'net_amount']];
            foreach ($sums[$name] as $what => $sum) {
                $rows[] = [str_replace(' ', '_', strtolower($what)), $currency, $money($sum)];
            }
        } else {
            $rows = [['reporting_category', 'currency', 'count', 'gross', 'fee', 'net']];
            $groups = [];
            foreach ($parts[$name] as $one) {
                $groups[$one->text('reporting_category') ?? ''][] = $one;
            }
            foreach ($groups + ['total' => $parts[$name]] as $what => $some) {
                $rows[] = [$what, $currency, (string) count($some), $money(self::sum($some, 'amount')), $money(self::sum($some, 'fee')), $money(self::sum($some, 'net'))];
            }
        }
        $lines = array_map(fn (array $row): string => implode(',', array_map(fn (string $cell): string => strpbrk($cell, ",\"\r\n") === false ? $cell : '"'.str_replace('"', '""', $cell).'"', $row)), $rows);

        return new Answer(200, implode("\n", $lines)."\n", [
            'Content-Type' => 'text/csv; charset=utf-8', 'Content-Disposition' => "attachment; filename=\"{$name}-{$kind}.csv\"", 'Cache-Control' => 'no-store', 'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * Gross volume is what customers paid. Net volume is less the refunds, disputes and fees.
     *
     * @link https://docs.stripe.com/connect/supported-embedded-components/reporting-chart#render-the-component
     */
    private function chart(Seller $seller): string
    {
        $report = $seller->told('ReportName');
        if (! in_array($report, ['net_volume', 'gross_volume'], true)) {
            $problem = 'The chart needs setReportName() with net_volume or gross_volume.';

            return Seller::tell(['error' => $problem]).Html::problem($problem);
        }
        $title = $report === 'net_volume' ? 'Net volume' : 'Gross volume';
        $currency = strtolower(Html::text($seller->account->values, 'default_currency')) ?: 'usd';
        $values = [];
        foreach ($this->transactions($seller) as $one) {
            $amount = match (true) {
                $report === 'gross_volume' => $one->text('reporting_category') === 'charge' ? $one->number('amount') : null,
                isset(self::GROUPS[$one->text('reporting_category') ?? '']) => $one->number('net'),
                default => null,
            };
            $own = (string) $one->text('currency');
            $rate = $own === $currency ? '1' : $this->rates->find($own, $currency);
            if ($amount !== null && $rate !== null) {
                $values[] = [$one->created, ExchangeRates::exchange($amount, $rate, ChargeLimits::places($own), ChargeLimits::places($currency))];
            }
        }
        $moment = fn (string $setting): ?int => ($time = strtotime($seller->told($setting))) === false ? null : $time;
        [$start, $end] = [$moment('IntervalStart'), $moment('IntervalEnd')];
        $values = array_values(array_filter($values, fn (array $one): bool => $one[0] >= ($start ?? 0) && $one[0] < ($end === null ? PHP_INT_MAX : intdiv($end, self::DAY) * self::DAY + self::DAY)));
        if ($values === []) {
            return Seller::list($title, '', 'There are no payments in this period yet.');
        }
        [$first, $last] = [max($start ?? 0, $values[0][0]), $values[count($values) - 1][0]];
        $days = intdiv($last - $first, self::DAY) + 1;
        $type = $seller->told('IntervalType');
        $type = in_array($type, ['day', 'week', 'month'], true) ? $type : ($days <= 31 ? 'day' : ($days <= 183 ? 'week' : 'month'));
        $type = $type === 'day' && $days > self::MOST_BARS ? 'week' : $type;
        $type = $type === 'week' && $days > 7 * self::MOST_BARS ? 'month' : $type;
        $sums = [];
        for ($time = self::begin($first, $type); $time <= $last; $time = self::begin($type === 'month' ? $time + 32 * self::DAY : $time + ($type === 'week' ? 7 : 1) * self::DAY, $type)) {
            $sums[$time] = 0;
        }
        foreach ($values as [$time, $amount]) {
            $sums[self::begin($time, $type)] = ($sums[self::begin($time, $type)] ?? 0) + $amount;
        }

        return '<div class="box"><h2>'.Html::in($title).'</h2><p class="big">'.Html::e(Html::money(array_sum($sums), $currency)).'</p>'.self::bars($sums, $currency, $type, $title, max(200, (int) $seller->told('Height'))).'</div>';
    }

    /** The first moment of the day, week or month in UTC. */
    private static function begin(int $time, string $type): int
    {
        $day = intdiv($time, self::DAY) * self::DAY;

        return match ($type) {
            'week' => $day - ((int) gmdate('N', $day) - 1) * self::DAY,
            'month' => $day - ((int) gmdate('j', $day) - 1) * self::DAY,
            default => $day,
        };
    }

    /**
     * Bars above and below zero, and the same numbers as a list.
     *
     * @param  non-empty-array<int, int>  $sums
     */
    private static function bars(array $sums, string $currency, string $type, string $title, int $height): string
    {
        [$most, $least] = [max(0, ...$sums), min(0, ...$sums)];
        $all = max(1, $most - $least);
        $above = round($most / $all * 100, 2);
        $bars = $rows = '';
        foreach ($sums as $time => $sum) {
            $name = match ($type) {
                'month' => Words::month($time),
                'week' => Words::in('Week of {date}', ['date' => Words::day(gmdate('j F Y', $time))]),
                default => Words::day(gmdate('j F Y', $time)),
            };
            $size = round(abs($sum) / $all * 100, 2);
            $gap = $sum < 0 ? $above : $above - $size;
            $bars .= '<div title="'.Html::e("{$name}: ".Html::money($sum, $currency)).'">'."<b style=\"height:{$gap}%\"></b>".($sum === 0 ? '' : '<i class="'.($sum < 0 ? 'down' : 'up')."\" style=\"height:{$size}%\"></i>").'</div>';
            $rows .= Html::row($name, Html::money($sum, $currency));
        }
        $room = max(80, $height - 180);

        return '<div class="chart"><div><span>'.Html::e(Html::money($most, $currency)).'</span><span>'.Html::e(Html::money($least, $currency)).'</span></div><div class="bars" role="img" aria-label="'.Html::in($title).'. '.Html::in('Bar chart. The numbers are in the list below.')."\" style=\"height:{$room}px\">{$bars}</div></div>"
            .'<p class="soft">'.Html::in('{start} to {end}', ['start' => Words::day(gmdate('j F Y', (int) array_key_first($sums))), 'end' => Words::day(gmdate('j F Y', (int) array_key_last($sums)))]).'</p><details><summary>'.Html::in('Numbers')."</summary><dl>{$rows}</dl></details>";
    }

    /** Stripe writes a bill for its fees once the month is over. */
    private function documents(Seller $seller): string|Answer
    {
        $months = [];
        foreach ($this->transactions($seller) as $one) {
            $fee = $one->text('reporting_category') === 'fee' ? -$one->number('amount') : 0;
            foreach ($one->map('fee_details') as $detail) {
                $fee += Html::text($detail, 'type') === 'stripe_fee' ? Html::number($detail, 'amount') : 0;
            }
            $month = gmdate('Y-m', $one->created);
            if ($fee !== 0 && $month < gmdate('Y-m', Clock::now())) {
                $months[$month][(string) $one->text('currency')] = ($months[$month][(string) $one->text('currency')] ?? 0) + $fee;
            }
        }
        krsort($months);
        $file = $seller->told('file');
        if (isset($months[$file])) {
            $pdf = (new Pdf)->row(Words::in('Tax invoice for {month}', ['month' => Words::month((int) strtotime("{$file}-01 UTC"))]), size: 20, isBold: true)->row(Words::in('Made by stripe-fake for a test. This is no real invoice.'), size: 9)->space()
                ->row(Words::in('Business').': '.(Html::text($seller->account->values, 'business_profile.name') ?: $seller->account->id))->space();
            foreach ($months[$file] as $currency => $fee) {
                $pdf->row(Words::in('Stripe processing fees'), Html::money($fee, $currency));
            }

            return $pdf->answer("Tax-invoice-{$file}");
        }
        $written = '';
        foreach ($months as $month => $fees) {
            $written .= '<li><div class="row"><span>'.$seller->link(Words::in('Tax invoice for {month}', ['month' => Words::month((int) strtotime("{$month}-01 UTC"))]), 'file', $month).'</span><span>'.Html::e(implode(', ', array_map(fn (string $currency): string => Html::money($fees[$currency], $currency), array_keys($fees)))).'</span></div></li>';
        }

        return Seller::list('Documents', $written, 'There are no documents yet. A tax invoice for the fees of Stripe comes when a month is over.');
    }
}
