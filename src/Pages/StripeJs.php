<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Pages;

use JonoBuilds\StripeFake\ApiVersion;
use JonoBuilds\StripeFake\BillingDetails;
use JonoBuilds\StripeFake\Browser;
use JonoBuilds\StripeFake\BrowserSetup;
use JonoBuilds\StripeFake\Clock;
use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use JonoBuilds\StripeFake\Id;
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
    /** What Stripe shows to a browser. @link https://docs.stripe.com/api/payment_intents/object The fields marked as retrievable with a publishable key. */
    private const PAYMENT = [
        'id', 'object', 'amount', 'amount_details', 'automatic_payment_methods', 'canceled_at', 'cancellation_reason', 'capture_method', 'client_secret', 'confirmation_method',
        'created', 'currency', 'description', 'last_payment_error', 'livemode', 'next_action', 'payment_method', 'payment_method_configuration_details', 'payment_method_types',
        'processing', 'receipt_email', 'setup_future_usage', 'shipping', 'source', 'status',
    ];

    private const SETUP = [
        'id', 'object', 'automatic_payment_methods', 'cancellation_reason', 'client_secret', 'created', 'description', 'last_setup_error', 'livemode', 'next_action',
        'payment_method', 'payment_method_configuration_details', 'payment_method_types', 'status', 'usage',
    ];

    /** The types that the script knows. */
    public const WAYS = [
        PaymentTypes::CARD, PaymentTypes::BANK_ACCOUNT, PaymentTypes::BACS, PaymentTypes::SEPA, 'amazon_pay', 'bancontact', 'eps', 'ideal', 'klarna', 'p24', 'pay_by_bank', 'paypal', 'revolut_pay', 'twint',
    ];

    public function __construct(
        private Library $library,
        private Vault $vault,
        private PaymentIntents $payments,
        private SetupIntents $setups,
        private Inside $inside,
        private CheckoutElements $sessions,
    ) {}

    /**
     * The script itself, which an application loads in place of the one from js.stripe.com.
     *
     * @param  string  $release  The release that the address names, such as endive, or v3.
     * @param  string  $address  Where a browser finds the server.
     */
    public static function script(string $release, string $address): string
    {
        return strtr((string) file_get_contents(__DIR__.'/stripe.js'), [
            "'__RELEASE__'" => $release === 'v3' ? '3' : json_encode($release, JSON_THROW_ON_ERROR),
            '__COUNTRIES__' => Html::COUNTRIES,
            "'__SERVER__'" => json_encode($address, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
        ]);
    }

    /** Whether a client secret belongs to something of this fake. */
    public function knows(#[SensitiveParameter] string $secret): bool
    {
        return $this->intent($secret) !== null || $this->sessions->session($secret) !== null || $this->customerSession($secret) !== null;
    }

    /**
     * @param  array<string, mixed>  $asked  What to do, and what that needs.
     * @return array<string, mixed>
     */
    public function answer(#[SensitiveParameter] array $asked, ApiVersion $version): array
    {
        $account = Html::text($asked, 'account');
        $account = $account === '' ? null : $account;

        return match (Html::text($asked, 'do')) {
            'open' => $this->open($asked, $account, $version),
            'retrieve' => $this->show($this->named($asked, $account), $version),
            'confirm' => $this->confirm($asked, $account, $version),
            'approve' => $this->authenticate($this->named($asked, $account), true, $version),
            'refuse' => $this->authenticate($this->named($asked, $account), false, $version),
            'payment_method' => ['paymentMethod' => $this->make(Tree::map($asked, 'data'), $account, $version)->toArray($version)],
            'confirmation_token' => ['confirmationToken' => $this->makeConfirmationToken($asked, $account, $version)->toArray($version)],
            'session', 'session_code', 'session_no_code', 'session_shipping', 'session_confirm' => $this->sessions->answer($asked, $account, is_array($asked['data'] ?? null) ? self::wayOf(Tree::map($asked, 'data')) : null),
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

        return $one !== null && $one->account === $account
            ? $one
            : throw StripeError::noSuch(404, str_starts_with($id, 'seti') ? 'setup_intent' : 'payment_intent', $id, 'intent');
    }

    /** @return array<string, mixed> */
    private function show(PaymentIntent|SetupIntent $of, ApiVersion $version): array
    {
        return $of instanceof PaymentIntent
            ? ['paymentIntent' => array_intersect_key($of->toArray($version), array_flip(self::PAYMENT))]
            : ['setupIntent' => array_intersect_key($of->toArray($version), array_flip(self::SETUP))];
    }

    /**
     * An error as the page may see it.
     *
     * @param  array<string, mixed>  $error
     * @return array<string, mixed>
     */
    public static function publicError(array $error): array
    {
        foreach (['payment_intent' => self::PAYMENT, 'setup_intent' => self::SETUP] as $name => $fields) {
            if (is_array($error[$name] ?? null)) {
                $error[$name] = array_intersect_key($error[$name], array_flip($fields));
            }
        }

        return $error;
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
            $about = [
                'mode' => $isPayment ? 'payment' : 'setup',
                'amount' => $isPayment ? $one->amount : null,
                'currency' => $isPayment ? $one->currency : null,
                'status' => $one->status,
                'ways' => $this->ways(
                    $one->types->types,
                    $isPayment ? $one->currency : null,
                    $isPayment ? $one->captureMethod : 'automatic',
                    ! $isPayment || $one->setupFutureUsage !== null || $one->invoice !== null || ($one->automaticPaymentMethods['allow_redirects'] ?? null) === 'never',
                ),
            ];
        } else {
            $mode = Html::text($asked, 'mode');
            $types = Tree::words($asked, 'types');
            $currency = strtolower(Html::text($asked, 'currency'));
            $about = [
                'mode' => $mode,
                'amount' => Html::number($asked, 'amount'),
                'currency' => $currency,
                'status' => 'requires_payment_method',
                'ways' => $this->ways($types === [] ? [PaymentTypes::CARD] : $types, $mode === 'setup' ? null : $currency, Html::text($asked, 'captureMethod'), $mode !== 'payment' || Html::text($asked, 'setupFutureUsage') !== ''),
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
     * @param  bool  $staysHere  Whether the customer cannot go to another page.
     * @return list<string>
     */
    private function ways(array $types, ?string $currency, string $captureMethod, bool $staysHere): array
    {
        return array_values(array_filter(array_unique($types), function (string $type) use ($currency, $captureMethod, $staysHere): bool {
            if (! in_array($type, self::WAYS, true) || ($staysHere && RedirectMethods::isKnown($type))) {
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
        $params = ['use_stripe_sdk' => 'true'] + $this->paying($asked, $account, $version);
        $method = $this->vault->card(is_string($params['payment_method'] ?? null) ? $params['payment_method'] : null) ?? $this->vault->card($one->paymentMethod);
        if ($method === null && $one->status !== 'requires_action') {
            throw StripeError::rule('There is nothing to pay with. Pass a payment method, or an element that the customer filled in.', 'payment_method', 'parameter_missing');
        }
        if ($method !== null && $method->type() === PaymentTypes::CARD) {
            $params['return_url'] ??= 'https://stripe-fake.invalid/'; // A card needs none here, because the page itself asks the customer.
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
        if ($method !== null && PaymentTypes::isDebit($method->type()) && $method->type() !== PaymentTypes::BACS) {
            $params['mandate_data'] = ['customer_acceptance' => ['type' => 'online', 'online' => ['ip_address' => '127.0.0.1', 'user_agent' => 'stripe-fake']]];
        }
        $request = self::request("/v1/{$this->path($one)}/{$one->id}/confirm", $params, $account);
        $response = $isPayment ? $this->payments->confirm($request, $one->id, $version) : $this->setups->confirm($request, $one->id, $version);
        if ($isPayment && Html::text($asked, 'receipt_email') !== '') {
            $one->receiptEmail = Html::text($asked, 'receipt_email');
        }
        if ($response->isLost) {
            throw LostConnection::after($request);
        }

        return $this->show($one, $version);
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

        return ['error' => self::publicError(($error ?? []) + [$of instanceof PaymentIntent ? 'payment_intent' : 'setup_intent' => $of->toArray($version)])];
    }

    /**
     * The payment method for what the customer typed. The number is not kept.
     *
     * @param  array<array-key, mixed>  $data  As stripe.createPaymentMethod() takes it, with the values of the fields.
     */
    private function make(#[SensitiveParameter] array $data, ?string $account, ApiVersion $version): PaymentMethod
    {
        $params = Parameters::ofPage(self::request('/v1/payment_methods', array_intersect_key($data, ['billing_details' => 1]), $account));
        $type = Html::text($data, 'type');
        $details = Tree::map($data, $type);
        if (RedirectMethods::isKnown($type) && in_array($type, self::WAYS, true)) {
            return $this->vault->makeRedirect($type, $account, $params, $version);
        }
        $method = $this->vault->makeCard(self::wayOf($data), $account);
        $method->billingDetails = (new BillingDetails)->with($params);
        if (Html::text($details, 'exp_year') !== '') {
            [$method->expiryMonth, $method->expiryYear] = [Html::number($details, 'exp_month'), Html::number($details, 'exp_year')];
        }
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
        if (! in_array($type, self::WAYS, true)) {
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
            'mandate_data' => PaymentTypes::isDebit($method->type()) && $method->type() !== PaymentTypes::BACS
                ? ['customer_acceptance' => ['type' => 'online', 'online' => ['ip_address' => '127.0.0.1', 'user_agent' => 'stripe-fake']]]
                : null,
            'payment_intent' => null,
            'payment_method_preview' => $method->preview($version),
            'return_url' => $params['return_url'] ?? null,
            'setup_future_usage' => Html::text($asked, 'setup_future_usage') === '' ? null : Html::text($asked, 'setup_future_usage'),
            'setup_intent' => null,
            'shipping' => is_array($asked['shipping'] ?? null) ? $asked['shipping'] : null,
            'use_stripe_sdk' => true,
            'card' => $method->id,
        ]));
    }

    /**
     * Its ID is that of Stripe's own token for the same test card, such as tok_visa, because every endpoint of the fake knows those.
     *
     * @param  array<string, mixed>  $asked
     * @return array<string, mixed>
     */
    private function makeToken(#[SensitiveParameter] array $asked, ?string $account, ApiVersion $version): array
    {
        $card = Tree::map($asked, 'card');
        $name = TestCards::fromNumber((string) preg_replace('/\D+/', '', Html::text($card, 'number'))) ?? throw StripeError::notATestCard();
        $id = 'tok_'.substr($name, strlen('pm_card_'));
        $token = $this->inside->call('GET /v1/tokens/{id}', [], $account, $version, $id);
        $shown = is_array($token['card'] ?? null) ? $token['card'] : [];
        $filled = array_filter(array_intersect_key($card, array_flip(['exp_month', 'exp_year', 'name', 'address_line1', 'address_line2', 'address_city', 'address_state', 'address_zip', 'address_country'])), fn (mixed $value): bool => $value !== '' && $value !== null);

        return ['id' => $id, 'card' => $filled + $shown] + $token;
    }

    /** @param  array<string, mixed>  $params */
    private static function request(string $path, array $params, ?string $account): RecordedRequest
    {
        return RecordedRequest::fromStripePhp('POST', $path, $account === null ? [] : ["Stripe-Account: {$account}"], $params, 0);
    }
}
