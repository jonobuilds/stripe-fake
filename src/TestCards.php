<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * @internal
 *
 * @link https://docs.stripe.com/testing
 */
final class TestCards
{
    /** Stripe makes its refunds pending at first. */
    public const PENDING_REFUND = 'pm_card_pendingRefund';

    /** Its refund succeeds, and fails some minutes later. */
    public const REFUND_FAILS = 'pm_card_refundFail';

    /** Its bank refuses to hold more than at first. */
    public const NEVER_INCREASED = 'pm_card_credit_disableEnterpriseCardFeatures';

    /** "Visa test card that doesn't support multicapture" @link https://docs.stripe.com/payments/multicapture#test-your-integration */
    public const ONLY_ONE_CAPTURE = 'pm_card_credit_disableEnterpriseCardFeatures';

    /** The only one for Interac. @link https://docs.stripe.com/terminal/payments/regional?integration-country=CA#interac-test-cards */
    public const INTERAC = 'interac';

    /** Its network wants an option of the payment that only accounts in Australia have. */
    public const EFTPOS = 'eftpos_au_debit';

    private const DECLINE_WHEN_ATTACHED = 'pm_card_chargeCustomerFail';

    private const AUTHENTICATE_UNLESS_SET_UP = 'pm_card_authenticationRequiredOnSetup';

    private const ALREADY_SET_UP = 'pm_card_authenticationRequiredSetupForOffSession';

    private const ALWAYS_AUTHENTICATE = 'pm_card_authenticationRequired';

    private const THREE_D_SECURE = 'pm_card_threeDSecure2Required';

    /**
     * Brand, last four digits, funding and country, as Stripe test mode returns them. Checked on 2026-12-28,
     * except for the cards that always decline, whose digits come from the testing page.
     */
    private const CARDS = [
        'pm_card_visa' => ['visa', '4242', 'credit', 'US'],
        'pm_card_visa_debit' => ['visa', '5556', 'debit', 'US'],
        'pm_card_mastercard' => ['mastercard', '4444', 'credit', 'US'],
        'pm_card_mastercard_debit' => ['mastercard', '8210', 'debit', 'US'],
        'pm_card_mastercard_prepaid' => ['mastercard', '5100', 'prepaid', 'US'],
        'pm_card_amex' => ['amex', '8431', 'credit', 'US'],
        'pm_card_discover' => ['discover', '9424', 'credit', 'US'],
        'pm_card_diners' => ['diners', '0004', 'credit', 'US'],
        'pm_card_jcb' => ['jcb', '0000', 'credit', 'JP'],
        'pm_card_unionpay' => ['unionpay', '0005', 'credit', 'CN'],
        // The refund of the second one fails some minutes later. In a test, lastRefund()->fails() is that moment, or timePasses().
        self::PENDING_REFUND => ['visa', '7726', 'credit', 'US'],
        self::REFUND_FAILS => ['visa', '5126', 'credit', 'US'],
        'pm_card_bypassPending' => ['visa', '0077', 'credit', 'US'], // Its money is available at once.
        // They answer to a higher authorisation: https://docs.stripe.com/payments/incremental-authorization#test-your-integration
        'pm_card_debit_incrementalAuthAuthorized' => ['visa', '0063', 'credit', 'US'],
        self::NEVER_INCREASED => ['visa', '0076', 'credit', 'US'],
        // What these do comes after the payment, in Disputes.
        'pm_card_createDispute' => ['visa', '0259', 'credit', 'US'],
        'pm_card_createDisputeProductNotReceived' => ['visa', '2685', 'credit', 'US'],
        'pm_card_createDisputeInquiry' => ['visa', '1976', 'credit', 'US'],
        'pm_card_createIssuerFraudRecord' => ['visa', '5423', 'credit', 'US'],
        self::DECLINE_WHEN_ATTACHED => ['visa', '0341', 'credit', 'US'],
        self::AUTHENTICATE_UNLESS_SET_UP => ['visa', '3155', 'credit', 'FR'],
        self::ALREADY_SET_UP => ['visa', '0446', 'credit', 'IT'],
        self::ALWAYS_AUTHENTICATE => ['visa', '3184', 'credit', 'DE'],
        self::THREE_D_SECURE => ['visa', '3220', 'credit', 'IE'],
        'pm_card_visa_chargeDeclined' => ['visa', '0002', 'credit', 'US'],
        'pm_card_visa_chargeDeclinedInsufficientFunds' => ['visa', '9995', 'credit', 'US'],
        'pm_card_visa_chargeDeclinedLostCard' => ['visa', '9987', 'credit', 'US'],
        'pm_card_visa_chargeDeclinedStolenCard' => ['visa', '9979', 'credit', 'US'],
        'pm_card_visa_chargeDeclinedVelocityLimitExceeded' => ['visa', '6975', 'credit', 'US'],
        'pm_card_chargeDeclinedExpiredCard' => ['visa', '0069', 'credit', 'US'],
        'pm_card_chargeDeclinedIncorrectCvc' => ['visa', '0127', 'credit', 'US'],
        'pm_card_chargeDeclinedProcessingError' => ['visa', '0119', 'credit', 'US'],
    ];

