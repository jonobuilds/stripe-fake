<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;
use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use JonoBuilds\StripeFake\Exceptions\UnsupportedRequest;

/**
 * Payouts from a financial account to other people, and the check of their names.
 *
 * It follows the documentation, because a payout needs a bank account number, which the comparison may not send. The errors for unknown IDs were
 * checked in Stripe test mode on 2026-12-29.
 *
 * @internal
 *
 * @phpstan-type PayoutPlan array{value: int, currency: string, debited: array{value: int, currency: string}, credited: array{value: int, currency: string}, rate: string|null, source: Record, recipient: string, method: Record, options: array<array-key, mixed>|null}
 *
 * @link https://docs.stripe.com/global-payouts/send-money
 * @link https://docs.stripe.com/api/v2/money-management/outbound-payments
 */
final class OutboundPayments implements Deadlines, Endpoints
{
    public const KIND = MoneyObjects::MONEY.'outbound_payment';

    private const CHECK = MoneyObjects::MONEY.'recipient_verification';

    private const PATH = '/v2/money_management/outbound_payments';

    private const CHECKS = '/v2/money_management/recipient_verifications';

    /** @link https://docs.stripe.com/api/v2/money-management/outbound-payments/object */
    private const FAILURES = ['fx_rate_drift_exceeded_after_review', 'payout_method_amount_limit_exceeded', 'payout_method_declined', 'payout_method_does_not_exist', 'payout_method_expired',
        'payout_method_unsupported', 'payout_method_usage_frequency_limit_exceeded', 'review_rejected', 'unknown_failure'];

    private const RETURNS = ['payout_method_canceled_by_customer', 'payout_method_closed', 'payout_method_currency_unsupported', 'payout_method_does_not_exist', 'payout_method_holder_address_incorrect',
        'payout_method_holder_details_incorrect', 'payout_method_holder_name_incorrect', 'payout_method_invalid_account_number', 'payout_method_restricted', 'recalled', 'unknown_failure'];

    /** What each network needs, and the most it takes: https://docs.stripe.com/global-payouts/payout-methods */
    private const NETWORKS = ['US' => ['ach' => 100_000_000, 'rtp' => 100_000_000, 'fedwire' => 1_000_000_000], 'GB' => ['fps' => 100_000_000]];

    private const DAY = 86400;

    /** Those that take "seconds to minutes". */
    private const QUICK = ['cards', 'rtp', 'fps', 'sepa_instant'];

    /** What the numbers of the documentation stand for: https://docs.stripe.com/global-payouts/testing#test-bank-account-numbers */
    private const TEST_FAILURES = [
        'failed' => 'unknown_failure', 'no_account' => 'payout_method_does_not_exist', 'invalid_currency' => 'payout_method_unsupported',
        'account_closed' => 'unknown_failure', 'insufficient_funds' => 'unknown_failure', 'debit_not_authorized' => 'unknown_failure',
    ];

    private const MOST_ON_A_CARD = 999_900;

    /** British test accounts whose bank cannot be asked: https://docs.stripe.com/global-payouts/testing#test-confirmation-of-payee */
    private const UNAVAILABLE = ['90012345', '33333335', '93333335', '22222227', '92222227'];

    /** @var Closure(Record, string, string|null): void|null What a payout intent does when its payout ends. */
    public ?Closure $afterChange = null;

    public function __construct(private readonly MoneyObjects $objects, private readonly MoneyAccounts $money, private readonly PayoutMethods $methods, private readonly PayoutCapabilities $capabilities, private readonly ExchangeRates $rates, private readonly PayoutFees $fees) {}

    /** @return array<string, Closure(RecordedRequest, ApiVersion, string, string): Response> */
    public function routes(): array
    {
        return [
            'GET '.self::PATH => fn (RecordedRequest $request, ApiVersion $version): Response => $this->objects->list(
                self::KIND, 'GET '.self::PATH, $request, $version,
                fn (Record $one, array $given): bool => in_array($given['recipient'] ?? null, [null, $one->map('to')['recipient'] ?? ''], true) && (($wanted = Tree::words($given, 'status')) === [] || in_array($one->text('status'), $wanted, true)),
            ),
            'GET '.self::PATH.'/{id}' => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => $this->retrieve($request, $version, self::KIND, self::PATH, $id),
            'POST '.self::PATH => $this->create(...),
            'POST '.self::PATH.'/{id}/cancel' => $this->cancelRequest(...),
            'POST '.self::CHECKS => $this->verify(...),
            'POST /v2/test_helpers/money_management/recipient_verifications' => $this->verify(...),
            'GET '.self::CHECKS.'/{id}' => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => $this->retrieve($request, $version, self::CHECK, self::CHECKS, $id),
            'POST '.self::CHECKS.'/{id}/acknowledge' => $this->acknowledgeRequest(...),
        ];
    }

