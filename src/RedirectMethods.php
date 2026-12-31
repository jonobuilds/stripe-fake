<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use stdClass;

/**
 * The ways to pay that the customer finishes somewhere else, on another page, in an app or with a voucher: what they take, what Stripe
 * shows about them, how they fail, and which of them can be saved.
 *
 * They were checked in Stripe test mode on 2026-12-29 and 2026-12-30, as far as the account could use them. The page on which Stripe lets you
 * approve or refuse a test payment was used for Afterpay, Alipay, Amazon Pay, Bancontact, EPS, iDEAL, Kakao Pay, Naver Pay, PAYCO, PayPal,
 * Przelewy24, Revolut Pay, Samsung Pay, Satispay and TWINT, and in another account for Cash App, FPX, Korean cards, Scalapay, Sunbit, UPI,
 * Wero and Zip, and in accounts in Japan, Singapore, Australia and France for PayPay, GrabPay, PayNow, PayTo, Alma, Billie and MobilePay. The
 * others were checked until the customer goes there. Those that no account could use, such as Swish and Boleto, follow the
 * documentation only: docs/reference/unconfirmed.md.
 *
 * Stripe has discontinued SOFORT and giropay. It still takes sofort for a payment and refuses it once the customer is to pay, and giropay for
 * nothing but a payment method.
 *
 * @internal
 *
 * @link https://docs.stripe.com/payments/payment-methods/payment-method-support
 */
final class RedirectMethods
{
    /** The currencies of each, or null for any. Which of them your account can use also depends on your country. */
    private const CURRENCIES = [
        'affirm' => ['cad', 'usd'],
        'afterpay_clearpay' => ['aud', 'cad', 'eur', 'gbp', 'nzd', 'usd'],
        'alipay' => ['aud', 'cad', 'cny', 'eur', 'gbp', 'hkd', 'jpy', 'myr', 'nzd', 'sgd', 'usd'],
        'alma' => ['eur'],
        'amazon_pay' => null, // https://docs.stripe.com/payments/amazon-pay
        'bancontact' => ['eur'],
        'billie' => ['chf', 'dkk', 'eur', 'gbp', 'nok', 'sek'],
        'bizum' => ['eur'],
        'blik' => ['pln'],
        'boleto' => ['brl'],
        'cashapp' => ['usd'],
        'crypto' => ['usd', 'usdc'],
        'eps' => ['eur'],
        'fpx' => ['myr'],
        'giropay' => ['eur'],
        'grabpay' => ['myr', 'sgd'],
        'ideal' => ['eur'],
        'kakao_pay' => ['krw'],
        'klarna' => ['aud', 'cad', 'chf', 'czk', 'dkk', 'eur', 'gbp', 'nok', 'nzd', 'pln', 'ron', 'sek', 'usd'], // https://docs.stripe.com/payments/klarna
        'konbini' => ['jpy'],
        'kr_card' => ['krw'],
        'link' => null,
        'mb_way' => ['eur'],
        'mobilepay' => ['dkk', 'eur', 'nok', 'sek'],
        'multibanco' => ['eur'],
        'naver_pay' => ['krw'],
        'oxxo' => ['mxn'],
        'p24' => ['eur', 'pln'],
        'pay_by_bank' => ['eur', 'gbp'],
        'payco' => ['krw'],
        'paynow' => ['sgd'],
        'paypal' => ['aud', 'cad', 'chf', 'czk', 'dkk', 'eur', 'gbp', 'hkd', 'nok', 'nzd', 'pln', 'sek', 'sgd', 'usd'], // https://docs.stripe.com/payments/paypal
        'paypay' => ['jpy'],
        'payto' => ['aud'],
        'pix' => ['brl'],
        'promptpay' => ['thb'],
        'revolut_pay' => ['dkk', 'eur', 'gbp', 'huf', 'pln', 'ron'], // https://docs.stripe.com/payments/revolut-pay
        'samsung_pay' => ['krw'],
        'satispay' => ['eur'],
        'scalapay' => ['eur'],
        'sequra' => ['eur'],
        'sofort' => ['eur'],
        'sunbit' => ['usd'],
        'swish' => ['sek'],
        'twint' => ['chf'],
        'upi' => ['inr'],
        'wechat_pay' => ['aud', 'cad', 'chf', 'cny', 'dkk', 'eur', 'gbp', 'hkd', 'jpy', 'nok', 'sek', 'sgd', 'usd'],
        'wero' => ['eur'],
        'zip' => ['aud', 'usd'],
    ];

