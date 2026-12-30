<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;
use JonoBuilds\StripeFake\Exceptions\StripeFakeException;

/**
 * The shared payment tokens that AI agents give to a shop, and what Stripe refuses when it charges one.
 *
 * A preview of Stripe, which can still change. Checked in Stripe test mode on 2026-12-29, on stable versions and on .preview ones.
 *
 * @internal
 *
 * @link https://docs.stripe.com/agentic-commerce/concepts/shared-payment-tokens
 */
final class SharedPaymentTokens implements Deadlines, Endpoints
{
    private const PARAMETER = 'shared_payment_granted_token';

    private const MOST_DAYS = 90;

    /** @var array<string, SharedPaymentToken> */
    private array $tokens = [];

    public function __construct(private readonly Vault $vault, private readonly Events $events) {}

    /** @return array<string, Closure(RecordedRequest, ApiVersion, string, string): Response> */
    public function routes(): array
    {
        return [
            'POST /v1/test_helpers/shared_payment/granted_tokens' => $this->create(...),
            'GET /v1/shared_payment/granted_tokens/{id}' => $this->retrieve(...),
            'POST /v1/test_helpers/shared_payment/granted_tokens/{id}/revoke' => $this->revoke(...),
        ];
    }

    /**
     * The stable version of the same day, for a request with one of Stripe's .preview versions. They are only known for these tokens.
     */
    public static function versionOf(RecordedRequest $request): ?ApiVersion
    {
        $isAboutToken = preg_match('#^/v1/(test_helpers/)?shared_payment/#', $request->path) === 1 || self::isNamedIn($request);
        if (! $isAboutToken || ! self::isPreview($request)) {
            return null;
        }
        foreach (ApiVersion::cases() as $version) {
            if (! $version->isBefore(ApiVersion::March2025) && str_starts_with($version->value, substr((string) $request->header('Stripe-Version'), 0, 10))) {
                return $version;
            }
        }

        return null;
    }

    private static function isPreview(RecordedRequest $request): bool
    {
        return preg_match('/^\d{4}-\d\d-\d\d\.preview$/', (string) $request->header('Stripe-Version')) === 1;
    }

    private static function isNamedIn(RecordedRequest $request): bool
    {
        $data = $request->params['payment_method_data'] ?? null;

        return is_array($data) && array_key_exists(self::PARAMETER, $data);
    }

    private function create(RecordedRequest $request, ApiVersion $version): Response
    {
        $params = Parameters::ofPage($request);
        $params->ensureOnly(['customer', 'payment_method', 'shared_metadata', 'usage_limits']);
        $name = $params->string('payment_method') ?? throw StripeError::rule('A shared payment token needs a payment_method.', 'payment_method');
        if (! $params->has('usage_limits')) {
            throw StripeError::missingParameter('usage_limits');
        }
        $isPreview = self::isPreview($request);
        $limits = $params->nested('usage_limits', null);
        $limits->ensureOnly(['currency', 'expires_at', 'max_amount', ...($isPreview ? ['recurring', 'recurring_interval'] : [])]);
        $most = $limits->amount('max_amount', $limits->required('max_amount'));
        $currency = strtolower($limits->required('currency'));
        if (preg_match('/^[a-z]{3}$/', $currency) !== 1) {
            throw StripeError::rule("Invalid currency: {$currency}.", $limits->name('currency'));
        }
        $recurring = $this->interval($limits);
        $expiresAt = $limits->string('expires_at') ?? throw StripeError::rule('A shared payment token needs usage_limits[expires_at].');
        $expiresAt = $limits->amount('expires_at', $expiresAt);
        if ($expiresAt <= Clock::now() || $expiresAt > Clock::now() + self::MOST_DAYS * 86400) {
            throw StripeError::rule('usage_limits[expires_at] has to be between now and '.self::MOST_DAYS.' days from now.');
        }

        $customer = $this->vault->customerFrom($params, $request->account());
        $card = $this->vault->find($name, $request->account(), $params);
        if ($card->type() === PaymentTypes::BANK_ACCOUNT) {
            throw StripeError::rule("A shared payment token does not take a payment method of type {$card->type()}.");
        }
        if ($card->type() !== PaymentTypes::CARD) {
            throw $params->unsupported("a payment method of type {$card->type()}");
        }
        if ($card->isDetached || $card->isOrphaned || ($customer !== null && $card->customer !== null && $card->customer !== $customer)) {
            throw $params->unsupported('a card that was detached, or that another customer has,');
        }
        $token = new SharedPaymentToken($request->account(), $card, $currency, $most, $expiresAt, $recurring, $params->map('shared_metadata'));
        $this->tokens[$token->id] = $token;

        return new Response(200, $token->toArray($version, $isPreview));
    }