    private function retrieve(RecordedRequest $request, ApiVersion $version, string $kind, string $path, string $id): Response
    {
        JsonInput::read($request, $version, "GET {$path}/{id}");
        $found = $this->objects->find($kind, $id, $request->account());
        if ($kind === self::CHECK) {
            $this->ensureCurrent($found);
        }

        return new Response(200, $found->toArray($version));
    }

    /**
     * Where a payout comes from and goes to, checked in the same way for a payout and for a payout intent.
     *
     * @param  array<string, mixed>  $given
     * @return PayoutPlan
     */
    public function plan(array $given, RecordedRequest $request): array
    {
        [$value, $currency] = MoneyAccounts::asked($given, $request);
        $from = Tree::get($given, 'from.financial_account');
        $source = $this->money->known(is_string($from) ? $from : '', $request->account())
            ?? throw StripeError::invalidFields(['from.financial_account' => 'The FinancialAccount ID is invalid. Please check the financial account id before retrying the request.']);
        $held = Tree::get($given, 'from.currency');
        $held = is_string($held) ? strtolower($held) : '';
        if (! MoneyAccounts::holds($source, $held)) {
            throw StripeError::documentedBelowV2('from_balance_unsupported_currency', 'The financial account does not hold the currency of from.currency.');
        }
        $recipient = Tree::get($given, 'to.recipient');
        if (! is_string($recipient)) {
            throw UnsupportedRequest::detail($request->method, $request->path, 'a payout without to.recipient, to an account of your own, because Stripe\'s specification does not have the outbound transfer that it makes');
        }
        $account = $this->objects->library->onAnyAccount(CoreAccounts::KIND, $recipient);
        if ($account === null || $account->is('closed')) {
            throw StripeError::documentedBelowV2('to_recipient_not_found', 'Error returned when the recipient account cannot be identified.');
        }
        if (! PayoutCapabilities::isWanted($account)) {
            throw StripeError::documentedBelowV2('account_not_configured_as_recipient', 'Error returned when the account is not configured as a recipient.');
        }
        $asked = Tree::get($given, 'to.currency');
        if ($asked === null && Tree::get($given, 'to.payout_method') === null && count(array_filter(Tree::map($account->values, 'defaults.payout_methods'))) > 1) {
            throw StripeError::documentedBelowV2('currency_required', 'Error returned when an OutboundPayment is created without a destination currency specified, no payout method is specified, and the recipient has more than one currency default pair set.');
        }
        $method = $this->destination($account, Tree::get($given, 'to.payout_method'), is_string($asked) ? strtolower($asked) : $held);
        if (is_string($asked) && strtolower($asked) !== $method->text('currency')) {
            throw StripeError::documentedBelowV2('payout_method_unsupported_currency', 'Error returned when the payout method does not support the request\'s payout method currency.');
        }
        $isIntent = str_contains($request->path, 'payout_intents');
        // "To send cross-border payouts from the UK, you must use the Payout Intents API"
        if (! $isIntent && $source->text('country') === 'GB' && $method->text('country') !== 'GB' && $method->text('type') === 'bank_account') {
            throw UnsupportedRequest::detail($request->method, $request->path, 'an outbound payment from Great Britain to another country. Create a payout intent');
        }
        $amounts = $this->amounts($value, $currency, $held, $method) ?? throw UnsupportedRequest::detail($request->method, $request->path, "a payout from {$held} to {$method->text('currency')} without an exchange rate. Give one with hasExchangeRate('{$held}', '{$method->text('currency')}', '1.2000')");
        if (! in_array($currency, [$held, $method->text('currency')], true)) {
            throw UnsupportedRequest::detail($request->method, $request->path, "an amount in {$currency} for a payout from {$held} to {$method->text('currency')}");
        }
        $options = Tree::map($given, 'to.payout_method_options');
        $this->ensureReachable($account, $method, Tree::map($options, 'bank_account'), $amounts['debited']['value'], $request);
        $this->ensureReceivable($method, $amounts['credited']['value'], $request);
        if (! $isIntent) {
            $this->ensureNotRefused($method);
        }
        $descriptor = $given['statement_descriptor'] ?? null;
        // "Must be between 3 and 22 characters long for most payout methods"
        if (is_string($descriptor) && (mb_strlen($descriptor) < 3 || mb_strlen($descriptor) > 22)) {
            throw UnsupportedRequest::detail($request->method, $request->path, 'a statement_descriptor of less than 3 or more than 22 characters');
        }

        return ['value' => $value, 'currency' => $currency] + $amounts + ['source' => $source, 'recipient' => $recipient, 'method' => $method, 'options' => $options === [] ? null : $options];
    }