    /**
     * The least and the most that one payment can be, by currency. Checked in Stripe test mode on 2026-12-30 and 2026-12-31, except boleto,
     * which follows the documentation. The limit of Pix is in dollars, so it is not here.
     */
    private const LIMITS = [
        'affirm' => ['usd' => [3500, 3_000_000]],
        'afterpay_clearpay' => ['aud' => [100, 2_000_000], 'gbp' => [100, 120_000], 'usd' => [100, 400_000]],
        'alipay' => ['usd' => [null, 99_999_999]],
        'alma' => ['eur' => [5000, 500_000]],
        'amazon_pay' => ['usd' => [null, 99_999_999]],
        'bizum' => ['eur' => [50, 500_000]],
        'blik' => ['pln' => [null, 99_999_999]],
        'boleto' => ['brl' => [500, 4_999_999]],
        'cashapp' => ['usd' => [null, 99_999_999]],
        'crypto' => ['usd' => [null, 1_000_000]],
        'eps' => ['eur' => [100, null]],
        'konbini' => ['jpy' => [120, 300_000]],
        'kr_card' => ['krw' => [null, 99_999_999]],
        'link' => ['usd' => [null, 99_999_999]],
        'mb_way' => ['eur' => [50, 500_000]],
        'multibanco' => ['eur' => [null, 9_999_900]],
        'naver_pay' => ['krw' => [null, 99_999_999]],
        'oxxo' => ['mxn' => [null, 1_000_000]],
        'p24' => ['eur' => [null, 99_999_999], 'pln' => [null, 99_999_999]],
        'pay_by_bank' => ['eur' => [null, 1_000_000], 'gbp' => [null, 1_000_000]],
        'payco' => ['krw' => [null, 99_999_999]],
        'paynow' => ['sgd' => [null, 20_000_000]],
        'paypal' => ['usd' => [null, 99_999_999]],
        'paypay' => ['jpy' => [null, 1_000_000]],
        'revolut_pay' => ['gbp' => [null, 99_999_999]],
        'samsung_pay' => ['krw' => [null, 99_999_999]],
        'scalapay' => ['eur' => [500, 499_999]],
        'sunbit' => ['usd' => [6000, 1_999_999]],
        'twint' => ['chf' => [null, 500_000]],
        'upi' => ['inr' => [100, 10_000_000]],
        'wechat_pay' => ['usd' => [null, 99_999_999]],
        'zip' => ['aud' => [null, 5_000_000], 'usd' => [3500, 150_000]],
    ];

    /** The days within which a payment can be refunded, as the documentation of each method says. */
    private const REFUNDABLE = [
        'affirm' => 120, 'afterpay_clearpay' => 120, 'alma' => 180, 'billie' => 365, 'cashapp' => 90, 'grabpay' => 90, 'p24' => 180, 'satispay' => 180, 'sunbit' => 180, 'twint' => 180, 'wechat_pay' => 180,
    ];

    /** Link can only be used on a page of Stripe or with Stripe.js. */
    public const LINK = 'link';

    /** Those that the page of Checkout offers when a session names none. Which ones your account has depends on your settings, which the fake does not know. */
    public const COMMON = ['afterpay_clearpay', 'alipay', 'amazon_pay', 'bancontact', 'cashapp', 'eps', 'ideal', 'klarna', 'link', 'p24', 'pay_by_bank', 'paypal', 'revolut_pay', 'twint'];

    /** Those that can hold the money until you capture it. */
    private const CAN_WAIT = [
        'affirm', 'afterpay_clearpay', 'alma', 'amazon_pay', 'billie', 'cashapp', 'kakao_pay', 'klarna', 'kr_card', 'link', 'mobilepay', 'naver_pay', 'payco', 'paypal',
        'revolut_pay', 'samsung_pay', 'satispay', 'scalapay', 'sequra', 'sunbit', 'wero',
    ];

    /**
     * Those of which only the whole amount can be captured. Checked in Stripe test mode on 2026-12-30.
     */
    private const TAKEN_WHOLE = ['affirm', 'kr_card', 'sunbit'];

    /**
     * Those that can be saved, and for what: also for payments while the customer is there, or only for those without them.
     *
     * Checked in Stripe test mode on 2026-12-30, except boleto and crypto, which the accounts that were used do not have.
     *
     * @link https://docs.stripe.com/payments/payment-methods/payment-method-support#product-support
     */
    private const SAVED = [
        'amazon_pay' => ['off_session', 'on_session'], 'bancontact' => ['off_session'], 'blik' => ['off_session'], 'boleto' => ['off_session', 'on_session'], 'cashapp' => ['off_session', 'on_session'],
        'crypto' => ['off_session'], 'ideal' => ['off_session'],
        'kakao_pay' => ['off_session', 'on_session'], 'klarna' => ['off_session', 'on_session'], 'kr_card' => ['off_session', 'on_session'], 'link' => ['off_session'],
        'naver_pay' => ['off_session', 'on_session'], 'paypal' => ['off_session', 'on_session'], 'payto' => ['off_session'], 'pix' => ['off_session'],
        'revolut_pay' => ['off_session', 'on_session'], 'satispay' => ['off_session', 'on_session'], 'sofort' => ['off_session'], 'twint' => ['off_session'], 'upi' => ['off_session', 'on_session'],
    ];

    /** Those of which Stripe does not say whether they can also be saved for payments while the customer is there. */
    private const UNKNOWN_ON_SESSION = ['crypto'];

    /**
     * Once saved, the money of these comes some time after the payment: the seconds until then. The bank tells the customer first about a payment
     * by Pix or UPI. How long blik takes is not documented, and it was some seconds in Stripe test mode.
     *
     * @link https://docs.stripe.com/payments/pix/pix-automatico#pre-debit-notifications
     * @link https://docs.stripe.com/payments/upi/upi-autopay#subsequent-payments
     * @link https://docs.stripe.com/payments/payto "typically reports the final payment status within 60 seconds"
     */
    private const TAKES = ['blik' => 60, 'payto' => 60, 'pix' => 3 * 86400, 'upi' => 86400];

    /** The most that UPI takes without the customer, in paise: "15,000 INR per automatic charge". */
    private const UPI_LIMIT = 1_500_000;

    /** The most that PayTo takes without the customer when the mandate names no amount, in cents. Checked in Stripe test mode on 2026-12-30. */
    public const PAYTO_LIMIT = 2_500_000;