    /** @return array{interval: string, interval_count: int}|null How often the limit begins again. */
    private function interval(Parameters $limits): ?array
    {
        if ($limits->has('recurring') && $limits->has('recurring_interval')) {
            throw StripeError::rule('Give one of recurring and recurring_interval, and not both.', $limits->name('recurring'));
        }
        if ($limits->has('recurring_interval')) {
            $limits->required('recurring_interval');

            return ['interval' => (string) $limits->oneOf('recurring_interval', ['month', 'week', 'year']), 'interval_count' => 1];
        }
        if (! $limits->has('recurring')) {
            return null;
        }
        $given = $limits->nested('recurring', ['interval', 'interval_count']);
        $given->required('interval');

        return [
            'interval' => (string) $given->oneOf('interval', ['day', 'month', 'week', 'year']),
            'interval_count' => $given->amount('interval_count', $given->string('interval_count') ?? '1'),
        ];
    }

    private function retrieve(RecordedRequest $request, ApiVersion $version, string $id): Response
    {
        Parameters::refuseAll($request);

        return new Response(200, $this->find($id, $request->account(), 404, self::PARAMETER)->toArray($version, self::isPreview($request)));
    }

    private function revoke(RecordedRequest $request, ApiVersion $version, string $id): Response
    {
        Parameters::refuseAll($request);
        $token = $this->find($id, $request->account(), 404, self::PARAMETER);
        if (! $token->isActive()) {
            throw StripeError::rule("The shared payment token cannot be revoked, because it is {$token->deactivatedReason} already.");
        }
        $this->end($token, 'revoked');

        return new Response(200, $token->toArray($version, self::isPreview($request)));
    }

    /** The token that a payment is confirmed with. Everything is checked that does not depend on the payment. */
    public function named(Parameters $params, ?string $account): ?SharedPaymentToken
    {
        if (! $params->has('payment_method_data') || ! $params->nested('payment_method_data', null)->has(self::PARAMETER)) {
            return null;
        }
        if ($params->has('payment_method')) {
            throw StripeError::rule('A payment takes a shared payment token or a payment_method, and not both.');
        }
        $data = $params->nested('payment_method_data', null);
        if ($data->has('type')) {
            throw StripeError::rule('payment_method_data takes a shared payment token or a type, and not both.');
        }
        $data = $params->nested('payment_method_data', ['billing_details', self::PARAMETER]); // Stripe takes billing_details, and does nothing with them.
        $options = $params->has('payment_method_options') ? $params->nested('payment_method_options', null) : null;
        $isInOptions = $options?->has(PaymentTypes::CARD) === true && $options->nested(PaymentTypes::CARD, null)->has('setup_future_usage');
        if ($params->has('setup_future_usage') || $isInOptions) {
            $name = $params->has('setup_future_usage') ? 'setup_future_usage' : 'payment_method_options[card][setup_future_usage]';

            throw StripeError::rule("{$name} cannot be used with a shared payment token.", $name);
        }

        return $this->find($data->required(self::PARAMETER), $account, 400, $data->name(self::PARAMETER));
    }

    /** What Stripe refuses before it asks the bank. */
    public function ensureUsable(SharedPaymentToken $token, PaymentIntent $payment, Parameters $params): void
    {
        if ($payment->usageFor(PaymentTypes::CARD) !== null) {
            throw $params->unsupported('a shared payment token for a payment that has setup_future_usage, which Stripe documents as refused and test mode accepts,');
        }
        if ($payment->types->mayCaptureAgain() || $payment->types->mayIncrease()) {
            throw $params->unsupported('a shared payment token with multicapture or incremental authorisation');
        }
        $problem = match (true) {
            $params->has('return_url') => 'The agent gives the return_url of a payment with a shared payment token, so the request cannot have one.',
            $params->boolean('off_session') && $token->recurring === null => 'off_session needs a recurring shared payment token, and this one is not.',
            ! $token->isActive() => "The shared payment token cannot be used, because it is {$token->deactivatedReason}.",
            $token->isInUse() && $token->payment !== $payment => 'Another payment that is not finished uses this shared payment token.',
            $payment->currency !== $token->currency => "This shared payment token is for payments in {$token->currency} only.",
            $payment->amount > $token->maxAmount => "The amount is more than the {$token->maxAmount} that this shared payment token allows.",
            default => null,
        };
        if ($problem !== null) {
            throw StripeError::rule($problem);
        }
    }

