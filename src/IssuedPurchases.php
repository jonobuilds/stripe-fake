<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;
use JonoBuilds\StripeFake\Exceptions\UnsupportedRequest;
use LogicException;

/**
 * What people do with the cards that an application gave them: authorizations, transactions, disputes and settlements.
 *
 * This follows Stripe's documentation. It was never compared with Stripe test mode, which made no cards for the account used for the comparison.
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

    /** The seller of Stripe's documentation. */
    private const SELLER = ['category' => 'taxicabs_limousines', 'city' => 'San Francisco', 'country' => 'US', 'name' => 'Rocket Rides', 'network_id' => '1234567890', 'postal_code' => '94107', 'state' => 'CA'];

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
            create: $this->dispute(...), update: $this->changeDispute(...), announced: ['created', 'updated'], eventName: 'issuing_dispute', called: 'issuing dispute',
            filters: ['status' => 'status', 'transaction' => 'transaction'],
        );

        return [
            ...$routes,
            ...$disputes->routes(),
            'POST '.self::PATH.'/disputes/{id}/submit' => $this->submit(...),
            'POST '.self::PATH.'/authorizations/{id}/approve' => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => $this->decide($request, $version, $id, true),
            'POST '.self::PATH.'/authorizations/{id}/decline' => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => $this->decide($request, $version, $id, false),
            self::AUTHORIZE => function (RecordedRequest $request, ApiVersion $version): Response {
                $given = Input::read($request, $version, self::AUTHORIZE);

                return new Response(200, $this->authorize($this->card($given, $request->account()), $given, asks: false)->toArray($version));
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
     * Someone pays with a card. Stripe looks at the card and its limits first, and asks the application only when those allow it.
     *
     * @param  array<string, mixed>  $given  As for the test helper that creates an authorization.
     * @param  bool  $asks  Whether the application decides.
     * @param  string|null  $refusal  Why Stripe or the network says no, whatever the limits say.
     */
    public function authorize(Record $card, array $given, bool $asks, ?string $refusal = null): Record
    {
        $currency = $card->text('currency');
        [$amount, $merchantAmount, $merchantCurrency] = $this->converted($given, (string) $currency);
        $seller = [...self::SELLER, ...(is_array($given['merchant_data'] ?? null) ? $given['merchant_data'] : [])];
        $method = $given['authorization_method'] ?? 'online';
        $holder = $card->values['cardholder'];
        $authorization = $this->library->add(new Record(self::AUTHORIZATION, Id::make('iauth'), $card->account, [
            'amount' => 0,
            'amount_details' => $given['amount_details'] ?? null,
            'approved' => false,
            'authorization_method' => $method,
            'balance_transactions' => [],
            'card' => $card,
            'card_presence' => in_array($method, ['chip', 'contactless', 'swipe'], true) ? 'present' : 'not_present',
            'cardholder' => $holder instanceof Record ? $holder->id : null,
            'currency' => $currency,
            'fleet' => $given['fleet'] ?? null,
            'fuel' => $given['fuel'] ?? null,
            'merchant_amount' => 0,
            'merchant_currency' => $merchantCurrency,
            'merchant_data' => [...$seller, 'category_code' => self::code($seller['category'])],
            'metadata' => [],
            'network_data' => $given['network_data'] ?? null,
            'pending_request' => null,
            'request_history' => [],
            'status' => 'pending',
            'transactions' => [],
            'verification_data' => ['address_line1_check' => 'not_provided', 'address_postal_code_check' => 'not_provided', 'cvc_check' => 'match', 'expiry_check' => 'match', ...(is_array($given['verification_data'] ?? null) ? $given['verification_data'] : [])],
            'verified_by_fraud_challenge' => null,
            'wallet' => $given['wallet'] ?? null,
        ]));
        $authorization->values['pending_request'] = [
            'amount' => $amount,
            'amount_details' => $given['amount_details'] ?? null,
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
            throw StripeError::rule('This authorization has no fraud challenge that waits for an answer.');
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
        $asked = is_string($given['currency'] ?? null) ? strtolower($given['currency']) : $currency;
        $other = is_string($given['merchant_currency'] ?? null) ? strtolower($given['merchant_currency']) : $asked;
        $amount = is_int($given['amount'] ?? null) ? $given['amount'] : null;
        if ($asked !== $currency && $amount !== null) {
            $amount = $this->exchange($amount, $asked, $currency) ?? throw UnsupportedRequest::detail('POST', $path, "an amount in {$asked} for a card in {$currency}, because only the card network knows the rate. Give it with hasExchangeRate(), or send both amount and merchant_amount,");
            $given['merchant_amount'] ??= $asked === $other ? $given['amount'] : null;
        }
        $merchantAmount = is_int($given['merchant_amount'] ?? null) ? $given['merchant_amount'] : null;
        if ($other !== $currency) {
            $amount ??= $merchantAmount === null ? 0 : $this->exchange($merchantAmount, $other, $currency);
            $merchantAmount ??= $amount === null ? null : $this->exchange($amount, $currency, $other);
            if ($amount === null || $merchantAmount === null) {
                throw UnsupportedRequest::detail('POST', $path, "a purchase in {$other} without both amount and merchant_amount, because only the card network knows the rate. Give it with hasExchangeRate(), or send both amounts,");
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
                ['amount' => $asked, 'merchant_amount' => $merchantAsked, 'approved' => $isApproved, 'authorization_code' => $isApproved ? (string) random_int(100000, 999999) : null, 'created' => Clock::now(), 'reason' => $reason, 'reason_message' => null, 'requested_at' => Clock::now()] + $pending,
                ...$authorization->map('request_history'),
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
        $before = clone $dispute;
        $dispute->values['status'] = $status;
        if ($lossReason !== null) {
            $dispute->values['loss_reason'] = $lossReason;
        }
        $purchase = $this->library->record(self::TRANSACTION, $dispute->text('transaction') ?? '', $dispute->account);
        $card = $this->library->record(Issuing::CARD, $purchase?->text('card') ?? '', $dispute->account);
        if ($status === 'won' && $card !== null) {
            $this->money->giveBack($dispute, $card);
        }
        $this->events->afterwards(function () use ($status, $before, $dispute): void {
            if ($status === 'won') {
                $this->events->record('issuing_dispute.funds_reinstated', $dispute);
            }
            $this->events->changed('issuing_dispute.closed', $before, $dispute);
        });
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
            $amount > self::MOST, ! $this->isAllowed($card, $authorization, $amount, [$card, ...$this->replacedBy($card)]) => 'spending_controls',
            $holder instanceof Record && ! $this->isAllowed($holder, $authorization, $amount, array_values(array_filter($this->library->records(Issuing::CARD, $card->account), fn (Record $one): bool => $one->values['cardholder'] === $holder))) => 'spending_controls',
            $amount <= self::SMALL && self::payments($card) !== null && $this->used($card)[1] >= self::payments($card) => 'spending_controls',
            ! $this->isOpenFor($card) => 'not_allowed',
            ! $this->money->has($card, $amount) => 'insufficient_funds',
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
        $codes = require __DIR__.'/merchant-categories.php';
        $code = is_array($codes) && is_string($category) ? $codes[$category] ?? null : null;

        return is_string($code) ? $code : throw StripeError::refusedValue('The category is not one of those in https://docs.stripe.com/issuing/categories.', 'merchant_data[category]');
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
            throw StripeError::rule('This authorization has no request that waits for an answer.');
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
        $authorization = $this->pending($id, $request->account(), ['pending', 'expired']);
        $left = max(0, $authorization->number('amount') - $this->captured($authorization));
        $amount = is_int($given['capture_amount'] ?? null) ? $given['capture_amount'] : $left;
        $before = clone $authorization;
        $card = $authorization->values['card'];
        if (! $card instanceof Record) {
            throw new LogicException('An authorization without a card.');
        }
        $transaction = $this->transaction($card, 'capture', -$amount, -self::atSeller($authorization, $amount), [
            ...array_intersect_key($authorization->values, ['cardholder' => 1, 'currency' => 1, 'merchant_currency' => 1, 'merchant_data' => 1, 'wallet' => 1]),
            'authorization' => $authorization->id,
            'purchase_details' => $given['purchase_details'] ?? null,
        ], $authorization, isLast: ($given['close_authorization'] ?? true) !== false);
        $this->events->changed('issuing_authorization.updated', $before, $authorization);
        $this->wearOut($card);

        return new Response(200, $authorization->toArray($version));
    }

    /** @param  list<string>  $statuses */
    private function pending(string $id, ?string $account, array $statuses = ['pending']): Record
    {
        $authorization = $this->find(self::AUTHORIZATION, $id, $account);
        if (! $authorization->is('approved') || ! in_array($authorization->text('status'), $statuses, true)) {
            throw StripeError::rule("This needs an authorization that was approved and is still pending. This one has the status {$authorization->text('status')}.");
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
            ...$values,
            'amount' => $amount,
            'balance_transaction' => null,
            'card' => $card->id,
            'merchant_amount' => $merchantAmount,
            'network_data' => ['authorization_code' => null, 'processing_date' => gmdate('Y-m-d', Clock::now()), 'transaction_id' => null],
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

        return $this->change($this->pending($id, $request->account()), $version, $this->endOf(...));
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

        $authorization = $this->pending($id, $request->account());

        return $this->change($authorization, $version, fn (): array => array_intersect_key($given, ['fleet' => 1, 'fuel' => 1]) + ['amount' => $given['final_amount'], 'merchant_amount' => self::atSeller($authorization, is_int($given['final_amount']) ? $given['final_amount'] : 0)]);
    }

    /** @link https://docs.stripe.com/api/issuing/authorizations/test_mode_increment */
    private function increment(RecordedRequest $request, ApiVersion $version, string $id): Response
    {
        $given = Input::read($request, $version, 'POST '.self::HELPERS.'/authorizations/{id}/increment');
        $authorization = $this->pending($id, $request->account());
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
        $authorization = $this->pending($id, $request->account(), ['pending', 'expired']);
        $captured = $this->captured($authorization);
        $left = max(0, $authorization->number('amount') - $captured);
        $amount = is_int($given['reverse_amount'] ?? null) ? $given['reverse_amount'] : $left;
        if ($amount > $left) {
            throw StripeError::refusedValue("Only {$left} of this authorization is left to reverse.", 'reverse_amount');
        }

        return $this->change($authorization, $version, fn (): array => [
            'amount' => $authorization->number('amount') - $amount,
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

        $amount = $type === 'capture' ? -$amount : $amount;
        if (is_string($given['currency'] ?? null) && strtolower($given['currency']) !== $card->text('currency')) {
            throw UnsupportedRequest::detail($request->method, $request->path, "an amount in {$given['currency']} for a card in {$card->text('currency')}, because only the card network knows the rate,");
        }
        $transaction = $this->transaction($card, $type, $amount, $amount, [
            'authorization' => null,
            'cardholder' => $holder instanceof Record ? $holder->id : null,
            'currency' => $card->text('currency'),
            'merchant_currency' => $card->text('currency'),
            'merchant_data' => [...$seller, 'category_code' => self::code($seller['category'])],
            'purchase_details' => $given['purchase_details'] ?? null,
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
        $left = $this->undisputed($purchase);
        $amount = is_int($given['refund_amount'] ?? null) ? $given['refund_amount'] : $left;
        if ($amount > $left) {
            throw StripeError::refusedValue("Only {$left} of this transaction is left to refund.", 'refund_amount');
        }
        $refund = $this->transaction($this->find(Issuing::CARD, (string) $purchase->text('card'), $purchase->account), 'refund', $amount, self::atSeller($purchase, $amount), [
            ...array_intersect_key($purchase->values, ['authorization' => 1, 'cardholder' => 1, 'currency' => 1, 'merchant_currency' => 1, 'merchant_data' => 1, 'wallet' => 1]),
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
        $debit = is_array($given['treasury'] ?? null) && is_string($given['treasury']['received_debit'] ?? null) ? $given['treasury']['received_debit'] : null;
        foreach ($debit === null ? [] : $this->library->records(self::TRANSACTION, $request->account()) as $one) {
            if (($one->map('treasury')['received_debit'] ?? null) === $debit) {
                $given['transaction'] ??= $one->id;
            }
        }
        if ($debit !== null && ! isset($given['transaction'])) {
            throw StripeError::noSuch(400, 'received debit', $debit, 'treasury[received_debit]');
        }
        $id = is_string($given['transaction'] ?? null) ? $given['transaction'] : throw StripeError::missingParameter('transaction');
        $purchase = $this->library->record(self::TRANSACTION, $id, $request->account()) ?? throw StripeError::noSuch(400, 'issuing transaction', $id, 'transaction');
        if ($purchase->text('type') !== 'capture') {
            throw StripeError::rule('A refund cannot be disputed, only a transaction of the type capture.', 'transaction');
        }
        if ($purchase->text('dispute') !== null) {
            throw StripeError::rule("The transaction '{$id}' already has a dispute.", 'transaction');
        }
        $values = [
            ...$given,
            'amount' => $this->disputed($given['amount'] ?? null, $purchase),
            'currency' => $purchase->text('currency'),
            'evidence' => self::evidence(is_array($given['evidence'] ?? null) ? $given['evidence'] : [], []),
            'id' => $dispute = Id::make('idp'),
            'status' => 'unsubmitted',
            'transaction' => $id,
            'treasury' => isset($purchase->map('treasury')['received_debit']) ? ['debit_reversal' => null, 'received_debit' => $purchase->map('treasury')['received_debit']] : null,
        ];
        $purchase->values['dispute'] = $dispute;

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
            throw StripeError::rule('This dispute was submitted, so only its metadata can change.');
        }
        $purchase = $this->library->record(self::TRANSACTION, $dispute->text('transaction') ?? '', $dispute->account);
        if (isset($given['amount']) && $purchase !== null) {
            $given['amount'] = $this->disputed($given['amount'], $purchase);
        }
        $evidence = $given['evidence'] ?? null;
        unset($given['evidence']);

        return [...Input::merge($dispute->values, $given), 'evidence' => self::evidence(is_array($evidence) ? $evidence : [], $dispute->map('evidence'))];
    }

    private function disputed(mixed $amount, Record $purchase): int
    {
        $left = $this->undisputed($purchase);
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
    private static function evidence(array $given, array $before): array
    {
        $reason = $given['reason'] ?? $before['reason'] ?? 'fraudulent';
        $reason = is_string($reason) ? $reason : 'fraudulent';
        $old = is_array($before[$reason] ?? null) ? $before[$reason] : [];
        $new = is_array($given[$reason] ?? null) ? $given[$reason] : [];

        return ['reason' => $reason, $reason => [...$old, ...$new]];
    }

    /** @link https://docs.stripe.com/api/issuing/disputes/submit */
    private function submit(RecordedRequest $request, ApiVersion $version, string $id): Response
    {
        $given = Input::read($request, $version, 'POST '.self::PATH.'/disputes/{id}/submit');
        $dispute = $this->find(self::DISPUTE, $id, $request->account());
        if ($dispute->text('status') !== 'unsubmitted') {
            throw StripeError::rule('A dispute can only be submitted once.');
        }
        $reason = $dispute->map('evidence')['reason'] ?? '';
        $evidence = is_string($reason) ? $dispute->map('evidence')[$reason] ?? [] : [];
        if (! is_array($evidence) || ! isset($evidence['explanation'])) {
            throw StripeError::rule('The dispute has no explanation yet. Add it to the evidence for its reason first.', is_string($reason) ? "evidence[{$reason}][explanation]" : null);
        }
        $before = clone $dispute;
        $dispute->values = [...Input::merge($dispute->values, $given), 'status' => 'submitted'];
        $this->events->changed('issuing_dispute.submitted', $before, $dispute);

        return new Response(200, $dispute->toArray($version));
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