    /** A bank account is saved instead: the test account that a payment with one of these leaves. */
    private const ACCOUNTS = ['bancontact' => 'pm_sepaDebit_success_be', 'ideal' => 'pm_sepaDebit_success_nl', 'sofort' => 'pm_sepaDebit_success_de'];

    /** Those that a customer can have before they agreed to anything. Paying without them then still needs a mandate. */
    private const ATTACHED_DIRECTLY = ['alipay', 'amazon_pay', 'billie', 'blik', 'boleto', 'cashapp', 'kr_card', 'naver_pay', 'paypal', 'paypay', 'payto', 'revolut_pay', 'satispay', 'twint'];

    /** What a subscription can name although it cannot be paid by it automatically, and only by invoices that are sent. */
    private const ONLY_SENT = [
        'affirm', 'alipay', 'bancontact', 'billie', 'eps', 'fpx', 'grabpay', 'ideal', 'konbini', 'mb_way', 'multibanco', 'p24', 'pay_by_bank', 'payco', 'paynow', 'promptpay',
        'swish', 'wechat_pay',
    ];

    /** The details of the customer without which Stripe refuses them, in the order in which it asks. */
    private const NEEDED = [
        'afterpay_clearpay' => ['name', 'email'], 'bizum' => ['phone'], 'boleto' => ['name', 'email', 'address', 'tax_id'], 'giropay' => ['name'], 'kakao_pay' => ['email'], 'konbini' => ['name', 'email'],
        'mb_way' => ['phone'], 'multibanco' => ['email'], 'oxxo' => ['name', 'email'], 'p24' => ['email'], 'payto' => ['name'], 'pix' => ['name', 'email', 'tax_id'], 'upi' => ['name', 'address'],
    ];

    /** Of these, the error names the detail with the parameter that it came in. */
    private const NAMED_WHOLE = ['afterpay_clearpay', 'konbini', 'mb_way', 'multibanco', 'p24', 'payto'];

    /** Those for which the customer does not leave the page, or leaves it with a code. The others need a return_url. */
    private const WITHOUT_RETURN = [
        'bizum', 'blik', 'boleto', 'konbini', 'mb_way', 'multibanco', 'oxxo', 'paynow', 'payto', 'pix', 'promptpay', 'swish', 'upi', 'wechat_pay',
    ];

    /** The customer gets a voucher and pays later, or never. */
    private const VOUCHERS = ['boleto', 'konbini', 'multibanco', 'oxxo'];

    /** The address on Stripe's test page of PayPal, for a payment method without one. */
    private const PAYER = 'fake_payer@personal.example.com';

    /** Once saved, these pay at once, also while the customer is there. The others ask them again. Checked in Stripe test mode on 2026-12-30. */
    private const PAID_AT_ONCE = ['cashapp', 'kakao_pay', 'naver_pay', 'paypal', 'twint'];

    /** What the error says when the customer does not approve the payment. Checked in Stripe test mode on 2026-12-29 and 2026-12-30. */
    private const REFUSALS = [
        'affirm' => 'payment_intent_payment_attempt_failed',
        'afterpay_clearpay' => 'payment_intent_payment_attempt_failed',
        'alipay' => 'payment_intent_payment_attempt_failed',
        'bancontact' => 'payment_method_provider_decline',
        'cashapp' => 'payment_method_provider_decline',
        'eps' => 'payment_method_provider_decline',
        'fpx' => 'payment_method_not_available',
        'grabpay' => 'payment_intent_payment_attempt_failed',
        'mobilepay' => 'payment_intent_authentication_failure',
        'p24' => 'payment_intent_authentication_failure',
        'pay_by_bank' => 'payment_intent_payment_attempt_failed',
        'paynow' => 'payment_intent_payment_attempt_expired',
        'paypal' => 'payment_intent_authentication_failure',
        'twint' => 'payment_method_provider_decline',
        'wechat_pay' => 'payment_method_provider_decline',
        'wero' => 'payment_method_provider_decline',
        'zip' => 'payment_intent_authentication_failure',
    ];

    /** The same for a setup. Checked in Stripe test mode on 2026-12-30. */
    private const SETUP_REFUSALS = [
        'bancontact' => 'payment_method_provider_decline',
        'cashapp' => 'payment_method_provider_decline',
        'ideal' => 'payment_method_customer_decline',
        'klarna' => 'payment_method_customer_decline',
        'paypal' => 'setup_intent_authentication_failure',
        'payto' => 'payment_method_customer_decline',
        'twint' => 'setup_intent_authentication_failure',
    ];

    /**
     * What happens with each of the PayIDs and accounts that Stripe has for tests, when the customer does not pay. Checked in Stripe test mode
     * on 2026-12-30 with the PayIDs. The accounts follow the documentation.
     *
     * @link https://docs.stripe.com/billing/subscriptions/payto?api-integration=subscription#test-your-integration
     */
    private const PAYTO_REFUSALS = [
        'succeed' => 'payment_method_customer_decline',
        'decline' => 'payment_method_customer_decline',
        'expire' => 'payment_method_provider_timeout',
        'insufficient_funds' => 'insufficient_funds',
        'revoke' => 'payment_method_customer_decline',
        'agreement_type_not_supported' => 'payment_method_provider_decline',
    ];

    /** The accounts for tests that do the same as those PayIDs. */
    public const PAYTO_ACCOUNTS = [
        '000123456' => 'succeed', '333333335' => 'decline', '333333337' => 'expire', '222222227' => 'insufficient_funds', '444444447' => 'revoke', '666666667' => 'agreement_type_not_supported',
    ];

