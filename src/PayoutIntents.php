<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use JonoBuilds\StripeFake\Exceptions\UnsupportedRequest;

/**
 * Payouts that Stripe guides from the review to the end, with a new attempt after a failure. It follows the documentation.
 *
 * @internal
 *
 * @phpstan-import-type PayoutPlan from OutboundPayments
 *
 * @link https://docs.stripe.com/global-payouts/send-money#submit-a-payout-with-payoutintents
 * @link https://docs.stripe.com/api/v2/money-management/payout-intents
 */
final readonly class PayoutIntents implements Deadlines, Endpoints
{
    private const KIND = MoneyObjects::MONEY.'payout_intent';

    private const PATH = '/v2/money_management/payout_intents';

    /** "up to 180 days ahead" */
    private const MOST_DAYS = 180;

    public function __construct(private MoneyObjects $objects, private MoneyAccounts $money, private OutboundPayments $payments)
    {
        $payments->afterChange = $this->follow(...);
    }

    /** @return array<string, Closure(RecordedRequest, ApiVersion, string, string): Response> */
    public function routes(): array
    {
        $on = fn (string $what, Closure $do): array => ['POST '.self::PATH."/{id}/{$what}" => function (RecordedRequest $request, ApiVersion $version, string $id) use ($what, $do): Response {
            JsonInput::read($request, $version, 'POST '.self::PATH."/{id}/{$what}");
            $intent = $this->objects->find(self::KIND, $id, $request->account());
            $do($intent, $request);

            return new Response(200, $this->shown($intent, $version));
        }];

        return [
            'GET '.self::PATH => fn (RecordedRequest $request, ApiVersion $version): Response => $this->objects->list(self::KIND, 'GET '.self::PATH, $request, $version, null, fn (Record $one): array => $this->shown($one, $version)),
            'GET '.self::PATH.'/{id}' => function (RecordedRequest $request, ApiVersion $version, string $id): Response {
                JsonInput::read($request, $version, 'GET '.self::PATH.'/{id}');

                return new Response(200, $this->shown($this->objects->find(self::KIND, $id, $request->account()), $version));
            },
            'POST '.self::PATH => $this->create(...),
            'POST '.self::PATH.'/{id}' => $this->update(...),
            ...$on('cancel', $this->cancel(...)),
            ...$on('confirm', $this->confirm(...)),
            ...$on('refresh_fx_quote', function (Record $intent): void {
                $this->ensureEditable($intent);
                if ($intent->map('fx_quote') !== []) {
                    $this->quoteAgain($intent);
                    $this->objects->tell($intent, 'updated', self::PATH);

                    return;
                }
                throw StripeError::documentedBelowV2('fx_quote_invalid_for_payout_intent_without_fx', 'Error returned attempting to create FX quote for a PayoutIntent without FX.');
            }),
            ...$on('refresh_recipient_verification', $this->checkAgain(...)),
        ];
    }

    /** @return array<string, mixed> With the lock of its exchange rate as it is now. */
    private function shown(Record $intent, ApiVersion $version): array
    {
        if ($intent->map('fx_quote') !== []) {
            $intent->values = ['fx_quote' => ExchangeRates::now($intent->map('fx_quote'))] + $intent->values;
        }

        return $intent->toArray($version);
    }

    /** The exchange rate that the test gives now, and what the payout costs with it. */
    private function quoteAgain(Record $intent): void
    {
        $method = $this->objects->library->onAnyAccount(PayoutMethods::KIND, $this->text($intent, 'to.payout_method'));
        $value = $intent->map('amount')['value'] ?? 0;
        $held = $this->text($intent, 'from.currency');
        $amounts = $method === null || ! is_int($value) ? null : $this->payments->amounts($value, $this->text($intent, 'amount.currency'), $held, $method);
        if ($amounts !== null && $amounts['rate'] !== null) {
            $intent->values = [
                'from' => ['debited' => $amounts['debited']] + $intent->map('from'), 'to' => ['credited' => $amounts['credited']] + $intent->map('to'),
                'fx_quote' => ExchangeRates::quote($held, $amounts['credited']['currency'], $amounts['rate']),
            ] + $intent->values;
        }
    }

    private function hasExpiredQuote(Record $intent): bool
    {
        return (ExchangeRates::now($intent->map('fx_quote'))['lock_status'] ?? null) === 'expired';
    }

    /**
     * "Stripe starts sending the payout at 09:00 on that date in your country's local time zone", and "immediately" without a date.
     *
     * @link https://docs.stripe.com/global-payouts/send-money#schedule-a-payout-intent
     */
    public function deadlines(): array
    {
        $all = [];
        foreach ($this->objects->library->everywhere(self::KIND) as $intent) {
            if ($intent->text('status') === 'pending') {
                $date = $this->text($intent, 'schedule_options.execute_on');
                $source = $this->money->known($this->text($intent, 'from.financial_account'), $intent->account);
                $zone = new DateTimeZone(['US' => 'America/New_York', 'GB' => 'Europe/London'][(string) $source?->text('country')] ?? 'UTC');
                $all[] = [$date === '' ? $intent->number('since') : (new DateTimeImmutable("{$date} 09:00", $zone))->getTimestamp(), fn () => $this->start($intent)];
            }
        }

        return $all;
    }

    /** @link https://docs.stripe.com/api/v2/money-management/payout-intents/create */
    private function create(RecordedRequest $request, ApiVersion $version): Response
    {
        $given = JsonInput::read($request, $version, 'POST '.self::PATH);
        $plan = $this->payments->plan($given, $request);
        $this->ensureDate($given, $request);
        $this->ensureSchedulable($given, $plan, $request->account());
        $intent = $this->objects->add(self::KIND, 'poi', $request->account(), [
            'confirmation_method' => $given['confirmation_method'] ?? 'automatic', 'metadata' => MoneyObjects::metadata($given), 'given' => $given, 'status' => 'pending',
            'status_transitions' => ['canceled_at' => null, 'posted_at' => null, 'processing_at' => null, 'requires_action_at' => null],
        ]);
        $this->prepare($intent, $plan);
        $this->objects->tell($intent, 'created', self::PATH);
        $this->objects->tell($intent, (string) $intent->text('status'), self::PATH, isAsked: false);

        return new Response(200, $this->shown($intent, $version));
    }

    /**
     * What the payout does, and whether it has to be confirmed first.
     *
     * @param  PayoutPlan  $plan
     */
    private function prepare(Record $intent, array $plan): void
    {
        $given = $intent->map('given');
        $check = null;
        if (OutboundPayments::needsCheck($plan['source'], $plan['method'])) {
            $check = $this->payments->lastCheck($plan['recipient'], $plan['method'], $intent->account);
            $check = $check !== null && $check->text('status') !== 'expired' ? $check : $this->checkName($plan['recipient'], $plan['method'], $intent->account);
        }
        $isUnclear = $check?->text('status') === 'awaiting_acknowledgement';
        $isManual = $intent->text('confirmation_method') === 'manual';
        // "Confirmation is required [...] for UK cross-border payouts"
        $mustConfirm = $isManual || self::isFromBritainAbroad($plan);
        $quote = $plan['rate'] === null ? null : ExchangeRates::quote($plan['debited']['currency'], $plan['credited']['currency'], $plan['rate']);
        $intent->values = [
            'amount' => MoneyObjects::amount($plan['value'], $plan['currency']), 'description' => $given['description'] ?? null,
            'estimated_fees' => $this->payments->fees($plan), 'fx_quote' => $quote, 'from' => ['currency' => $plan['debited']['currency'], 'debited' => $plan['debited'], 'financial_account' => $plan['source']->id],
            'recipient_notification' => $given['recipient_notification'] ?? null, 'schedule_options' => $given['schedule_options'] ?? null, 'statement_descriptor' => $given['statement_descriptor'] ?? null,
            'recipient_verification' => $check === null ? null : ['match_result' => $check->text('match_result'), 'match_result_details' => $check->map('match_result_details')],
            'to' => ['credited' => $plan['credited'], 'currency' => $plan['credited']['currency'], 'payout_method' => $plan['method']->id, 'payout_method_options' => $plan['options'], 'recipient' => $plan['recipient']],
            'check' => $check?->id,
        ] + $intent->values;
        $mustConfirm || $isUnclear
            ? $this->askFor($intent, ['confirm' => ['fields_to_review' => [...($mustConfirm ? ['estimated_fees'] : []), ...($quote !== null ? ['fx_quote'] : []), ...($check !== null ? ['recipient_verification'] : [])], 'reason' => $isManual ? 'manually_requested' : 'automatically_required'], 'type' => 'confirm'])
            : $this->turn($intent, 'pending');
    }

    /** @param  PayoutPlan  $plan */
    private static function isFromBritainAbroad(array $plan): bool
    {
        return $plan['source']->text('country') === 'GB' && $plan['method']->text('type') === 'bank_account' && $plan['method']->text('country') !== 'GB';
    }

    /**
     * "You can't schedule a PayoutIntent that requires confirmation"
     *
     * @link https://docs.stripe.com/global-payouts/send-money
     *
     * @param  array<string, mixed>  $given
     * @param  PayoutPlan  $plan
     */
    private function ensureSchedulable(array $given, array $plan, ?string $owner): void
    {
        if (isset($given['schedule_options']) && self::isFromBritainAbroad($plan)) {
            throw StripeError::documentedBelowV2('schedule_options_incompatible_with_confirmation_required', 'A payout that has to be confirmed cannot be scheduled.');
        }
        if (! isset($given['schedule_options']) || ! OutboundPayments::needsCheck($plan['source'], $plan['method'])) {
            return;
        }
        $status = $this->payments->lastCheck($plan['recipient'], $plan['method'], $owner)?->text('status');
        if ($status === 'awaiting_acknowledgement' || (! in_array($status, ['verified', 'acknowledged'], true) && ! $this->payments->isRightName($plan['recipient'], $plan['method']))) {
            throw StripeError::documentedBelowV2('schedule_options_incompatible_with_confirmation_required', 'A payout that has to be confirmed cannot be scheduled.');
        }
    }

    /**
     * "If a scheduled payout fails, create a new PayoutIntent instead of retrying it." What Stripe answers to a retry is not documented.
     *
     * @link https://docs.stripe.com/global-payouts/send-money
     */
    private function ensureNotScheduled(Record $intent, RecordedRequest $request): void
    {
        if ($intent->map('schedule_options') !== [] && ($intent->map('next_action')['type'] ?? null) === 'handle_failure') {
            throw UnsupportedRequest::detail($request->method, $request->path, 'trying a scheduled payout again. Create a new payout intent');
        }
    }

    private function checkName(string $recipient, Record $method, ?string $owner): ?Record
    {
        $account = $this->objects->library->onAnyAccount(CoreAccounts::KIND, $recipient);

        return $account === null ? null : $this->payments->check($account, $method, $owner, isAsked: false);
    }

    /** @param  array<string, mixed>  $action */
    private function askFor(Record $intent, array $action): void
    {
        $this->turn($intent, 'requires_action');
        $intent->values = ['next_action' => $action] + $intent->values;
    }

    private function turn(Record $intent, string $status): void
    {
        $times = array_key_exists("{$status}_at", $intent->map('status_transitions')) ? ["{$status}_at" => JsonInput::moment(Clock::now())] : [];
        $intent->values = ['status' => $status, 'since' => Clock::now(), 'next_action' => null, 'status_transitions' => $times + $intent->map('status_transitions')] + $intent->values;
    }

    /** @param  array<string, mixed>  $given */
    private function ensureDate(array $given, RecordedRequest $request): void
    {
        $date = Tree::get($given, 'schedule_options.execute_on');
        if ($date === null) {
            if (isset($given['schedule_options'])) {
                throw UnsupportedRequest::detail($request->method, $request->path, 'schedule_options without execute_on');
            }

            return;
        }
        if (($given['confirmation_method'] ?? null) === 'manual') {
            throw StripeError::documentedBelowV2('manual_confirmation_not_supported_with_schedule_options', 'A payout with the confirmation_method manual cannot be scheduled.');
        }
        if (! is_string($date) || preg_match('/^\d{4}-\d\d-\d\d$/D', $date) !== 1) {
            throw UnsupportedRequest::detail($request->method, $request->path, 'an execute_on that is not a date such as 2026-12-31');
        }
        if ($date <= gmdate('Y-m-d', Clock::now())) {
            throw StripeError::documentedBelowV2('payout_intent_scheduled_date_too_soon', 'Error returned when the scheduled date is not in the future.');
        }
        if ($date > gmdate('Y-m-d', Clock::now() + self::MOST_DAYS * 86400)) {
            throw StripeError::documentedBelowV2('payout_intent_scheduled_date_exceed_maximum', 'Error returned when the scheduled date exceeds the maximum allowed range.');
        }
    }

    private function ensureEditable(Record $intent): void
    {
        if (! in_array($intent->text('status'), ['pending', 'requires_action'], true)) {
            throw StripeError::documentedBelowV2('payout_intent_cannot_be_modified', 'Error returned when the payout intent cannot be modified.');
        }
    }

    /** @link https://docs.stripe.com/api/v2/money-management/payout-intents/update */
    private function update(RecordedRequest $request, ApiVersion $version, string $id): Response
    {
        $given = JsonInput::read($request, $version, 'POST '.self::PATH.'/{id}');
        $intent = $this->objects->find(self::KIND, $id, $request->account());
        $this->ensureEditable($intent);
        $this->ensureNotScheduled($intent, $request);
        if (Tree::nulls(array_diff_key($request->params, ['metadata' => 1])) !== []) {
            throw UnsupportedRequest::detail($request->method, $request->path, 'null for a field of a payout intent');
        }
        $new = Library::named(Tree::merge($intent->map('given'), array_diff_key($given, ['metadata' => 1])));
        $plan = $this->payments->plan($new, $request);
        if (isset($given['schedule_options'])) {
            $this->ensureDate(['confirmation_method' => $intent->text('confirmation_method')] + $new, $request);
        }
        $this->ensureSchedulable($new, $plan, $intent->account);
        $was = $intent->text('status');
        $intent->values = ['given' => $new, 'metadata' => MoneyObjects::metadata($given, $intent)] + $intent->values;
        if (isset($given['to'])) {
            $this->prepare($intent, $plan);
        } else {
            $intent->values = array_intersect_key($new, ['description' => 1, 'recipient_notification' => 1, 'schedule_options' => 1, 'statement_descriptor' => 1]) + $intent->values;
        }
        $this->objects->tell($intent, 'updated', self::PATH);
        if ($intent->text('status') !== $was) {
            $this->objects->tell($intent, (string) $intent->text('status'), self::PATH, isAsked: false);
        }

        return new Response(200, $this->shown($intent, $version));
    }

    /** "Confirming moves the PayoutIntent to `pending`", and "also acknowledges the Confirmation of Payee result". */
    private function confirm(Record $intent, RecordedRequest $request): void
    {
        if ($intent->text('status') !== 'requires_action') {
            throw StripeError::documentedBelowV2('payout_intent_not_confirmable', 'Error returned when a payout intent is not confirmable. A payout intent is only confirmable when it has status=requires_action.');
        }
        $this->ensureNotScheduled($intent, $request);
        // "If the exchange rate lock expired before you confirm, the request fails"
        if ($this->hasExpiredQuote($intent)) {
            throw StripeError::documentedBelowV2('payout_intent_fx_quote_expired', 'The exchange rate lock of the payout intent has expired. Refresh the FX quote, and confirm again.');
        }
        $check = $this->payments->knownCheck($intent->text('check'), $intent->account);
        if ($check?->text('status') === 'expired') {
            throw UnsupportedRequest::detail($request->method, $request->path, 'a payout whose recipient has another name since the check. Call refresh_recipient_verification first');
        }
        if ($check?->text('status') === 'awaiting_acknowledgement') {
            $this->payments->acknowledge($check);
        }
        $this->turn($intent, 'pending');
        $this->objects->tell($intent, 'pending', self::PATH);
    }

    private function cancel(Record $intent): void
    {
        $payment = $intent->text('status') === 'processing' ? $this->attempt($intent) : null;
        if (! in_array($intent->text('status'), ['pending', 'requires_action'], true) && $payment?->is('cancelable') !== true) {
            throw StripeError::documentedBelowV2('payout_intent_not_cancelable', 'Error returned when the payout intent cannot be canceled.', ['type' => 'not_cancelable']);
        }
        if ($payment !== null) {
            $this->payments->cancel($payment);
        }
        $this->turn($intent, 'canceled');
        $this->objects->tell($intent, 'canceled', self::PATH);
    }

    /** "The PayoutIntent stays in `requires_action`, and the response includes the updated `recipient_verification`." */
    private function checkAgain(Record $intent, RecordedRequest $request): void
    {
        $this->ensureEditable($intent);
        $method = $this->objects->library->onAnyAccount(PayoutMethods::KIND, $this->text($intent, 'to.payout_method'));
        if ($intent->map('recipient_verification') === [] || $method === null) {
            throw UnsupportedRequest::detail($request->method, $request->path, 'a payout whose recipient needs no check');
        }
        if ($method->is('archived')) {
            throw StripeError::documentedBelowV2('payout_method_archived', 'Error returned when the payout method in the OutboundPayment/OutboundTransfer request is archived and invalid.');
        }
        $check = $this->checkName($this->text($intent, 'to.recipient'), $method, $intent->account);
        $intent->values = ['check' => $check?->id, 'recipient_verification' => ['match_result' => $check?->text('match_result'), 'match_result_details' => $check?->map('match_result_details')]] + $intent->values;
        $this->objects->tell($intent, 'updated', self::PATH);
    }

    private function text(Record $intent, string $path): string
    {
        $value = Tree::get($intent->values, $path);

        return is_string($value) ? $value : '';
    }

    private function attempt(Record $intent): ?Record
    {
        return $this->objects->library->record(OutboundPayments::KIND, $this->text($intent, 'latest_payout.outbound_payment'), $intent->account);
    }

    /** The one that a test names. */
    public function named(string $id): Record
    {
        return $this->objects->library->onAnyAccount(self::KIND, $id) ?? throw new StripeFakeException("There is no payout intent {$id}.");
    }

    /**
     * Stripe starts with the payout, on its date if it has one. "Stripe doesn't hold funds for a scheduled payout", so it can fail for want of money.
     */
    public function start(Record $intent): void
    {
        if ($intent->text('status') !== 'pending') {
            throw new StripeFakeException("The payout intent {$intent->id} is {$intent->text('status')}, and Stripe only starts a pending one.");
        }
        $source = $this->money->known($this->text($intent, 'from.financial_account'), $intent->account);
        $method = $this->objects->library->onAnyAccount(PayoutMethods::KIND, $this->text($intent, 'to.payout_method'));
        // A scheduled payout starts long after the lock of its rate ended, and Stripe then has another one.
        if ($this->hasExpiredQuote($intent)) {
            $this->quoteAgain($intent);
        }
        $value = $intent->map('amount')['value'] ?? 0;
        $debited = Tree::get($intent->values, 'from.debited.value');
        $credited = Tree::get($intent->values, 'to.credited.value');
        if ($source === null || $method === null || ! is_int($value) || ! is_int($debited) || ! is_int($credited)) {
            return;
        }
        // "you must complete a new check before your next payout", and what Stripe does with this one is not documented.
        if ($this->payments->knownCheck($intent->text('check'), $intent->account)?->text('status') === 'expired') {
            throw new StripeFakeException("The recipient of the payout intent {$intent->id} has another name since Stripe checked it. Call refresh_recipient_verification first.");
        }
        $obstacle = $this->payments->obstacle($this->text($intent, 'to.recipient'), $method, Tree::words($intent->values, 'to.payout_method_options.bank_account.preferred_networks'))
            ?? ($this->money->available($source, $this->text($intent, 'from.debited.currency')) < $debited ? 'insufficient_funds' : null);
        if ($obstacle !== null) {
            $this->askFor($intent, ['handle_failure' => ['failure_message' => null, 'failure_reason' => $obstacle], 'type' => 'handle_failure']);
            $this->objects->tell($intent, 'requires_action', self::PATH, isAsked: false);

            return;
        }
        $options = Tree::map($intent->values, 'to.payout_method_options');
        $payment = $this->payments->send(
            [
                'value' => $value, 'currency' => $this->text($intent, 'amount.currency'), 'debited' => MoneyObjects::amount($debited, $this->text($intent, 'from.debited.currency')),
                'credited' => MoneyObjects::amount($credited, $this->text($intent, 'to.credited.currency')), 'rate' => null, 'source' => $source, 'recipient' => $this->text($intent, 'to.recipient'), 'method' => $method, 'options' => $options === [] ? null : $options,
            ],
            Library::named($intent->map('given')), $intent->text('check'), $intent,
        );
        $this->turn($intent, 'processing');
        $intent->values = ['latest_payout' => ['outbound_payment' => $payment->id, 'type' => 'outbound_payment']] + $intent->values;
        $this->objects->tell($intent, 'processing', self::PATH, isAsked: false);
    }

    /** The payout of an intent, which starts now if it has not yet. */
    public function started(Record $intent): Record
    {
        if ($intent->text('status') === 'pending') {
            $this->start($intent);
        }

        return $this->attempt($intent) ?? throw new StripeFakeException("The payout intent {$intent->id} has no payout. It is {$intent->text('status')}.");
    }

    /** What the end of a payout does to its intent. */
    private function follow(Record $payment, string $status, ?string $reason): void
    {
        if ($status === 'canceled') {
            return;
        }
        $intent = $this->named((string) $payment->text('payout_intent'));
        if ($status === 'posted') {
            $this->turn($intent, 'posted');
        } else {
            $this->askFor($intent, ['handle_failure' => ['failure_message' => null, 'failure_reason' => $reason], 'type' => 'handle_failure']);
        }
        $this->objects->tell($intent, (string) $intent->text('status'), self::PATH, isAsked: false);
    }
}