    /**
     * What leaves the financial account and what arrives. Null without the exchange rate that it needs.
     *
     * @return array{debited: array{value: int, currency: string}, credited: array{value: int, currency: string}, rate: string|null}|null
     */
    public function amounts(int $value, string $currency, string $held, Record $method): ?array
    {
        $paid = (string) $method->text('currency');
        if ($held === $paid) {
            return ['debited' => MoneyObjects::amount($value, $held), 'credited' => MoneyObjects::amount($value, $paid), 'rate' => null];
        }
        $rate = $this->rates->find($held, $paid);
        if ($rate === null) {
            return null;
        }
        // A financial account holds usd, gbp or eur, which have two.
        $digits = PayoutCountries::find((string) $method->text('country'))['digits'] ?? 2;

        return [
            'debited' => MoneyObjects::amount($currency === $held ? $value : ExchangeRates::reverse($value, $rate, 2, $digits), $held),
            'credited' => MoneyObjects::amount($currency === $held ? ExchangeRates::exchange($value, $rate, 2, $digits) : $value, $paid), 'rate' => $rate,
        ];
    }

    /** @link https://docs.stripe.com/global-payouts/payout-methods#maximum-receiving-amounts-by-recipient-currency */
    private function ensureReceivable(Record $method, int $value, RecordedRequest $request): void
    {
        $country = PayoutCountries::find((string) $method->text('country'));
        if ($country !== null && $country['most'] !== null && $value > $country['most']) {
            throw StripeError::documentedBelowV2('amount_too_large_for_payout_method', 'Error returned when the specified amount exceeds the payout method\'s amount limits.');
        }
        if ($country !== null && $value < $country['least']) {
            throw UnsupportedRequest::detail($request->method, $request->path, "a payout of {$value} {$country['currency']} to {$method->text('country')}, where Stripe pays out no less than {$country['least']}, because the documentation does not say how it refuses it");
        }
    }

    /** "The API returns the `outbound_payment_cannot_be_processed` error code and doesn't create an OutboundPayment." */
    private function ensureNotRefused(Record $method): void
    {
        match (PayoutCountries::outcome($method)) {
            'rejected' => throw StripeError::documentedBelowV2('outbound_payment_cannot_be_processed', 'Error returned when the OutboundPayment cannot be processed due to a Stripe review rejection.'),
            'blocked' => throw StripeError::documentedBelowV2('blocked_payout_method', 'Returned when a payout method is blocked by Stripe.'),
            default => null,
        };
    }

    /** @link https://docs.stripe.com/global-payouts/recipient-creation#set-a-default-payout-method-for-a-recipient */
    private function destination(Record $account, mixed $id, string $currency): Record
    {
        if ($id === null) {
            $id = Tree::map($account->values, 'defaults.payout_methods')[$currency] ?? throw StripeError::documentedBelowV2('default_payout_method_config_not_found', 'Error returned when a payout method is not provided in the OutboundPayment request and the recipient account does not have a default payout method.');
        }
        $method = $this->methods->known(is_string($id) ? $id : '', $account->id) ?? throw StripeError::documentedBelowV2('payout_method_invalid', 'Error returned when the payout method in the OutboundPayment/OutboundTransfer request cannot be identified.');
        $error = match (true) {
            $method->is('archived') => ['payout_method_archived', 'Error returned when the payout method in the OutboundPayment/OutboundTransfer request is archived and invalid.'],
            $method->text('type') === 'card' && ! $method->is('is_debit') => ['card_payout_method_not_supported', 'Error returned when the provided Card payout method is not eligible for outbound payment or outbound transfer.'],
            $method->text('type') === 'card' && $method->number('exp_year') * 100 + $method->number('exp_month') < (int) gmdate('Ym', Clock::now()) => ['payout_method_expired', 'Error returned when the provided payout method is expired.'],
            self::isAbroad($account, $method) => ['invalid_payout_method_country', 'Error returned when the payout method country does not match the recipient account country.'],
            $method->text('type') === 'bank_account' && $method->text('country') !== 'GB' && $method->text('payments') !== 'eligible' => ['payout_method_disabled', 'Error returned when the payout method in the OutboundPayment/OutboundTransfer request is disabled and needs to be enabled via OutboundSetupIntent.'],
            default => null,
        };

        return $error === null ? $method : throw StripeError::documentedBelowV2(...$error);
    }

    private static function isAbroad(Record $account, Record $method): bool
    {
        return $method->text('type') === 'bank_account' && $method->text('country') !== Tree::get($account->values, 'identity.country');
    }