    private const MESSAGES = [
        'insufficient_funds' => 'The bank account has insufficient funds to complete the purchase.',
        'payment_intent_authentication_failure' => 'The payment method failed authentication.',
        'payment_intent_payment_attempt_expired' => 'The customer did not pay in time.',
        'payment_intent_payment_attempt_failed' => 'The payment attempt failed.',
        'payment_method_customer_decline' => 'The customer did not approve the payment.',
        'payment_method_not_available' => 'The payment method is not available at the moment.',
        'payment_method_provider_decline' => 'The provider of the payment method declined the payment.',
        'payment_method_provider_timeout' => 'The customer did not answer in time.',
        'setup_attempt_failed' => 'The setup attempt failed.',
        'setup_intent_authentication_failure' => 'The payment method failed authentication.',
    ];

    /** The banks of iDEAL and what identifies them. That of ING was checked in Stripe test mode on 2026-12-30, and the others follow the specification. */
    private const IDEAL_BANKS = [
        'abn_amro' => 'ABNANL2A', 'adyen' => 'ADYBNL2A', 'asn_bank' => 'ASNBNL21', 'bunq' => 'BUNQNL2A', 'buut' => 'BUUTNL2A', 'finom' => 'FNOMNL22', 'handelsbanken' => 'HANDNL2A', 'ing' => 'INGBNL2A',
        'knab' => 'KNABNL2H', 'mollie' => 'MLLENL2A', 'n26' => 'NTSBDEB1', 'nn' => 'NNBANL2G', 'rabobank' => 'RABONL2U', 'regiobank' => 'RBRBNL21', 'revolut' => 'REVOLT21', 'sns_bank' => 'SNSBNL2A', 'triodos_bank' => 'TRIONL2U',
        'van_lanschot' => 'FVLBNL22', 'yoursafe' => 'BITSNL2A',
    ];

    /** The countries of SOFORT. Checked in Stripe test mode on 2026-12-30. */
    public const SOFORT = ['AT', 'BE', 'DE', 'ES', 'IT', 'NL'];

    /** Those that then leave no charge. */
    private const WITHOUT_CHARGE = ['ideal', 'klarna', 'mobilepay', 'p24'];

    /** @return list<string> */
    public static function types(): array
    {
        return array_keys(self::CURRENCIES);
    }

    public static function isKnown(string $type): bool
    {
        return array_key_exists($type, self::CURRENCIES);
    }

    /** @return list<string>|null Null for any. */
    public static function currencies(string $type): ?array
    {
        return self::CURRENCIES[$type];
    }

    public static function canWait(string $type): bool
    {
        return in_array($type, self::CAN_WAIT, true);
    }

    /** @return list<string> Whether, and for what, it can be saved: off_session, on_session or both. */
    public static function usages(string $type): array
    {
        return self::SAVED[$type] ?? [];
    }

    /** After how many seconds the money of a saved one comes, or null when it is there at once. */
    public static function takes(string $type): ?int
    {
        return self::TAKES[$type] ?? null;
    }

    /**
     * The most that a payment without the customer may take with the mandate of a saved one. Pix goes on with more in Stripe test mode, checked on 2026-12-30.
     *
     * @param  array<string, mixed>  $wanted  Its payment_method_options.
     */
    public static function limit(string $type, array $wanted): ?int
    {
        $amount = is_array($wanted['mandate_options'] ?? null) ? $wanted['mandate_options']['amount'] ?? null : null;

        return match ($type) {
            'payto' => is_int($amount) ? $amount : self::PAYTO_LIMIT,
            'upi' => min(is_int($amount) ? $amount : self::UPI_LIMIT, self::UPI_LIMIT),
            default => null,
        };
    }

    /**
     * Whether every payment has to be of the amount in the mandate: "fixed (the charge must equal amount)"
     *
     * @link https://docs.stripe.com/payments/payto#mandate-options
     *
     * @param  array<string, mixed>  $wanted  Its payment_method_options.
     */
    public static function isFixed(string $type, array $wanted): bool
    {
        return $type === 'payto' && is_array($wanted['mandate_options'] ?? null) && ($wanted['mandate_options']['amount_type'] ?? null) === 'fixed';
    }

    public static function isUnknown(string $type, string $usage): bool
    {
        return $usage === 'on_session' && in_array($type, self::UNKNOWN_ON_SESSION, true);
    }

    /** What Stripe takes for no payment any more, only for a payment method. */
    public static function isGone(string $type): bool
    {
        return $type === 'giropay';
    }

    /** Stripe refuses the payment when it is confirmed. Checked in Stripe test mode on 2026-12-30. */
    public static function isRefused(string $type): bool
    {
        return $type === 'sofort';
    }

    /** @return array<string, string> */
    public static function noLonger(string $type): array
    {
        return ['type' => 'card_error', 'code' => 'payment_method_not_available', 'message' => "Stripe has discontinued {$type}, so it cannot pay any more.", 'payment_method_type' => $type];
    }

    /**
     * The customer gets a new voucher for every payment, by email. So they agree to nothing ahead, and nobody can charge them without it.
     *
     * @link https://docs.stripe.com/payments/boleto/set-up-subscription
     */
    public static function asksEveryTime(string $type): bool
    {
        return $type === 'boleto';
    }

