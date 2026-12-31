<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * The debit cards that a connected account can be paid out to.
 *
 * What they show and which cards are refused comes from Stripe test mode, checked on 2026-12-30 with an account in the United States.
 *
 * @internal
 *
 * @link https://docs.stripe.com/connect/payouts-debit-cards
 */
final class PayoutCards
{
    public const BRANDS = ['amex' => 'American Express', 'diners' => 'Diners Club', 'discover' => 'Discover', 'jcb' => 'JCB', 'mastercard' => 'MasterCard', 'unionpay' => 'UnionPay', 'visa' => 'Visa'];

    /** The places in payout-cards.php. */
    private const ENDINGS = ['visa_transferSuccess' => 0, 'visa_transferFail' => 1, 'visa_instantPayoutUnsupported' => 2, 'mastercard_transferSuccess' => 3];

    /** Those that are in no list of a country. */
    private const OTHERS = [
        'tok_discover_debit_us_transferSuccess' => ['discover', '1113', 'debit', 'US', null, true],
        'tok_visa_credit_ae' => ['visa', '0001', 'credit', 'AE', null, true],
        'tok_visa_credit_au' => ['visa', '0006', 'credit', 'AU', null, true],
    ];

    /** @return array{string, string, string, string, string|null, bool}|null Brand, last four digits, funding, country, how a payout to it fails, and whether it takes instant ones. */
    private static function read(string $token): ?array
    {
        if (isset(self::OTHERS[$token])) {
            return self::OTHERS[$token];
        }
        if (preg_match('/^tok_(visa|mastercard)_debit_([a-z]{2})_(\w+)$/', $token, $match) === 1) {
            /** @var array<string, list<string>> $endings */
            $endings = require __DIR__.'/payout-cards.php';
            $place = self::ENDINGS["{$match[1]}_{$match[3]}"] ?? null;
            $last4 = $place === null ? null : $endings[$match[2]][$place] ?? null;

            // The documentation says could_not_process, and Stripe test mode declined.
            return $last4 === null ? null : [$match[1], $last4, 'debit', strtoupper($match[2]), $place === 1 ? 'declined' : null, $place !== 2];
        }
        $card = TestCards::fromToken($token);

        return $card === null ? null : [...TestCards::details($card), null, true];
    }

    /**
     * What the account shows of the card.
     *
     * @return array<string, mixed>|null Null for a token that Stripe does not know.
     */
    public static function ofToken(string $token, Record $account): ?array
    {
        $card = self::read($token);
        if ($card === null) {
            return null;
        }
        [$brand, $last4, $funding, $country, $failure, $isInstant] = $card;
        if ($brand === 'amex') {
            throw StripeError::rule('This card does not take payouts.', code: 'invalid_card_type');
        }
        if ($funding === 'prepaid') {
            throw StripeError::rule('A prepaid card takes no Instant Payouts.', code: 'instant_payouts_unsupported');
        }
        if ($funding !== 'debit') {
            throw StripeError::rule('This card is no debit card, so it takes no payouts.', code: 'invalid_card_type');
        }
        $currency = Accounts::currencyOf($country);
        if ($currency === null || $currency !== Accounts::currencyOf((string) $account->text('country'))) {
            throw StripeError::rule("This card comes from a bank in {$country}, and the account {$account->id} is in {$account->text('country')}.");
        }

        return [
            'allow_redisplay' => 'unspecified',
            'available_payout_methods' => $isInstant ? ['standard', 'instant'] : ['standard'],
            'brand' => self::BRANDS[$brand] ?? ucfirst($brand),
            'country' => $country,
            'currency' => $currency,
            'cvc_check' => 'pass',
            'exp_month' => 12,
            'exp_year' => (int) date('Y', Clock::now()) + 1,
            'fingerprint' => ExternalAccounts::fingerprint("{$brand} {$last4}"),
            'funding' => 'debit',
            'last4' => $last4,
            'regulated_status' => 'unregulated',
            'status' => 'new',
            '_failure' => $failure,
        ];
    }

    /**
     * What an update leaves of a card. Whatever it says of the address passes.
     *
     * @param  array<string, mixed>  $given
     * @return array<string, mixed>
     */
    public static function change(Record $card, array $given): array
    {
        $expiry = array_filter(['exp_month' => $given['exp_month'] ?? null, 'exp_year' => $given['exp_year'] ?? null], fn (mixed $value): bool => $value !== null);
        if ($expiry !== []) {
            [$given['exp_month'], $given['exp_year']] = self::expiry(($expiry + $card->values)['exp_month'] ?? null, ($expiry + $card->values)['exp_year'] ?? null);
        }
        $values = Input::merge($card->values, $given);
        foreach (['address_line1' => 'address_line1_check', 'address_zip' => 'address_zip_check'] as $name => $check) {
            if (array_key_exists($name, $given)) {
                $values[$check] = $given[$name] === null ? null : 'pass';
            }
        }

        return $values;
    }

    /** @return array{int, int} */
    private static function expiry(mixed $month, mixed $year): array
    {
        [$month, $year] = [is_numeric($month) ? (int) $month : 0, is_numeric($year) ? (int) $year : 0];
        $year = $year < 100 ? $year + 2000 : $year;
        if ($month < 1 || $month > 12) {
            throw StripeError::invalidExpiry('month');
        }

        return $year * 100 + $month < (int) date('Ym', Clock::now()) ? throw StripeError::invalidExpiry('year') : [$month, $year];
    }
}