    /** Stripe's test cards for a reader that no payment method is named after. Checked in Stripe test mode on 2026-12-29 and 2026-12-30, except for Interac, which only accounts in Canada can take. */
    private const ONLY_PRESENTED = [
        'amex' => ['amex', '0005', 'credit', 'US'],
        'cartes_bancaires_mastercard_debit' => ['mastercard', '1001', 'credit', 'FR'],
        'cartes_bancaires_visa_debit' => ['visa', '1001', 'credit', 'FR'],
        'diners_14digits' => ['diners', '1667', 'credit', 'US'],
        'discover' => ['discover', '1117', 'credit', 'US'],
        self::EFTPOS => ['eftpos_au', '0978', 'debit', 'AU'],
        'eftpos_au_mastercard_debit' => ['mastercard', '0080', 'debit', 'AU'],
        'eftpos_au_visa_debit' => ['visa', '0001', 'debit', 'AU'],
        'girocard_debit' => ['visa', '6877', 'debit', 'DE'],
        self::INTERAC => ['interac', '1933', 'debit', 'CA'],
        'jcb' => ['jcb', '0505', 'credit', 'JP'],
        'offline_pin_cvm' => ['visa', '0002', 'credit', 'US'],
        'offline_pin_sca_retry' => ['visa', '0075', 'credit', 'US'],
        'online_pin_cvm' => ['visa', '0005', 'credit', 'US'],
        'online_pin_sca_retry' => ['visa', '0008', 'credit', 'US'],
    ];

    /**
     * Stripe's test cards for a reader, by number.
     *
     * @link https://docs.stripe.com/terminal/references/testing#simulated-test-cards
     */
    private const PRESENTED = [
        '4242424242424242' => 'pm_card_visa',
        '4000056655665556' => 'pm_card_visa_debit',
        '5555555555554444' => 'pm_card_mastercard',
        '5200828282828210' => 'pm_card_mastercard_debit',
        '5105105105105100' => 'pm_card_mastercard_prepaid',
        '378282246310005' => 'amex',
        '371449635398431' => 'pm_card_amex',
        '6011111111111117' => 'discover',
        '6011000990139424' => 'pm_card_discover',
        '3056930009020004' => 'pm_card_diners',
        '36227206271667' => 'diners_14digits',
        '3566002020360505' => 'jcb',
        '6200000000000005' => 'pm_card_unionpay',
        '4001007020000002' => 'offline_pin_cvm',
        '4001000360000005' => 'online_pin_cvm',
        '4000008260000075' => 'offline_pin_sca_retry',
        '4000002760000008' => 'online_pin_sca_retry',
        '4506445006931933' => self::INTERAC,
        '6280000360000978' => self::EFTPOS,
        '4000050360000001' => 'eftpos_au_visa_debit',
        '5555050360000080' => 'eftpos_au_mastercard_debit',
        '4000002500001001' => 'cartes_bancaires_visa_debit',
        '5555552500001001' => 'cartes_bancaires_mastercard_debit',
        '4711009900000316877' => 'girocard_debit',
        '4000000000000002' => 'pm_card_visa_chargeDeclined',
        '4000000000009995' => 'pm_card_visa_chargeDeclinedInsufficientFunds',
        '4000000000009987' => 'pm_card_visa_chargeDeclinedLostCard',
        '4000000000009979' => 'pm_card_visa_chargeDeclinedStolenCard',
        '4000000000000069' => 'pm_card_chargeDeclinedExpiredCard',
        '4000000000000119' => 'pm_card_chargeDeclinedProcessingError',
        '4000000000005126' => self::REFUND_FAILS,
    ];