    /** Whether saving it leaves a mandate of its own. */
    public static function hasMandate(string $type): bool
    {
        return self::accountOf($type) === null && ! self::asksEveryTime($type);
    }

    /** Whether the customer has to agree to later payments in the request itself. The page of Klarna asks for that. */
    public static function needsMandate(string $type): bool
    {
        return $type !== 'klarna' && ! self::asksEveryTime($type);
    }

    /** The name of the test account that is saved instead of it, or null when it is saved itself. */
    public static function accountOf(string $type): ?string
    {
        return self::ACCOUNTS[$type] ?? null;
    }

    public static function isAttachedDirectly(string $type): bool
    {
        return in_array($type, self::ATTACHED_DIRECTLY, true);
    }

    /** Whether Stripe collects the invoices of a subscription with it. Checked in Stripe test mode on 2026-12-30. */
    public static function paysSubscriptions(string $type): bool
    {
        return isset(self::SAVED[$type]) && ! isset(self::ACCOUNTS[$type]);
    }

    public static function paysOnlySent(string $type): bool
    {
        return in_array($type, self::ONLY_SENT, true);
    }

    public static function needsReturnUrl(string $type): bool
    {
        return ! in_array($type, self::WITHOUT_RETURN, true);
    }

    /** Whether a part of the money on hold can be captured. */
    public static function takesParts(string $type): bool
    {
        return ! in_array($type, self::TAKEN_WHOLE, true);
    }

    /** Whether the money can go back. Boleto follows the documentation. OXXO was checked in Stripe test mode on 2026-12-30. */
    public static function isRefundable(string $type): bool
    {
        return ! in_array($type, ['boleto', 'oxxo'], true);
    }

    /**
     * For how many days after the payment the money can go back, or null when it always can.
     *
     * @link https://docs.stripe.com/payments/payment-methods/payment-method-support#additional-api-supportability
     */
    public static function refundableFor(string $type): ?int
    {
        return self::REFUNDABLE[$type] ?? null;
    }

    /** Whether the customer takes a voucher away, and pays it within some days. */
    public static function isVoucher(string $type): bool
    {
        return in_array($type, self::VOUCHERS, true);
    }

    /** Checked in Stripe test mode on 2026-12-30. */
    public static function ensureDetails(string $type, BillingDetails $details, Parameters $params): void
    {
        foreach (self::NEEDED[$type] ?? [] as $name) {
            if (! $details->has($name)) {
                throw StripeError::missingParameter(in_array($type, self::NAMED_WHOLE, true) ? $params->nested('billing_details', null)->name($name) : "billing_details[{$name}]");
            }
        }
    }

    /** What a customer of a test fills in on the page, as far as the type needs it. */
    public static function details(string $type, BillingDetails $given): BillingDetails
    {
        $given = isset(self::NEEDED[$type]) ? $given->filled(self::NEEDED[$type]) : $given;

        return $type === 'pix' ? $given->withDigits() : $given;
    }

    /**
     * What Stripe needs when the payment is confirmed. Checked in Stripe test mode on 2026-12-30.
     *
     * @param  array<string, mixed>  $wanted
     */
    public static function ensureOptions(string $type, array $wanted, bool $isSaved = false): void
    {
        if ($type === 'wechat_pay' && ! isset($wanted['client'])) {
            throw StripeError::missingParameter('payment_method_options[wechat_pay][client]');
        }
        if ($type === 'blik' && ! $isSaved && ! isset($wanted['code'])) {
            throw StripeError::refusedValue('A payment by blik needs payment_method_options[blik][code].');
        }
        if ($type === 'konbini' && ($wanted['confirmation_number'] ?? null) === '01234567890') { // The number of the example in the documentation.
            throw StripeError::rule("The value provided for `payment_method_options[konbini][confirmation_number]` was rejected. Use a different number, such as the customer's phone number.", code: 'payment_intent_konbini_rejected_confirmation_number');
        }
    }

    /**
     * What Stripe refuses as soon as a payment names it. Checked in Stripe test mode on 2026-12-30.
     *
     * @link https://docs.stripe.com/payments/konbini/accept-a-payment
     *
     * @param  array<string, mixed>  $wanted
     */
    public static function ensureKonbini(array $wanted): void
    {
        $name = fn (string $option): string => "payment_method_options[konbini][{$option}]";
        $number = $wanted['confirmation_number'] ?? null;
        $description = $wanted['product_description'] ?? null;
        $end = $wanted['expires_at'] ?? null;
        if (isset($wanted['expires_after_days']) && ($wanted['expires_after_days'] < 1 || $wanted['expires_after_days'] > 60)) {
            throw StripeError::outOfRange($name('expires_after_days'), 1, 60);
        }
        if (is_string($number) && preg_match('/\\A\\d{10,11}\\z/', $number) !== 1) {
            throw StripeError::refusedValue('A confirmation number has 10 or 11 digits.', $name('confirmation_number'));
        }
        if (is_string($number) && trim($number, '0') === '') {
            throw StripeError::rule('A confirmation number must not consist of only zeroes.', $name('confirmation_number'), 'payment_intent_invalid_parameter');
        }
        if (is_string($description) && preg_match_all('/./su', $description) > 22) {
            throw StripeError::refusedValue('A product description has at most 22 characters.', $name('product_description'));
        }
        if (is_string($description) && @iconv('UTF-8', 'SHIFT_JIS', $description) === false) {
            throw StripeError::refusedValue('The provided value is not encodable in Shift JIS.', $name('product_description'));
        }
        if (isset($wanted['expires_after_days'], $end)) {
            throw StripeError::refusedValue("Only one of `{$name('expires_after_days')}` or `{$name('expires_at')}` may be set.");
        }
        if (is_int($end) && ($end <= Clock::now() + 30 * 60 || $end >= Clock::now() + 61 * 86400)) { // It says 60 days, and takes some minutes more.
            throw StripeError::refusedValue('A voucher ends more than 30 minutes and less than 60 days from now.', $name('expires_at'));
        }
    }

