<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use JonoBuilds\StripeFake\Exceptions\StripeFakeException;

/**
 * What becomes of a financial report that your application asked for.
 *
 * Each method returns the event that Stripe sends about it.
 *
 * @link https://docs.stripe.com/reports/api
 */
final readonly class ReportRunTimes
{
    /** @internal */
    public function __construct(private Reports $reports, private Events $events, private Record $run) {}

    /**
     * The report is ready. Read what is in its file with StripeFake::fileContent().
     *
     * @param  string|null  $csv  What is in it. Without one, reports about the balance and payouts tell what happened in the test, and others are empty.
     */
    public function succeeds(?string $csv = null): WebhookEvent
    {
        $this->ensureIsPending();
        $this->reports->finish($this->run, $csv);

        return $this->events->last('reporting.report_run.succeeded');
    }

    public function fails(string $message = 'The report could not be made.'): WebhookEvent
    {
        $this->ensureIsPending();
        $this->reports->fail($this->run, $message);

        return $this->events->last('reporting.report_run.failed');
    }

    private function ensureIsPending(): void
    {
        $status = $this->run->text('status');
        if ($status !== 'pending') {
            throw new StripeFakeException("The report run {$this->run->id} is over: its status is {$status}.");
        }
    }
}
