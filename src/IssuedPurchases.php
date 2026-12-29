<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;
use JonoBuilds\StripeFake\Exceptions\UnsupportedRequest;

/**
 * What people do with the cards that an application gave them: authorizations, transactions, disputes and settlements.
 *
 * This follows Stripe's documentation. It was never compared with Stripe test mode, which needs an account with Issuing.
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

    public function __construct(private Library $library, private Events $events) {}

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
        $amount = is_int($given['amount'] ?? null) ? $given['amount'] : 0;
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
            'merchant_currency' => $given['merchant_currency'] ?? $given['currency'] ?? $currency,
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
            'merchant_amount' => $given['merchant_amount'] ?? $amount,
            'merchant_currency' => $authorization->values['merchant_currency'],
        ];
        $refusal ??= $this->refusal($card, $authorization, $amount);
        if ($asks && $refusal === null) {
            $this->events->record('issuing_authorization.request', $authorization);
        } else {
            $this->conclude($authorization, $refusal === null, $refusal ?? 'card_active');
        }

        return $authorization;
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
        if ($isNew) {
            $this->events->record('issuing_authorization.created', $authorization);
        } else {
            $this->events->changed('issuing_authorization.updated', $before, $authorization);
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
            $card->text('status') === 'inactive' => 'card_inactive',
            $isExpired => 'card_expired',
            $holder instanceof Record && $holder->text('status') === 'blocked' => 'cardholder_blocked',
            $holder instanceof Record && $holder->text('status') === 'inactive' => 'cardholder_inactive',
            ($checks['cvc_check'] ?? null) === 'mismatch', ($checks['expiry_check'] ?? null) === 'mismatch' => 'verification_failed',
            $amount > self::MOST, ! $this->isAllowed($card, $authorization, $amount, [$card, ...$this->replacedBy($card)]) => 'spending_controls',
            $holder instanceof Record && ! $this->isAllowed($holder, $authorization, $amount, array_values(array_filter($this->library->records(Issuing::CARD, $card->account), fn (Record $one): bool => $one->values['cardholder'] === $holder))) => 'spending_controls',
            default => null,
        };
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
        $transaction = $this->transaction($authorization->account, 'capture', -$amount, [
            ...array_intersect_key($authorization->values, ['cardholder' => 1, 'currency' => 1, 'merchant_currency' => 1, 'merchant_data' => 1, 'wallet' => 1]),
            'authorization' => $authorization->id,
            'card' => $authorization->values['card'] instanceof Record ? $authorization->values['card']->id : null,
            'purchase_details' => $given['purchase_details'] ?? null,
        ]);
        $authorization->values['transactions'] = [...$authorization->map('transactions'), $transaction];
        if (($given['close_authorization'] ?? true) !== false && $authorization->text('status') === 'pending') {
            $authorization->values['status'] = 'closed';
        }
        $this->events->changed('issuing_authorization.updated', $before, $authorization);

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

    /** @param  array<string, mixed>  $values */
    private function transaction(?string $account, string $type, int $amount, array $values): Record
    {
        $transaction = $this->library->add(new Record(self::TRANSACTION, Id::make('ipi'), $account, [
            ...$values,
            'amount' => $amount,
            'balance_transaction' => null,
            'merchant_amount' => $amount,
            'network_data' => ['authorization_code' => null, 'processing_date' => gmdate('Y-m-d', Clock::now()), 'transaction_id' => null],
            'type' => $type,
        ]));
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
                $deadlines[] = [$authorization->created + self::DAYS_HELD * 86400, function () use ($authorization): void {
                    $before = clone $authorization;
                    $authorization->values = [...$authorization->values, ...$this->endOf($authorization)];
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

        return $this->change($this->pending($id, $request->account()), $version, fn (): array => array_intersect_key($given, ['fleet' => 1, 'fuel' => 1]) + ['amount' => $given['final_amount'], 'merchant_amount' => $given['final_amount']]);
    }

    /** @link https://docs.stripe.com/api/issuing/authorizations/test_mode_increment */
    private function increment(RecordedRequest $request, ApiVersion $version, string $id): Response
    {
        $given = Input::read($request, $version, 'POST '.self::HELPERS.'/authorizations/{id}/increment');
        $authorization = $this->pending($id, $request->account());
        $amount = is_int($given['increment_amount']) ? $given['increment_amount'] : 0;
        $authorization->values['pending_request'] = [
            'amount' => $amount, 'amount_details' => null, 'currency' => $authorization->text('currency'), 'is_amount_controllable' => $given['is_amount_controllable'] ?? false,
            'merchant_amount' => $amount, 'merchant_currency' => $authorization->text('merchant_currency'),
        ];
        $card = $authorization->values['card'];
        $refusal = $card instanceof Record ? $this->refusal($card, $authorization, $amount) : null;
        $this->conclude($authorization, $refusal === null, $refusal ?? 'card_active', isNew: false);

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
            'merchant_amount' => max(0, $authorization->number('merchant_amount') - $amount),
            'status' => $amount < $left ? $authorization->values['status'] : ($captured > 0 ? 'closed' : 'reversed'),
        ]);
    }

    /** @param  Closure(Record): array<string, mixed>  $change */
    private function change(Record $authorization, ApiVersion $version, Closure $change): Response
    {
        $before = clone $authorization;
        $authorization->values = [...$authorization->values, ...$change($authorization)];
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

        return new Response(200, $this->transaction($request->account(), $type, $type === 'capture' ? -$amount : $amount, [
            'authorization' => null,
            'card' => $card->id,
            'cardholder' => $holder instanceof Record ? $holder->id : null,
            'currency' => $card->text('currency'),
            'merchant_currency' => $given['currency'] ?? $card->text('currency'),
            'merchant_data' => [...$seller, 'category_code' => self::code($seller['category'])],
            'purchase_details' => $given['purchase_details'] ?? null,
        ])->toArray($version));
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
        $refund = $this->transaction($purchase->account, 'refund', $amount, [
            ...array_intersect_key($purchase->values, ['authorization' => 1, 'card' => 1, 'cardholder' => 1, 'currency' => 1, 'merchant_currency' => 1, 'merchant_data' => 1, 'wallet' => 1]),
            '_refunds' => $purchase->id,
        ]);
        $authorization = $this->library->record(self::AUTHORIZATION, $purchase->text('authorization') ?? '', $purchase->account);
        if ($authorization !== null) {
            $authorization->values['transactions'] = [...$authorization->map('transactions'), $refund];
        }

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
        if (isset($given['treasury'])) {
            throw UnsupportedRequest::detail($request->method, $request->path, 'the treasury parameter');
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