    /** What one payment may take, or null when the limits of the method allow the amount. */
    public static function outsideLimits(string $type, int $amount, string $currency): ?StripeError
    {
        [$least, $most] = self::LIMITS[$type][$currency] ?? [null, null];
        $spoken = fn (int $limit): string => number_format($limit / 10 ** ChargeLimits::places($currency), ChargeLimits::places($currency)).' '.strtoupper($currency).($type === 'affirm' ? ' for Affirm payments.' : '');

        return match (true) {
            $least !== null && $amount < $least => StripeError::outsideLimits('amount_too_small', "Amount must be no less than {$spoken($least)}", 'amount'),
            $most !== null && $amount > $most => $type === 'oxxo'
                ? StripeError::refusedValue('Invalid parameter amount. Amount must be at most $10,000.00 MXN.', 'amount')
                : StripeError::outsideLimits('amount_too_large', "Amount must be no more than {$spoken($most)}", 'amount'),
            default => null,
        };
    }

    public static function ensureAmount(string $type, int $amount, string $currency): void
    {
        $error = self::outsideLimits($type, $amount, $currency);
        if ($error !== null) {
            throw $error;
        }
    }

    /** Whether the customer agreed to a payment that then does not come. */
    public static function failsAfterwards(PaymentMethod $method): bool
    {
        return $method->testsPayTo === 'insufficient_funds';
    }

    /** @return array<string, string> */
    public static function refusal(PaymentMethod $method): array
    {
        $type = $method->type();
        if (self::isVoucher($type) || in_array($type, ['paynow', 'pix'], true)) { // Checked in Stripe test mode on 2026-12-30 with multibanco, konbini and paynow.
            $code = 'payment_intent_payment_attempt_expired';

            return ['type' => 'card_error', 'code' => $code, 'message' => self::MESSAGES[$code], 'payment_method_type' => $type];
        }
        $code = self::PAYTO_REFUSALS[$method->testsPayTo ?? ''] ?? self::REFUSALS[$type] ?? 'payment_method_customer_decline';

        return [
            'type' => self::leavesCharge($type) ? 'card_error' : 'invalid_request_error',
            'code' => $code,
            ...match (true) {
                $type === 'klarna' => ['decline_code' => 'klarna_payment_declined'],
                $type === 'affirm' => ['decline_code' => 'affirm_checkout_canceled'],
                $type === 'fpx' => ['decline_code' => $code],
                $type === 'cashapp' => ['decline_code' => 'cashapp_customer_request_declined'],
                in_array($type, ['wechat_pay', 'wero'], true) => ['decline_code' => 'partner_generic_decline'],
                default => self::leavesCharge($type) ? ['decline_code' => 'generic_decline'] : [],
            },
            'message' => self::MESSAGES[$code],
            'payment_method_type' => $type,
        ];
    }

    /** @return array<string, string> */
    public static function setupRefusal(PaymentMethod $method): array
    {
        $type = $method->type();
        $code = self::PAYTO_REFUSALS[$method->testsPayTo ?? ''] ?? self::SETUP_REFUSALS[$type] ?? 'setup_attempt_failed';

        return $type === 'ideal'
            ? ['type' => 'invalid_request_error', 'code' => $code, 'message' => self::MESSAGES[$code], 'payment_method_type' => $type]
            : ['type' => 'card_error', 'code' => $code, 'decline_code' => 'generic_decline', 'message' => self::MESSAGES[$code], 'payment_method_type' => $type];
    }

    /** Whether a saved one pays at once while the customer is there. */
    public static function paysAtOnce(string $type): bool
    {
        return in_array($type, self::PAID_AT_ONCE, true);
    }

    /**
     * Why the money of PayTo did not come although the customer had agreed. Checked in Stripe test mode on 2026-12-30.
     *
     * @return array<string, string>
     */
    public static function failure(): array
    {
        $code = 'insufficient_funds';

        return ['type' => 'card_error', 'code' => $code, 'decline_code' => 'generic_decline', 'message' => self::MESSAGES[$code], 'payment_method_type' => 'payto'];
    }

    /**
     * Why a saved one could not be charged without the customer.
     *
     * @return array<string, string>
     */
    public static function declineLater(string $type): array
    {
        $code = 'payment_method_provider_decline';

        return ['type' => 'card_error', 'code' => $code, 'decline_code' => 'generic_decline', 'message' => self::MESSAGES[$code], 'payment_method_type' => $type];
    }

    public static function leavesCharge(string $type): bool
    {
        return ! in_array($type, self::WITHOUT_CHARGE, true);
    }