    /** @param  array<array-key, mixed>  $options */
    private function ensureReachable(Record $account, Record $method, array $options, int $value, RecordedRequest $request): void
    {
        $asked = Tree::words($options, 'preferred_networks');
        if ($method->text('type') === 'card' && $options !== []) {
            throw StripeError::documentedBelowV2('invalid_payout_method_options', 'Error returned when payout method options do not match the supplied payout method type.');
        }
        if (array_diff($asked, array_keys(self::reach($method))) !== []) {
            throw StripeError::documentedBelowV2('network_not_supported_for_payout_method', 'Error returned when the requested networks are not supported for the provided payout method.');
        }
        if (Tree::map($options, 'preferred_network_options') !== [] && ! in_array('ach', $asked, true)) {
            throw UnsupportedRequest::detail($request->method, $request->path, 'preferred_network_options without the network ach in preferred_networks');
        }
        if ($asked === ['fedwire'] && ! self::takesWires($method)) {
            throw UnsupportedRequest::detail($request->method, $request->path, 'fedwire to a bank account that takes no wires. Stripe\'s test account 000123456789 with the routing number 110000000 does');
        }
        // "PayoutIntents with `preferred_networks: ["rtp"]` to this account fail with `preferred_networks_not_available`."
        if ($asked === ['rtp'] && PayoutCountries::outcome($method) === 'has_no_rtp') {
            throw StripeError::documentedBelowV2('preferred_networks_not_available', 'Error returned when the requested network is temporarily unavailable.');
        }
        $open = $this->networks($account, $method, $asked);
        if ($open === []) {
            throw StripeError::documentedBelowV2('recipient_capability_not_active', 'The recipient has no active capability for this payout method.');
        }
        if ($value > max($open)) {
            throw $asked === []
                ? StripeError::documentedBelowV2('amount_too_large_for_payout_method', 'Error returned when the specified amount exceeds the payout method\'s amount limits.')
                : StripeError::documentedBelowV2('amount_too_large_for_preferred_networks', 'Error returned when the amount is too large for the requested preferred_networks.');
        }
    }

    /**
     * The networks that reach a payout method now, with the most that each takes.
     *
     * @param  list<string>  $asked
     * @return array<string, int>
     */
    private function networks(Record $account, Record $method, array $asked): array
    {
        $active = $this->capabilities->active($account);
        if ($method->text('type') === 'card') {
            return in_array('cards', $active, true) ? ['cards' => self::MOST_ON_A_CARD] : [];
        }
        $open = [];
        foreach (self::reach($method) as $name => $most) {
            if (in_array("bank_accounts.{$name}", $active, true) && ($asked === [] || in_array($name, $asked, true)) && ($name !== 'fedwire' || self::takesWires($method)) && ($name !== 'rtp' || PayoutCountries::outcome($method) !== 'has_no_rtp')) {
                $open[$name] = $most;
            }
        }

        $isLocal = in_array('local', PayoutCountries::find((string) $method->text('country'))['networks'] ?? [], true);

        return $open + ($isLocal && in_array('bank_accounts.local', $active, true) && $asked === [] ? ['local' => 100_000_000] : []);
    }

    /**
     * The networks that a request can name for a bank account, with the most that each takes.
     *
     * @link https://docs.stripe.com/global-payouts/send-money#select-a-payment-network
     *
     * @return array<string, int>
     */
    private static function reach(Record $method): array
    {
        $country = (string) $method->text('country');

        return self::NETWORKS[$country] ?? (PayoutCapabilities::isInEurozone($country) ? ['sepa' => 100_000_000, 'sepa_instant' => 100_000_000] : [])
            + (in_array('swift', PayoutCountries::find($country)['networks'] ?? [], true) ? ['swift' => 1_000_000_000] : []);
    }

    /** A wire needs a routing number for it, which the first of these test accounts has: https://docs.stripe.com/global-payouts/testing#test-bank-account-numbers */
    private static function takesWires(Record $method): bool
    {
        return $method->text('fedwire_routing_number') !== null || [$method->text('routing_number'), $method->text('number')] === ['110000000', '000123456789'];
    }

    /**
     * Why a payout that was fine when you asked for it cannot be made any more, as one of the reasons of a payout intent.
     *
     * @link https://docs.stripe.com/api/v2/money-management/payout-intents/object
     *
     * @param  list<string>  $asked
     */
    public function obstacle(string $recipient, Record $method, array $asked): ?string
    {
        $account = $this->objects->library->onAnyAccount(CoreAccounts::KIND, $recipient);

        return match (true) {
            $account === null || $account->is('closed') || ! PayoutCapabilities::isWanted($account) => 'account_not_configured_as_recipient',
            PayoutCountries::outcome($method) === 'rejected' => 'review_rejected',
            $method->is('archived') => 'payout_method_invalid',
            $this->networks($account, $method, $asked) === [] => 'recipient_capability_not_active',
            default => null,
        };
    }

    /**
     * "When you send a GBP payout from a UK financial account to a UK bank account"
     *
     * @link https://docs.stripe.com/global-payouts/send-money#confirmation-of-payee-outbound-payments
     */
    public static function needsCheck(Record $source, Record $method): bool
    {
        return $source->text('country') === 'GB' && $method->text('country') === 'GB' && $method->text('type') === 'bank_account';
    }

    /** @link https://docs.stripe.com/api/v2/money-management/outbound-payments/create */
    private function create(RecordedRequest $request, ApiVersion $version): Response
    {
        $given = JsonInput::read($request, $version, 'POST '.self::PATH);
        $plan = $this->plan($given, $request);
        if ($plan['source']->text('country') !== 'US' && ! $this->money->hasAddress($plan['source'], $plan['debited']['currency'])) {
            throw StripeError::documentedBelowV2('financial_address_creation_required', 'Error returned when there is no active financial address required for GB and EU OBPs or OBTs.');
        }
        $check = $this->checked($given, $plan, $request);
        if ($this->money->available($plan['source'], $plan['debited']['currency']) < $plan['debited']['value']) {
            throw StripeError::documentedBelowV2('insufficient_funds', 'Error returned when the balance of provided financial account and balance type in the OutboundPayment/OutboundTransfer request does not have enough funds.', ['type' => 'insufficient_funds']);
        }

        return new Response(200, $this->send($plan, $given, $check, null)->toArray($version));
    }

