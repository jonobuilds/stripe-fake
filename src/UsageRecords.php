<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;

/**
 * Usage that an application reports for a subscription item. Newer API versions have meters instead.
 *
 * Checked in Stripe test mode on 2026-12-28.
 *
 * @internal
 *
 * @link https://docs.stripe.com/billing/subscriptions/usage-based-legacy/recording-usage
 */
final readonly class UsageRecords implements Endpoints
{
    private const PATH = '/v1/subscription_items/{id}';

    public function __construct(private Library $library, private Billing $billing, private Usage $usage) {}

    /** @return array<string, Closure(RecordedRequest, ApiVersion, string, string): Response> */
    public function routes(): array
    {
        return [
            'POST '.self::PATH.'/usage_records' => $this->report(...),
            'GET '.self::PATH.'/usage_record_summaries' => $this->summaries(...),
        ];
    }

    private function report(RecordedRequest $request, ApiVersion $version, string $id): Response
    {
        $given = Input::read($request, $version, 'POST '.self::PATH.'/usage_records');
        [$subscription, $item] = $this->find($id, $request);
        if (! $item->isMetered()) {
            throw StripeError::rule("The price of {$id} is not billed by usage.");
        }
        $quantity = is_int($given['quantity'] ?? null) ? $given['quantity'] : 0;
        $time = $given['timestamp'] ?? 'now';
        $time = is_numeric($time) ? (int) $time : $subscription->now();
        if ($time > $subscription->now() + 300) {
            throw StripeError::rule('The timestamp cannot be in the future.', 'timestamp');
        }
        ($given['action'] ?? 'increment') === 'set' ? $this->usage->set($item, $quantity, $time) : $this->usage->add($item, $quantity, $time);

        $report = $this->library->add(new Record('usage_record', Id::make('mbur'), $request->account(), ['quantity' => (int) $this->usage->at($item, $time), 'subscription_item' => $id, 'timestamp' => $time]));

        return new Response(200, Specification::complete('usage_record', ['id' => $report->id, 'object' => 'usage_record'] + $report->values, $version));
    }

    private function summaries(RecordedRequest $request, ApiVersion $version, string $id): Response
    {
        Input::read($request, $version, 'GET '.self::PATH.'/usage_record_summaries');
        [$subscription, $item] = $this->find($id, $request);
        $summary = new Record('usage_record_summary', Id::make('sis'), $request->account(), [
            'invoice' => null,
            'period' => ['start' => $subscription->periodStart, 'end' => null],
            'subscription_item' => $id,
            'total_usage' => $this->usage->total($item, $subscription->periodStart, $subscription->periodEnd),
        ]);

        return new Response(200, ['object' => 'list', 'data' => [$summary->toArray($version)], 'has_more' => false, 'url' => $request->path]);
    }

    /** @return array{Subscription, SubscriptionItem} */
    private function find(string $id, RecordedRequest $request): array
    {
        foreach ($this->billing->subscriptions($request->account()) as $subscription) {
            foreach ($subscription->items as $item) {
                if ($item->id === $id) {
                    return [$subscription, $item];
                }
            }
        }

        throw StripeError::noSuchSubscriptionItem($id);
    }
}