    /**
     * @param  array<string, mixed>  $wanted  What the request gave.
     * @return array<string, mixed> As a payment shows it.
     */
    public static function options(string $type, array $wanted = []): array
    {
        return $wanted + match ($type) {
            'afterpay_clearpay', 'billie', 'swish' => ['reference' => null],
            'amazon_pay' => ['express_checkout_element_session_id' => null],
            'bancontact' => ['preferred_language' => 'en'],
            'boleto', 'oxxo' => ['expires_after_days' => 3],
            'klarna' => ['preferred_locale' => null],
            'konbini' => ['confirmation_number' => null, 'expires_after_days' => null, 'expires_at' => null, 'product_description' => null],
            'link' => ['persistent_token' => null],
            'paypal' => ['preferred_locale' => null, 'reference' => null],
            'pix' => ['expires_after_seconds' => null, 'expires_at' => null],
            'sofort' => ['preferred_language' => null],
            'upi' => ['flow' => null],
            'wechat_pay' => ['app_id' => null, 'client' => null],
            default => [],
        };
    }

    /**
     * What the payment method says about itself. Only PayPal says more once it has paid.
     *
     * @return array<string, mixed>|stdClass
     */
    public static function method(PaymentMethod $method): array|stdClass
    {
        return match ($method->type()) {
            'bizum', 'blik' => ['buyer_id' => null],
            'boleto' => ['tax_id' => $method->billingDetails->taxId() ?? ''],
            'cashapp' => $method->isApproved ? ['buyer_id' => 'test_buyer_id', 'cashtag' => '$test_cashtag'] : ['buyer_id' => null, 'cashtag' => null],
            'eps', 'p24' => ['bank' => $method->bank],
            'fpx' => ['bank' => $method->bank],
            'sofort' => ['country' => $method->bank],
            'payto' => ($method->holder ?? []) + ['bsb_number' => null, 'last4' => null, 'pay_id' => null],
            'kr_card' => ['brand' => null, 'last4' => null],
            'link' => ['email' => $method->billingDetails->email()],
            'naver_pay' => ['buyer_id' => $method->isApproved ? 'testmode_fake_buyer_id' : null, 'funding' => $method->bank ?? 'card'],
            'pix' => ['fingerprint' => $method->fingerprint()],
            'upi' => ['vpa' => $method->mandate === null ? null : 'testbuyer@bank'],
            'ideal' => ['bank' => $method->bank, 'bic' => self::IDEAL_BANKS[$method->bank ?? ''] ?? null],
            'paypal' => match (true) {
                ! $method->isApproved => ['country' => null, 'payer_email' => null, 'payer_id' => null],
                $method->mandate !== null => ['country' => 'GB', 'payer_email' => self::PAYER, 'payer_id' => 'STRIPEFAKE123'], // As the page for saving it says.
                default => ['country' => 'FR', 'payer_email' => $method->billingDetails->email() ?? self::PAYER, 'payer_id' => 'STRIPEFAKE123'],
            },
            default => new stdClass,
        };
    }

    /** The name that the bank gives on Stripe's test page. The account that is saved has it too. */
    public static function ownerOf(string $type): string
    {
        return $type === 'ideal' ? 'John Smith' : 'Jenny Rosen';
    }

    /** @return array<string, mixed>|stdClass What the attempt to save it says. Checked in Stripe test mode on 2026-12-30. */
    public static function inSetupAttempt(PaymentMethod $method, bool $isSaved): array|stdClass
    {
        $account = ['generated_sepa_debit' => $isSaved ? $method->generatedAccount : null, 'generated_sepa_debit_mandate' => $isSaved ? $method->mandate : null];

        return match ($method->type()) {
            'bancontact' => ($isSaved
                ? ['bank_code' => 'VAPE', 'bank_name' => 'VAN DE PUT & CO', 'bic' => 'VAPEBE22', 'iban_last4' => '7061', 'verified_name' => self::ownerOf('bancontact')]
                : ['bank_code' => null, 'bank_name' => null, 'bic' => null, 'iban_last4' => null, 'verified_name' => null]) + ['preferred_language' => null] + $account,
            'ideal' => ($isSaved
                ? ['bank' => 'rabobank', 'bic' => 'RABONL2U', 'iban_last4' => '5264', 'verified_name' => self::ownerOf('ideal')]
                : ['bank' => null, 'bic' => null, 'iban_last4' => null, 'verified_name' => null]) + $account,
            'naver_pay' => ['buyer_id' => $isSaved ? 'testmode_fake_buyer_id' : ''],
            default => new stdClass,
        };
    }

