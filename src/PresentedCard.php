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
        'offline_pin_cvm' => ['Visa Business', 'Srp Federal Credit Union'],
        'online_pin_cvm' => ['Visa Business', 'Srp Federal Credit Union'],
    ];

    /** The ordinary payment method that Stripe makes from it, to charge the card again without the reader. */
    public ?string $generatedCard = null;

    public ?string $setupAttempt = null;

    /** What the test wants the bank to say, instead of what the card does by itself. */
    public ?string $declineCode = null;

    public function __construct(public readonly string $reader, public readonly ?string $location) {}

    /**
     * @link https://docs.stripe.com/api/payment_methods/object#payment_method_object-card_present
     *
     * @return array<string, mixed>
     */
    public function method(PaymentMethod $card): array
    {
        return [...self::describe($card), 'networks' => ['available' => [TestCards::details($card->testCard)[0]], 'preferred' => null]];
    }

    /**
     * @link https://docs.stripe.com/api/charges/object#charge_object-payment_method_details-card_present
     *
     * @param  int|null  $amount  What the bank holds, or null when it was not asked or said no.
     * @param  bool  $isSetup  Whether the card was only saved.
     * @return array<string, mixed>
     */
    public function charge(PaymentMethod $card, ?int $amount, bool $isSetup = false, ?int $captureBefore = null): array
    {
        return [
            ...self::describe($card),
            'amount_authorized' => $amount,
            ...($captureBefore === null ? [] : ['capture_before' => $captureBefore]),
            'emv_auth_data' => $isSetup ? null : ($amount === null ? '8A023031' : '8A023030'),
            'generated_card' => $this->generatedCard,
            'incremental_authorization_supported' => false,
            ...($isSetup ? [] : ['location' => $this->location]),
            'network' => TestCards::details($card->testCard)[0],
            'network_transaction_id' => $isSetup ? null : '123456789012345',
            'overcapture_supported' => false,
            ...($isSetup ? [] : ['reader' => $this->reader]),
            'receipt' => [
                'account_type' => TestCards::details($card->testCard)[2] === 'debit' ? 'checking' : 'credit',
                'application_cryptogram' => null,
                'application_preferred_name' => null,
                'authorization_code' => $amount === null ? null : '123456',
                'authorization_response_code' => $isSetup ? null : ($amount === null ? '3031' : '3030'),
                'cardholder_verification_method' => TestCards::verification($card->testCard),
                'dedicated_file_name' => null,
                'terminal_verification_results' => null,
                'transaction_status_information' => null,
            ],
        ];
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
            'preferred_locales' => [],
            'read_method' => 'contact_emv',
        ];
    }
}
