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
 * Wero and Zip. The others were checked until the customer goes there. Those that no account could use, such as Swish and PayPay, follow the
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
     * Checked in Stripe test mode on 2026-12-30, except boleto, crypto and payto, which the accounts that were used do not have.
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
    private const UNKNOWN_ON_SESSION = ['crypto', 'payto'];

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

    /** A bank account is saved instead: the test account that a payment with one of these leaves. */
    private const ACCOUNTS = ['bancontact' => 'pm_sepaDebit_success_be', 'ideal' => 'pm_sepaDebit_success_nl', 'sofort' => 'pm_sepaDebit_success_de'];

    /** Those that a customer can have before they agreed to anything. Paying without them then still needs a mandate. */
    private const ATTACHED_DIRECTLY = ['alipay', 'amazon_pay', 'blik', 'boleto', 'cashapp', 'kr_card', 'naver_pay', 'paypal', 'revolut_pay', 'satispay', 'twint'];

    /** What a subscription can name although it cannot be paid by it automatically, and only by invoices that are sent. */
    private const ONLY_SENT = [
        'affirm', 'alipay', 'bancontact', 'billie', 'eps', 'fpx', 'grabpay', 'ideal', 'konbini', 'mb_way', 'multibanco', 'p24', 'pay_by_bank', 'payco', 'paynow', 'promptpay',
        'swish', 'wechat_pay',
    ];

    /** The details of the customer without which Stripe refuses them, in the order in which it asks. */
    private const NEEDED = [
        'afterpay_clearpay' => ['name', 'email'], 'bizum' => ['phone'], 'boleto' => ['name', 'email', 'address', 'tax_id'], 'giropay' => ['name'], 'kakao_pay' => ['email'], 'konbini' => ['name', 'email'],
        'mb_way' => ['phone'], 'multibanco' => ['email'], 'oxxo' => ['name', 'email'], 'p24' => ['email'], 'pix' => ['name', 'email', 'tax_id'], 'upi' => ['name', 'address'],
    ];

    /** Of these, the error names the detail with the parameter that it came in. */
    private const NAMED_WHOLE = ['afterpay_clearpay', 'mb_way', 'multibanco', 'p24'];

    /** What payment_method_options takes for each. */
    private const OPTIONS = [
        'afterpay_clearpay' => ['reference'], 'billie' => ['reference'], 'blik' => ['code'], 'boleto' => ['expires_after_days'],
        'konbini' => ['confirmation_number', 'expires_after_days', 'expires_at', 'product_description'], 'klarna' => ['currency', 'on_demand', 'preferred_locale', 'subscriptions'], 'oxxo' => ['expires_after_days'],
        'paypal' => ['preferred_locale', 'reference', 'risk_correlation_id'], 'pix' => ['expires_after_seconds', 'expires_at', 'mandate_options'], 'sofort' => ['preferred_language'], 'swish' => ['reference'], 'upi' => ['mandate_options'],
        'payto' => ['mandate_options'], 'wechat_pay' => ['app_id', 'client'],
    ];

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
        'p24' => 'payment_intent_authentication_failure',
        'pay_by_bank' => 'payment_intent_payment_attempt_failed',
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
        'twint' => 'setup_intent_authentication_failure',
    ];

    private const MESSAGES = [
        'payment_intent_authentication_failure' => 'The payment method failed authentication.',
        'payment_intent_payment_attempt_expired' => 'The customer did not pay in time.',
        'payment_intent_payment_attempt_failed' => 'The payment attempt failed.',
        'payment_method_customer_decline' => 'The customer did not approve the payment.',
        'payment_method_not_available' => 'The payment method is not available at the moment.',
        'payment_method_provider_decline' => 'The provider of the payment method declined the payment.',
        'setup_attempt_failed' => 'The setup attempt failed.',
        'setup_intent_authentication_failure' => 'The payment method failed authentication.',
    ];

    /** The countries of SOFORT. Checked in Stripe test mode on 2026-12-30. */
    public const SOFORT = ['AT', 'BE', 'DE', 'ES', 'IT', 'NL'];

    /** Those that then leave no charge. */
    private const WITHOUT_CHARGE = ['ideal', 'klarna', 'p24'];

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
            'payto' => is_int($amount) ? $amount : null,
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

    /** @return list<string> */
    public static function optionNames(string $type): array
    {
        return self::OPTIONS[$type] ?? [];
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
    }

    /** @return array<string, string> */
    public static function refusal(string $type): array
    {
        if (self::isVoucher($type)) { // Checked in Stripe test mode on 2026-12-30 with multibanco.
            $code = 'payment_intent_payment_attempt_expired';

            return ['type' => 'card_error', 'code' => $code, 'message' => self::MESSAGES[$code], 'payment_method_type' => $type];
        }
        $code = self::REFUSALS[$type] ?? 'payment_method_customer_decline';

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
    public static function setupRefusal(string $type): array
    {
        $code = self::SETUP_REFUSALS[$type] ?? 'setup_attempt_failed';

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
        unset($wanted['code'], $wanted['risk_correlation_id']); // They are used up.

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
            'eps', 'p24' => ['bank' => null],
            'fpx' => ['bank' => $method->bank],
            'sofort' => ['country' => $method->bank],
            'payto' => ($method->holder ?? []) + ['bsb_number' => null, 'last4' => null, 'pay_id' => null],
            'kr_card' => ['brand' => null, 'last4' => null],
            'link' => ['email' => $method->billingDetails->email()],
            'naver_pay' => ['buyer_id' => $method->isApproved ? 'testmode_fake_buyer_id' : null, 'funding' => 'card'],
            'pix' => ['fingerprint' => $method->fingerprint()],
            'upi' => ['vpa' => $method->mandate === null ? null : 'testbuyer@bank'],
            'ideal' => ['bank' => null, 'bic' => null],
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
     * @return array<string, mixed>|stdClass
     */
    public static function charge(PaymentMethod $method, string $transaction, bool $isPaid, bool $isTaken): array|stdClass
    {
        $later = $isTaken ? $transaction : null;
        $country = $isPaid ? $method->billingDetails->address()['country'] ?? null : null;

        return match ($method->type()) {
            // Checked in Stripe test mode: affirm, afterpay_clearpay, alipay, bizum, blik, kakao_pay, multibanco, naver_pay, payco, pix, samsung_pay, satispay
            // and twint on 2026-12-30, and the older ones on 2026-12-29. The rest follow the specification.
            'affirm' => ['transaction_id' => $isPaid ? $transaction : null],
            'afterpay_clearpay' => ['order_id' => $isPaid ? substr($transaction, 0, 12) : null, 'reference' => null],
            'alipay' => ['fingerprint' => null, 'transaction_id' => null],
            'alma' => ['installments' => ['count' => 3], 'transaction_id' => $later],
            'satispay', 'scalapay', 'sunbit' => ['transaction_id' => $transaction],
            'billie', 'grabpay', 'sequra' => ['transaction_id' => $later],
            'bizum' => ['buyer_id' => 'testmode_fake_buyer_id', 'transaction_id' => 'test_partner_transaction_id'],
            'blik' => ['buyer_id' => null],
            'boleto' => ['tax_id' => $method->billingDetails->taxId() ?? ''],
            'cashapp' => ['buyer_id' => 'test_buyer_id', 'cashtag' => '$test_cashtag', 'transaction_id' => $isPaid ? $transaction : null],
            'crypto' => ['buyer_address' => null, 'network' => null, 'token_currency' => null, 'transaction_hash' => null],
            'fpx' => ['bank' => $method->bank, 'transaction_id' => null],
            'kakao_pay', 'naver_pay', 'payco', 'samsung_pay' => ['buyer_id' => $isPaid ? 'testmode_fake_buyer_id' : 'test_buyer_id', 'transaction_id' => 'test_partner_transaction_id'],
            'twint' => $method->mandate === null ? new stdClass : ['mandate' => $method->mandate],
            'konbini' => ['store' => ['chain' => 'lawson']],
            'kr_card' => ['brand' => null, 'buyer_id' => match (true) {
                ! $isPaid => '',
                $method->mandate !== null => 'mock_buyer_id',
                default => 'testmode_fake_buyer_id',
            }, 'last4' => null, 'transaction_id' => $transaction],
            'link' => ['country' => null],
            'mobilepay' => ['card' => null],
            'multibanco' => ['entity' => '12345', 'reference' => '123456789'],
            'oxxo' => ['number' => $isPaid ? NextAction::OXXO_NUMBER : null],
            'paynow' => ['location' => null, 'reader' => null, 'reference' => null],
            'paypay' => ['fingerprint' => $method->fingerprint()],
            'pix' => ['bank_transaction_id' => null, 'fingerprint' => $method->fingerprint(), ...($method->mandate === null ? [] : ['mandate' => $method->mandate])],
            'promptpay' => ['reference' => null],
            'payto' => ($method->holder ?? []) + ['bsb_number' => null, 'last4' => null, ...($method->mandate === null ? [] : ['mandate' => $method->mandate]), 'pay_id' => null],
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
