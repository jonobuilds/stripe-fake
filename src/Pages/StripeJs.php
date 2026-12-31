<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Pages;

use JonoBuilds\StripeFake\ApiVersion;
use JonoBuilds\StripeFake\BillingDetails;
use JonoBuilds\StripeFake\Browser;
use JonoBuilds\StripeFake\BrowserSetup;
use JonoBuilds\StripeFake\ChargeLimits;
use JonoBuilds\StripeFake\Clock;
use JonoBuilds\StripeFake\DetailTokens;
use JonoBuilds\StripeFake\Events;
use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use JonoBuilds\StripeFake\FinancialConnections;
use JonoBuilds\StripeFake\Id;
use JonoBuilds\StripeFake\Identity;
use JonoBuilds\StripeFake\Inside;
use JonoBuilds\StripeFake\Library;
use JonoBuilds\StripeFake\LostConnection;
use JonoBuilds\StripeFake\Parameters;
use JonoBuilds\StripeFake\PaymentIntent;
use JonoBuilds\StripeFake\PaymentIntents;
use JonoBuilds\StripeFake\PaymentMethod;
use JonoBuilds\StripeFake\PaymentTypes;
use JonoBuilds\StripeFake\Record;
use JonoBuilds\StripeFake\RecordedRequest;
use JonoBuilds\StripeFake\RedirectMethods;
use JonoBuilds\StripeFake\SetupIntent;
use JonoBuilds\StripeFake\SetupIntents;
use JonoBuilds\StripeFake\StripeError;
use JonoBuilds\StripeFake\TestBankAccounts;
use JonoBuilds\StripeFake\TestCards;
use JonoBuilds\StripeFake\Tree;
use JonoBuilds\StripeFake\Vault;
use JonoBuilds\StripeFake\VerificationTimes;
use SensitiveParameter;

/**
 * What stripe.js, the stand-in for Stripe's JavaScript, asks the local server. It knows no more than a publishable key and the client
 * secrets on the page allow.
 *
 * @internal
 *
 * @link https://docs.stripe.com/js
 */