    /** The numbers that a customer types on a page. https://docs.stripe.com/testing#cards */
    private const NUMBERS = [
        '4242424242424242' => 'pm_card_visa',
        '4000056655665556' => 'pm_card_visa_debit',
        '5555555555554444' => 'pm_card_mastercard',
        '2223003122003222' => 'pm_card_mastercard',
        '5200828282828210' => 'pm_card_mastercard_debit',
        '5105105105105100' => 'pm_card_mastercard_prepaid',
        '378282246310005' => 'pm_card_amex',
        '371449635398431' => 'pm_card_amex',
        '6011111111111117' => 'pm_card_discover',
        '6011000990139424' => 'pm_card_discover',
        '3056930009020004' => 'pm_card_diners',
        '3566002020360505' => 'pm_card_jcb',
        '6200000000000005' => 'pm_card_unionpay',
        '4000000000007726' => self::PENDING_REFUND,
        '4000000000005126' => 'pm_card_refundFail',
        '4000000000000077' => 'pm_card_bypassPending',
        '4000000000000259' => 'pm_card_createDispute',
        '4000000000002685' => 'pm_card_createDisputeProductNotReceived',
        '4000000000001976' => 'pm_card_createDisputeInquiry',
        '4000000000005423' => 'pm_card_createIssuerFraudRecord',
        '4000000000000341' => self::DECLINE_WHEN_ATTACHED,
        '4000002500003155' => self::AUTHENTICATE_UNLESS_SET_UP,
        '4000003800000446' => self::ALREADY_SET_UP,
        '4000002760003184' => self::ALWAYS_AUTHENTICATE,
        '4000000000003220' => self::THREE_D_SECURE,
        '4000000000000002' => 'pm_card_visa_chargeDeclined',
        '4000000000009995' => 'pm_card_visa_chargeDeclinedInsufficientFunds',
        '4000000000009987' => 'pm_card_visa_chargeDeclinedLostCard',
        '4000000000009979' => 'pm_card_visa_chargeDeclinedStolenCard',
        '4000000000006975' => 'pm_card_visa_chargeDeclinedVelocityLimitExceeded',
        '4000000000000069' => 'pm_card_chargeDeclinedExpiredCard',
        '4000000000000127' => 'pm_card_chargeDeclinedIncorrectCvc',
        '4000000000000119' => 'pm_card_chargeDeclinedProcessingError',
    ];

    /** @var array<string, array{string, string, string, string}>|null */
    private static ?array $countries = null;

    private const DECLINE = [
        'pm_card_visa_chargeDeclined' => 'generic_decline',
        'pm_card_visa_chargeDeclinedInsufficientFunds' => 'insufficient_funds',
        'pm_card_visa_chargeDeclinedLostCard' => 'lost_card',
        'pm_card_visa_chargeDeclinedStolenCard' => 'stolen_card',
        'pm_card_visa_chargeDeclinedVelocityLimitExceeded' => 'card_velocity_exceeded',
        'pm_card_chargeDeclinedExpiredCard' => 'expired_card',
        'pm_card_chargeDeclinedIncorrectCvc' => 'incorrect_cvc',
        'pm_card_chargeDeclinedProcessingError' => 'processing_error',
    ];

    public static function isKnown(string $name): bool
    {
        return isset(self::CARDS[$name]) || $name === 'pm_card_us' || isset(self::countries()[$name]);
    }

    /**
     * The name of the test card that a token such as tok_visa stands for, or null. The two lists have the same names.
     *
     * @link https://docs.stripe.com/testing?testing-method=tokens
     */
    public static function fromToken(string $token): ?string
    {
        $name = 'pm_card_'.substr($token, strlen('tok_'));

        return str_starts_with($token, 'tok_') && self::isKnown($name) ? $name : null;
    }

    /** The name of the test card for a reader with this number or name. Null for what is none of them. */
    public static function presented(string $card): ?string
    {
        return self::PRESENTED[$card] ?? (in_array($card, self::PRESENTED, true) ? $card : null);
    }

    /** How the customer showed the reader that the card is theirs. */
    public static function verification(string $name): ?string
    {
        return ['offline_pin_cvm' => 'offline_pin', 'offline_pin_sca_retry' => 'offline_pin', 'online_pin_cvm' => 'online_pin', 'online_pin_sca_retry' => 'online_pin'][$name] ?? null;
    }

    /** @link https://docs.stripe.com/testing#invalid-data "a card number that fails the Luhn check" */
    public static function isNumber(string $number): bool
    {
        if (preg_match('/^[0-9]{12,19}$/', $number) !== 1) {
            return false;
        }
        $sum = 0;
        foreach (str_split(strrev($number)) as $place => $digit) {
            $sum += $place % 2 === 0 ? (int) $digit : array_sum(str_split((string) ((int) $digit * 2)));
        }

        return $sum % 10 === 0;
    }

    /** The name of the test card with this number, or null. */
    public static function fromNumber(string $number): ?string
    {
        if (isset(self::NUMBERS[$number])) {
            return self::NUMBERS[$number];
        }
        $name = array_search($number, array_column(self::countries(), 0), true);

        return $name === false ? null : array_keys(self::countries())[$name];
    }

