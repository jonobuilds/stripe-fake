<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use JonoBuilds\StripeFake\Exceptions\StripeFakeException;

/**
 * What Stripe finds out about a person or a company that has cards of your application. Get one with StripeFake::issuedCardholder().
 *
 * While something is wrong, all their cards are declined with the reason cardholder_verification_required.
 *
 * @link https://docs.stripe.com/api/issuing/cardholders/object#issuing_cardholder_object-requirements
 */
final readonly class IssuedCardholderTimes
{
    private const FIELDS = [
        'company.tax_id', 'individual.card_issuing.user_terms_acceptance.date', 'individual.card_issuing.user_terms_acceptance.ip', 'individual.dob.day', 'individual.dob.month',
        'individual.dob.year', 'individual.first_name', 'individual.last_name', 'individual.verification.document',
    ];

    /** @internal */
    public function __construct(private Issuing $issuing, private Record $holder) {}

    /**
     * Stripe needs more information. An update of the cardholder with all of it ends that.
     *
     * @param  string  ...$fields  As in requirements.past_due, such as individual.verification.document.
     */
    public function needs(string ...$fields): WebhookEvent
    {
        $unknown = array_diff($fields, self::FIELDS);
        if ($fields === [] || $unknown !== []) {
            throw new StripeFakeException(($fields === [] ? 'Name what Stripe needs.' : 'Stripe never asks for '.implode(', ', $unknown).'.').' It can ask for: '.implode(', ', self::FIELDS).'.');
        }

        return $this->issuing->require($this->holder, 'requirements.past_due', array_values($fields));
    }

    /** Stripe looks at the cardholder by hand. */
    public function isUnderReview(): WebhookEvent
    {
        return $this->issuing->require($this->holder, 'under_review', []);
    }

    /**
     * The cardholder may be on a list of people that nobody may do business with.
     *
     * @param  bool  $isRejected  Whether Stripe is sure, which cannot be undone.
     */
    public function isListed(bool $isRejected = false): WebhookEvent
    {
        return $this->issuing->require($this->holder, $isRejected ? 'rejected.listed' : 'listed', []);
    }

    /** Nothing is wrong, or not any more. */
    public function isCleared(): WebhookEvent
    {
        if (($this->holder->map('requirements')['disabled_reason'] ?? null) === null) {
            throw new StripeFakeException("Stripe wants nothing from the cardholder {$this->holder->id}.");
        }

        return $this->issuing->require($this->holder, null, []);
    }
}