final readonly class StripeJs
{
    /** The wallets of a browser, which hold cards. @link https://docs.stripe.com/elements/express-checkout-element */
    private const WALLETS = ['apple_pay', 'google_pay'];

    /** What a customer agrees to when they pay in a way that needs a mandate. */
    private const AGREED = ['customer_acceptance' => ['type' => 'online', 'online' => ['ip_address' => '127.0.0.1', 'user_agent' => 'stripe-fake']]];

    /** Stripe's test accounts for tokens, by country and the number that a customer types. @link https://docs.stripe.com/connect/testing#account-numbers */
    private const BANK_TOKENS = [
        'US000123456789' => 'btok_us_verified', 'US000111111116' => 'btok_us_verified_noAccount', 'US000111111113' => 'btok_us_verified_accountClosed',
        'US000222222227' => 'btok_us_verified_insufficientFunds', 'US000333333335' => 'btok_us_verified_debitNotAuthorized', 'GBGB82WEST12345698765432' => 'btok_gb',
    ];

    public function __construct(
        private Library $library,
        private Vault $vault,
        private PaymentIntents $payments,
        private SetupIntents $setups,
        private Inside $inside,
        private CheckoutElements $sessions,
        private FinancialConnections $connections,
        private Identity $identity,
        private Events $events,
    ) {}

    /** @return list<string> The types that the script knows. */
    public static function types(): array
    {
        return [PaymentTypes::CARD, ...PaymentTypes::debits(), ...array_values(array_filter(RedirectMethods::types(), fn (string $type): bool => ! RedirectMethods::isGone($type) && ! RedirectMethods::isRefused($type)))];
    }

    /**
     * The script itself, which an application loads in place of the one from js.stripe.com.
     *
     * @param  string  $release  The release that the address names, such as endive, or v3.
     * @param  string  $address  Where a browser finds the server.
     */
    public static function script(string $release, string $address): string
    {
        $script = (string) file_get_contents(__DIR__.'/stripe.js');
        $texts = array_values(array_filter(Words::texts(), fn (string $text): bool => str_contains($script, "'{$text}'") || str_contains($script, "\"{$text}\"")));

        return strtr($script, [
            "'__WORDS__'" => json_encode(Words::everywhere($texts), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            "'__SHARED__'" => json_encode(Words::shared(), JSON_THROW_ON_ERROR),
            "'__RELEASE__'" => $release === 'v3' ? '3' : json_encode($release, JSON_THROW_ON_ERROR),
            "'__CURRENCIES__'" => json_encode(ChargeLimits::currencies(), JSON_THROW_ON_ERROR),
            '__COUNTRIES__' => Html::COUNTRIES,
            "'__NAMES__'" => json_encode(CardForm::NAMES, JSON_THROW_ON_ERROR),
            "'__TAX_IDS__'" => json_encode(TaxIdForm::TYPES, JSON_THROW_ON_ERROR),
            "'__SERVER__'" => json_encode($address, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
        ]);
    }

    /** The script for the parts of a dashboard, which Stripe has at connect-js.stripe.com. */
    public static function connect(string $address): string
    {
        return strtr((string) file_get_contents(__DIR__.'/connect.js'), [
            "'__COMPONENTS__'" => json_encode(DashboardScreen::COMPONENTS, JSON_THROW_ON_ERROR),
            "'__SERVER__'" => json_encode($address, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
        ]);
    }

    /** Whether a client secret belongs to something of this fake. */
    public function knows(#[SensitiveParameter] string $secret): bool
    {
        return $this->intent($secret) !== null || $this->sessions->session($secret) !== null || $this->customerSession($secret) !== null
            || $this->withSecret('financial_connections.session', 'client_secret', $secret) !== null || $this->withSecret(Identity::SESSION, 'client_secret', $secret) !== null
            || $this->withSecret('ephemeral_key', '_secret', $secret) !== null;
    }

    private function withSecret(string $kind, string $field, #[SensitiveParameter] string $secret): ?Record
    {
        foreach ($secret === '' ? [] : $this->library->everywhere($kind) as $record) {
            if (hash_equals($record->text($field) ?? '', $secret)) {
                return $record;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $asked  What to do, and what that needs.
     * @return array<string, mixed>
     */
    public function answer(#[SensitiveParameter] array $asked, ApiVersion $version): array
    {
        $account = Html::text($asked, 'account');
        $account = $account === '' ? null : $account;
        $locale = Html::text($asked, 'locale');
        Words::speak($locale === '' ? 'en' : $locale);

        return match (Html::text($asked, 'do')) {
            'open' => $this->open($asked, $account, $version),
            'retrieve' => $this->show($this->named($asked, $account), $version),
            'confirm' => $this->confirm($asked, $account, $version),
            'approve' => $this->authenticate($this->named($asked, $account), true, $version),
            'refuse' => $this->authenticate($this->named($asked, $account), false, $version),
            'payment_method' => ['paymentMethod' => ForBrowser::method($this->make(Tree::map($asked, 'data'), $account, $version)->toArray($version)) + ['shared_payment_granted_token' => null]],
            'confirmation_token' => ['confirmationToken' => self::shownToken($this->makeConfirmationToken($asked, $account, $version)->toArray($version))],
            'verify' => $this->verify($asked, $account, $version),
            'collect_bank' => $this->collectBank($asked, $account, $version),
            'connect_bank' => $this->connectBank($asked, $account, $version),
            'identity' => $this->identify($asked, $account),
            'issued_card' => $this->issuedCard($asked, $account),
            'session', 'session_code', 'session_no_code', 'session_shipping', 'session_quantity', 'session_optional', 'session_tax_id', 'session_place', 'session_currency', 'session_confirm' => $this->sessions->answer($asked, $account, Html::text($asked, 'saved') ?: (is_array($asked['data'] ?? null) ? self::wayOf(Tree::map($asked, 'data')) : null)),
            'token' => ['token' => $this->makeToken($asked, $account, $version)],
            default => throw new StripeFakeException('The page asked stripe-fake for something that it does not know.'),
        };
    }

    private function intent(#[SensitiveParameter] string $secret): PaymentIntent|SetupIntent|null
    {
        $id = explode('_secret_', $secret, 2)[0];
        $one = $this->payments->onAnyAccount($id) ?? $this->setups->onAnyAccount($id);

        return $one !== null && hash_equals($one->clientSecret(), $secret) ? $one : null;
    }

    /** @param  array<string, mixed>  $asked */
    private function named(#[SensitiveParameter] array $asked, ?string $account): PaymentIntent|SetupIntent
    {
        $secret = Html::text($asked, 'secret');
        $one = $this->intent($secret);
        $id = explode('_secret_', $secret, 2)[0];

        if ($one !== null && $one->account === $account) {
            return $one;
        }
        [$kind, $name, $known] = str_starts_with($id, 'seti') ? ['setup_intent', 'SetupIntent', $this->setups->onAnyAccount($id)] : ['payment_intent', 'PaymentIntent', $this->payments->onAnyAccount($id)];

        throw $known !== null && $known->account === $account
            ? StripeError::rule("The client_secret provided does not match the client_secret associated with the {$name}.", 'client_secret', "{$kind}_invalid_parameter")
            : StripeError::rule("No such {$kind}: '{$id}'", 'intent', 'resource_missing');
    }

    /** @return array<string, mixed> */
    private function show(PaymentIntent|SetupIntent $of, ApiVersion $version): array
    {
        $refused = $this->vault->card($of->refusedMethod)?->toArray($version);

        return $of instanceof PaymentIntent
            ? ['paymentIntent' => ForBrowser::payment($of->toArray($version), $refused)]
            : ['setupIntent' => ForBrowser::setup($of->toArray($version), $refused)];
    }

    /**
     * What the Payment Element needs to know before it shows anything.
     *
     * @param  array<string, mixed>  $asked
     * @return array<string, mixed>
     */
    private function open(array $asked, ?string $account, ApiVersion $version): array
    {
        $secret = Html::text($asked, 'secret');
        if ($secret !== '') {
            $one = $this->named($asked, $account);
            $isPayment = $one instanceof PaymentIntent;
            if (! in_array(Html::text($asked, 'release'), ['acacia', 'basil'], true)) {
                self::ensureIsOpen($one);
            }
            $about = [
                'mode' => $isPayment ? 'payment' : 'setup',
                'amount' => $isPayment ? $one->amount : null,
                'currency' => $isPayment ? $one->currency : null,
                'status' => $one->status,
                'saves' => ! $isPayment || $one->setupFutureUsage !== null,
                'ways' => $this->ways(
                    $one->types->types,
                    $isPayment ? $one->currency : null,
                    $isPayment ? $one->captureMethod : 'automatic',
                    $isPayment ? $one->setupFutureUsage ?? ($one->invoice === null ? null : 'off_session') : $one->usage,
                    ($one->automaticPaymentMethods['allow_redirects'] ?? null) !== 'never',
                ),
            ];
        } else {
            $mode = Html::text($asked, 'mode');
            $types = Tree::words($asked, 'types');
            $currency = strtolower(Html::text($asked, 'currency'));
            $usage = Html::text($asked, 'setupFutureUsage');
            $usage = $usage === '' && $mode !== 'payment' ? 'off_session' : $usage;
            $amount = Html::number($asked, 'amount');
            if ($amount > 0 && ChargeLimits::isTooSmall($amount, $currency)) {
                return ['error' => ['type' => 'validation_error', 'message' => "No valid payment method types for this configuration. Please ensure that you have activated payment methods compatible with your chosen currency in your dashboard (https://dashboard.stripe.com/settings/payment_methods) and that the `amount` ({$amount}) is not lower than the `currency` ({$currency}) minimum: https://stripe.com/docs/currencies#minimum-and-maximum-charge-amounts."]];
            }
            $about = [
                'mode' => $mode,
                'amount' => $amount,
                'currency' => $currency,
                'status' => 'requires_payment_method',
                'saves' => $usage !== '',
                'ways' => $this->ways($types === [] ? [PaymentTypes::CARD] : $types, $mode === 'setup' ? null : $currency, Html::text($asked, 'captureMethod'), $usage === '' ? null : $usage, true),
            ];
        }
        $about['ways'] = array_values(array_diff($about['ways'], Tree::words($asked, 'excluded')));
        $customer = Html::text($asked, 'customerSession');

        return $about + ($customer === '' ? [] : $this->saved($customer, $account, $version));
    }

    /**
     * The types that the fake can take on a page. As a payment says itself, it only takes cards unless the application names other types.
     *
     * @param  list<string>  $types
     * @param  string|null  $usage  What it is saved for, or null when it is not saved.
     * @param  bool  $mayLeave  Whether the customer can go to another page.
     * @return list<string>
     */
    private function ways(array $types, ?string $currency, string $captureMethod, ?string $usage, bool $mayLeave): array
    {
        return array_values(array_filter(array_unique($types), function (string $type) use ($currency, $captureMethod, $usage, $mayLeave): bool {
            if (! in_array($type, self::types(), true) || (RedirectMethods::isKnown($type) && (($usage !== null && ! in_array($usage, RedirectMethods::usages($type), true)) || (! $mayLeave && RedirectMethods::needsReturnUrl($type) && $type !== RedirectMethods::LINK)))) {
                return false;
            }
            try {
                if ($currency !== null) {
                    PaymentTypes::ensureTakes($type, $currency, $captureMethod);
                }

                return true;
            } catch (StripeError) {
                return false;
            }
        }));
    }

    private function customerSession(#[SensitiveParameter] string $secret): ?Record
    {
        foreach (str_starts_with($secret, 'cuss_') ? $this->library->everywhere('customer_session') : [] as $session) {
            if (hash_equals($session->text('client_secret') ?? '', $secret)) {
                return $session;
            }
        }

        return null;
    }

    /**
     * The cards that the customer may choose again.
     *
     * @link https://docs.stripe.com/payments/save-customer-payment-methods
     *
     * @return array<string, mixed>
     */
    private function saved(#[SensitiveParameter] string $secret, ?string $account, ApiVersion $version): array
    {
        $session = $this->customerSession($secret);
        if ($session === null || $session->account !== $account || $session->number('expires_at') < Clock::now()) {
            throw StripeError::rule('The client secret of the customer session is unknown or has expired.', 'customer_session_client_secret');
        }
        $element = Tree::map($session->map('components'), 'payment_element');
        if (($element['enabled'] ?? false) !== true) {
            throw StripeError::rule('This customer session does not have the payment_element component.', 'customer_session_client_secret');
        }
        $features = Tree::map($element, 'features');
        $shown = [];
        foreach ($this->vault->cards($account) as $card) {
            if ($card->customer === $session->text('customer') && ! $card->isOrphaned && $card->type() === PaymentTypes::CARD && in_array($card->allowRedisplay, Tree::words($features, 'payment_method_allow_redisplay_filters'), true)) {
                $shown[] = $card->toArray($version);
            }
        }

        return [
            'saved' => Html::text($features, 'payment_method_redisplay') === 'enabled' ? array_slice(array_reverse($shown), 0, max(1, Html::number($features, 'payment_method_redisplay_limit'))) : [],
            'mayRemove' => Html::text($features, 'payment_method_remove') === 'enabled',
            'maySave' => Html::text($features, 'payment_method_save') === 'enabled',
            'saveUsage' => Html::text($features, 'payment_method_save_usage'),
        ];
    }

    /**
     * @param  array<string, mixed>  $asked
     * @return array<string, mixed>
     */
    private function confirm(array $asked, ?string $account, ApiVersion $version): array
    {
        $one = $this->named($asked, $account);
        $isPayment = $one instanceof PaymentIntent;
        if ($isPayment && $one->confirmationMethod === 'manual') {
            throw StripeError::rule('This payment has confirmation_method=manual, so only your server can confirm it, with your secret key.')->about($one, $version);
        }
        $expected = Tree::map($asked, 'elements');
        if ($expected !== []) {
            self::ensureFits($one, $expected, $version);
        }
        $params = ['use_stripe_sdk' => 'true'] + $this->paying($asked, $account, $version);
        if (is_string($params['payment_method'] ?? null)) {
            $method = $this->vault->find($params['payment_method'], $account, Parameters::ofPage(self::request('/v1/payment_methods', [], $account)));
            $params['payment_method'] = $method->id; // It may have been the name of a test card.
        } else {
            $method = $this->vault->card($one->paymentMethod);
        }
        if ($method === null && $one->status !== 'requires_action' && ! isset($params['payment_method_data']) && ! isset($params['confirmation_token'])) {
            throw self::nothingToPayWith($one, Html::text($asked, 'expects'))->about($one, $version);
        }
        $type = $method?->type();
        if ($method === null || $method->isApprovedAhead || ! RedirectMethods::isKnown($method->type()) || ! RedirectMethods::needsReturnUrl($method->type())) {
            $params['return_url'] ??= 'https://stripe-fake.invalid/'; // They need none here, because the page itself asks the customer.
        }
        if (is_array($asked['options'] ?? null)) {
            $params['payment_method_options'] = $asked['options'];
        }
        if (is_array($asked['shipping'] ?? null) && $isPayment) {
            $params['shipping'] = $asked['shipping'];
        }
        if (Html::text($asked, 'setup_future_usage') !== '' && $isPayment) {
            $params['setup_future_usage'] = Html::text($asked, 'setup_future_usage');
        }

        if (! $isPayment && $method?->type() === PaymentTypes::BACS && in_array($one->status, ['requires_payment_method', 'requires_confirmation'], true)) {
            $this->setups->saveAccount($one->id, $method); // Only here may the customer agree to the mandate. See Mandate.

            return $this->show($one, $version);
        }
        $isSaved = ! $isPayment || isset($params['setup_future_usage']) || $one->setupFutureUsage !== null || $one->invoice !== null;
        if ($type !== null && self::needsMandate($type, $isSaved)) {
            $params['mandate_data'] = self::AGREED;
        }
        $request = self::request("/v1/{$this->path($one)}/{$one->id}/confirm", $params, $account);
        try {
            $response = $isPayment ? $this->payments->confirm($request, $one->id, $version) : $this->setups->confirm($request, $one->id, $version);
        } catch (StripeError $error) {
            $refused = isset($error->error['decline_code']) ? $this->vault->card($one->refusedMethod) : null;

            throw $refused === null ? $error : $error->with(['payment_method' => $refused->toArray($version)]);
        }
        if ($isPayment && Html::text($asked, 'receipt_email') !== '') {
            $one->receiptEmail = Html::text($asked, 'receipt_email');
        }
        if ($response->isLost) {
            throw LostConnection::after($request);
        }

        return $this->show($one, $version);
    }

    /** Newer releases of Stripe.js show no form for what is over. Compared on 2026-12-31. */
    private static function ensureIsOpen(PaymentIntent|SetupIntent $one): void
    {
        $name = $one instanceof PaymentIntent ? 'PaymentIntent' : 'SetupIntent';
        $why = match ($one->status) {
            'succeeded', 'canceled' => "This {$name} is in a terminal state and cannot be used to initialize Elements. Avoid rendering Elements in this state, or create a new {$name} if intending to collect new payment details.",
            'requires_capture' => 'This PaymentIntent has been authorized and is awaiting capture. Avoid rendering Elements in this state, or create a new PaymentIntent if intending to collect new payment details, or capture the existing PaymentIntent.',
            default => null,
        };
        if ($why !== null) {
            throw StripeError::rule($why);
        }
    }

    /**
     * A page that made its elements without a client secret says what the payment will be like, and the payment has to be like that. Only another
     * amount goes through. Compared with Stripe.js on 2026-12-31.
     *
     * @link https://docs.stripe.com/payments/accept-a-payment-deferred
     *
     * @param  array<array-key, mixed>  $expected
     */
    private static function ensureFits(PaymentIntent|SetupIntent $one, array $expected, ApiVersion $version): void
    {
        $isPayment = $one instanceof PaymentIntent;
        [$name, $mode] = [$isPayment ? 'Payment Intent' : 'Setup Intent', Html::text($expected, 'mode')];
        if ($mode === ($isPayment ? 'setup' : 'payment')) {
            throw StripeError::rule("Payment details were collected through Stripe Elements in `{$mode}` mode and cannot be confirmed with a {$name}.")->about($one, $version);
        }
        $named = Html::text($expected, 'named');
        $has = $one->types->allowed !== null ? 'allowed_payment_method_types' : (($one->automaticPaymentMethods['enabled'] ?? false) ? '' : 'payment_method_types');
        if ($named !== $has) {
            throw StripeError::rule(match (true) {
                $named === '' => 'Payment details were collected through Stripe Elements using automatic payment methods and cannot be confirmed through the API configured with payment_method_types or allowed_payment_method_types.',
                $named === 'allowed_payment_method_types' && $has === '' => 'Stripe Elements collected payment details using allowed_payment_method_types, but the PaymentIntent or SetupIntent uses automatic payment methods. When creating the intent, set allowed_payment_method_types to include every payment method type specified in Elements.',
                default => 'Payment details were collected through Stripe Elements using '.$named.' and cannot be confirmed through the API configured with '.($named === 'payment_method_types' ? 'automatic payment methods or allowed_payment_method_types.' : 'payment_method_types.'),
            })->about($one, $version);
        }
        $usage = Html::text($expected, 'usage');
        $capture = Html::text($expected, 'captureMethod');
        foreach ($isPayment ? [
            'currency' => [$one->currency, Html::text($expected, 'currency')],
            'setup_future_usage' => [$one->setupFutureUsage ?? '', $usage],
            'capture_method' => [$capture === '' && $one->captureMethod === 'automatic_async' ? 'automatic' : $one->captureMethod, $capture === '' ? 'automatic' : $capture],
        ] : ($mode === 'setup' && $usage !== '' ? ['usage' => [$one->usage, $usage]] : []) as $param => [$given, $wanted]) {
            if ($given !== $wanted) {
                [$given, $wanted] = [$given === '' ? 'null' : $given, $wanted === '' ? 'null' : $wanted];
                throw StripeError::rule("The provided {$param} ({$given}) does not match the expected ".($param === 'usage' ? 'setup_future_usage' : $param)." ({$wanted}). Try confirming with a {$name} that is configured to use the same parameters as Stripe Elements.", $param)->about($one, $version);
            }
        }
        $types = Tree::words($expected, 'types');
        if ($named !== '' && array_diff($types, $one->types->types) !== []) {
            $list = fn (string ...$all): string => '["'.implode('", "', $all).'"]';
            throw StripeError::rule("The provided {$named} ({$list(...$one->types->types)}) does not match the expected {$named} ({$list(...$types)}). Try confirming with the same parameters in both the API and Stripe Elements.")->about($one, $version);
        }
    }

    /** Compared with Stripe.js on 2026-12-30 for a payment: with confirmCardPayment(), which expects a card, and with confirmPayment(). */
    private static function nothingToPayWith(PaymentIntent|SetupIntent $of, string $expected): StripeError
    {
        [$kind, $name] = $of instanceof PaymentIntent ? ['payment_intent', 'PaymentIntent'] : ['setup_intent', 'SetupIntent'];

        return $expected !== '' && $of instanceof PaymentIntent
            ? StripeError::rule("A payment method of type {$expected} was expected to be present, but this {$name} does not have a payment method and none was provided. Try again providing either the payment_method or payment_method_data parameters.", code: "{$kind}_incompatible_payment_method")
            : StripeError::rule("This {$name} cannot be confirmed because it has no payment method.", code: "{$kind}_unexpected_state");
    }

    /**
     * @param  array<string, mixed>  $token
     * @return array<string, mixed>
     */
    private static function shownToken(array $token): array
    {
        unset($token['mandate_data'], $token['metadata']);
        if (is_array($token['payment_method_preview'] ?? null)) {
            $token['payment_method_preview'] = ForBrowser::method(Library::named($token['payment_method_preview']));
        }

        return $token;
    }

    /** Whether Stripe wants to know that the customer agreed. Only a page of Stripe can ask for that with Bacs. */
    private static function needsMandate(string $type, bool $isSaved): bool
    {
        return $type !== PaymentTypes::BACS && (PaymentTypes::isDebit($type) || ($isSaved && RedirectMethods::usages($type) !== [] && RedirectMethods::needsMandate($type)));
    }

    private function path(PaymentIntent|SetupIntent $of): string
    {
        return $of instanceof PaymentIntent ? 'payment_intents' : 'setup_intents';
    }

    /**
     * What the page pays with: a payment method that exists, a confirmation token, or what the customer typed.
     *
     * @param  array<string, mixed>  $asked
     * @return array<string, mixed>
     */
    private function paying(array $asked, ?string $account, ApiVersion $version): array
    {
        $params = array_filter(['return_url' => Html::text($asked, 'return_url')], fn (string $value): bool => $value !== '');
        if (Html::text($asked, 'confirmation_token') !== '') {
            return $params + ['confirmation_token' => Html::text($asked, 'confirmation_token')];
        }
        if (Html::text($asked, 'payment_method') !== '') {
            return $params + ['payment_method' => Html::text($asked, 'payment_method')];
        }

        if (Html::text($asked, 'data.type') === PaymentTypes::CASH) {
            return $params + ['payment_method_data' => ['type' => PaymentTypes::CASH]];
        }

        return $params + (is_array($asked['data'] ?? null) ? ['payment_method' => $this->make(Tree::map($asked, 'data'), $account, $version)->id] : []);
    }

    /** @return array<string, mixed> */
    private function authenticate(PaymentIntent|SetupIntent $of, bool $isApproved, ApiVersion $version): array
    {
        $browser = $of instanceof PaymentIntent ? new Browser($this->payments, $of->id) : new BrowserSetup($this->setups, $of->id);
        if ($isApproved) {
            $browser->completesAuthentication();

            return $this->show($of, $version);
        }
        $browser->failsAuthentication();
        $error = $of instanceof PaymentIntent ? $of->lastPaymentError : $of->lastSetupError;

        $refused = $this->vault->card($of->refusedMethod);
        $about = $refused === null ? [] : ['payment_method' => $refused->toArray($version)] + ($of instanceof PaymentIntent ? ['payment_method_type' => $refused->type()] : []);

        return ['error' => ForBrowser::error(($error ?? []) + $about + [$of instanceof PaymentIntent ? 'payment_intent' : 'setup_intent' => $of->toArray($version)])];
    }

    /**
     * The payment method for what the customer typed. The number is not kept.
     *
     * @param  array<array-key, mixed>  $data  As stripe.createPaymentMethod() takes it, with the values of the fields.
     */
    private function make(#[SensitiveParameter] array $data, ?string $account, ApiVersion $version): PaymentMethod
    {
        $type = Html::text($data, 'type');
        $details = Tree::map($data, $type);
        if ($type === 'pix' && Html::text($details, 'tax_id') !== '') { // Boleto keeps its own.
            $data['billing_details'] = ['tax_id' => Html::text($details, 'tax_id')] + Tree::map($data, 'billing_details');
        }
        $params = Parameters::ofPage(self::request('/v1/payment_methods', array_intersect_key($data, ['billing_details' => 1, 'boleto' => 1, 'fpx' => 1, 'payto' => 1]), $account));
        if (RedirectMethods::isKnown($type)) {
            if ($type === RedirectMethods::LINK) { // Only here can it be made.
                $method = $this->vault->makeCard($type, $account);
                $method->billingDetails = (new BillingDetails)->with($params);
            } else {
                $method = $this->vault->makeRedirect($type, $account, $params, $version);
            }
            $method->isApprovedAhead = ($data['approved'] ?? null) === true;

            return $method;
        }
        $method = $this->vault->makeCard(self::wayOf($data), $account);
        $method->billingDetails = (new BillingDetails)->with($params);
        if (Html::text($details, 'exp_year') !== '') {
            [$method->expiryMonth, $method->expiryYear] = [Html::number($details, 'exp_month'), Html::number($details, 'exp_year')];
        }
        $method->wallet = $type === PaymentTypes::CARD && in_array(Html::text($data, 'wallet'), self::WALLETS, true) ? Html::text($data, 'wallet') : null;
        $redisplay = Html::text($data, 'allow_redisplay');
        if (in_array($redisplay, ['always', 'limited'], true)) {
            $method->allowRedisplay = $redisplay;
        }

        return $method;
    }

    /**
     * The name of the test card or of the test account that the customer typed, or a type such as klarna.
     *
     * @param  array<array-key, mixed>  $data
     */
    private static function wayOf(#[SensitiveParameter] array $data): string
    {
        $type = Html::text($data, 'type');
        $details = Tree::map($data, $type);
        if (! in_array($type, self::types(), true)) {
            throw new StripeFakeException("stripe-fake does not support payment methods of type '{$type}' on a page of your application.");
        }
        if (isset(TestBankAccounts::EXAMPLES[$type])) {
            return TestBankAccounts::fromNumber($type, Html::text($details, 'iban').Html::text($details, 'account_number'))
                ?? throw StripeError::rule('This is no test account that stripe-fake knows. Use a number from docs.stripe.com/testing, such as '.TestBankAccounts::EXAMPLES[$type].'.', "{$type}[".($type === PaymentTypes::SEPA ? 'iban' : 'account_number').']');
        }
        if ($type !== PaymentTypes::CARD) {
            return $type;
        }
        $token = Html::text($details, 'token');
        $name = $token !== '' ? TestCards::fromToken($token) : TestCards::fromNumber((string) preg_replace('/\D+/', '', Html::text($details, 'number')));

        return $name ?? throw StripeError::notATestCard();
    }

    /**
     * @link https://docs.stripe.com/js/confirmation_tokens/create_confirmation_token
     *
     * @param  array<string, mixed>  $asked
     */
    private function makeConfirmationToken(array $asked, ?string $account, ApiVersion $version): Record
    {
        $params = $this->paying($asked, $account, $version);
        $id = is_string($params['payment_method'] ?? null) ? $params['payment_method'] : '';
        $method = $this->vault->find($id, $account, Parameters::ofPage(self::request('/v1/confirmation_tokens', [], $account)));

        return $this->library->add(new Record('confirmation_token', Id::make('ctoken'), $account, [
            'expires_at' => Clock::now() + 12 * 3600,
            'mandate_data' => self::needsMandate($method->type(), Html::text($asked, 'setup_future_usage') !== '' || Html::text($asked, 'mode') === 'setup') ? self::AGREED : null,
            'payment_intent' => null,
            'payment_method_preview' => $method->preview($version),
            'return_url' => $params['return_url'] ?? null,
            'setup_future_usage' => Html::text($asked, 'setup_future_usage') === '' ? null : Html::text($asked, 'setup_future_usage'),
            'setup_intent' => null,
            'shipping' => is_array($asked['shipping'] ?? null) ? $asked['shipping'] : null,
            'use_stripe_sdk' => true,
            'card' => $method->id,
            'types_named_by' => in_array(Html::text($asked, 'typesNamedBy'), ['allowed_payment_method_types', 'payment_method_types'], true) ? Html::text($asked, 'typesNamedBy') : null,
        ]));
    }

    /**
     * The customer types what the microdeposits to their account said.
     *
     * @link https://docs.stripe.com/js/payment_intents/verify_microdeposits_for_payment
     *
     * @param  array<string, mixed>  $asked
     * @return array<string, mixed>
     */
    private function verify(array $asked, ?string $account, ApiVersion $version): array
    {
        $one = $this->named($asked, $account);
        $this->inside->call("POST /v1/{$this->path($one)}/{id}/verify_microdeposits", array_intersect_key($asked, ['amounts' => 1, 'descriptor_code' => 1]), $account, $version, $one->id);

        return $this->show($one, $version);
    }

    /**
     * The customer chose an account of their bank for a payment or a setup, which still has to be confirmed.
     *
     * @link https://docs.stripe.com/js/payment_intents/collect_bank_account_for_payment
     *
     * @param  array<string, mixed>  $asked
     * @return array<string, mixed>
     */
    private function collectBank(array $asked, ?string $account, ApiVersion $version): array
    {
        $one = $this->named($asked, $account);
        $name = Html::text($asked, 'account_name');
        if (! TestBankAccounts::isKnown($name) || TestBankAccounts::type($name) !== PaymentTypes::BANK_ACCOUNT) {
            throw StripeError::rule('This is no test account in the United States.', 'payment_method');
        }
        $method = $this->vault->makeCard($name, $account);
        $method->billingDetails = (new BillingDetails)->with(Parameters::ofPage(self::request('/v1/payment_methods', array_intersect_key($asked, ['billing_details' => 1]), $account)));
        $request = self::request("/v1/{$this->path($one)}/{$one->id}", ['payment_method' => $method->id], $account);
        $one instanceof PaymentIntent ? $this->payments->update($request, $one->id, $version) : $this->setups->update($request, $one->id, $version);

        return $this->show($one, $version);
    }

    /**
     * What a session for Financial Connections has, with one more account when the customer connected it.
     *
     * @link https://docs.stripe.com/js/financial_connections/collect_financial_connections_accounts
     *
     * @param  array<string, mixed>  $asked
     * @return array<string, mixed>
     */
    private function connectBank(array $asked, ?string $account, ApiVersion $version): array
    {
        $session = $this->withSecret('financial_connections.session', 'client_secret', Html::text($asked, 'secret'));
        if ($session === null || $session->account !== $account) {
            throw StripeError::rule('This client secret belongs to no session for Financial Connections.', 'client_secret', 'resource_missing');
        }
        if (($asked['connects'] ?? null) === true) {
            $bank = $this->connections->connect($session, []);
        }
        $shown = $this->inside->call('GET /v1/financial_connections/sessions/{id}', [], $account, $version, $session->id);
        $accounts = Tree::map($shown, 'accounts');

        return ['financialConnectionsSession' => ['accounts' => $accounts['data'] ?? []] + $shown]
            + (isset($bank) && ($asked['token'] ?? null) === true ? ['token' => $this->connections->token($bank)->toArray($version)] : []);
    }

    /**
     * Somebody proves who they are in a window over the page.
     *
     * @link https://docs.stripe.com/js/identity/modal
     *
     * @param  array<string, mixed>  $asked
     * @return array<string, mixed>
     */
    private function identify(array $asked, ?string $account): array
    {
        $session = $this->withSecret(Identity::SESSION, 'client_secret', Html::text($asked, 'secret'));
        if ($session === null || $session->account !== $account) {
            throw StripeError::rule('This client secret belongs to no verification session.', 'client_secret', 'resource_missing');
        }
        if ($session->text('status') !== 'requires_input') {
            throw StripeError::rule("The verification session has the status {$session->text('status')}, so there is nothing to send.", code: 'session_invalid_state');
        }
        $times = new VerificationTimes($this->identity, $this->events, $session);
        match (Html::text($asked, 'answer')) {
            'verify' => $times->verifies(),
            'fail' => $times->fails(),
            'wait' => $times->submits(),
            default => null,
        };

        return ['verificationSession' => ['id' => $session->id]];
    }

    /**
     * The number of an issued card, for somebody with an ephemeral key for it.
     *
     * @link https://docs.stripe.com/issuing/elements
     *
     * @param  array<string, mixed>  $asked
     * @return array<string, mixed>
     */
    private function issuedCard(#[SensitiveParameter] array $asked, ?string $account): array
    {
        $key = $this->withSecret('ephemeral_key', '_secret', Html::text($asked, 'secret'));
        $id = Html::text($asked, 'card');
        $card = $key === null || $key->account !== $account || $key->text('_issuing_card') !== $id || $key->number('expires') < Clock::now() || $key->text('_nonce') !== Html::text($asked, 'nonce')
            ? null
            : $this->library->record('issuing.card', $id, $account);
        if ($card === null) {
            throw StripeError::rule('The ephemeral key and the nonce do not belong to this card, or the key has expired.', code: 'resource_missing');
        }
        if ($card->text('number') === null) {
            throw StripeError::rule('Only a virtual card can be shown on a page. The number of a physical one stands on the card itself.', 'issuing_card');
        }

        return ['issuedCard' => [
            'number' => $card->text('number'),
            'cvc' => $card->text('cvc'),
            'exp_month' => $card->number('exp_month'),
            'exp_year' => $card->number('exp_year'),
        ]];
    }

    /**
     * As stripe-php sends it.
     *
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     */
    private static function written(array $data): array
    {
        return array_map(fn (mixed $value): mixed => match (true) {
            is_array($value) => self::written($value),
            is_bool($value) => $value ? 'true' : 'false',
            is_int($value) => (string) $value,
            default => $value,
        }, $data);
    }

    /**
     * @param  array<string, mixed>  $own
     * @return array<string, mixed>
     */
    private static function bankToken(string $id, array $own): array
    {
        return ['id' => $id, 'object' => 'token', 'bank_account' => $own + [
            'object' => 'bank_account', 'account_holder_name' => null, 'account_holder_type' => null, 'bank_name' => 'STRIPE TEST BANK', 'country' => 'US', 'currency' => 'usd', 'routing_number' => '110000000', 'status' => 'new',
        ], 'client_ip' => null, 'created' => Clock::now(), 'livemode' => false, 'type' => 'bank_account', 'used' => false];
    }

    /**
     * Its ID is that of Stripe's own token for the same test card, such as tok_visa, because every endpoint of the fake knows those.
     *
     * @param  array<string, mixed>  $asked
     * @return array<string, mixed>
     */
    private function makeToken(#[SensitiveParameter] array $asked, ?string $account, ApiVersion $version): array
    {
        $kind = Html::text($asked, 'kind');
        $data = Tree::map($asked, 'data');
        if ($kind === 'bank_account') {
            $number = strtoupper((string) preg_replace('/[^A-Za-z0-9]+/', '', Html::text($data, 'account_number')));
            $id = self::BANK_TOKENS[strtoupper(Html::text($data, 'country')).$number]
                ?? throw StripeError::rule('This is no test account that stripe-fake knows. Use a number from docs.stripe.com/connect/testing, such as 000123456789 in the United States.', 'bank_account[account_number]');

            return self::bankToken($id, ['last4' => substr($number, -4)] + array_intersect_key($data, array_flip(['account_holder_name', 'account_holder_type', 'country', 'currency', 'routing_number'])));
        }
        if (in_array($kind, ['pii', 'cvc_update', ...array_keys(DetailTokens::KINDS)], true)) {
            return $this->inside->call('POST /v1/tokens', [$kind => self::written($data)], $account, $version);
        }
        $card = Tree::map($asked, 'card');
        $name = TestCards::fromNumber((string) preg_replace('/\D+/', '', Html::text($card, 'number'))) ?? throw StripeError::notATestCard();
        $id = 'tok_'.substr($name, strlen('pm_card_'));
        $token = $this->inside->call('GET /v1/tokens/{id}', [], $account, $version, $id);
        $shown = is_array($token['card'] ?? null) ? $token['card'] : [];
        $filled = array_filter(array_intersect_key($card, array_flip(['exp_month', 'exp_year', 'name', 'address_line1', 'address_line2', 'address_city', 'address_state', 'address_zip', 'address_country'])), fn (mixed $value): bool => $value !== '' && $value !== null);

        unset($shown['currency'], $shown['fingerprint'], $shown['metadata']); // Compared with Stripe.js on 2026-12-30, like what is added.

        return ['id' => $id, 'card' => $filled + ['address_zip_check' => isset($filled['address_zip']) ? 'unchecked' : null, 'email' => null, 'phone' => null] + $shown, 'client_ip' => '127.0.0.1'] + $token;
    }

    /** @param  array<string, mixed>  $params */
    private static function request(string $path, array $params, ?string $account): RecordedRequest
    {
        return RecordedRequest::fromStripePhp('POST', $path, $account === null ? [] : ["Stripe-Account: {$account}"], $params, 0);
    }
}
