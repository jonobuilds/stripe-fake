<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;
use JonoBuilds\StripeFake\Exceptions\StripeFakeException;

/**
 * The rules of Radar, which decide about each payment by card before the bank does, and the evaluation of payments that are made elsewhere.
 *
 * Rules can only be made in the Dashboard, so what they do here follows Stripe's documentation. The answer about the built-in rules was
 * checked in Stripe test mode on 2026-12-30.
 *
 * @internal
 *
 * @link https://docs.stripe.com/radar/rules
 */
final class Radar implements Endpoints
{
    private const EVALUATIONS = 'POST /v1/radar/payment_evaluations';

    /** The rules that every account has. Checked in Stripe test mode on 2026-12-30. */
    private const BUILT_IN = [
        'block_if_high_fraud_dispute_score' => ':fraudulent_dispute_score: >= :fraud_dispute_score_threshold:',
        'block_if_high_efw_score' => ':early_fraud_warning_score: >= :efw_score_threshold:',
    ];

    /** From which score the built-in rule blocks. @link https://docs.stripe.com/radar/transaction-risk-prevention#risk-outcomes */
    private const BLOCKED_FROM = 75;

    /** The rule of the allow lists that every account has. */
    private const ALLOWLIST = 'allow_if_in_allowlist';

    private const LEVELS = ['normal', 'elevated', 'highest', 'not_assessed'];

    /** @var array<string, RadarRule> */
    private array $rules = [];

    /** @var array<string, string|int|float|bool|null> */
    private array $given = [];

    public function __construct(private readonly Library $library, private readonly Vault $vault, private readonly ExchangeRateList $rates, private readonly DefaultLists $lists) {}

    /** @return array<string, Closure(RecordedRequest, ApiVersion, string, string): Response> */
    public function routes(): array
    {
        return [self::EVALUATIONS => $this->evaluate(...)];
    }

    /** As Stripe.js does it in the browser of the customer. */
    public function startSession(?string $account): string
    {
        return $this->library->add(new Record(RadarOptions::SESSION, Id::make('rse'), $account))->id;
    }

    public function add(string $rule): RadarRule
    {
        $made = new RadarRule($rule);

        return $this->rules[$made->id] = $made;
    }

    /** @param  array<string, string|int|float|bool|null>  $given */
    public function see(array $given): void
    {
        foreach ($given as $name => $value) {
            $kind = RadarRule::kind($name) ?? throw new StripeFakeException("Radar has no attribute '{$name}'. See https://docs.stripe.com/radar/rules/supported-attributes.");
            $fits = match ($kind) {
                'numbers' => is_int($value) || is_float($value),
                'booleans' => is_bool($value),
                default => is_string($value),
            };
            if ($value !== null && ! $fits) {
                throw new StripeFakeException("'{$name}' is ".match ($kind) {
                    'numbers' => 'a number',
                    'booleans' => 'true or false',
                    default => 'a text',
                }.' for Radar, or null when it is missing.');
            }
        }
        $score = $given['risk_score'] ?? null;
        if ($score !== null && ($score < 0 || $score > 100)) {
            throw new StripeFakeException('A risk score goes from 0 to 100.');
        }
        if (isset($given['risk_level']) && ! in_array($given['risk_level'], self::LEVELS, true)) {
            throw new StripeFakeException("'{$given['risk_level']}' is not a risk level. Use one of: ".implode(', ', self::LEVELS).'.');
        }
        $this->given = $given;
    }

    /** @return array<string, MatchedRule> What a charge can name, by ID. */
    public function named(): array
    {
        $all = array_map(fn (RadarRule $rule): MatchedRule => new MatchedRule($rule->id, $rule->action, $rule->predicate), $this->rules);
        foreach (self::BUILT_IN as $id => $predicate) {
            $all[$id] = new MatchedRule($id, 'block', $predicate);
        }
        $all[self::ALLOWLIST] = new MatchedRule(self::ALLOWLIST, 'allow', DefaultLists::predicate('allowlist'));
        $all[Assessment::BLOCKLIST] = new MatchedRule(Assessment::BLOCKLIST, 'block', DefaultLists::predicate('blocklist'));

        return $all;
    }

