<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Tests\Contract;

use Closure;
use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\Tests\Version;
use Stripe\Reporting\ReportRun;

/** Financial Connections, as far as an application can take it without a person on Stripe's page. Reports too. */
final class BankConnectionStories
{
    /** @return array<string, Closure(Story): void> */
    public static function all(): array
    {
        return [
            'ask for a bank account' => function (Story $story): void {
                $sessions = $story->stripe->financialConnections->sessions;
                $accounts = $story->stripe->financialConnections->accounts;
                $customer = $story->customer(null);
                $country = fn (string $country): array => Version::isBefore('2026-09-30.endive') ? ['countries' => [$country]] : ['country' => $country];
                $ask = fn (array $params = []) => fn () => $sessions->create($params + ['account_holder' => ['type' => 'customer', 'customer' => $customer], 'permissions' => ['transactions', 'payment_method', 'ownership']]);
                $session = $story->tell('create', $ask(['prefetch' => ['transactions', 'ownership'], 'filters' => $country('US')]));
                $story->tell('see it', fn () => $sessions->retrieve($session->id));
                $story->tell('its accounts', fn () => $accounts->all(['session' => $session->id]));
                $story->tell('accounts of the customer', fn () => $accounts->all(['account_holder' => ['customer' => $customer]]));
                $story->tell('prefetch without permission', $ask(['prefetch' => ['balances']]));
                $story->tell('another country', $ask(['filters' => $country('GB')]));
                $story->tell('unknown customer', $ask(['account_holder' => ['type' => 'customer', 'customer' => 'cus_nope']]));
                $story->tell('no customer', $ask(['account_holder' => ['type' => 'customer']]));
                $story->tell('no permissions', fn () => $sessions->create(['account_holder' => ['type' => 'customer', 'customer' => $customer]]));
                $story->tell('unknown session', fn () => $sessions->retrieve('fcsess_nope'));
                $story->tell('unknown account', fn () => $accounts->retrieve('fca_nope'));
                $story->tell('accounts of an unknown session', fn () => $accounts->all(['session' => 'fcsess_nope']));
            },
            'ask for a report' => function (Story $story): void {
                $runs = $story->stripe->reporting->reportRuns;
                $day = intdiv(time(), 86400) * 86400 - 2 * 86400;
                $run = $runs->create(['report_type' => 'balance.summary.1', 'parameters' => ['interval_start' => $day, 'interval_end' => $day + 86400, 'columns' => ['category', 'net_amount']]]);
                $story->soon(fn () => $runs->retrieve($run->id), fn (ReportRun $run): bool => $run->status !== 'pending');
                $story->inTheFake(fn (StripeFake $fake) => $fake->reportRun($run->id)->succeeds());
                $story->tell('ready', fn () => $runs->retrieve($run->id));
                $story->tell('unknown type', fn () => $runs->create(['report_type' => 'nope']));
                $story->tell('no interval', fn () => $runs->create(['report_type' => 'balance.summary.1']));
                $story->tell('no start', fn () => $runs->create(['report_type' => 'balance.summary.1', 'parameters' => ['interval_end' => $day]]));
                $story->tell('long ago', fn () => $runs->create(['report_type' => 'balance.summary.1', 'parameters' => ['interval_start' => 1, 'interval_end' => $day]]));
                $story->tell('a start that it does not take', fn () => $runs->create(['report_type' => 'payout_reconciliation.by_id.summary.1', 'parameters' => ['interval_start' => $day]]));
                $story->tell('unknown payout', fn () => $runs->create(['report_type' => 'payout_reconciliation.by_id.summary.1', 'parameters' => ['payout' => 'po_nope']]));
                $story->tell('unknown run', fn () => $runs->retrieve('frr_nope'));
                $story->tell('unknown type to see', fn () => $story->stripe->reporting->reportTypes->retrieve('nope'));
            },
        ];
    }
}