    /**
     * The check of the name that allows this payout.
     *
     * @param  array<string, mixed>  $given
     * @param  PayoutPlan  $plan
     */
    private function checked(array $given, array $plan, RecordedRequest $request): ?string
    {
        $id = $given['recipient_verification'] ?? null;
        if (! self::needsCheck($plan['source'], $plan['method'])) {
            return $id === null ? null : throw UnsupportedRequest::detail($request->method, $request->path, 'recipient_verification for a payout that needs none');
        }
        $refuse = fn (string $why, string $message): StripeError => StripeError::documentedBelowV2("outbound_payment_recipient_verification_{$why}", $message);
        if (is_string($id)) {
            $check = $this->objects->library->record(self::CHECK, $id, $request->account()) ?? throw $refuse('not_found', 'Error returned when the provided recipient verification cannot be identified.');
            if ($check->text('payout_method') !== $plan['method']->id) {
                throw $refuse('payout_method_mismatch', 'Error returned when payout method on recipient verification creation request don\'t match outbound payment creation request.');
            }
            if ($check->text('recipient') !== $plan['recipient']) {
                throw $refuse('recipient_mismatch', 'Error returned when recipient on recipient verification creation request don\'t match outbound payment creation request.');
            }
            $this->ensureCurrent($check);
        } else {
            $check = $this->lastCheck($plan['recipient'], $plan['method'], $request->account()) ?? throw $refuse('missing', 'Error returned when recipient verification is missing for OBPs which requires recipient verification prior to OBP initiation.');
        }

        return match ($check->text('status')) {
            'verified', 'acknowledged' => is_string($id) ? $id : null,
            'awaiting_acknowledgement' => throw $refuse('awaiting_acknowledgement', 'Error returned when provided recipient verification has not been acknowledged.'),
            default => throw $refuse('expired', 'Error returned when provided recipient verification is expired.'),
        };
    }

    /**
     * The money leaves the available balance at once, and stays pending until the payout is posted.
     *
     * @param  PayoutPlan  $plan
     * @param  array<string, mixed>  $given
     */
    public function send(array $plan, array $given, ?string $check, ?Record $intent): Record
    {
        ['debited' => $debited, 'source' => $source, 'method' => $method] = $plan;
        $isReviewed = in_array(PayoutCountries::outcome($method), ['approved', 'refused', 'approved_later', 'refused_later'], true);
        $isQuick = in_array($this->network($plan), self::QUICK, true);
        $payment = $this->objects->add(self::KIND, 'obp', $source->account, [
            'amount' => MoneyObjects::amount($plan['value'], $plan['currency']), 'cancelable' => true, 'description' => $given['description'] ?? null,
            'from' => ['debited' => $debited, 'financial_account' => $source->id], 'metadata' => MoneyObjects::metadata($given), 'payout_intent' => $intent?->id,
            'recipient_notification' => is_array($given['recipient_notification'] ?? null) ? $given['recipient_notification'] : ['setting' => 'configured'], 'recipient_verification' => $check,
            // "Defaults to `STRIPE` if not configured in the account settings."
            'statement_descriptor' => $given['statement_descriptor'] ?? 'STRIPE', 'status' => 'processing', 'status_details' => null,
            'status_transitions' => ['canceled_at' => null, 'failed_at' => null, 'posted_at' => null, 'returned_at' => null],
            'to' => ['credited' => $plan['credited'], 'payout_method' => $method->id, 'payout_method_options' => $plan['options'], 'recipient' => $plan['recipient']],
            'tracking_details' => ['status' => 'pending', 'type' => $method->text('type')],
            'since' => Clock::now(), 'isQuick' => $isQuick, 'expected_arrival_date' => self::arrives($isQuick),
        ]);
        $this->money->move($payment, $source->id, 'outbound_payment', 'outbound_payment', -$debited['value'], $debited['currency'], ['available' => -$debited['value'], 'outbound_pending' => $debited['value']], $intent === null);
        $this->objects->tell($payment, 'created', self::PATH, isAsked: $intent === null);
        if ($isReviewed) {
            $this->review($payment);
        }

        return $payment;
    }

    /**
     * @param  PayoutPlan  $plan
     * @return array<string, int>
     */
    private function networksTo(array $plan): array
    {
        $account = $this->objects->library->onAnyAccount(CoreAccounts::KIND, $plan['recipient']);

        return $account === null ? [] : $this->networks($account, $plan['method'], Tree::words($plan['options'] ?? [], 'bank_account.preferred_networks'));
    }

    /**
     * The network that a payout goes by: the quickest that is open to it.
     *
     * @param  PayoutPlan  $plan
     */
    private function network(array $plan): ?string
    {
        $open = array_keys($this->networksTo($plan));

        return array_values(array_intersect(self::QUICK, $open))[0] ?? $open[0] ?? null;
    }

