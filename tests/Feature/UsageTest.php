<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\Tests\Version;

beforeEach(function () {
    $this->fake = StripeFake::install();
});

// https://docs.stripe.com/billing/subscriptions/usage-based Checked in Stripe test mode on 2026-12-28.
describe('meters', function () {
    it('bills what a customer has used when the period ends', function () {
        [$id] = metered(['meter' => meter()->id]);
        $subscription = stripe()->subscriptions->retrieve($id);

        // The classic billing mode begins with a line of 0. Checked in Stripe test mode on 2026-12-28.
        expect($subscription->latest_invoice === null)->toBe(! Version::isBefore('2025-09-30.clover'));

        used($subscription->customer, 25);
        used($subscription->customer, 7);
        $this->fake->subscription($id)->renews();

        expect(stripe()->invoices->all(['subscription' => $id])->data[0]->total)->toBe(320)
            ->and(stripe()->invoices->all(['subscription' => $id])->data[0]->status)->toBe('paid');
    });

    it('counts by the formula of the meter', function (string $formula, int $total) {
        [$id] = metered(['meter' => meter($formula)->id]);
        $customer = stripe()->subscriptions->retrieve($id)->customer;
        used($customer, 25);
        used($customer, 7);
        $this->fake->subscription($id)->renews();

        expect(stripe()->invoices->all(['subscription' => $id])->data[0]->total)->toBe($total);
    })->with(['sum' => ['sum', 320], 'count' => ['count', 20]] + (Version::isBefore('2025-03-31.basil') ? [] : ['last' => ['last', 70]]));

    it('takes back what was sent by mistake', function () {
        $meter = meter();
        $customer = customer();
        used($customer, 25);
        used($customer, 7, ['identifier' => 'call_1']);
        $sum = fn (): float => stripe()->billing->meters->allEventSummaries($meter->id, ['customer' => $customer, 'start_time' => intdiv(time(), 60) * 60 - 60, 'end_time' => intdiv(time(), 60) * 60 + 60])->data[0]->aggregated_value;

        expect($sum())->toEqual(32);

        stripe()->billing->meterEventAdjustments->create(['event_name' => 'calls', 'type' => 'cancel', 'cancel' => ['identifier' => 'call_1']]);

        expect($sum())->toEqual(25);
    });

    // https://docs.stripe.com/api/billing/meter-event-summary/list#list_billing_meter_event_summary-value_grouping_window "If not specified, a single event summary would be returned for the specified time range."
    it('sums the whole time that is asked for, or each hour of it', function () {
        $id = meter()->id;
        $customer = customer();
        $start = intdiv(time(), HOUR) * HOUR - 5 * HOUR;
        used($customer, 25, ['timestamp' => $start + 60]);
        used($customer, 7, ['timestamp' => $start + 3 * HOUR]);
        $summaries = fn (array $more = []): array => array_map(
            fn ($one): array => [$one->start_time, $one->end_time, (int) $one->aggregated_value],
            stripe()->billing->meters->allEventSummaries($id, $more + ['customer' => $customer, 'start_time' => $start, 'end_time' => $start + 4 * HOUR])->data,
        );

        expect($summaries())->toBe([[$start, $start + 4 * HOUR, 32]])
            ->and($summaries(['value_grouping_window' => 'hour']))->toEqualCanonicalizing([[$start, $start + HOUR, 25], [$start + 3 * HOUR, $start + 4 * HOUR, 7]]);
    });

    it('refuses events that Stripe refuses', function (Closure $send) {
        meter();
        $customer = customer();
        used($customer, 1, ['identifier' => 'call_1']);

        expect(thrownBy(fn () => $send($customer))->getHttpStatus())->toBe(400);
    })->with([
        'unknown name' => [fn ($customer) => stripe()->billing->meterEvents->create(['event_name' => 'nope', 'payload' => ['stripe_customer_id' => $customer, 'value' => '1']])],
        'no value' => [fn ($customer) => stripe()->billing->meterEvents->create(['event_name' => 'calls', 'payload' => ['stripe_customer_id' => $customer]])],
        'no customer' => [fn () => stripe()->billing->meterEvents->create(['event_name' => 'calls', 'payload' => ['value' => '1']])],
        'sent twice' => [fn ($customer) => used($customer, 1, ['identifier' => 'call_1'])],
        'too old' => [fn ($customer) => used($customer, 1, ['timestamp' => time() - 40 * DAY])],
        'in the future' => [fn ($customer) => used($customer, 1, ['timestamp' => time() + DAY])],
        'the same name again' => [fn () => meter()],
    ]);

    it('takes nothing for a meter that is off', function () {
        $meter = meter();
        stripe()->billing->meters->deactivate($meter->id);

        expect(thrownBy(fn () => used(customer(), 1))->getHttpStatus())->toBe(400);

        stripe()->billing->meters->reactivate($meter->id);
        used($customer = customer(), 1);

        expect(eventTypes())->toContain('billing.meter.deactivated', 'billing.meter.reactivated');
    });

    it('needs a meter for a price that is paid by use', function () {
        expect(thrownBy(fn () => metered())->getHttpStatus())->toBe(400);
    })->skip(Version::isBefore('2025-03-31.basil'), 'It can have usage records instead.');
})->skip(! Version::has('Billing\Meter'), 'Meters are newer than this version.');

