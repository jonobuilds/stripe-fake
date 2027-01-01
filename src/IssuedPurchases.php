<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;
use JonoBuilds\StripeFake\Exceptions\UnsupportedRequest;
use LogicException;

/**
 * What people do with the cards that an application gave them: authorizations, transactions, disputes and settlements.
 *
 * Purchases, refunds and disputes with a card that spends a financial account were compared with an account in the US on 2026-12-31. What belongs to
 * the Issuing balance, settlements, fraud challenges and answers in real time follow Stripe's documentation.
 *
 * @internal
 *
 * @link https://docs.stripe.com/issuing/purchases/authorizations
 */
final readonly class IssuedPurchases implements Deadlines, Endpoints
{
    private const AUTHORIZATION = 'issuing.authorization';

    private const TRANSACTION = 'issuing.transaction';

    private const DISPUTE = 'issuing.dispute';

    private const SETTLEMENT = 'issuing.settlement';

    private const PATH = '/v1/issuing';

    private const HELPERS = '/v1/test_helpers/issuing';

    private const AUTHORIZE = 'POST /v1/test_helpers/issuing/authorizations';

    /** The most that Stripe lets through at once, whatever the limits say. @link https://docs.stripe.com/issuing/controls/spending-controls#spending-limits */
    private const MOST = 1000000;

    /** Hotels, airlines and car rental get longer at Stripe. */
    private const DAYS_HELD = 7;

    /** The codes of Conexxus for what was sold, by type. Checked in Stripe test mode on 2027-01-01. */
    private const FUELS = ['diesel' => '019', 'other' => '099', 'unleaded_plus' => '002', 'unleaded_regular' => '001', 'unleaded_super' => '003'];

    /** The seller of Stripe test mode. Checked on 2026-12-31. */
    private const SELLER = [
        'category' => 'transportation_services', 'city' => 'San Francisco', 'country' => 'US', 'name' => 'Rocket Rides', 'network_id' => '1234567890', 'postal_code' => '94103', 'state' => 'CA',
        'terminal_id' => '99999999', 'url' => 'https://rocketrides.io',
    ];

    /** What Stripe wants to know before it takes a dispute, by reason. Checked in Stripe test mode on 2026-12-31. */
    private const EVIDENCE = [
        'canceled' => ['expected_at', 'product_type', 'product_description', 'canceled_at', 'cancellation_policy_provided', 'cancellation_reason'],
        'merchandise_not_as_described' => ['return_description', 'returned_at', 'return_status', 'received_at', 'explanation'],
        'no_valid_authorization' => ['explanation'],
        'not_received' => ['product_type', 'product_description', 'expected_at'],
        'service_not_as_described' => ['canceled_at', 'cancellation_reason', 'received_at', 'explanation'],
    ];

    /** What the evidence for a reason has. */
    private const DETAILS = [
        'canceled' => ['additional_documentation', 'canceled_at', 'cancellation_policy_provided', 'cancellation_reason', 'expected_at', 'explanation', 'product_description', 'product_type', 'return_status', 'returned_at'],
        'duplicate' => ['additional_documentation', 'card_statement', 'cash_receipt', 'check_image', 'explanation', 'original_transaction'],
        'fraudulent' => ['additional_documentation', 'explanation'],
        'merchandise_not_as_described' => ['additional_documentation', 'explanation', 'received_at', 'return_description', 'return_status', 'returned_at'],
        'no_valid_authorization' => ['additional_documentation', 'explanation'],
        'not_received' => ['additional_documentation', 'expected_at', 'explanation', 'product_description', 'product_type'],
        'other' => ['additional_documentation', 'explanation', 'product_description', 'product_type'],
        'service_not_as_described' => ['additional_documentation', 'canceled_at', 'cancellation_reason', 'explanation', 'received_at'],
    ];

    /** One of these belongs to a dispute about a purchase that was charged twice. */
    private const TWICE = ['original_transaction', 'cash_receipt', 'card_statement', 'check_image'];

    /** The smallest unit up to which a purchase can be a look at whether the card works: 1.00. @link https://docs.stripe.com/issuing/controls/lifecycle-controls */
    private const SMALL = 100;

    /** How many wrong PINs in a row block a PIN. @link https://docs.stripe.com/issuing/cards/pin-management#unblock-a-cards-pin */
    private const PINS = 3;

    public function __construct(private Library $library, private Events $events, private IssuedMoney $money, public IssuingRules $rules, private ExchangeRates $exchangeRates) {}

    /** @return array<string, Closure(RecordedRequest, ApiVersion, string, string): Response> */
    public function routes(): array
    {
        $routes = [];
        foreach ([
            [self::AUTHORIZATION, 'authorizations', 'issuing authorization', ['cardholder' => 'cardholder', 'status' => 'status', 'card' => '']],
            [self::TRANSACTION, 'transactions', 'issuing transaction', ['card' => 'card', 'cardholder' => 'cardholder', 'type' => 'type']],
            [self::SETTLEMENT, 'settlements', 'issuing settlement', []],
        ] as [$kind, $path, $called, $filters]) {
            $routes += (new Resource(
                $this->library, $this->events, $kind, self::PATH."/{$path}", null, substr($path, 0, -1),
                create: fn (array $given): array => $given, without: ['create', 'delete'], called: $called, filters: $filters, isListed: self::isListed(...),
                announced: ['updated'], eventName: str_replace('.', '_', $kind),
            ))->routes();
        }
        $disputes = new Resource(
            $this->library, $this->events, self::DISPUTE, self::PATH.'/disputes', 'idp', 'dispute',
            create: $this->dispute(...), update: $this->changeDispute(...), announced: ['created'], eventName: 'issuing_dispute', called: 'issuing dispute',
            filters: ['status' => 'status', 'transaction' => 'transaction'],
        );

        return [
            ...$routes,
            ...$disputes->routes(),
            'POST '.self::PATH.'/disputes/{id}' => function (RecordedRequest $request, ApiVersion $version, string $id) use ($disputes): Response {
                $response = $disputes->routes()['POST '.self::PATH.'/disputes/{id}']($request, $version, $id, '');
                $this->events->record('issuing_dispute.updated', $this->find(self::DISPUTE, $id, $request->account())); // It does not say what changed. Checked in Stripe test mode on 2026-12-31.

                return $response;
            },
            'POST '.self::PATH.'/disputes/{id}/submit' => $this->submit(...),
            'POST '.self::PATH.'/authorizations/{id}/approve' => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => $this->decide($request, $version, $id, true),
            'POST '.self::PATH.'/authorizations/{id}/decline' => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => $this->decide($request, $version, $id, false),
            self::AUTHORIZE => function (RecordedRequest $request, ApiVersion $version): Response {
                $given = Input::read($request, $version, self::AUTHORIZE);

                $card = $this->card($given, $request->account());

                return new Response(200, $this->authorize($card, $given, asks: false, refusal: self::refusalInTests($card, $given))->toArray($version));
            },
            'POST '.self::HELPERS.'/authorizations/{id}/capture' => $this->capture(...),
            'POST '.self::HELPERS.'/authorizations/{id}/expire' => $this->expire(...),
            'POST '.self::HELPERS.'/authorizations/{id}/finalize_amount' => $this->finalize(...),
            'POST '.self::HELPERS.'/authorizations/{id}/fraud_challenges/respond' => $this->respond(...),
            'POST '.self::HELPERS.'/authorizations/{id}/increment' => $this->increment(...),
            'POST '.self::HELPERS.'/authorizations/{id}/reverse' => $this->reverse(...),
            'POST '.self::HELPERS.'/transactions/create_force_capture' => fn (RecordedRequest $request, ApiVersion $version): Response => $this->unlinked($request, $version, 'create_force_capture', 'capture'),
            'POST '.self::HELPERS.'/transactions/create_unlinked_refund' => fn (RecordedRequest $request, ApiVersion $version): Response => $this->unlinked($request, $version, 'create_unlinked_refund', 'refund'),
            'POST '.self::HELPERS.'/transactions/{id}/refund' => $this->refund(...),
            'POST '.self::HELPERS.'/settlements' => $this->settle(...),
            'POST '.self::HELPERS.'/settlements/{id}/complete' => $this->completeSettlement(...),
        ];
    }

    /**
     * What the test helper of Stripe refuses or declines before it looks at the card. Checked in Stripe test mode on 2026-12-31.
     *
     * @param  array<string, mixed>  $given
     */
    private static function refusalInTests(Record $card, array $given): ?string
    {
        if (is_int($given['merchant_amount'] ?? null) && $given['merchant_amount'] < 1) {
            throw StripeError::rule('This value must be greater than or equal to 1.', code: 'parameter_invalid_integer');
        }
        if (isset($given['merchant_amount']) && ! isset($given['merchant_currency'])) { // Checked in Stripe test mode on 2027-01-01.
            throw StripeError::rule("Cannot set 'merchant_amount' without 'merchant_currency'.");
        }
        if (isset($given['amount'], $given['merchant_amount'])) {
            throw StripeError::rule("'amount' and 'merchant_amount' cannot be used together.");
        }
        $amount = $given['amount'] ?? $given['merchant_amount'] ?? throw StripeError::rule("Either 'amount' or 'merchant_amount' must be provided as a parameter.");
        if ($amount < 1) {
            throw StripeError::rule('This value must be greater than or equal to 1.', code: 'parameter_invalid_integer');
        }
        $method = $given['authorization_method'] ?? 'online';
        $isVirtual = $card->text('type') === 'virtual';
        if ($isVirtual && ($method === 'chip' || $method === 'swipe')) {
            throw StripeError::rule("`{$method}` is not a valid authorization_method for virtual cards.");
        }

        return match (true) {
            $method === 'keyed_in' => 'insecure_authorization_method',
            $method === 'swipe', $method === 'contactless' && $isVirtual && ! isset($given['wallet']) => 'suspected_fraud',
            ((is_array($given['amount_details'] ?? null) ? $given['amount_details'] : [])['cashback_amount'] ?? 0) > 0 => 'not_allowed',
            default => null,
        };
    }

    /**
     * What a gas station says. Checked in Stripe test mode on 2027-01-01.
     *
     * @link https://docs.stripe.com/issuing/controls/fleet
     *
     * @param  array<string, mixed>  $given
     * @return array{fleet: array<array-key, mixed>|null, fuel: array<array-key, mixed>|null}
     */
    private static function atPump(array $given): array
    {
        $fleet = is_array($given['fleet'] ?? null) ? $given['fleet'] : null;
        $fuel = is_array($given['fuel'] ?? null) ? $given['fuel'] : null;
        if ($fleet === null && $fuel === null) {
            return ['fleet' => null, 'fuel' => null];
        }
        $said = is_array($fleet['cardholder_prompt_data'] ?? null) ? $fleet['cardholder_prompt_data'] : null;
        if (isset($said['unspecified_id'])) {
            $said['alphanumeric_id'] = $said['unspecified_id']; // Its older name.
        }
        if (isset($fuel['type']) && is_string($fuel['type'])) {
            $fuel['industry_product_code'] ??= self::FUELS[$fuel['type']] ?? null;
        }
        $isSold = array_diff_key(array_filter($fuel ?? [], fn (mixed $value): bool => $value !== null && $value !== 'other'), ['industry_product_code' => 1]) !== [] || isset($fuel['type']);

        return [
            'fleet' => ['cardholder_prompt_data' => $said] + self::texts($fleet ?? []) + ['purchase_type' => null, 'reported_breakdown' => null, 'service_type' => null],
            'fuel' => $isSold && $fuel !== null ? self::texts($fuel) : null,
        ];
    }

    /**
     * Stripe answers with decimals as text.
     *
     * @param  array<array-key, mixed>  $given
     * @return array<array-key, mixed>
     */
    private static function texts(array $given): array
    {
        foreach ($given as $name => $value) {
            $given[$name] = match (true) {
                is_array($value) => self::texts($value),
                str_ends_with((string) $name, '_decimal') && (is_int($value) || is_float($value)) => (string) $value,
                default => $value,
            };
        }

        return $given;
    }

    private static function withText(mixed $given): mixed
    {
        return is_array($given) ? self::texts($given) : $given;
    }

    /**
     * The parts of an amount that are cash.
     *
     * @return array{atm_fee: mixed, cashback_amount: mixed}
     */
    private static function cash(mixed $given, ?int $back): array
    {
        $given = is_array($given) ? $given : [];

        return ['atm_fee' => $given['atm_fee'] ?? null, 'cashback_amount' => $back === null ? null : $given['cashback_amount'] ?? $back];
    }

    /** The number that the card gets in the wallet of a phone, which Stripe makes for each purchase of test mode. Checked on 2026-12-31. */
    private function token(Record $card): string
    {
        return $this->library->add(new Record('issuing.token', Id::make('intok'), $card->account, [
            'card' => $card->id, 'device_fingerprint' => null, 'last4' => sprintf('%04d', random_int(0, 9999)), 'network' => 'visa', 'network_updated_at' => Clock::now(), 'status' => 'active',
        ]))->id;
    }

    /**
     * Someone pays with a card. Stripe looks at the card and its limits first, and asks the application only when those allow it.
     *
     * @param  array<string, mixed>  $given  As for the test helper that creates an authorization.
     * @param  bool  $asks  Whether the application decides.
     * @param  string|null  $refusal  Why Stripe or the network says no, whatever the limits say.
     */
    public function authorize(Record $card, array $given, bool $asks, ?string $refusal = null): Record
    {
        $currency = is_string($given['currency'] ?? null) ? strtolower($given['currency']) : (string) $card->text('currency');
        $refusal ??= $currency === $card->text('currency') ? null : 'not_allowed'; // Checked in Stripe test mode on 2026-12-31.
        [$amount, $merchantAmount, $merchantCurrency] = $this->converted($given, $currency);
        $seller = [...self::SELLER, ...(is_array($given['merchant_data'] ?? null) ? $given['merchant_data'] : [])];
        $method = $given['authorization_method'] ?? 'online';
        $holder = $card->values['cardholder'];
        $authorization = $this->library->add(new Record(self::AUTHORIZATION, Id::make('iauth'), $card->account, [
            'amount' => 0,
            'amount_details' => self::cash($given['amount_details'] ?? null, 0),
            'approved' => false,
            'authorization_method' => $method,
            'balance_transactions' => [],
            'card' => $card,
            'card_presence' => match ($method) {
                'chip', 'contactless', 'swipe' => 'present', 'keyed_in' => null, default => 'not_present'
            },
            'cardholder' => $holder instanceof Record ? $holder->id : null,
            'currency' => $currency,
            ...self::atPump($given),
            'merchant_amount' => 0,
            'merchant_currency' => $merchantCurrency,
            'merchant_data' => [...$seller, 'category_code' => self::code($seller['category'])],
            'metadata' => [],
            'network_data' => ['acquiring_institution_id' => '123456', 'system_trace_audit_number' => '1234567890', 'transaction_id' => Id::make('test'), ...(is_array($given['network_data'] ?? null) ? $given['network_data'] : [])],
            'pending_request' => null,
            'request_history' => [],
            'status' => 'pending',
            'transactions' => [],
            'verification_data' => ['address_line1_check' => 'not_provided', 'address_postal_code_check' => 'not_provided', 'cvc_check' => 'not_provided', 'expiry_check' => 'match', 'postal_code' => '94103', ...(is_array($given['verification_data'] ?? null) ? $given['verification_data'] : [])],
            'token' => isset($given['wallet']) ? $this->token($card) : null,
            'treasury' => $this->money->accountOf($card) === null ? null : ['received_credits' => [], 'received_debits' => [], 'transaction' => null],
            'verified_by_fraud_challenge' => false,
            'wallet' => $given['wallet'] ?? null,
        ]));
        $authorization->values['pending_request'] = [
            'amount' => $amount,
            'amount_details' => self::cash($given['amount_details'] ?? null, 0),
            'currency' => $currency,
            'is_amount_controllable' => $given['is_amount_controllable'] ?? false,
            'merchant_amount' => $merchantAmount,
            'merchant_currency' => $authorization->values['merchant_currency'],
        ];
        $wasVerified = $this->wasVerified($authorization);
        $isRisky = is_array($given['risk_assessment'] ?? null) && is_array($given['risk_assessment']['fraud_risk'] ?? null) && ($given['risk_assessment']['fraud_risk']['level'] ?? null) === 'highest';
        $refusal ??= $this->refusal($card, $authorization, $amount) ?? ($isRisky && ! $wasVerified ? 'suspected_fraud' : null);
        if ($wasVerified) {
            $authorization->values['verified_by_fraud_challenge'] = true;
        }
        $this->decideNew($authorization, $refusal, $asks, isNew: true);

        return $authorization;
    }

    /**
     * Someone pays with a card and its PIN. The terminal checks an offline PIN by itself, and Stripe only hears of it when it is right, or wrong
     * for the third time.
     *
     * @link https://docs.stripe.com/issuing/cards/pin-management#online-and-offline-pins
     *
     * @param  array<string, mixed>  $given
     * @return bool Whether Stripe heard of it.
     */
    public function authorizeWithPin(Record $card, array $given, bool $isRight, bool $isOffline): bool
    {
        [$counter, $kind] = $isOffline ? ['_wrongOfflinePins', 'offline'] : ['_wrongOnlinePins', 'online'];
        $wrong = $card->number($counter);
        if ($isOffline && $wrong >= self::PINS) {
            return false;
        }
        $isUsable = $card->text('status') === 'active';
        if ($isUsable) {
            $card->values[$counter] = $isRight ? 0 : ++$wrong;
        }
        if ($isUsable && $isOffline && ! $isRight && $wrong < self::PINS) {
            return false;
        }
        $checks = is_array($given['verification_data'] ?? null) ? $given['verification_data'] : [];
        // Stripe's guide has pin_check, but its reference does not, so an answer does not show it.
        $this->authorize($card, ['verification_data' => ['pin_check' => $kind.($isRight ? '_pin_match' : '_pin_mismatch')] + $checks] + $given + ['authorization_method' => 'chip'], asks: false);
        if ($isUsable && ! $isOffline && ! $isRight && $wrong >= self::PINS) {
            $before = clone $card;
            $card->values['status'] = 'inactive';
            $this->events->changed('issuing_card.updated', $before, $card);
        }

        return true;
    }

    /** Stripe decides, or asks the application when the account has real-time authorizations. */
    private function decideNew(Record $authorization, ?string $refusal, bool $asks, bool $isNew): void
    {
        $answer = $this->rules->answer;
        if ($refusal !== null || (! $asks && $answer === null && ! $this->rules->asksByWebhook)) {
            if ($refusal === 'suspected_fraud' && $this->rules->challengesFraud) {
                $this->challenge($authorization);
            }
            $this->conclude($authorization, $refusal === null, $refusal ?? 'card_active', isNew: $isNew);

            return;
        }
        $event = $this->events->record('issuing_authorization.request', $authorization);
        $said = $answer === null ? null : $answer($event);
        if ($answer === null || $authorization->map('pending_request') === []) {
            return; // It waits for an answer, or the application gave one with a request of its own.
        }
        $this->hear($authorization, $said, $said === null ? 'webhook_timeout' : 'webhook_error', $isNew);
    }

    /** The answer of the application to a request, or why there is none that Stripe can use. */
    public function hear(Record $authorization, mixed $said, string $problem, bool $isNew = true): void
    {
        $said = is_bool($said) ? ['approved' => $said] : $said;
        $isApproved = is_array($said) && is_bool($said['approved'] ?? null) ? $said['approved'] : null;
        if (! is_array($said) || $isApproved === null) {
            $this->conclude($authorization, false, $problem, isNew: $isNew);

            return;
        }
        $metadata = is_array($said['metadata'] ?? null) ? $said['metadata'] : [];
        $authorization->values = Input::merge($authorization->values, ['metadata' => array_map(fn (mixed $value): string => is_scalar($value) ? (string) $value : '', $metadata)]);
        if (! $isApproved && ($said['send_fraud_challenges'] ?? []) === ['sms']) {
            $this->challenge($authorization);
        }
        $this->conclude($authorization, $isApproved, $isApproved ? 'webhook_approved' : 'webhook_declined', is_int($said['amount'] ?? null) ? $said['amount'] : null, $isNew);
    }

    /**
     * Stripe asks the cardholder in a text message whether the purchase was theirs.
     *
     * @link https://docs.stripe.com/issuing/controls/fraud-challenges
     */
    public function challenge(Record $authorization): void
    {
        $card = $authorization->values['card'];
        $holder = $card instanceof Record ? $card->values['cardholder'] : null;
        $phone = $holder instanceof Record ? $holder->text('phone_number') : null;
        $reason = match (true) {
            $phone === null || $phone === '' => 'no_phone_number',
            preg_match('/^\+(1|44)/', $phone) !== 1 => 'unsupported_phone_number',
            default => null,
        };
        $authorization->values['fraud_challenges'] = [['channel' => 'sms', 'status' => $reason === null ? 'pending' : 'undeliverable', 'undeliverable_reason' => $reason]];
    }

    /** @link https://docs.stripe.com/api/issuing/authorizations/respond_to_fraud_challenges */
    private function respond(RecordedRequest $request, ApiVersion $version, string $id): Response
    {
        $given = Input::read($request, $version, 'POST '.self::HELPERS.'/authorizations/{id}/fraud_challenges/respond');
        $authorization = $this->find(self::AUTHORIZATION, $id, $request->account());
        $challenge = $authorization->map('fraud_challenges')[0] ?? null;
        if (! is_array($challenge) || $challenge['status'] !== 'pending') {
            throw StripeError::rule('There was no fraud challenge on this authorization to respond to.');
        }

        return $this->change($authorization, $version, fn (): array => ['fraud_challenges' => [['status' => $given['confirmed'] === true ? 'verified' : 'rejected'] + $challenge]]);
    }

    /** Whether the cardholder said that an earlier purchase at the same seller, which was declined, was theirs. */
    private function wasVerified(Record $authorization): bool
    {
        $seller = fn (Record $one): array => array_intersect_key($one->map('merchant_data'), ['name' => 1, 'network_id' => 1]);
        foreach ($this->library->records(self::AUTHORIZATION, $authorization->account) as $other) {
            $challenge = $other->map('fraud_challenges')[0] ?? null;
            if (is_array($challenge) && $challenge['status'] === 'verified' && $other->text('cardholder') === $authorization->text('cardholder') && $seller($other) === $seller($authorization)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The amount in the currency of the card, and in that of the seller. Only the card network knows its rate of the day, so a test gives it.
     *
     * @link https://docs.stripe.com/issuing/purchases/authorizations#authorizations-in-other-currencies
     *
     * @param  array<string, mixed>  $given
     * @return array{int, int, string}
     */
    private function converted(array $given, string $currency): array
    {
        $path = self::HELPERS.'/authorizations';
        $other = is_string($given['merchant_currency'] ?? null) ? strtolower($given['merchant_currency']) : $currency;
        $amount = is_int($given['amount'] ?? null) ? $given['amount'] : null;
        $merchantAmount = is_int($given['merchant_amount'] ?? null) ? $given['merchant_amount'] : null;
        if ($other !== $currency) {
            $amount ??= $merchantAmount === null ? 0 : $this->exchange($merchantAmount, $other, $currency);
            $merchantAmount ??= $amount === null ? null : $this->exchange($amount, $currency, $other);
            if ($amount === null || $merchantAmount === null) {
                throw UnsupportedRequest::detail('POST', $path, "a purchase in {$other} without both amount and merchant_amount, because only the card network knows the rate. Give it with hasExchangeRate(), or give both amounts to requests(),");
            }
        }
        $amount ??= $merchantAmount ?? 0;

        return [$amount, $merchantAmount ?? $amount, $other];
    }

    /** An amount in another currency, at a rate of the test in either direction. */
    private function exchange(int $amount, string $from, string $to): ?int
    {
        $rate = $this->exchangeRates->find($from, $to);
        if ($rate !== null) {
            return ExchangeRates::exchange($amount, $rate, ChargeLimits::places($from), ChargeLimits::places($to));
        }
        $rate = $this->exchangeRates->find($to, $from);

        return $rate === null ? null : ExchangeRates::reverse($amount, $rate, ChargeLimits::places($to), ChargeLimits::places($from));
    }

    /** A part of a purchase in the currency of the seller, at the rate of the whole. */
    private static function atSeller(Record $of, int $amount): int
    {
        return $of->number('amount') === 0 || $of->text('merchant_currency') === $of->text('currency') ? $amount : (int) round($amount * $of->number('merchant_amount') / $of->number('amount'));
    }

    /** Holds as much money as the purchase still needs. */
    private function hold(Record $authorization): void
    {
        $held = $authorization->values['_held'] ?? 0;
        $wanted = $authorization->is('approved') && $authorization->text('status') === 'pending' ? max(0, $authorization->number('amount') - $this->captured($authorization)) : 0;
        $this->money->hold($authorization, $wanted - (is_int($held) ? $held : 0));
    }

    /**
     * A virtual card can be for a number of payments only.
     *
     * @link https://docs.stripe.com/issuing/controls/lifecycle-controls
     */
    private function wearOut(Record $card): void
    {
        $most = self::payments($card);
        if ($most === null || $card->text('status') === 'canceled' || $this->used($card)[0] < $most) {
            return;
        }
        $before = clone $card;
        $card->values['status'] = 'canceled';
        $this->events->changed('issuing_card.updated', $before, $card);
    }

    private static function payments(Record $card): ?int
    {
        $after = $card->map('lifecycle_controls')['cancel_after'] ?? null;

        return is_array($after) && is_int($after['payment_count'] ?? null) ? $after['payment_count'] : null;
    }

    /** @return array{int, int} The payments of a card, and the small purchases that nobody took the money of. */
    private function used(Record $card): array
    {
        [$payments, $small] = [0, 0];
        foreach ($this->library->records(self::AUTHORIZATION, $card->account) as $authorization) {
            if ($authorization->values['card'] !== $card || ! $authorization->is('approved')) {
                continue;
            }
            $counts = $authorization->number('_most') > self::SMALL || $this->captured($authorization) > 0;
            $payments += $counts ? 1 : 0;
            $small += $counts ? 0 : 1;
        }
        foreach ($this->library->records(self::TRANSACTION, $card->account) as $transaction) {
            $payments += $transaction->text('card') === $card->id && $transaction->text('type') === 'capture' && $transaction->text('authorization') === null ? 1 : 0;
        }

        return [$payments, $small];
    }

    /** What happens to the request that is waiting for an answer. */
    public function conclude(Record $authorization, bool $isApproved, string $reason, ?int $amount = null, bool $isNew = true): void
    {
        $isNew = $isNew && $authorization->map('request_history') === []; // An answer through the API does not say which one it is for.
        $before = clone $authorization;
        $pending = $authorization->map('pending_request');
        $asked = is_int($pending['amount'] ?? null) ? $pending['amount'] : 0;
        $merchantAsked = is_int($pending['merchant_amount'] ?? null) ? $pending['merchant_amount'] : 0;
        if ($amount !== null && $amount < $asked && ($pending['is_amount_controllable'] ?? false) === true) {
            [$asked, $merchantAsked] = [$amount, $merchantAsked === $asked ? $amount : (int) round($merchantAsked * $amount / $asked)];
        }
        unset($pending['is_amount_controllable']);
        // The amount of the first request is there even when it was declined. A later one only counts when it was approved.
        if ($isNew || $isApproved) {
            $authorization->values['amount'] = $authorization->number('amount') + $asked;
            $authorization->values['merchant_amount'] = $authorization->number('merchant_amount') + $merchantAsked;
        }
        $authorization->values = [
            ...$authorization->values,
            'approved' => $isNew ? $isApproved : $authorization->values['approved'],
            'pending_request' => null,
            'request_history' => [
                ...$authorization->map('request_history'),
                ['amount' => $asked, 'merchant_amount' => $merchantAsked, 'approved' => $isApproved, 'authorization_code' => $isApproved ? (string) random_int(100000, 999999) : null, 'created' => Clock::now(), 'reason' => $reason, 'reason_message' => null, 'requested_at' => Clock::now()] + ['amount_details' => self::cash($pending['amount_details'] ?? null, null), 'network_risk_score' => 10] + $pending,
            ],
            'status' => $isNew && ! $isApproved ? 'closed' : $authorization->values['status'],
        ];
        if ($isApproved) {
            $authorization->values['_most'] = max($authorization->number('_most'), $authorization->number('amount'));
            $this->hold($authorization);
        }
        if ($isApproved && ! $isNew) {
            $authorization->values['_grownAt'] = Clock::now(); // "Approving an incremental authorization extends the expiration date."
        }
        if ($isNew) {
            $this->events->record('issuing_authorization.created', $authorization);
        } else {
            $this->events->changed('issuing_authorization.updated', $before, $authorization);
        }
        $card = $authorization->values['card'];
        if ($isApproved && $card instanceof Record) {
            $this->wearOut($card);
        }
    }

    /** @return list<string> The purchases that the application has to answer in its response to the event. */
    public function unanswered(): array
    {
        $all = $this->rules->asksByWebhook ? $this->library->everywhere(self::AUTHORIZATION) : [];

        return array_values(array_map(fn (Record $one): string => $one->id, array_filter($all, fn (Record $one): bool => $one->map('pending_request') !== [])));
    }

    /** What it answered. */
    public function decidedByWebhook(string $id, mixed $said, string $problem): void
    {
        $authorization = $this->library->onAnyAccount(self::AUTHORIZATION, $id);
        if ($authorization !== null && $authorization->map('pending_request') !== []) {
            $this->events->afterwards(fn () => $this->hear($authorization, $said, $problem, $authorization->map('request_history') === []));
        }
    }

    /** The newest request of a card that waits for an answer. */
    public function waiting(Record $card): ?Record
    {
        foreach (array_reverse($this->library->records(self::AUTHORIZATION, $card->account)) as $authorization) {
            if ($authorization->values['card'] === $card && $authorization->map('pending_request') !== []) {
                return $authorization;
            }
        }

        return null;
    }

    /**
     * @link https://docs.stripe.com/issuing/purchases/disputes#lifecycle
     *
     * @param  'won'|'lost'|'expired'  $status
     */
    public function closeDispute(Record $dispute, string $status, ?string $lossReason = null): void
    {
        $dispute->values['status'] = $status;
        if ($lossReason !== null) {
            $dispute->values['loss_reason'] = $lossReason;
        }
        $card = $this->cardOf($dispute);
        $this->events->afterwards(function () use ($status, $card, $dispute): void {
            if ($card !== null) {
                $this->money->giveBack($dispute, $card, $status === 'won');
            }
            if ($status === 'won') {
                $this->events->record('issuing_dispute.funds_reinstated', $dispute);
            }
            $this->events->record('issuing_dispute.closed', $dispute);
        });
    }

    private function cardOf(Record $dispute): ?Record
    {
        $purchase = $this->library->record(self::TRANSACTION, $dispute->text('transaction') ?? '', $dispute->account);

        return $this->library->record(Issuing::CARD, $purchase?->text('card') ?? '', $dispute->account);
    }

    public function disputeNamed(string $id): ?Record
    {
        return $this->library->onAnyAccount(self::DISPUTE, $id);
    }

    /**
     * Why Stripe says no by itself, or null when it does not.
     *
     * @link https://docs.stripe.com/issuing/purchases/authorizations#authorization-outcomes
     */
    private function refusal(Record $card, Record $authorization, int $amount): ?string
    {
        $holder = $card->values['cardholder'];
        $isExpired = $card->number('exp_year') * 12 + $card->number('exp_month') < (int) date('Y', Clock::now()) * 12 + (int) date('n', Clock::now());
        $checks = $authorization->map('verification_data');

        return match (true) {
            $card->text('status') === 'canceled' => 'card_canceled',
            $card->text('status') === 'inactive' => isset($checks['pin_check']) && $card->number('_wrongOnlinePins') >= self::PINS ? 'pin_blocked' : 'card_inactive',
            $isExpired => 'card_expired',
            $holder instanceof Record && $holder->text('status') === 'blocked' => 'cardholder_blocked',
            $holder instanceof Record && $holder->text('status') === 'inactive' => 'cardholder_inactive',
            $holder instanceof Record && ! Issuing::isNew($holder) && isset($holder->map('requirements')['disabled_reason']) => 'cardholder_verification_required',
            ($checks['cvc_check'] ?? null) === 'mismatch', ($checks['expiry_check'] ?? null) === 'mismatch', str_ends_with(is_string($checks['pin_check'] ?? null) ? $checks['pin_check'] : '', 'mismatch') => 'verification_failed',
            ! $this->money->has($card, $amount) => 'insufficient_funds',
            $amount > self::MOST, ! $this->isAllowed($card, $authorization, $amount, [$card, ...$this->replacedBy($card)]) => 'authorization_controls',
            $holder instanceof Record && ! $this->isAllowed($holder, $authorization, $amount, array_values(array_filter($this->library->records(Issuing::CARD, $card->account), fn (Record $one): bool => $one->values['cardholder'] === $holder))) => 'authorization_controls',
            $amount <= self::SMALL && self::payments($card) !== null && $this->used($card)[1] >= self::payments($card) => 'authorization_controls',
            ! $this->isOpenFor($card) => 'not_allowed',
            default => null,
        };
    }

    /** "If the financial account associated with the issued card has outbound_flows restricted, authorizations on the card aren't allowed." */
    private function isOpenFor(Record $card): bool
    {
        $account = $this->money->accountOf($card);

        return $account === null || ! Treasury::isRestricted($account, 'outbound_flows');
    }

    /**
     * The limits of a card also count what the cards spent that it replaced.
     *
     * @return list<Record>
     */
    private function replacedBy(Record $card): array
    {
        $older = [];
        while (($card = $this->library->record(Issuing::CARD, $card->text('replacement_for') ?? '', $card->account)) !== null) {
            $older[] = $card;
        }

        return $older;
    }

    /**
     * @link https://docs.stripe.com/issuing/controls/spending-controls
     *
     * @param  Record  $owner  The card or the cardholder that has the rules.
     * @param  list<Record>  $cards  Those whose spending counts.
     */
    private function isAllowed(Record $owner, Record $authorization, int $amount, array $cards): bool
    {
        $controls = $owner->map('spending_controls');
        $seller = $authorization->map('merchant_data');
        foreach (['categories' => $seller['category'], 'merchant_countries' => $seller['country'], 'card_presences' => $authorization->values['card_presence']] as $what => $value) {
            $allowed = $controls["allowed_{$what}"] ?? null;
            $blocked = $controls["blocked_{$what}"] ?? null;
            if ((is_array($allowed) && $allowed !== [] && ! in_array($value, $allowed, true)) || (is_array($blocked) && in_array($value, $blocked, true))) {
                return false;
            }
        }
        foreach (is_array($controls['spending_limits'] ?? null) ? $controls['spending_limits'] : [] as $limit) {
            $limit = is_array($limit) ? $limit : [];
            $categories = is_array($limit['categories'] ?? null) ? $limit['categories'] : [];
            if ($categories !== [] && ! in_array($seller['category'], $categories, true)) {
                continue;
            }
            // The days, weeks, months and years are those of UTC.
            $now = Clock::now();
            $midnight = $now - $now % 86400;
            $since = match ($limit['interval'] ?? null) {
                'per_authorization' => PHP_INT_MAX,
                'daily' => $midnight,
                'weekly' => $midnight - (int) gmdate('w', $now) * 86400,
                'monthly' => gmmktime(0, 0, 0, (int) gmdate('n', $now), 1, (int) gmdate('Y', $now)),
                'yearly' => gmmktime(0, 0, 0, 1, 1, (int) gmdate('Y', $now)),
                default => 0,
            };
            $before = $since === PHP_INT_MAX ? $authorization->number('amount') : $this->spent($cards, (int) $since, $categories);
            if ($amount + $before > ($limit['amount'] ?? PHP_INT_MAX)) {
                return false;
            }
        }

        return true;
    }

    /**
     * What is held and what was taken since a moment.
     *
     * @param  list<Record>  $cards
     * @param  array<array-key, mixed>  $categories  None for all of them.
     */
    private function spent(array $cards, int $since, array $categories): int
    {
        $isCounted = fn (Record $one): bool => $one->created >= $since && ($categories === [] || in_array($one->map('merchant_data')['category'] ?? null, $categories, true));
        $ids = array_map(fn (Record $card): string => $card->id, $cards);
        $spent = 0;
        foreach ($cards === [] ? [] : $this->library->records(self::AUTHORIZATION, $cards[0]->account) as $authorization) {
            if (in_array($authorization->values['card'], $cards, true) && $authorization->is('approved') && $authorization->text('status') === 'pending' && $isCounted($authorization)) {
                $spent += max(0, $authorization->number('amount') - $this->captured($authorization));
            }
        }
        foreach ($cards === [] ? [] : $this->library->records(self::TRANSACTION, $cards[0]->account) as $transaction) {
            if (in_array($transaction->text('card'), $ids, true) && $transaction->text('type') === 'capture' && $isCounted($transaction)) {
                $spent -= $transaction->number('amount');
            }
        }

        return $spent;
    }

    private function captured(Record $authorization): int
    {
        $captured = 0;
        foreach ($authorization->map('transactions') as $transaction) {
            $captured -= $transaction instanceof Record && $transaction->text('type') === 'capture' ? $transaction->number('amount') : 0;
        }

        return $captured;
    }

    private static function code(mixed $category): string
    {
        return IssuedMoney::category($category)[0] ?? throw StripeError::refusedValue('The category is not one of those in https://docs.stripe.com/issuing/categories.', 'merchant_data[category]');
    }

    /** @param  array<string, mixed>  $given */
    private function card(array $given, ?string $account): Record
    {
        $id = is_string($given['card'] ?? null) ? $given['card'] : '';

        return $this->library->record(Issuing::CARD, $id, $account) ?? throw StripeError::noSuch(400, 'issuing card', $id, 'card');
    }

    private function find(string $kind, string $id, ?string $account): Record
    {
        return $this->library->record($kind, $id, $account) ?? throw StripeError::noSuch(404, str_replace('.', ' ', $kind), $id, substr($kind, 8));
    }

    /** @link https://docs.stripe.com/api/issuing/authorizations/approve */
    private function decide(RecordedRequest $request, ApiVersion $version, string $id, bool $isApproved): Response
    {
        $given = Input::read($request, $version, 'POST '.self::PATH.'/authorizations/{id}/'.($isApproved ? 'approve' : 'decline'));
        $authorization = $this->find(self::AUTHORIZATION, $id, $request->account());
        if ($authorization->map('pending_request') === []) {
            throw StripeError::rule('The period for acting on this authorization has passed and it is no longer pending approval. Please see https://stripe.com/docs/issuing/controls/real-time-authorizations#authorization-handling');
        }
        $authorization->values = Input::merge($authorization->values, array_intersect_key($given, ['metadata' => 1]));
        $this->conclude($authorization, $isApproved, $isApproved ? 'webhook_approved' : 'webhook_declined', is_int($given['amount'] ?? null) ? $given['amount'] : null);

        return new Response(200, $authorization->toArray($version));
    }

    /**
     * @link https://docs.stripe.com/api/issuing/authorizations/test_mode_capture
     * @link https://docs.stripe.com/issuing/purchases/transactions
     */
    private function capture(RecordedRequest $request, ApiVersion $version, string $id): Response
    {
        $given = Input::read($request, $version, 'POST '.self::HELPERS.'/authorizations/{id}/capture');
        $authorization = $this->pending($id, $request->account(), 'Full, partial and over captures require that the authorization is approved and in the pending state.');
        $left = max(0, $authorization->number('amount') - $this->captured($authorization));
        $amount = is_int($given['capture_amount'] ?? null) ? $given['capture_amount'] : $left;
        $card = $authorization->values['card'];
        if (! $card instanceof Record) {
            throw new LogicException('An authorization without a card.');
        }
        $transaction = $this->transaction($card, 'capture', -$amount, -self::atSeller($authorization, $amount), [
            ...array_intersect_key($authorization->values, ['amount_details' => 1, 'cardholder' => 1, 'currency' => 1, 'merchant_currency' => 1, 'merchant_data' => 1, 'token' => 1, 'wallet' => 1]),
            'authorization' => $authorization->id,
            'purchase_details' => self::withText($given['purchase_details'] ?? null),
        ], $authorization, isLast: ($given['close_authorization'] ?? true) !== false);
        if ($authorization->text('status') !== 'pending') { // Its event only names the status. Checked in Stripe test mode on 2026-12-31.
            $before = clone $authorization;
            $before->values['status'] = 'pending';
            $this->events->changed('issuing_authorization.updated', $before, $authorization);
        }
        $this->wearOut($card);

        return new Response(200, $authorization->toArray($version));
    }

    /** @param  list<string>  $statuses */
    private function pending(string $id, ?string $account, string $problem, array $statuses = ['pending']): Record
    {
        $authorization = $this->find(self::AUTHORIZATION, $id, $account);
        if (! $authorization->is('approved') || ! in_array($authorization->text('status'), $statuses, true)) {
            throw StripeError::rule($problem);
        }

        return $authorization;
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  bool  $isLast  Whether the authorization ends with it.
     */
    private function transaction(Record $card, string $type, int $amount, int $merchantAmount, array $values, ?Record $authorization, bool $isLast = false): Record
    {
        $transaction = $this->library->add(new Record(self::TRANSACTION, Id::make('ipi'), $card->account, [
            'amount_details' => self::cash(null, 0),
            ...$values,
            'amount' => $amount,
            'balance_transaction' => null,
            'card' => $card->id,
            'merchant_amount' => $merchantAmount,
            'network_data' => ['authorization_code' => sprintf('%06d', random_int(0, 999_999)), 'processing_date' => gmdate('Y-m-d', Clock::now()), 'transaction_id' => Id::make('test')],
            'type' => $type,
        ]));
        if ($authorization !== null) {
            $authorization->values['transactions'] = [...$authorization->map('transactions'), $transaction];
            if ($isLast && $authorization->text('status') === 'pending') {
                $authorization->values['status'] = 'closed';
            }
            $this->hold($authorization);
        }
        $this->money->move($transaction, $card, $authorization);
        $this->events->record('issuing_transaction.created', $transaction);

        return $transaction;
    }

    /** @link https://docs.stripe.com/api/issuing/authorizations/test_mode_expire */
    private function expire(RecordedRequest $request, ApiVersion $version, string $id): Response
    {
        Input::read($request, $version, 'POST '.self::HELPERS.'/authorizations/{id}/expire');

        return $this->change($this->pending($id, $request->account(), 'Authorization must be approved to be able to be expired.'), $version, $this->endOf(...));
    }

    /** @return array{status: string} */
    private function endOf(Record $authorization): array
    {
        return ['status' => $this->captured($authorization) > 0 ? 'closed' : 'expired'];
    }

    /** A purchase that the seller did not finish expires. @link https://docs.stripe.com/issuing/purchases/authorizations */
    public function deadlines(): array
    {
        $deadlines = [];
        foreach ($this->library->everywhere(self::AUTHORIZATION) as $authorization) {
            if ($authorization->text('status') === 'pending') {
                $deadlines[] = [max($authorization->created, $authorization->number('_grownAt')) + self::DAYS_HELD * 86400, function () use ($authorization): void {
                    $before = clone $authorization;
                    $authorization->values = [...$authorization->values, ...$this->endOf($authorization)];
                    $this->hold($authorization);
                    $this->events->afterwards(fn () => $this->events->changed('issuing_authorization.updated', $before, $authorization));
                }];
            }
        }

        return $deadlines;
    }

    /** @link https://docs.stripe.com/api/issuing/authorizations/test_mode_finalize_amount */
    private function finalize(RecordedRequest $request, ApiVersion $version, string $id): Response
    {
        $given = Input::read($request, $version, 'POST '.self::HELPERS.'/authorizations/{id}/finalize_amount');

        $authorization = $this->pending($id, $request->account(), 'Authorization must be approved in order to finalize the amount.');

        return $this->change($authorization, $version, fn (): array => array_filter(self::atPump($given), is_array(...)) + ['amount' => $given['final_amount'], 'merchant_amount' => self::atSeller($authorization, is_int($given['final_amount']) ? $given['final_amount'] : 0)]);
    }

    /** @link https://docs.stripe.com/api/issuing/authorizations/test_mode_increment */
    private function increment(RecordedRequest $request, ApiVersion $version, string $id): Response
    {
        $given = Input::read($request, $version, 'POST '.self::HELPERS.'/authorizations/{id}/increment');
        $authorization = $this->pending($id, $request->account(), 'Authorization must be approved to be able to be incremented.');
        $amount = is_int($given['increment_amount']) ? $given['increment_amount'] : 0;
        $authorization->values['pending_request'] = [
            'amount' => $amount, 'amount_details' => null, 'currency' => $authorization->text('currency'), 'is_amount_controllable' => $given['is_amount_controllable'] ?? false,
            'merchant_amount' => self::atSeller($authorization, $amount), 'merchant_currency' => $authorization->text('merchant_currency'),
        ];
        $card = $authorization->values['card'];
        $refusal = $card instanceof Record ? $this->refusal($card, $authorization, $amount) : null;
        $this->decideNew($authorization, $refusal, false, isNew: false);

        return new Response(200, $authorization->toArray($version));
    }

    /** @link https://docs.stripe.com/api/issuing/authorizations/test_mode_reverse */
    private function reverse(RecordedRequest $request, ApiVersion $version, string $id): Response
    {
        $given = Input::read($request, $version, 'POST '.self::HELPERS.'/authorizations/{id}/reverse');
        $authorization = $this->pending($id, $request->account(), 'Authorization must be approved to be able to be reversed.');
        if ($authorization->is('_isReversed')) {
            throw StripeError::rule('Authorization is already partially reversed.');
        }
        $captured = $this->captured($authorization);
        $left = max(0, $authorization->number('amount') - $captured);
        $amount = is_int($given['reverse_amount'] ?? null) ? $given['reverse_amount'] : $left;
        if ($amount > $left) {
            throw StripeError::rule('Reversal amount can not exceed authorization amount.');
        }

        return $this->change($authorization, $version, fn (): array => [
            'amount' => $authorization->number('amount') - $amount,
            '_isReversed' => true, // Test mode does it once. Checked on 2026-12-31.
            'merchant_amount' => max(0, $authorization->number('merchant_amount') - self::atSeller($authorization, $amount)),
            'status' => $amount < $left ? $authorization->values['status'] : ($captured > 0 ? 'closed' : 'reversed'),
        ]);
    }

    /** @param  Closure(Record): array<string, mixed>  $change */
    private function change(Record $authorization, ApiVersion $version, Closure $change): Response
    {
        $before = clone $authorization;
        $authorization->values = [...$authorization->values, ...$change($authorization)];
        $this->hold($authorization);
        $this->events->changed('issuing_authorization.updated', $before, $authorization);

        return new Response(200, $authorization->toArray($version));
    }

    /** A purchase or a refund that belongs to no authorization. */
    private function unlinked(RecordedRequest $request, ApiVersion $version, string $name, string $type): Response
    {
        $given = Input::read($request, $version, 'POST '.self::HELPERS."/transactions/{$name}");
        $card = $this->card($given, $request->account());
        $amount = is_int($given['amount']) ? $given['amount'] : 0;
        $seller = [...self::SELLER, ...(is_array($given['merchant_data'] ?? null) ? $given['merchant_data'] : [])];
        $holder = $card->values['cardholder'];

        $asked = is_string($given['currency'] ?? null) ? strtolower($given['currency']) : (string) $card->text('currency');
        [$amount, $merchantAmount] = $this->converted(['merchant_amount' => $amount, 'merchant_currency' => $asked], (string) $card->text('currency'));
        $sign = $type === 'capture' ? -1 : 1;
        $transaction = $this->transaction($card, $type, $sign * $amount, $sign * $merchantAmount, [
            'authorization' => null,
            'cardholder' => $holder instanceof Record ? $holder->id : null,
            'currency' => $card->text('currency'),
            'merchant_currency' => $asked,
            'merchant_data' => [...$seller, 'category_code' => self::code($seller['category'])],
            'purchase_details' => self::withText($given['purchase_details'] ?? null),
        ], null);
        $this->wearOut($card);

        return new Response(200, $transaction->toArray($version));
    }

    /** @link https://docs.stripe.com/api/issuing/transactions/test_mode_refund */
    private function refund(RecordedRequest $request, ApiVersion $version, string $id): Response
    {
        $given = Input::read($request, $version, 'POST '.self::HELPERS.'/transactions/{id}/refund');
        $purchase = $this->find(self::TRANSACTION, $id, $request->account());
        if ($purchase->text('type') !== 'capture') {
            throw StripeError::rule('Only a transaction of the type capture can be refunded.');
        }
        // Stripe does not count what was refunded before. Checked in Stripe test mode on 2026-12-31.
        $amount = is_int($given['refund_amount'] ?? null) ? $given['refund_amount'] : -$purchase->number('amount');
        if ($amount > -$purchase->number('amount')) {
            throw StripeError::rule('Reversal amount can not exceed transaction amount.');
        }
        $refund = $this->transaction($this->find(Issuing::CARD, (string) $purchase->text('card'), $purchase->account), 'refund', $amount, self::atSeller($purchase, $amount), [
            ...array_intersect_key($purchase->values, ['amount_details' => 1, 'authorization' => 1, 'cardholder' => 1, 'currency' => 1, 'merchant_currency' => 1, 'merchant_data' => 1, 'token' => 1, 'wallet' => 1]),
            '_refunds' => $purchase->id,
        ], $this->library->record(self::AUTHORIZATION, $purchase->text('authorization') ?? '', $purchase->account));

        return new Response(200, $refund->toArray($version));
    }

    /** What the seller has not given back of a purchase. */
    private function undisputed(Record $purchase): int
    {
        $left = -$purchase->number('amount');
        foreach ($this->library->records(self::TRANSACTION, $purchase->account) as $other) {
            $left -= $other->text('_refunds') === $purchase->id ? $other->number('amount') : 0;
        }

        return $left;
    }

    /**
     * @link https://docs.stripe.com/api/issuing/disputes/create
     *
     * @param  array<string, mixed>  $given
     * @return array<string, mixed>
     */
    private function dispute(array $given, RecordedRequest $request): array
    {
        if (isset($given['transaction']) && isset($given['treasury'])) { // Checked in Stripe test mode on 2027-01-01.
            throw StripeError::rule('You may only specify one of these parameters: transaction, treasury.', 'transaction');
        }
        $debit = is_array($given['treasury'] ?? null) && is_string($given['treasury']['received_debit'] ?? null) ? $given['treasury']['received_debit'] : null;
        foreach ($debit === null ? [] : $this->library->records(self::TRANSACTION, $request->account()) as $one) {
            if (($one->map('treasury')['received_debit'] ?? null) === $debit) {
                $given['transaction'] ??= $one->id;
            }
        }
        if ($debit !== null && ! isset($given['transaction'])) {
            throw StripeError::noSuch(400, 'received debit', $debit, 'treasury[received_debit]');
        }
        $id = is_string($given['transaction'] ?? null) ? $given['transaction'] : throw StripeError::rule('You may only specify one of these parameters: ["transaction", "treasury"].', 'transaction');
        $purchase = $this->library->record(self::TRANSACTION, $id, $request->account()) ?? throw StripeError::noSuch(400, 'issuing transaction', $id, 'transaction');
        if ($purchase->text('type') !== 'capture') {
            throw StripeError::rule('A refund cannot be disputed, only a transaction of the type capture.', 'transaction');
        }
        if ($purchase->text('dispute') !== null) {
            throw StripeError::rule('This transaction has already been disputed.', 'transaction');
        }
        $this->ensureProof($given['evidence'] ?? null, $request->account());
        $evidence = is_array($given['evidence'] ?? null) && $given['evidence'] !== [] ? $given['evidence'] : throw StripeError::missingParameter('evidence');
        if (! isset($evidence['reason'])) {
            throw StripeError::missingParameter('evidence[reason]');
        }
        $values = [
            ...$given,
            'amount' => $this->disputed($given['amount'] ?? null, $purchase),
            'currency' => $purchase->text('currency'),
            'evidence' => $this->evidence($evidence, [], $request->account()),
            'id' => $dispute = Id::make('idp'),
            'status' => 'unsubmitted',
            'transaction' => $id,
            'treasury' => isset($purchase->map('treasury')['received_debit']) ? ['debit_reversal' => null, 'received_debit' => $purchase->map('treasury')['received_debit']] : null,
        ];
        $before = clone $purchase;
        $purchase->values['dispute'] = $dispute;
        $this->events->changed('issuing_transaction.updated', $before, $purchase);

        return $values;
    }

    /**
     * @link https://docs.stripe.com/api/issuing/disputes/update
     *
     * @param  array<string, mixed>  $given
     * @return array<string, mixed>
     */
    private function changeDispute(array $given, Record $dispute): array
    {
        if ($dispute->text('status') !== 'unsubmitted' && array_diff_key($given, ['metadata' => 1]) !== []) {
            throw StripeError::rule('Evidence can only be modified while the dispute is unsubmitted.');
        }
        $purchase = $this->library->record(self::TRANSACTION, $dispute->text('transaction') ?? '', $dispute->account);
        if (isset($given['amount']) && $purchase !== null) {
            $given['amount'] = $this->disputed($given['amount'], $purchase);
        }
        $evidence = $given['evidence'] ?? null;
        $this->ensureProof($evidence, $dispute->account);
        if (is_array($evidence) && ! isset($evidence['reason'])) { // Checked in Stripe test mode on 2027-01-01.
            throw StripeError::missingParameter('evidence[reason]');
        }
        unset($given['evidence']);

        return [...Input::merge($dispute->values, $given), 'evidence' => $this->evidence(is_array($evidence) ? $evidence : [], $dispute->map('evidence'), $dispute->account)];
    }

    private function disputed(mixed $amount, Record $purchase): int
    {
        $left = $this->undisputed($purchase);
        if (is_int($amount) && $amount < 1) {
            throw StripeError::rule('This value must be greater than or equal to 1.', 'amount', 'parameter_invalid_integer');
        }
        if (is_int($amount) && $amount > $left) {
            throw StripeError::refusedValue("At most {$left} of this transaction can be disputed.", 'amount');
        }

        return is_int($amount) ? $amount : $left;
    }

    /**
     * Only the evidence for the reason is there.
     *
     * @param  array<array-key, mixed>  $given
     * @param  array<array-key, mixed>  $before
     * @return array<string, mixed>
     */
    private function evidence(array $given, array $before, ?string $account): array
    {
        $reason = $given['reason'] ?? $before['reason'] ?? 'fraudulent';
        $reason = is_string($reason) ? $reason : 'fraudulent';
        $old = is_array($before[$reason] ?? null) ? $before[$reason] : [];
        $new = is_array($given[$reason] ?? null) ? $given[$reason] : [];
        if (array_diff_key($given, ['reason' => 1, $reason => 1]) !== []) { // Checked in Stripe test mode on 2026-12-31, like the rest here.
            throw StripeError::rule("The evidence has to go with its reason, which is {$reason}.", 'reason');
        }
        if ($old === [] && is_string($before['reason'] ?? null) && is_array($before[$before['reason']] ?? null)) {
            $old = array_intersect_key($before[$before['reason']], array_flip(self::DETAILS[$reason] ?? [])); // Checked in Stripe test mode on 2027-01-01.
        }

        return ['reason' => $reason, $reason => [...array_fill_keys(self::DETAILS[$reason] ?? [], null), ...$old, ...$new]];
    }

    /** The files and the purchase that prove something have to be there, whatever the reason is. */
    private function ensureProof(mixed $evidence, ?string $account): void
    {
        foreach (is_array($evidence) ? $evidence : [] as $reason => $details) {
            foreach (is_array($details) ? $details : [] as $name => $value) {
                [$kind, $called] = $name === 'original_transaction' ? [self::TRANSACTION, 'issuing transaction'] : ['file', 'file_upload'];
                if (in_array($name, ['additional_documentation', 'card_statement', 'cash_receipt', 'check_image', 'original_transaction'], true) && is_string($value) && $value !== '' && $this->library->record($kind, $value, $account) === null) {
                    throw StripeError::noSuch(400, $called, $value, "evidence[{$reason}][{$name}]");
                }
            }
        }
    }

    /** @link https://docs.stripe.com/api/issuing/disputes/submit */
    private function submit(RecordedRequest $request, ApiVersion $version, string $id): Response
    {
        $given = Input::read($request, $version, 'POST '.self::PATH.'/disputes/{id}/submit');
        $dispute = $this->find(self::DISPUTE, $id, $request->account());
        if ($dispute->text('status') !== 'unsubmitted') {
            throw StripeError::rule('The dispute has already been submitted.');
        }
        $reason = $dispute->map('evidence')['reason'] ?? null;
        $reason = is_string($reason) ? $reason : '';
        $evidence = $dispute->map('evidence')[$reason] ?? [];
        $evidence = is_array($evidence) ? array_filter($evidence, fn (mixed $value): bool => $value !== null && $value !== '') : [];
        $missing = array_diff(self::EVIDENCE[$reason] ?? [], array_keys($evidence));
        if ($missing !== []) {
            throw StripeError::rule("A `{$reason}` dispute cannot be submitted without the following evidence fields: ".implode(', ', $missing).'.');
        }
        if ($reason === 'duplicate' && count(array_intersect_key($evidence, array_flip(self::TWICE))) !== 1) {
            throw StripeError::rule('Disputes for duplicate transactions require exactly one of the following evidence fields to be present: '.implode(', ', self::TWICE).'.');
        }
        $dispute->values = [...Input::merge($dispute->values, $given), 'status' => 'submitted'];
        $card = $this->cardOf($dispute);
        if ($card !== null) {
            $this->money->askBack($dispute, $card);
        }
        $this->events->record('issuing_dispute.submitted', $dispute);
        $response = new Response(200, $dispute->toArray($version));
        $explanation = $evidence['explanation'] ?? null;
        if ($explanation === 'winning_evidence' || $explanation === 'losing_evidence') { // @link https://docs.stripe.com/issuing/purchases/disputes#testing-disputes
            $explanation === 'winning_evidence' ? $this->closeDispute($dispute, 'won') : $this->closeDispute($dispute, 'lost', 'other');
        }

        return $response;
    }

    /** @link https://docs.stripe.com/api/issuing/settlements/create */
    private function settle(RecordedRequest $request, ApiVersion $version): Response
    {
        $given = Input::read($request, $version, 'POST '.self::HELPERS.'/settlements');
        $settlement = $this->library->add(new Record(self::SETTLEMENT, Id::make('ise'), $request->account(), [
            'interchange_fees_amount' => 0,
            'network' => 'visa',
            'network_settlement_identifier' => (string) random_int(1000000000, 9999999999),
            'settlement_service' => 'international',
            'transaction_amount' => 0,
            'transaction_count' => 0,
            ...$given,
            'network_fees_amount' => 0,
            'status' => 'pending',
        ]));

        return new Response(200, $settlement->toArray($version));
    }

    private function completeSettlement(RecordedRequest $request, ApiVersion $version, string $id): Response
    {
        Input::read($request, $version, 'POST '.self::HELPERS.'/settlements/{id}/complete');
        $settlement = $this->find(self::SETTLEMENT, $id, $request->account());
        $settlement->values['status'] = 'complete';

        return new Response(200, $settlement->toArray($version));
    }

    /**
     * An authorization has the whole card in it, and the list looks for its ID.
     *
     * @param  array<string, mixed>  $object
     * @param  array<string, mixed>  $given
     */
    private static function isListed(array $object, array $given): bool
    {
        $card = $object['card'] ?? null;

        return ! isset($given['card']) || (is_array($card) ? $card['id'] ?? null : $card) === $given['card'];
    }
}
