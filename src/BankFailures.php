<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use JonoBuilds\StripeFake\Exceptions\StripeFakeException;

/**
 * Why a bank sends money back.
 *
 * @internal
 *
 * @link https://docs.stripe.com/api/payouts/failures
 */
final class BankFailures
{
    private const MESSAGES = [
        'account_closed' => 'The bank account has been closed.',
        'account_frozen' => 'The bank account has been frozen.',
        'bank_account_restricted' => 'The bank account has restrictions on either the type, or the number, of payouts allowed.',
        'bank_ownership_changed' => 'The destination bank account is no longer valid because its branch has changed ownership.',
        'could_not_process' => 'The bank could not process this payout.',
        'debit_not_authorized' => 'Debit transactions are not approved on the bank account.',
        'declined' => 'The bank has declined this transfer.',
        'expired_card' => 'The card used has expired.',
        'incorrect_account_holder_name' => 'The account holder name on the bank account is incorrect.',
        'insufficient_funds' => 'The Stripe account has insufficient funds to cover the payout.',
        'invalid_account_number' => 'The routing number seems correct, but the account number is invalid.',
        'invalid_currency' => 'The bank was unable to process this payout because of its currency.',
        'no_account' => 'The bank account could not be located.',
        'unsupported_card' => 'The bank no longer supports payouts to this card.',
    ];

    /** The message that goes with a code. */
    public static function message(string $code): string
    {
        return self::MESSAGES[$code] ?? throw new StripeFakeException("'{$code}' is not a failure code that the fake knows. Use one of: ".implode(', ', array_keys(self::MESSAGES)).'.');
    }
}
