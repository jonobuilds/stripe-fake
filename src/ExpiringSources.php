<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * A card that a customer has as a source expires at the end of a month, and Stripe says so at its start. It does not for payment methods.
 *
 * @internal
 *
 * @link https://docs.stripe.com/api/events/types#event_types-customer.source.expiring
 */
final readonly class ExpiringSources implements Deadlines
{
    public function __construct(private Vault $vault, private Events $events) {}

    public function deadlines(): array
    {
        $all = [];
        foreach ($this->vault->accounts() as $account) {
            foreach ($this->vault->cards($account) as $method) {
                $source = $method->source;
                $month = sprintf('%04d-%02d', $method->expiryYear, $method->expiryMonth);
                $start = (int) strtotime("{$month}-01 UTC");
                if ($source === null || $source->isBankAccount() || $method->customer === null || $method->isDetached || $source->announced === $month || $start <= $method->created) {
                    continue;
                }
                if ($this->vault->customer($method->customer, $account)?->clock !== null) {
                    continue; // Their time is another one.
                }
                $all[] = [$start, function () use ($source, $month): void {
                    $source->announced = $month;
                    $this->events->record('customer.source.expiring', $source);
                }];
            }
        }

        return $all;
    }
}