    /** A payment that was tried with a token takes no other one, and no card either. */
    public static function ensureSame(?SharedPaymentToken $token, PaymentIntent $payment, Parameters $params, ?PaymentMethod $current): void
    {
        // The payment keeps in mind that it was tried with one, also after an update gave it a card. Checked in Stripe test mode on 2026-12-30.
        $isOther = $token !== null || ($current !== null && $current->sharedToken === null) || $params->has('payment_method') || $params->has('payment_method_data');
        if ($payment->sharedToken !== null && $isOther && $payment->sharedToken !== $token) {
            throw StripeError::rule('This payment was tried with a shared payment token before, and can only be confirmed with the same one.');
        }
    }

    /** The shop gets a copy of the customer's card. */
    public function use(SharedPaymentToken $token, PaymentIntent $payment): PaymentMethod
    {
        $card = $this->vault->makeCard($token->card->testCard, $token->account);
        $card->billingDetails = $token->card->billingDetails;
        $card->expiryMonth = $token->card->expiryMonth;
        $card->expiryYear = $token->card->expiryYear;
        $card->sharedToken = $token->id;
        $card->isUsed = true;
        $token->payment = $payment;

        return $card;
    }

    /**
     * One payment uses a token up, whatever is left of its limit. A recurring one goes on. Its limit is for all payments of a month or the
     * like, but Stripe test mode does not add them up, so neither does the fake.
     */
    public function wasCharged(PaymentIntent $payment, int $amount): void
    {
        $token = $payment->sharedToken;
        if ($token === null) {
            return;
        }
        $this->ensureCurrent($token);
        $token->amountCaptured += $amount;
        if ($token->recurring === null && $token->isActive()) {
            $token->deactivate('consumed', Clock::now());
            $this->events->following(fn () => $this->announce($token)); // After the events of the payment.
        }
    }

    /** The time of a token is over, before the test itself gets there. */
    public function expire(string $id): void
    {
        $token = $this->tokens[$id] ?? throw new StripeFakeException("There is no shared payment token '{$id}' in this test. Create it through stripe-php first.");
        $this->ensureCurrent($token);
        if (! $token->isActive()) {
            throw new StripeFakeException("The shared payment token {$id} cannot expire, because it is {$token->deactivatedReason} already.");
        }
        $token->expiresAt = Clock::now();
        $this->ensureCurrent($token);
    }

    private function find(string $id, ?string $account, int $status, string $param): SharedPaymentToken
    {
        $token = $this->tokens[$id] ?? null;
        if ($token === null || $token->account !== $account) {
            throw StripeError::noSuch($status, 'shared_payment_token', $id, $param);
        }
        $this->ensureCurrent($token);

        return $token;
    }

    private function ensureCurrent(SharedPaymentToken $token): void
    {
        if ($token->isActive() && $token->expiresAt <= Clock::now()) {
            $this->events->afterwards(fn () => $this->end($token, 'expired')); // It expired by itself, before this request.
        }
    }

    private function end(SharedPaymentToken $token, string $reason): void
    {
        $token->deactivate($reason, $reason === 'expired' ? $token->expiresAt : Clock::now());
        $this->announce($token);
    }

    private function announce(SharedPaymentToken $token): void
    {
        $this->events->record('shared_payment.granted_token.deactivated', $token);
    }

    public function deadlines(): array
    {
        $active = array_filter($this->tokens, fn (SharedPaymentToken $token): bool => $token->isActive());

        return array_values(array_map(fn (SharedPaymentToken $token): array => [$token->expiresAt, fn () => $this->ensureCurrent($token)], $active));
    }
}