    /**
     * @param  PayoutPlan  $plan
     * @return list<array<string, mixed>>
     */
    public function fees(array $plan): array
    {
        return $this->fees->of($plan, $this->network($plan));
    }

    /** When it is posted if nothing goes wrong. */
    private static function arrives(bool $isQuick): string
    {
        return JsonInput::moment(Clock::now() + ($isQuick ? 60 : self::DAY));
    }

    /**
     * What happens to a payout when time passes, as the test number of its bank account or card says.
     *
     * The documentation gives no exact times. Here a payout by card or by an instant network is posted after a minute and any other after a day, and one that
     * comes back does so a day later.
     *
     * @link https://docs.stripe.com/global-payouts/testing
     * @link https://docs.stripe.com/global-payouts/payout-methods
     */
    public function deadlines(): array
    {
        $all = [];
        foreach ($this->objects->library->everywhere(self::KIND) as $payment) {
            $next = $this->next($payment);
            if ($next !== null) {
                $all[] = [$payment->number('since') + $next[0], $next[1]];
            }
        }

        return $all;
    }

    /** @return array{int, Closure(): void}|null */
    private function next(Record $payment): ?array
    {
        $id = $payment->map('to')['payout_method'] ?? null;
        $method = $this->objects->library->onAnyAccount(PayoutMethods::KIND, is_string($id) ? $id : '');
        $outcome = $method === null ? 'succeeds' : PayoutCountries::outcome($method);
        $isHeld = $payment->map('status_details') !== [];
        $wait = str_ends_with($outcome, '_later') ? self::DAY : 0;

        return match (true) {
            $payment->text('status') === 'posted' => $outcome === 'returned' ? [self::DAY, fn () => $this->return($payment, 'unknown_failure')] : null,
            $payment->text('status') !== 'processing' || $outcome === 'stays_processing' => null,
            $isHeld && str_starts_with($outcome, 'refused') => [$wait, fn () => $this->fail($payment, 'review_rejected')],
            $isHeld && str_starts_with($outcome, 'approved') => [$wait, function () use ($payment): void {
                $payment->values = ['status_details' => null, 'since' => Clock::now(), 'expected_arrival_date' => self::arrives($payment->is('isQuick'))] + $payment->values;
            }],
            // A review that your test started ends when your test says so.
            $isHeld => null,
            default => [$payment->is('isQuick') ? 60 : self::DAY, fn () => isset(self::TEST_FAILURES[$outcome]) ? $this->fail($payment, self::TEST_FAILURES[$outcome]) : $this->post($payment)],
        };
    }

    private function cancelRequest(RecordedRequest $request, ApiVersion $version, string $id): Response
    {
        JsonInput::read($request, $version, 'POST '.self::PATH.'/{id}/cancel');
        $payment = $this->objects->find(self::KIND, $id, $request->account());
        if ($payment->text('payout_intent') !== null) {
            throw UnsupportedRequest::detail($request->method, $request->path, 'cancelling the payout of a payout intent. Cancel the payout intent');
        }
        $this->cancel($payment);

        return new Response(200, $payment->toArray($version));
    }

    public function cancel(Record $payment): void
    {
        if ($payment->text('status') === 'canceled') {
            throw StripeError::documentedBelowV2('outbound_payment_already_canceled', 'Error returned when user tries to cancel an OutboundPayment that was already canceled.', ['type' => 'already_canceled']);
        }
        if (! $payment->is('cancelable')) {
            throw StripeError::documentedBelowV2('outbound_payment_not_cancelable', 'Error returned when user tries to cancel an OutboundPayment that is not cancelable.', ['type' => 'not_cancelable']);
        }
        $this->end($payment, 'canceled', null, true);
    }

    /** The one that a test names. */
    public function named(string $id): Record
    {
        return $this->objects->library->onAnyAccount(self::KIND, $id) ?? throw new StripeFakeException("There is no outbound payment {$id}.");
    }

    public function review(Record $payment): void
    {
        $this->ensure($payment, 'processing', 'be reviewed');
        $payment->values = ['status_details' => ['processing' => ['reason' => 'under_review']]] + $payment->values;
        $this->objects->tell($payment, 'under_review', self::PATH, isAsked: false);
    }

    public function post(Record $payment): void
    {
        $this->ensure($payment, 'processing', 'be posted');
        $this->end($payment, 'posted');
    }

    public function fail(Record $payment, string $reason): void
    {
        $this->ensure($payment, 'processing', 'fail');
        self::ensureReason($reason, self::FAILURES);
        $this->end($payment, 'failed', $reason);
    }

    /** "Stripe returns the funds to you in a separate transaction." */
    public function return(Record $payment, string $reason): void
    {
        $this->ensure($payment, 'posted', 'be returned');
        self::ensureReason($reason, self::RETURNS);
        $this->end($payment, 'returned', $reason);
    }