// https://docs.stripe.com/api/usage_records Checked in Stripe test mode on 2026-12-28.
describe('usage records', function () {
    it('bills the usage that was reported', function (array $recurring, int $total) {
        [$id, $item] = metered($recurring);
        stripe()->subscriptionItems->createUsageRecord($item, ['quantity' => 100]);
        stripe()->subscriptionItems->createUsageRecord($item, ['quantity' => 5, 'timestamp' => time() + 60]); // Clocks may differ a little.

        expect(stripe()->invoices->upcoming(['subscription' => $id])->total)->toBe($total);

        $this->fake->subscription($id)->renews();

        expect(stripe()->invoices->all(['subscription' => $id])->data[0]->total)->toBe($total);
    })->with(['sum' => [[], 1050], 'max' => [['aggregate_usage' => 'max'], 1000], 'last' => [['aggregate_usage' => 'last_during_period'], 50]]);

    it('replaces a record of the same moment', function () {
        [, $item] = metered();
        $time = time();
        stripe()->subscriptionItems->createUsageRecord($item, ['quantity' => 100, 'timestamp' => $time]);
        stripe()->subscriptionItems->createUsageRecord($item, ['quantity' => 5, 'timestamp' => $time, 'action' => 'set']);

        expect(stripe()->subscriptionItems->allUsageRecordSummaries($item)->data[0]->total_usage)->toBe(5);
    });

    it('refuses usage of the future, or of a price that is not metered', function () {
        [, $item] = metered();

        expect(thrownBy(fn () => stripe()->subscriptionItems->createUsageRecord($item, ['quantity' => 1, 'timestamp' => time() + DAY]))->getStripeParam())->toBe('timestamp')
            ->and(thrownBy(fn () => stripe()->subscriptionItems->createUsageRecord(subscribe()->items->data[0]->id, ['quantity' => 1]))->getHttpStatus())->toBe(400);
    });
})->skip(! Version::isBefore('2025-03-31.basil'), 'Newer versions have meters instead.');

