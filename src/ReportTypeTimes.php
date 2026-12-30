<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * What Stripe has for one type of financial report.
 *
 * @link https://docs.stripe.com/api/reporting/report_type/object
 */
final readonly class ReportTypeTimes
{
    /** @internal */
    public function __construct(private Reports $reports, private Events $events, private string $type) {}

    /**
     * Stripe has data from one moment until another. A report about more than that is refused.
     *
     * @param  int  $from  A Unix timestamp.
     * @param  int|null  $until  A Unix timestamp. The end of the last whole hour when null.
     */
    public function hasData(int $from, ?int $until = null): WebhookEvent
    {
        $this->reports->setData($this->type, $from, $until);

        return $this->events->last('reporting.report_type.updated');
    }
}
