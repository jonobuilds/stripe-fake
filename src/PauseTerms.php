<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * What a pause of a subscription bills and gives back.
 *
 * @internal
 *
 * @link https://docs.stripe.com/api/subscriptions/pause
 */
final readonly class PauseTerms
{
    /**
     * @param  bool  $billsUsage  Whether what was used until then is billed.
     * @param  string  $unusedFrom  From when the time that was paid for is given back: pause_at, item_current_period_start or none.
     * @param  bool  $isInvoiced  Whether that makes an invoice at once. Otherwise it waits for the next one.
     */
    public function __construct(public bool $billsUsage = true, public string $unusedFrom = 'pause_at', public bool $isInvoiced = false) {}

    /** @param  array<array-key, mixed>  $given  The settings of a request or of an entry in a schedule. */
    public static function of(array $given): self
    {
        $bill = is_array($given['bill_for'] ?? null) ? $given['bill_for'] : [];
        $type = fn (string $name): string => is_array($bill[$name] ?? null) && is_string($bill[$name]['type'] ?? null) ? $bill[$name]['type'] : 'pause_at';

        return new self($type('outstanding_usage_through') !== 'none', $type('unused_time_from') === 'now' ? 'pause_at' : $type('unused_time_from'), ($given['invoicing_behavior'] ?? null) === 'invoice');
    }
}