    /** Whether a rule wants the customer to authenticate this card. */
    public function asksToAuthenticate(PaymentIntent $payment, PaymentMethod $card): bool
    {
        return $this->match('request_3ds', $payment, $card) !== null;
    }

    /**
     * Allow comes before block, and block before review.
     *
     * @param  string|null  $builtIn  The built-in rule that this test card is for.
     *
     * @link https://docs.stripe.com/radar/rules/reference#transaction-rule-processing-and-ordering
     */
    public function assess(PaymentIntent $payment, PaymentMethod $card, ?string $builtIn = null): Assessment
    {
        $facts = $this->about($payment, $card);
        $isGiven = isset($this->given['risk_score']) || isset($this->given['risk_level']);
        [$score, $level] = $isGiven ? [$facts->score(), $facts->level()] : [null, null];
        if ($isGiven && $builtIn === null && ($level === 'highest' || $score >= self::BLOCKED_FROM)) {
            $builtIn = 'block_if_high_fraud_dispute_score';
        }
        $rule = null;
        $stops = $builtIn ?? ($this->lists->hold('blocklist', $facts, $payment->account) ? Assessment::BLOCKLIST : ($rule = $this->match('block', $payment, $card))?->id);
        $allows = $this->lists->hold('allowlist', $facts, $payment->account) ? self::ALLOWLIST : $this->match('allow', $payment, $card)?->id;
        if ($allows !== null) {
            return new Assessment('allow', $allows, $score, $level, isOverriding: $stops !== null);
        }
        if ($stops !== null) {
            return new Assessment('block', $stops, $score, $level, $rule?->isAfterBank === true, isByScore: isset(self::BUILT_IN[$stops]));
        }
        $review = $this->match('review', $payment, $card);

        return new Assessment($review === null ? null : 'review', $review?->id, $score, $level);
    }

    /** Rules that need no answer of the bank come first. */
    private function match(string $action, PaymentIntent $payment, PaymentMethod $card): ?RadarRule
    {
        $facts = $this->about($payment, $card);
        $rules = array_filter($this->rules, fn (RadarRule $rule): bool => $rule->action === $action);
        uasort($rules, fn (RadarRule $one, RadarRule $other): int => $one->isAfterBank <=> $other->isAfterBank);
        foreach ($rules as $rule) {
            if ($rule->matches($facts->find(...), fn (string $alias): array => $this->list($alias, $payment->account))) {
                return $rule;
            }
        }

        return null;
    }

    private function about(PaymentIntent $payment, PaymentMethod $card): RadarFacts
    {
        return new RadarFacts(
            $payment, $card, $this->given,
            fn (): array => array_filter($this->library->all('charge', $payment->account), fn (object $charge): bool => $charge instanceof Charge),
            function (string $id) use ($payment): ?Customer {
                $customer = $this->library->find('customer', $id, $payment->account);

                return $customer instanceof Customer ? $customer : null;
            },
            fn (string $id): ?Record => $this->library->record('account', $id, null),
            $this->rates,
        );
    }

    /** @return list<string> */
    private function list(string $alias, ?string $account): array
    {
        $this->lists->open($account);
        foreach ($this->library->records('radar.value_list', $account) as $list) {
            if ($list->text('alias') === $alias) {
                $items = $this->lists->items($list->id, $account);

                return array_values(array_map(fn (Record $item): string => (string) $item->text('value'), $items));
            }
        }

        throw new StripeFakeException("A Radar rule asks for the list @{$alias}, and there is none with that alias. Make it with radar.valueLists.create().");
    }

