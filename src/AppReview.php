<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use JonoBuilds\StripeFake\Exceptions\StripeFakeException;

/**
 * What Stripe decides about a version of an app for your readers. Stripe tells you in the Dashboard and by email, and sends no event.
 *
 * @link https://docs.stripe.com/terminal/features/apps-on-devices/app-review
 */
final readonly class AppReview
{
    /** @internal */
    public function __construct(private Record $version) {}

    /** The version can be in a deploy plan from now on. */
    public function approves(): void
    {
        $this->decide('approved');
    }

    public function rejects(): void
    {
        $this->decide('rejected');
    }

    private function decide(string $status): void
    {
        if ($this->version->text('status') !== 'awaiting_review') {
            throw new StripeFakeException("Stripe is not reviewing {$this->version->id}, because its status is {$this->version->text('status')}.");
        }
        $this->version->values['status'] = $status;
    }
}