// https://docs.stripe.com/billing/subscriptions/usage-based/billing-credits Checked in Stripe test mode on 2026-12-28.
describe('credits', function () {
    function credit(string $customer, int $amount = 1000, array $more = []): string
    {
        return stripe()->billing->creditGrants->create(['customer' => $customer, 'category' => 'paid', 'amount' => ['type' => 'monetary', 'monetary' => ['currency' => 'gbp', 'value' => $amount]], 'applicability_config' => ['scope' => ['price_type' => 'metered']], ...$more])->id;
    }

    function credits(string $customer): int
    {
        return stripe()->billing->creditBalanceSummary->retrieve(['customer' => $customer, 'filter' => ['type' => 'applicability_scope', 'applicability_scope' => ['price_type' => 'metered']]])->balances[0]->available_balance->monetary->value;
    }

    it('keeps credits until they end or are taken back', function () {
        $customer = customer();
        $first = credit($customer);
        $second = credit($customer, 500);
        credit($customer, 300, ['effective_at' => time() + DAY]);

        expect(credits($customer))->toBe(1500);

        stripe()->billing->creditGrants->expire($first);

        expect(credits($customer))->toBe(500);

        stripe()->billing->creditGrants->voidGrant($second);

        expect(credits($customer))->toBe(0)
            ->and(stripe()->billing->creditGrants->all(['customer' => $customer])->data)->toHaveCount(3)
            ->and(stripe()->billing->creditBalanceTransactions->all(['customer' => $customer])->data)->not->toBe([])
            ->and(thrownBy(fn () => credit($customer, 0))->getStripeParam())->toBe('amount[monetary][value]');
    });

    /** @return array{string, string} The subscription and its customer, who made ten calls for £1. */
    function calls(int $value = 10): array
    {
        [$id] = metered(['meter' => meter()->id]);
        $customer = stripe()->subscriptions->retrieve($id)->customer;
        used($customer, $value);

        return [$id, $customer];
    }

    /** @return list<array{string, int}> Every movement, the oldest first. */
    function movementsOf(string $customer): array
    {
        $all = array_map(function ($movement): array {
            $moved = $movement->credit ?? $movement->debit;

            return [$moved->type, $moved->amount->monetary->value];
        }, stripe()->billing->creditBalanceTransactions->all(['customer' => $customer])->data);

        return array_reverse($all);
    }

    // Checked in Stripe test mode on 2026-12-30.
    it('pays for usage, and leaves the rest for later', function (int $credit, int $total, int $left) {
        [$id, $customer] = calls();
        credit($customer, $credit);
        $this->fake->subscription($id)->renews();
        $invoice = stripe()->invoices->all(['subscription' => $id])->data[0];

        expect([$invoice->subtotal, $invoice->total, $invoice->status])->toBe([100, $total, 'paid'])
            ->and($invoice->total_pretax_credit_amounts[0]->credit_balance_transaction)->toStartWith('cbtxn_')
            ->and(credits($customer))->toBe($left)
            ->and(movementsOf($customer))->toBe([['credits_granted', $credit], ['credits_applied', 100 - $total]]);
    })->with(['some of it' => [30, 70, 0], 'all of it' => [250, 0, 150]]);

    it('uses them from the end of the period in the classic billing mode', function (string $mode, int $hours) {
        $customer = member();
        $price = stripe()->prices->create(['currency' => 'gbp', 'unit_amount' => 10, 'recurring' => ['interval' => 'month', 'usage_type' => 'metered', 'meter' => meter()->id], 'product_data' => ['name' => 'Calls']])->id;
        $id = stripe()->subscriptions->create(['customer' => $customer, 'items' => [['price' => $price]], 'billing_mode' => ['type' => $mode]])->id;
        used($customer, 10);
        credit($customer, 30);
        $this->fake->subscription($id)->renews();
        $movement = stripe()->billing->creditBalanceTransactions->all(['customer' => $customer])->data[0];

        expect($movement->created - $movement->effective_at)->toBe($hours * HOUR);
    })->with([['classic', 1], ['flexible', 0]])->skip(Version::isBefore('2025-06-30.basil'), 'It has no billing modes yet.');

    it('shows them on a preview without using them', function () {
        [$id, $customer] = calls();
        credit($customer, 30);
        $invoice = Version::isBefore('2024-06-20') ? stripe()->invoices->upcoming(['subscription' => $id]) : stripe()->invoices->createPreview(['subscription' => $id]);

        expect($invoice->total)->toBe(70)->and(credits($customer))->toBe(30)
            ->and(isset($invoice->total_pretax_credit_amounts[0]->credit_balance_transaction))->toBeFalse();
    });

    it('leaves out what does not fit', function (Closure $more) {
        [$id, $customer] = calls();
        credit($customer, 30, $more());
        $this->fake->subscription($id)->renews();

        expect(stripe()->invoices->all(['subscription' => $id])->data[0]->total)->toBe(100);
    })->with([
        'another currency' => [fn () => ['amount' => ['type' => 'monetary', 'monetary' => ['currency' => 'eur', 'value' => 30]]]],
        'begins too late' => [fn () => ['effective_at' => time() + 60 * DAY]],
        'ends too early' => [fn () => ['expires_at' => time() + DAY]],
    ]);

    it('takes a lower priority number first, and then what ends first', function () {
        [$id, $customer] = calls();
        $last = credit($customer, 100, ['priority' => 90]);
        $second = credit($customer, 60);
        $first = credit($customer, 60, ['expires_at' => time() + 90 * DAY]);
        $this->fake->subscription($id)->renews();
        $used = fn (string $grant): int => array_sum(array_map(fn ($movement): int => $movement->debit?->amount->monetary->value ?? 0, stripe()->billing->creditBalanceTransactions->all(['customer' => $customer, 'credit_grant' => $grant])->data));

        expect([$used($first), $used($second), $used($last)])->toBe([60, 40, 0]);
    })->skip(Version::isBefore('2025-02-24.acacia'), 'A grant has no priority yet.');

    it('gives them back when the invoice becomes void', function () {
        [$id, $customer] = calls();
        stripe()->subscriptions->update($id, ['collection_method' => 'send_invoice', 'days_until_due' => 30]);
        $grant = credit($customer, 30);
        $this->fake->subscription($id)->renews();
        expect(credits($customer))->toBe(0)
            ->and(thrownBy(fn () => stripe()->billing->creditGrants->voidGrant($grant))->getStripeCode())->toBe('credit_grant_applied_void');

        stripe()->invoices->voidInvoice(stripe()->invoices->all(['subscription' => $id])->data[0]->id);

        expect(credits($customer))->toBe(30)->and(array_column(movementsOf($customer), 0))->toBe(['credits_granted', 'credits_applied', 'credits_application_invoice_voided']);
    });

    it('takes them off a credit note too', function () {
        [$id, $customer] = calls();
        credit($customer, 30);
        $this->fake->subscription($id)->renews();
        $invoice = stripe()->invoices->all(['subscription' => $id])->data[0];
        $note = stripe()->creditNotes->create(['invoice' => $invoice->id, 'refund_amount' => 35, 'lines' => [['type' => 'invoice_line_item', 'invoice_line_item' => $invoice->lines->data[0]->id, 'quantity' => 5]]]);

        expect([$note->lines->data[0]->amount, $note->subtotal, $note->total])->toBe([50, 35, 35])->and(credits($customer))->toBe(0);
    });

    it('grants what begins later when that time comes', function () {
        $customer = customer();
        credit($customer, 30, ['effective_at' => time() + 5 * DAY]);
        expect(movementsOf($customer))->toBe([]);

        $this->fake->timePasses('6 days');

        expect(movementsOf($customer))->toBe([['credits_granted', 30]])->and(credits($customer))->toBe(30);
    });
})->skip(! Version::has('Billing\CreditGrant'), 'Credits are newer than this version.');
