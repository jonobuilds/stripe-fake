<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * That a card was held against a reader, or put into it. Checked in Stripe test mode on 2026-12-29.
 *
 * @internal
 *
 * @link https://docs.stripe.com/terminal
 */
final class PresentedCard
{
    /** What Stripe test mode says about the kind of card and its bank. */
    private const KNOWN = [
        'pm_card_visa' => ['Visa Classic', 'Stripe Payments UK Limited'],
        'pm_card_visa_debit' => ['Visa Business', 'Jonestown Bank and Trust Company, of Jonestown, Pennsylvania / Lewis & Clark Bank'],
        'pm_card_mastercard' => ['MasterCard Prepaid Card (Non-US)', 'CIAGROUP'],
        'pm_card_mastercard_debit' => ['', 'NETWORK ONLY'],
        'pm_card_amex' => ['', ''],
        'amex' => ['', ''],
        'pm_card_discover' => ['Consumer Credit - Rewards', ''],
        'discover' => ['Consumer Credit - Rewards', 'Bank Of Italy'],
        'pm_card_diners' => ['Commercial Credit', ''],
        'diners_14digits' => ['Commercial Credit', ''],
        'jcb' => ['Consumer Credit - Premium', ''],
        'eftpos_au_visa_debit' => ['Visa Business', 'Jonestown Bank and Trust Company, of Jonestown, Pennsylvania / Lewis & Clark Bank'],
        'eftpos_au_mastercard_debit' => ['MasterCard Prepaid Card (Non-US) / Prepaid MasterCard Business Card (Non-US)', 'GLOBAL CARD SA'],
        'cartes_bancaires_mastercard_debit' => ['MasterCard Prepaid Card (Non-US)', 'CIAGROUP'],
        'girocard_debit' => ['V Pay', 'Deutsche Bank AG'],
        'offline_pin_cvm' => ['Visa Business', 'Srp Federal Credit Union'],
        'online_pin_cvm' => ['Visa Business', 'Srp Federal Credit Union'],
    ];

    /** The network of the country that a card belongs to besides its brand. Checked in Stripe test mode on 2026-12-30. */
    private const NETWORKS = ['cartes_bancaires_visa_debit' => 'cartes_bancaires', 'cartes_bancaires_mastercard_debit' => 'cartes_bancaires', 'girocard_debit' => 'girocard'];

    /**
     * Amounts that end in these are declined, whatever the card: the decline code, what the bank answers to the chip and the code of the network.
     * Checked in Stripe test mode on 2026-12-30.
     *
     * @link https://docs.stripe.com/terminal/references/testing#physical-test-cards
     */
    private const AMOUNTS = [
        1 => ['call_issuer', '4530', 'E0'],
        5 => ['generic_decline', '4531', 'E1'],
        55 => ['incorrect_pin', '4532', 'E2'],
        65 => ['withdrawal_count_limit_exceeded', '3635', '65'],
        75 => ['pin_try_exceeded', '4533', 'E3'],
    ];

    /** What the chip and the bank say about a card that asks for its PIN after a first try. Checked in Stripe test mode on 2026-12-30. */
    private const AFTER_PIN = ['offline_pin_sca_retry' => '8A0230309F3403410302', 'online_pin_sca_retry' => '8A0230309F3403020000'];

    /** The ordinary payment method that Stripe makes from it, to charge the card again without the reader. */
    public ?string $generatedCard = null;

    public ?string $setupAttempt = null;

    /** What the test wants the bank to say, instead of what the card does by itself. */
    public ?string $declineCode = null;

    /** The network of eftpos that a payment in Australia goes through, instead of the one of the brand. */
    public ?string $network = null;

    /** The amount for which the bank was asked, when that is why it said no. */
    private ?int $refusedAmount = null;

    /** @param  bool  $isInterac  Whether a card of another brand, such as Visa, also belongs to Interac and pays through it. */
    public function __construct(public readonly string $reader, public readonly ?string $location, public readonly bool $isInterac = false) {}

    /** The decline code of an amount that Stripe's test mode always declines, or null. */
    public static function declineByAmount(int $amount): ?string
    {
        return self::AMOUNTS[$amount % 100][0] ?? null;
    }

    /** What the bank says when it is asked for this amount, or null when it agrees. */
    public function declines(string $testCard, int $amount): ?string
    {
        if ($this->declineCode === null && self::declineByAmount($amount) !== null) {
            $this->refusedAmount = $amount;

            return self::declineByAmount($amount);
        }

        return $this->declineCode ?? TestCards::decline($testCard);
    }

    /**
     * @param  array<string, string>  $error
     * @return array<string, string>
     */
    public function explain(array $error): array
    {
        return $this->refusedAmount === null ? $error : ['message' => "{$error['message']} In testmode, using a physical test card with designated amount ending values produce specific decline responses. "
            .'See https://stripe.com/docs/terminal/references/testing#physical-test-cards for details.'] + $error;
    }