    /**
     * Names without an address: the answer has an empty one.
     *
     * @param  array<array-key, mixed>  $details
     * @return array<array-key, mixed>
     */
    private static function withAddresses(array $details): array
    {
        $empty = array_fill_keys(['city', 'country', 'line1', 'line2', 'postal_code', 'state'], null);
        if (is_array($details['shipping_details'] ?? null)) {
            $details['shipping_details'] += ['address' => $empty];
        }
        if (is_array($details['payment_method_details'] ?? null) && is_array($details['payment_method_details']['billing_details'] ?? null)) {
            $details['payment_method_details']['billing_details'] += ['address' => $empty];
        }

        return $details;
    }

    /**
     * What Radar thinks of a payment that another company processes. Stripe opens this to accounts that ask for it, so it follows the
     * documentation only.
     *
     * @link https://docs.stripe.com/radar/multiprocessor
     */
    private function evaluate(RecordedRequest $request, ApiVersion $version): Response
    {
        $given = Input::read($request, $version, self::EVALUATIONS);
        $details = is_array($given['payment_details'] ?? null) ? $given['payment_details'] : [];
        $method = is_array($details['payment_method_details'] ?? null) ? $details['payment_method_details'] : [];
        $id = is_string($method['payment_method'] ?? null) ? $method['payment_method'] : '';
        $card = $this->vault->find($id, $request->account(), Parameters::ofPage($request));
        if ($card->type() !== PaymentTypes::CARD) {
            throw StripeError::refusedValue('Radar evaluates payments by card here.', 'payment_details[payment_method_details][payment_method]');
        }
        $people = is_array($given['customer_details'] ?? null) ? $given['customer_details'] : [];
        $customer = $people['customer'] ?? null;
        if (is_string($customer) && $this->library->find('customer', $customer, $request->account()) === null) {
            throw StripeError::noSuchCustomer($customer, 400, 'customer_details[customer]');
        }
        $asked = is_array($given['requested_signals'] ?? null) ? array_values($given['requested_signals']) : ['fraudulent_payment'];
        if (! in_array('fraudulent_payment', $asked, true)) {
            throw StripeError::refusedValue('The signals have to include fraudulent_payment.', 'requested_signals');
        }

        if (is_array($details['payment_method_details'] ?? null)) {
            $details['payment_method_details']['payment_method'] = $card->id;
        }
        $given['payment_details'] = $details = self::withAddresses($details);
        $facts = $this->about(new PaymentIntent(0, 'usd', 'automatic', 'automatic', null, $request->account()), $card);
        $signals = [];
        foreach (array_filter($asked, is_string(...)) as $name) {
            $attribute = ['bot' => 'bot_score', 'card_testing' => 'card_testing_score', 'early_fraud_warning' => 'early_fraud_warning_score', 'fraudulent_dispute' => 'fraudulent_dispute_score'][$name] ?? 'fraudulent_payment_score';
            $score = $this->given[$attribute] ?? null;
            $score = is_numeric($score) ? (int) $score : (in_array($name, ['bot', 'card_testing'], true) ? 0 : $facts->score());
            $signals[$name] = ['evaluated_at' => Clock::now(), 'risk_level' => RadarFacts::levelOf($score), 'score' => (float) $score];
        }
        $action = $signals['fraudulent_payment']['score'] >= self::BLOCKED_FROM ? 'block' : 'continue';
        unset($given['requested_signals'], $given['expand']);
        $evaluation = $this->library->add(new Record('radar.payment_evaluation', Id::make('peval'), $request->account(), [
            ...$given,
            'created_at' => Clock::now(),
            'events' => [],
            'insights' => [ // Until 2026-03-25.dahlia.
                'card_issuer_decline' => null,
                'evaluated_at' => Clock::now(),
                'fraudulent_dispute' => ['recommended_action' => $action, 'risk_score' => $facts->score()],
            ],
            'outcome' => null,
            'recommended_action' => $action,
            'signals' => $signals,
        ]));

        return new Response(200, $evaluation->toArray($version));
    }
}