    /** What a page has to do with a card that a customer types for the first time: take it, ask for authentication, or say why it is declined. */
    public static function onPage(string $name, bool $takesMoney): PlannedOutcome
    {
        return match ($name) {
            self::ALWAYS_AUTHENTICATE, self::AUTHENTICATE_UNLESS_SET_UP, self::ALREADY_SET_UP, self::THREE_D_SECURE => new PlannedOutcome(Outcome::RequiresAction),
            self::DECLINE_WHEN_ATTACHED => $takesMoney ? new PlannedOutcome(Outcome::Declines, 'generic_decline') : new PlannedOutcome(Outcome::Succeeds),
            default => self::decline($name) === null ? new PlannedOutcome(Outcome::Succeeds) : new PlannedOutcome(Outcome::Declines, self::decline($name)),
        };
    }

    /** @return array{string, string, string, string} Brand, last four digits, funding and country. */
    public static function details(string $name): array
    {
        if (isset(self::countries()[$name])) {
            [$number, $brand, $funding, $country] = self::countries()[$name];

            return [$brand, substr($number, -4), $funding, $country];
        }

        return self::CARDS[$name === 'pm_card_us' ? 'pm_card_visa' : $name] ?? self::ONLY_PRESENTED[$name];
    }

    /** @return array<string, array{string, string, string, string}> Number, brand, funding and country, by name. */
    private static function countries(): array
    {
        if (self::$countries === null) {
            /** @var array<string, array{string, string, string, string}> $read */
            $read = require __DIR__.'/test-country-cards.php';
            self::$countries = $read;
        }

        return self::$countries;
    }

    /**
     * Whether every kind of business can raise an authorisation on its brand.
     *
     * @link https://docs.stripe.com/payments/incremental-authorization#availability
     */
    public static function mayIncrease(PaymentMethod $card): bool
    {
        return $card->type() === PaymentTypes::CARD && in_array(self::details($card->testCard)[0], ['amex', 'mastercard', 'visa'], true);
    }

    /** @link https://docs.stripe.com/payments/overcapture#availability */
    public static function mayOvercapture(PaymentMethod $card): bool
    {
        return $card->type() === PaymentTypes::CARD && $card->testCard !== self::NEVER_INCREASED && in_array(self::details($card->testCard)[0], ['amex', 'discover', 'mastercard', 'visa'], true);
    }

    /** The code with which a card is always declined, or null. */
    public static function decline(string $name): ?string
    {
        return self::DECLINE[$name] ?? null;
    }

    /**
     * How a payment with this card ends.
     *
     * @link https://docs.stripe.com/testing#authentication-and-setup
     */
    public static function payment(PaymentMethod $card, bool $isOffSession): PlannedOutcome
    {
        return match ($card->testCard) {
            self::ALWAYS_AUTHENTICATE, self::THREE_D_SECURE => new PlannedOutcome(Outcome::RequiresAction),
            self::ALREADY_SET_UP => new PlannedOutcome($isOffSession ? Outcome::Succeeds : Outcome::RequiresAction),
            // Also without a customer. Checked in Stripe test mode on 2026-12-28.
            self::DECLINE_WHEN_ATTACHED => new PlannedOutcome(Outcome::Declines, 'generic_decline'),
            // Stripe's two tables disagree about on-session payments after a setup. They ask again. Checked in Stripe test mode on 2026-12-30.
            self::AUTHENTICATE_UNLESS_SET_UP => new PlannedOutcome($card->setUpFor === 'off_session' && $isOffSession ? Outcome::Succeeds : Outcome::RequiresAction),
            default => self::ordinary($card),
        };
    }

    /** How setting this card up ends. Checked in Stripe test mode on 2026-12-28. */
    public static function setup(PaymentMethod $card, string $usage): PlannedOutcome
    {
        return match ($card->testCard) {
            // For payments on session there is nothing to authenticate yet. Checked in Stripe test mode on 2026-12-30.
            self::AUTHENTICATE_UNLESS_SET_UP => new PlannedOutcome($usage === 'on_session' ? Outcome::Succeeds : Outcome::RequiresAction),
            self::ALWAYS_AUTHENTICATE, self::ALREADY_SET_UP, self::THREE_D_SECURE => new PlannedOutcome(Outcome::RequiresAction),
            default => self::ordinary($card),
        };
    }

    /**
     * Whether the bank turned the payment down, which leaves a charge. For the other cards Stripe asks for
     * authentication itself, and no charge is made. Checked in Stripe test mode on 2026-12-28.
     */
    public static function isAskedByBank(PaymentMethod $card): bool
    {
        return $card->testCard === self::AUTHENTICATE_UNLESS_SET_UP;
    }

    private static function ordinary(PaymentMethod $card): PlannedOutcome
    {
        $code = self::decline($card->testCard);

        return $code === null ? new PlannedOutcome(Outcome::Succeeds) : new PlannedOutcome(Outcome::Declines, $code);
    }
}