    /**
     * What becomes of the money: https://docs.stripe.com/global-payouts/manage-payouts#view-payout-status
     */
    private function end(Record $payment, string $status, ?string $reason = null, bool $isAsked = false): void
    {
        $value = Tree::get($payment->values, 'from.debited.value');
        $currency = Tree::get($payment->values, 'from.debited.currency');
        $value = is_int($value) ? $value : 0;
        $source = $payment->map('from')['financial_account'] ?? '';
        $payment->values = [
            'cancelable' => false, 'since' => Clock::now(), 'status' => $status, 'status_details' => $reason === null ? null : [$status => ['reason' => $reason]],
            'status_transitions' => ["{$status}_at" => JsonInput::moment(Clock::now())] + $payment->map('status_transitions'),
        ] + ($status === 'posted' ? [] : ['expected_arrival_date' => null]) + $payment->values;
        match ($status) {
            'posted' => $this->money->settle($payment, ['outbound_pending' => -$value]),
            'returned' => $this->money->move($payment, is_string($source) ? $source : '', 'outbound_payment', 'outbound_payment_reversal', $value, is_string($currency) ? $currency : '', ['available' => $value], false),
            default => $this->money->settle($payment, ['available' => $value, 'outbound_pending' => -$value]),
        };
        $this->objects->tell($payment, $status, self::PATH, isAsked: $isAsked);
        if ($this->afterChange !== null && $payment->text('payout_intent') !== null) {
            ($this->afterChange)($payment, $status, $reason);
        }
    }

    private function ensure(Record $payment, string $status, string $what): void
    {
        if ($payment->text('status') !== $status) {
            throw new StripeFakeException("The outbound payment {$payment->id} is {$payment->text('status')}, and only a {$status} one can {$what}.");
        }
    }

    /** @param  list<string>  $known */
    private static function ensureReason(string $reason, array $known): void
    {
        if (! in_array($reason, $known, true)) {
            throw new StripeFakeException("Stripe has no reason {$reason} for this. It has ".implode(', ', $known).'.');
        }
    }

    /** @link https://docs.stripe.com/api/v2/money-management/recipient-verifications/create */
    private function verify(RecordedRequest $request, ApiVersion $version): Response
    {
        $given = JsonInput::read($request, $version, "POST {$request->path}");
        $recipient = $given['recipient'] ?? null;
        $id = is_string($given['payout_method'] ?? null) ? $given['payout_method'] : '';
        if (! is_string($recipient)) {
            throw UnsupportedRequest::detail($request->method, $request->path, 'a check without a recipient');
        }
        if ($this->objects->library->onAnyAccount(PayoutMethods::KIND, $id) === null) {
            throw StripeError::invalidFields(['payout_method' => 'The payout method ID is invalid. Please check the id before retrying the request.']);
        }
        $account = $this->objects->library->onAnyAccount(CoreAccounts::KIND, $recipient) ?? throw StripeError::documentedBelowV2('recipient_verification_recipient_not_found', 'Error returned when the recipient account in the request or the required account information of the recipient cannot be identified.');
        if (! PayoutCapabilities::isWanted($account)) {
            throw StripeError::documentedBelowV2('recipient_verification_account_not_configured_as_recipient', 'Error returned when the recipient account in the RECVER request is not configured as a recipient.');
        }
        $method = $this->methods->known($id, $recipient) ?? throw StripeError::documentedBelowV2('recipient_verification_payout_method_not_found', 'Error returned when the payout method in the request cannot be identified.');
        if (self::isAbroad($account, $method)) {
            throw StripeError::documentedBelowV2('recipient_verification_invalid_payout_method_country', 'Error returned when the payout method country does not match the recipient account country.');
        }
        if ($method->text('country') !== 'GB') {
            throw StripeError::documentedBelowV2('recipient_verification_invalid_payout_method_currency', 'Error returned when the country and currency of the payout method means it does not require recipient verification.');
        }
        $result = is_string($given['match_result'] ?? null) ? $given['match_result'] : null;

        return new Response(200, $this->check($account, $method, $request->account(), $result)->toArray($version));
    }

    /** Asks the bank of the recipient whether the name is right, as its test numbers say. */
    public function check(Record $account, Record $method, ?string $owner, ?string $wanted = null, bool $isAsked = true): Record
    {
        [$name, $type] = $this->holder($account);
        [$result, $matched, $matchedType] = $wanted === null ? self::compare($name, $type, $method) : [
            $wanted, ['match' => $name, 'close_match' => "{$name} close_match"][$wanted] ?? null, in_array($wanted, ['match', 'close_match'], true) ? $type : null,
        ];
        $check = $this->objects->add(self::CHECK, 'recver', $owner, [
            'consumed_by' => null, 'expires_at' => null, 'match_result' => $result, 'match_result_details' => [
                'matched_business_type' => $matchedType, 'matched_name' => $matched,
                // The first two are in the examples of the documentation. It does not say the others.
                'message' => [
                    'match' => 'The provided name matches the name the bank has on file for this account.',
                    'close_match' => 'The provided name is a close match to the name the bank has on file for this account.',
                    'no_match' => 'The provided name does not match the name the bank has on file for this account.',
                ][$result] ?? 'The name could not be checked with the bank.',
                'provided_business_type' => $type, 'provided_name' => $name,
            ],
            'payout_method' => $method->id, 'recipient' => $account->id, 'status' => $result === 'match' ? 'verified' : 'awaiting_acknowledgement',
            'status_transitions' => ['acknowledged_at' => null, 'consumed_at' => null], 'verification_type' => 'confirmation_of_payee',
        ]);
        $this->objects->tell($check, 'created', self::CHECKS, isAsked: $isAsked);
        if ($result === 'match') {
            $this->methods->isChecked($method);
        }

        return $check;
    }