    /**
     * What the charge says about it, with the names and banks of Stripe's test page.
     *
     * @param  bool  $isPaid  Whether the customer approved it.
     * @param  bool  $isTaken  Whether the money was taken, and is not only on hold.
     * @param  string  $mandate  What the customer agreed to for this payment only.
     * @return array<string, mixed>|stdClass
     */
    public static function charge(PaymentMethod $method, string $transaction, bool $isPaid, bool $isTaken, string $mandate): array|stdClass
    {
        $later = $isTaken ? $transaction : null;
        $country = $isPaid ? $method->billingDetails->address()['country'] ?? null : null;

        return match ($method->type()) {
            // Checked in Stripe test mode: affirm, afterpay_clearpay, alipay, bizum, blik, kakao_pay, multibanco, naver_pay, payco, pix, samsung_pay, satispay,
            // twint, alma, billie, grabpay, konbini, mobilepay, paynow, paypay and payto on 2026-12-30, and the older ones on 2026-12-29. The rest follow the specification.
            'affirm' => ['transaction_id' => $isPaid ? $transaction : null],
            'afterpay_clearpay' => ['order_id' => $isPaid ? substr($transaction, 0, 12) : null, 'reference' => null],
            'alipay' => ['fingerprint' => null, 'transaction_id' => null],
            'alma' => ($isPaid ? ['installments' => ['count' => 2]] : []) + ['transaction_id' => $transaction],
            'billie', 'satispay', 'scalapay', 'sunbit' => ['transaction_id' => $transaction],
            'grabpay' => ['transaction_id' => null],
            'sequra' => ['transaction_id' => $later],
            'bizum' => ['buyer_id' => 'testmode_fake_buyer_id', 'transaction_id' => 'test_partner_transaction_id'],
            'blik' => ['buyer_id' => null],
            'boleto' => ['tax_id' => $method->billingDetails->taxId() ?? ''],
            'cashapp' => ['buyer_id' => 'test_buyer_id', 'cashtag' => '$test_cashtag', 'transaction_id' => $isPaid ? $transaction : null],
            'crypto' => ['buyer_address' => null, 'network' => null, 'token_currency' => null, 'transaction_hash' => null],
            'fpx' => ['bank' => $method->bank, 'transaction_id' => null],
            'kakao_pay', 'naver_pay', 'payco', 'samsung_pay' => ['buyer_id' => $isPaid ? 'testmode_fake_buyer_id' : 'test_buyer_id', 'transaction_id' => 'test_partner_transaction_id'],
            'twint' => $method->mandate === null ? new stdClass : ['mandate' => $method->mandate],
            'konbini' => ['store' => ['chain' => $isPaid ? 'familymart' : null]],
            'kr_card' => ['brand' => null, 'buyer_id' => match (true) {
                ! $isPaid => '',
                $method->mandate !== null => 'mock_buyer_id',
                default => 'testmode_fake_buyer_id',
            }, 'last4' => null, 'transaction_id' => $transaction],
            'link' => ['country' => null],
            'mobilepay' => ['card' => ['brand' => 'visa', 'country' => 'US', 'exp_month' => 12, 'exp_year' => 2034, 'last4' => '4242']],
            'multibanco' => ['entity' => '12345', 'reference' => '123456789'],
            'oxxo' => ['number' => $isPaid ? NextAction::OXXO_NUMBER : null],
            'paynow' => ['reference' => substr($transaction, 0, 20)],
            'paypay' => ['fingerprint' => null],
            'pix' => ['bank_transaction_id' => null, 'fingerprint' => $method->fingerprint(), ...($method->mandate === null ? [] : ['mandate' => $method->mandate])],
            'promptpay' => ['reference' => null],
            'payto' => ($method->holder ?? []) + ['bsb_number' => null, 'last4' => null, 'mandate' => $method->mandate ?? $mandate, 'pay_id' => null],
            'sofort' => [
                'bank_code' => null, 'bank_name' => null, 'bic' => null, 'country' => $method->bank, 'generated_sepa_debit' => null, 'generated_sepa_debit_mandate' => null, 'iban_last4' => null,
                'preferred_language' => null, 'verified_name' => null,
            ],
            'swish' => ['fingerprint' => $method->fingerprint(), 'payment_reference' => null, 'verified_phone_last4' => null],
            'upi' => ['vpa' => 'success@stripeupi'],
            'wechat_pay' => ['fingerprint' => null, 'transaction_id' => null],
            'amazon_pay', 'revolut_pay' => ['funding' => ['type' => null], 'transaction_id' => $transaction],
            'bancontact' => [
                ...($isPaid ? ['bank_code' => 'VAPE', 'bank_name' => 'VAN DE PUT & CO', 'bic' => 'VAPEBE22'] : ['bank_code' => null, 'bank_name' => null, 'bic' => null]),
                'generated_sepa_debit' => $method->generatedAccount,
                'generated_sepa_debit_mandate' => $method->generatedAccount === null ? null : $method->mandate,
                'iban_last4' => $isPaid ? '7061' : null,
                'preferred_language' => 'en',
                'verified_name' => $isPaid ? 'Jenny Rosen' : null,
            ],
            'eps' => ['bank' => null, 'verified_name' => $isPaid ? 'Jenny Rosen' : null],
            'ideal' => ['bank' => 'rabobank', 'bic' => 'RABONL2U', 'generated_sepa_debit' => $method->generatedAccount, 'generated_sepa_debit_mandate' => $method->generatedAccount === null ? null : $method->mandate, 'iban_last4' => '5264', 'transaction_id' => "test_{$transaction}", 'verified_name' => 'John Smith'],
            // The customer chooses one of its offers there. Here it is always the same one, and a method that was saved pays at once.
            'klarna' => ['payer_details' => $country === null ? null : ['address' => ['country' => $country]], 'payment_method_category' => match (true) {
                ! $isPaid => null, $method->setUpFor !== null => 'pay_now', default => 'pay_in_installments'
            }, 'preferred_locale' => $country === null ? null : "en-{$country}"],
            'p24' => ['bank' => 'ing', 'reference' => 'P24-000-000-000', 'verified_name' => 'Jenny Rosen'],
            'paypal' => [
                'country' => $isPaid ? 'FR' : null,
                'payer_email' => $isPaid ? $method->billingDetails->email() ?? self::PAYER : null,
                'payer_id' => $isPaid ? 'STRIPEFAKE123' : null,
                'payer_name' => $isPaid ? 'Name Surname' : null,
                'seller_protection' => $isPaid ? ['dispute_categories' => ['product_not_received', 'fraudulent'], 'status' => 'eligible'] : null,
                'transaction_id' => $isTaken ? $transaction : null,
            ],
            default => new stdClass,
        };
    }
}
