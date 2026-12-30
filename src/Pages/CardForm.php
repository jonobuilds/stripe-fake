<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Pages;

use JonoBuilds\StripeFake\Clock;
use JonoBuilds\StripeFake\Outcome;
use JonoBuilds\StripeFake\RedirectMethods;
use JonoBuilds\StripeFake\Server\Answer;
use JonoBuilds\StripeFake\TestCards;

/**
 * Reads the card that a customer types. No number is kept, and none but those of test cards is taken.
 *
 * @internal
 */
final class CardForm
{
    /** What customers call each type of payment method. */
    public const NAMES = [
        'card' => 'Card', 'us_bank_account' => 'US bank account', 'bacs_debit' => 'Bacs Direct Debit', 'sepa_debit' => 'SEPA Direct Debit', 'acss_debit' => 'Canadian pre-authorized debit',
        'au_becs_debit' => 'BECS Direct Debit', 'nz_bank_account' => 'New Zealand BECS Direct Debit', 'affirm' => 'Affirm', 'afterpay_clearpay' => 'Afterpay (Clearpay)', 'alipay' => 'Alipay',
        'alma' => 'Alma', 'amazon_pay' => 'Amazon Pay', 'bancontact' => 'Bancontact', 'billie' => 'Billie', 'bizum' => 'Bizum', 'blik' => 'BLIK', 'boleto' => 'Boleto', 'cashapp' => 'Cash App Pay',
        'crypto' => 'Stablecoins', 'eps' => 'EPS', 'fpx' => 'FPX', 'grabpay' => 'GrabPay', 'ideal' => 'iDEAL', 'kakao_pay' => 'Kakao Pay', 'klarna' => 'Klarna', 'konbini' => 'Konbini',
        'kr_card' => 'Korean card', 'link' => 'Link', 'mb_way' => 'MB WAY', 'mobilepay' => 'MobilePay', 'multibanco' => 'Multibanco', 'naver_pay' => 'Naver Pay', 'oxxo' => 'OXXO',
        'p24' => 'Przelewy24', 'pay_by_bank' => 'Pay by Bank', 'payco' => 'PAYCO', 'paynow' => 'PayNow', 'paypal' => 'PayPal', 'paypay' => 'PayPay', 'payto' => 'PayTo', 'pix' => 'Pix',
        'promptpay' => 'PromptPay', 'revolut_pay' => 'Revolut Pay', 'samsung_pay' => 'Samsung Pay', 'satispay' => 'Satispay', 'scalapay' => 'Scalapay', 'sequra' => 'seQura', 'sunbit' => 'Sunbit',
        'swish' => 'Swish', 'twint' => 'TWINT', 'upi' => 'UPI', 'wechat_pay' => 'WeChat Pay', 'wero' => 'Wero', 'zip' => 'Zip',
    ];

    /**
     * @param  array<array-key, mixed>  $form
     * @return string The name of the test card, such as pm_card_visa.
     */
    public static function read(array $form): string
    {
        $number = (string) preg_replace('/[\s-]+/', '', Html::text($form, 'number'));
        $name = TestCards::fromNumber($number);
        if ($name === null) {
            throw new Refused($number === '' ? 'Type a card number, such as 4242 4242 4242 4242.' : 'This is not a test card that stripe-fake knows. Use a number from docs.stripe.com/testing, such as 4242 4242 4242 4242.');
        }
        [$month, $year] = self::expiry($form) ?? throw new Refused('Type the month and year in which the card expires, such as 12/34.');
        if ($year * 12 + $month < (int) date('Y', Clock::now()) * 12 + (int) date('n', Clock::now())) {
            throw new Refused('This card has expired. Type a date in the future, such as 12/34.');
        }
        if (preg_match('/^\d{3,4}$/', Html::text($form, 'cvc')) !== 1) {
            throw new Refused('Type the security code of the card, which can be any 3 digits.');
        }

        return $name;
    }

    /**
     * @param  array<array-key, mixed>  $form
     * @return array{int, int}|null The month and the year that the customer typed.
     */
    public static function expiry(array $form): ?array
    {
        if (preg_match('#^(\d{1,2})\s*/?\s*(\d{2}|\d{4})$#', Html::text($form, 'expiry'), $date) !== 1 || (int) $date[1] < 1 || (int) $date[1] > 12) {
            return null;
        }

        return [(int) $date[1], (int) $date[2] < 100 ? 2000 + (int) $date[2] : (int) $date[2]];
    }

    /** Whether the customer has to do something on another page first. */
    public static function needsApproval(string $method, bool $takesMoney): bool
    {
        return RedirectMethods::isKnown($method) || (TestCards::isKnown($method) && TestCards::onPage($method, $takesMoney)->outcome === Outcome::RequiresAction);
    }

    /** The page of the bank or of a provider such as Klarna, where the customer says yes or no. */
    public static function approve(string $method, string $what, string $hidden = '', bool $takesMoney = true): Answer
    {
        $isCard = ! RedirectMethods::isKnown($method);
        $by = $isCard ? 'the bank' : self::nameOf($method);

        return Html::page('Approve', '<div class="box"><h1>'.Html::e($isCard ? 'Authenticate your card' : ($takesMoney ? "Pay with {$by}" : "Save {$by} for later payments")).'</h1><p>'.Html::e($what).'</p>'
            .'<p class="soft">Here the page of '.Html::e($by).' would open. Choose what the customer does there.</p>'
            ."<form method=\"post\">{$hidden}<div class=\"actions\"><button class=\"main\" name=\"do\" value=\"approve\">Approve</button><button name=\"do\" value=\"refuse\">Refuse</button></div></form></div>", isNarrow: true);
    }

    public static function nameOf(string $type): string
    {
        return self::NAMES[$type] ?? $type;
    }
}