    /** What the network said about an amount that is always declined, or null for any other decline. */
    public function networkCode(): ?string
    {
        return $this->refusedAmount === null ? null : self::AMOUNTS[$this->refusedAmount % 100][2];
    }

    /**
     * @link https://docs.stripe.com/api/payment_methods/object#payment_method_object-card_present
     *
     * @return array<string, mixed>
     */
    public function method(PaymentMethod $card): array
    {
        if ($card->type() === PaymentTypes::INTERAC) {
            return [...array_diff_key(self::describe($card), ['brand_product' => 1, 'offline' => 1]), 'networks' => ['available' => ['interac'], 'preferred' => null]]; // As documented.
        }

        return [...self::describe($card), 'networks' => ['available' => [self::NETWORKS[$card->testCard] ?? TestCards::details($card->testCard)[0]], 'preferred' => null]];
    }

    /**
     * @link https://docs.stripe.com/api/charges/object#charge_object-payment_method_details-card_present
     *
     * @param  int|null  $amount  What the bank holds, or null when it was not asked or said no.
     * @param  bool  $isSetup  Whether the card was only saved.
     * @param  bool  $mayIncrease  Whether more can be put on hold later.
     * @return array<string, mixed>
     */
    public function charge(PaymentMethod $card, ?int $amount, bool $isSetup = false, ?int $captureBefore = null, bool $mayIncrease = false): array
    {
        $isByAmount = $this->refusedAmount !== null;
        $answer = $isByAmount ? self::AMOUNTS[$this->refusedAmount % 100][1] : ($amount === null ? '3031' : '3030');
        $shown = [
            ...self::describe($card),
            'amount_authorized' => $amount,
            ...($captureBefore === null ? [] : ['capture_before' => $captureBefore]),
            'emv_auth_data' => $isSetup ? null : ($amount === null ? null : self::AFTER_PIN[$card->testCard] ?? null) ?? "8A02{$answer}",
            'generated_card' => $this->generatedCard,
            'incremental_authorization_supported' => $mayIncrease,
            ...($isSetup ? [] : ['location' => $this->location]),
            'network' => $this->isInterac ? 'interac' : $this->network ?? TestCards::details($card->testCard)[0],
            'network_transaction_id' => $isSetup ? null : '123456789012345',
            'overcapture_supported' => false,
            ...($isSetup ? [] : ['reader' => $this->reader]),
            'receipt' => [
                'account_type' => TestCards::details($card->testCard)[2] === 'debit' ? 'checking' : 'credit',
                'application_cryptogram' => null,
                'application_preferred_name' => self::isFrench($card) ? 'Cartes Bancaires' : null,
                'authorization_code' => $amount === null && ! $isByAmount ? null : '123456',
                'authorization_response_code' => $isSetup ? null : $answer,
                'cardholder_verification_method' => TestCards::verification($card->testCard),
                'dedicated_file_name' => null,
                'terminal_verification_results' => null,
                'transaction_status_information' => null,
            ],
        ];

        // Its specification has neither of these.
        return $card->type() === PaymentTypes::INTERAC
            ? array_diff_key($shown, ['amount_authorized' => 1, 'brand_product' => 1, 'incremental_authorization_supported' => 1, 'offline' => 1, 'overcapture_supported' => 1])
            : $shown;
    }

    private static function isFrench(PaymentMethod $card): bool
    {
        return (self::NETWORKS[$card->testCard] ?? null) === 'cartes_bancaires';
    }

    /**
     * @link https://docs.stripe.com/api/setup_attempts/object#setup_attempt_object-payment_method_details-card_present
     *
     * @return array<string, mixed>
     */
    public function inSetupAttempt(): array
    {
        return ['generated_card' => $this->generatedCard, 'offline' => ['stored_at' => null, 'type' => null]];
    }

    /** @return array<string, mixed> */
    private static function describe(PaymentMethod $card): array
    {
        [$brand, $last4, $funding, $country] = TestCards::details($card->testCard);

        return [
            'brand' => $brand,
            'brand_product' => ['mastercard' => 'MCS', 'visa' => 'A'][$brand] ?? null,
            'cardholder_name' => null,
            'country' => $country,
            'description' => self::KNOWN[$card->testCard][0] ?? null,
            'exp_month' => $card->expiryMonth,
            'exp_year' => $card->expiryYear,
            'fingerprint' => $card->fingerprint(),
            'funding' => $funding,
            'issuer' => self::KNOWN[$card->testCard][1] ?? ($brand === 'visa' ? 'Stripe Test (multi-country)' : null),
            'last4' => $last4,
            'offline' => ['stored_at' => null, 'type' => null],
            'preferred_locales' => self::isFrench($card) ? ['fr', 'en', 'de', 'es'] : [],
            'read_method' => 'contact_emv',
        ];
    }
}