    /** Whether a new check would match, without making one. */
    public function isRightName(string $recipient, Record $method): bool
    {
        $account = $this->objects->library->onAnyAccount(CoreAccounts::KIND, $recipient);

        return $account !== null && self::compare(...[...$this->holder($account), $method])[0] === 'match';
    }

    /** @return array{string, string} The legal name, and whether it is of a person or a business. */
    private function holder(Record $account): array
    {
        if (Tree::get($account->values, 'identity.entity_type') === 'individual') {
            $person = CorePersons::representativeOf($this->objects->library, $account);

            return [trim("{$person?->text('given_name')} {$person?->text('surname')}"), 'personal'];
        }
        $name = Tree::get($account->values, 'identity.business_details.registered_name');

        return [is_string($name) ? $name : '', 'business'];
    }

    /**
     * @link https://docs.stripe.com/global-payouts/testing#test-confirmation-of-payee
     *
     * @return array{string, string|null, string|null}
     */
    private static function compare(string $name, string $type, Record $method): array
    {
        $isTest = $method->text('routing_number') === '108800';
        if ($isTest && in_array($method->text('number'), self::UNAVAILABLE, true)) {
            return ['unavailable', null, null];
        }
        // "Any unlisted sort code and account number"
        if (! $isTest || $method->text('number') !== '00012345') {
            return ['match', $name, $type];
        }

        return match ($name) {
            'Jenny Rosen' => [$type === 'personal' ? 'match' : 'close_match', $name, 'personal'],
            'Best Cookie Co' => [$type === 'business' ? 'match' : 'close_match', $name, 'business'],
            'Jennifer Rosen' => $type === 'personal' ? ['close_match', 'Jenny Rosen', 'personal'] : ['no_match', null, null],
            default => ['no_match', null, null],
        };
    }

    public function knownCheck(?string $id, ?string $owner): ?Record
    {
        $check = $id === null ? null : $this->objects->library->record(self::CHECK, $id, $owner);
        if ($check !== null) {
            $this->ensureCurrent($check);
        }

        return $check;
    }

    /** "Stripe uses the most recent CoP check for the recipient and payout method." */
    public function lastCheck(string $recipient, Record $method, ?string $owner): ?Record
    {
        foreach (array_reverse($this->objects->library->records(self::CHECK, $owner)) as $check) {
            if ($check->text('recipient') === $recipient && $check->text('payout_method') === $method->id) {
                $this->ensureCurrent($check);

                return $check;
            }
        }

        return null;
    }

    /** "If the recipient's legal name or business type changes, Stripe sets the RecipientVerification's `status` to `expired`" */
    private function ensureCurrent(Record $check): void
    {
        $account = $this->objects->library->onAnyAccount(CoreAccounts::KIND, (string) $check->text('recipient'));
        $details = $check->map('match_result_details');
        if ($account !== null && $check->text('status') !== 'expired' && $this->holder($account) !== [$details['provided_name'] ?? null, $details['provided_business_type'] ?? null]) {
            $check->values = ['status' => 'expired'] + $check->values;
            $this->objects->tell($check, 'updated', self::CHECKS, isAsked: false);
        }
    }

    private function acknowledgeRequest(RecordedRequest $request, ApiVersion $version, string $id): Response
    {
        JsonInput::read($request, $version, 'POST '.self::CHECKS.'/{id}/acknowledge');
        $check = $this->objects->find(self::CHECK, $id, $request->account());
        $this->ensureCurrent($check);
        if ($check->text('status') !== 'awaiting_acknowledgement') {
            throw StripeError::documentedBelowV2('recipient_verification_not_acknowledgable', 'Error returned when the user tries to acknowledge a RECVER that is not in awaiting_acknowledgement status.');
        }
        $this->acknowledge($check);

        return new Response(200, $check->toArray($version));
    }

    public function acknowledge(Record $check): void
    {
        $check->values = ['status' => 'acknowledged', 'status_transitions' => ['acknowledged_at' => JsonInput::moment(Clock::now()), 'consumed_at' => null]] + $check->values;
        $this->objects->tell($check, 'updated', self::CHECKS);
        $method = $this->methods->known((string) $check->text('payout_method'), $check->text('recipient'));
        if ($method !== null) {
            $this->methods->isChecked($method);
        }
    }
}
