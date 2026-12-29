<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * What Stripe finds out for an account evaluation that you asked for.
 *
 * @link https://docs.stripe.com/api/v2/signals/account-evaluations
 */
final readonly class AccountEvaluationTimes
{
    /** @internal */
    public function __construct(private Signals $signals, public string $id) {}

    /**
     * One of the signals is ready. After the last one Stripe sends v2.signals.account_evaluation.complete.
     *
     * @param  string  $signal  One that you asked for, such as user_multi_accounting.
     * @param  string  $risk  low, normal, elevated, highest or unknown.
     * @param  float|null  $score  Between 0 and 100. Stripe leaves it out for some accounts, and always for fraudulent_website.
     */
    public function finds(string $signal, string $risk, ?float $score = null): void
    {
        $this->signals->answer($this->signals->named($this->id), $signal, $risk, $score);
    }
}
