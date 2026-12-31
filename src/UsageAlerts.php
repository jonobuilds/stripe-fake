<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * Tells once per customer that enough of a meter was used. "Alerts don't work with test clocks."
 *
 * @internal
 *
 * @link https://docs.stripe.com/billing/subscriptions/usage-based/alerts
 */
final class UsageAlerts
{
    /** @var array<string, true> By alert and customer. */
    private array $told = [];

    public function __construct(private readonly Library $library, private readonly Events $events) {}

    /** @param  int  $used  All that the customer has used, also before the alert was there. */
    public function check(Record $meter, string $customer, int $used): void
    {
        $known = $this->library->find('customer', $customer, $meter->account);
        if (! $known instanceof Customer || $known->clock !== null) {
            return;
        }
        foreach ($this->library->records('billing.alert', $meter->account) as $alert) {
            $threshold = $alert->map('usage_threshold');
            $filters = is_array($threshold['filters'] ?? null) ? array_column($threshold['filters'], 'customer') : [];
            $isMeant = $alert->text('status') === 'active' && ($threshold['meter'] ?? null) === $meter->id && ($filters === [] || in_array($customer, $filters, true));
            if (! $isMeant || $used < ($threshold['gte'] ?? 0) || isset($this->told["{$alert->id} {$customer}"])) {
                continue;
            }
            $this->told["{$alert->id} {$customer}"] = true;
            $this->events->describe('billing.alert.triggered', [
                'object' => 'billing.alert_triggered', 'alert' => $alert->toArray($this->events->version()), 'created' => Clock::now(), 'customer' => $customer, 'livemode' => false, 'value' => $used,
            ], null, $meter->account);
        }
    }
}
