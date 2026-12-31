<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;
use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use stdClass;

/**
 * 3D Secure without a payment on Stripe, for an application that charges the card somewhere else or later.
 *
 * Checked in Stripe test mode on 2026-12-30, with every outcome that its test cards have, and on its test page.
 *
 * @internal
 *
 * @link https://docs.stripe.com/payments/3d-secure/standalone-three-d-secure
 */
final readonly class ThreeDSecureAuthentications implements Endpoints
{
    public const KIND = 'three_d_secure.authentication';

    private const PATH = '/v1/three_d_secure/authentications';

    /** What Stripe makes of a reason. For regulatory_compliance it decides whether to ask at all, and with test cards it does not. */
    private const REASONS = [
        'cardholder_authentication' => ['type' => 'challenge', 'challenge' => ['type' => 'preferred']],
        'issuer_requested' => ['type' => 'challenge', 'challenge' => ['type' => 'preferred']],
        'liability_shift' => ['type' => 'frictionless', 'frictionless' => ['type' => 'none']],
        'processing_costs' => ['type' => 'data_share', 'data_share' => ['type' => 'emv_standard']],
    ];

    private const SERVERS = ['amex' => 'american_express', 'diners' => 'discover', 'discover' => 'discover', 'mastercard' => 'mastercard', 'visa' => 'visa'];

    /** The version of the protocol. */
    private const VERSION = '2.2.0';

    public function __construct(private Library $library, private Events $events, private Vault $vault) {}

    /** @return array<string, Closure(RecordedRequest, ApiVersion, string, string): Response> */
    public function routes(): array
    {
        return [
            'POST '.self::PATH => $this->create(...),
            'GET '.self::PATH => fn (RecordedRequest $request, ApiVersion $version): Response => (new Lists($this->library))->list($request, $version, 'GET '.self::PATH, self::KIND, ['status' => 'status']),
            'GET '.self::PATH.'/{id}' => function (RecordedRequest $request, ApiVersion $version, string $id): Response {
                Input::read($request, $version, 'GET '.self::PATH.'/{id}');

                return new Response(200, $this->find($id, $request)->toArray($version));
            },
            'POST '.self::PATH.'/{id}/submit' => $this->submit(...),
            'POST '.self::PATH.'/{id}/cancel' => $this->cancel(...),
        ];
    }

    /** @link https://docs.stripe.com/api/three_d_secure/authentications/create */
    private function create(RecordedRequest $request, ApiVersion $version): Response
    {
        $given = Input::read($request->without('payment_method_data'), $version, 'POST '.self::PATH); // The card has two shapes, so card() reads it.
        $this->ensureComplete($given, $request->account());
        $card = $this->card($request, $version);
        $brand = TestCards::details($card->testCard)[0];
        $own = self::SERVERS[$brand] ?? throw StripeError::refusedValue("Stripe has no 3D Secure without a payment for {$brand}.");
        $server = $given['directory_server'] ?? $own;
        if ($server === 'cartes_bancaires' && ! in_array($server, TestCards::networks($card->testCard), true)) {
            throw StripeError::refusedValue('The card is not of Cartes Bancaires, so directory_server cannot be that.');
        }
        $id = Id::make('tdsa');
        $submit = $given['submit'] ?? 'never';
        $reason = $given['reason'] ?? null;
        unset($given['submit']);
        $values = [
            ...$given,
            ...(is_string($reason) && isset(self::REASONS[$reason]) ? ['flow_preference' => self::REASONS[$reason]] : []),
            ...(is_string($given['currency'] ?? null) ? ['currency' => strtolower($given['currency'])] : []),
            'directory_server' => $server,
            'metadata' => Metadata::merge([], is_array($given['metadata'] ?? null) ? $given['metadata'] : []) ?: new stdClass,
            'payment_method' => $card->id,
            'status' => 'requires_submission',
        ];
        $usage = $values['future_usage'] ?? null;
        if (is_array($usage)) {
            $kind = is_string($usage['type'] ?? null) ? $usage['type'] : '';
            $plan = $usage[$kind] ?? null;
            $values['future_usage'] = ['type' => $kind] + (is_array($plan) ? [$kind => $plan + ['interval' => 'day', 'interval_count' => 1]] : []);
        }
        $one = $this->library->add(new Record(self::KIND, $id, $request->account(), $values));
        $isByServer = self::isWithoutCustomer($one);
        if ($reason === 'regulatory_compliance') {
            $this->end($one, 'succeeded', 'not_triggered', []);
        } elseif (! TestCards::is3ds($card->testCard)) {
            $this->end($one, 'error', 'not_supported', []);
        } elseif ($submit === 'always' || ($submit === 'if_fingerprinting_not_supported' && $isByServer)) {
            $this->send($one);
        } else {
            $one->values += $isByServer ? [] : ['fingerprinting_url' => "https://stripe-fake.invalid/fingerprint/{$id}"];
            $this->events->record(self::KIND.'.requires_submission', $one);
        }

        return new Response(200, $one->toArray($version));
    }

    /** @param  array<string, mixed>  $given */
    private function ensureComplete(array $given, ?string $account): void
    {
        $isPayment = $given['message_category'] === 'payment_authentication';
        if ($isPayment && ! isset($given['amount'], $given['currency'])) {
            throw StripeError::refusedValue('message_category=payment_authentication needs an amount and a currency.');
        }
        if (! $isPayment && isset($given['amount'])) {
            throw StripeError::refusedValue('message_category=non_payment_authentication takes no amount.');
        }
        if (is_int($given['amount'] ?? null) && $given['amount'] < 0) {
            throw StripeError::refusedValue('The amount cannot be negative.');
        }
        if (is_string($given['currency'] ?? null) && preg_match('/^[a-zA-Z]{3}$/', $given['currency']) !== 1) {
            throw StripeError::refusedValue("Invalid currency: {$given['currency']}.", 'currency');
        }
        foreach (['channel', 'future_usage', 'flow_preference'] as $name) {
            if (is_array($given[$name] ?? null)) {
                self::ensureOfType($name, Library::named($given[$name]));
            }
        }
        $channel = is_array($given['channel'] ?? null) ? $given['channel'] : [];
        $browser = is_array($channel['browser'] ?? null) ? $channel['browser'] : [];
        foreach (($browser['javascript_enabled'] ?? false) === true ? ['java_enabled', 'color_depth', 'screen_height', 'screen_width', 'timezone_offset'] : [] as $name) {
            if (! isset($browser[$name])) {
                throw StripeError::refusedValue("channel[browser][javascript_enabled]=true needs channel[browser][{$name}].");
            }
        }
        if (is_array($channel['three_r_i'] ?? null)) {
            $this->ensureFollows($channel['three_r_i'], isset($given['future_usage']), $account);
        }
        $usage = is_array($given['future_usage'] ?? null) ? $given['future_usage'] : [];
        $kind = is_string($usage['type'] ?? null) ? $usage['type'] : '';
        if (is_array($usage[$kind] ?? null)) {
            if (! isset($given['currency'])) {
                throw StripeError::refusedValue("future_usage[type]={$kind} needs a currency.");
            }
            $expiry = is_array($usage[$kind]['expiry'] ?? null) ? $usage[$kind]['expiry'] : [];
            $date = $expiry['date'] ?? null;
            if ($date === null && ($expiry['type'] ?? null) === 'date') {
                throw StripeError::refusedValue("future_usage[{$kind}][expiry][type]=date needs future_usage[{$kind}][expiry][date].");
            }
            if (is_string($date) && (preg_match('/^(\d{4})(\d{2})(\d{2})$/', $date, $day) !== 1 || ! checkdate((int) $day[2], (int) $day[3], (int) $day[1]))) {
                throw StripeError::refusedValue("future_usage[{$kind}][expiry][date] is a date such as 20300131.");
            }
        }
        if (isset($given['reason'], $given['flow_preference'])) {
            throw StripeError::refusedValue('Send either flow_preference or reason, not both.', 'flow_preference');
        }
        if (isset($given['acquirer_details']) && ! isset($given['directory_server'])) {
            throw StripeError::refusedValue('acquirer_details needs directory_server.', 'directory_server');
        }
        $share = is_array($given['flow_preference'] ?? null) ? $given['flow_preference']['data_share'] ?? null : null;
        if (is_array($share) && ($share['type'] ?? null) === 'ds_specific' && ($given['directory_server'] ?? null) !== 'mastercard') {
            throw StripeError::refusedValue('flow_preference[data_share][type]=ds_specific needs directory_server=mastercard.');
        }
    }

    /**
     * Objects with a type carry what belongs to that type, and nothing else.
     *
     * @param  array<string, mixed>  $given
     */
    private static function ensureOfType(string $name, array $given): void
    {
        $type = is_string($given['type'] ?? null) ? $given['type'] : '';
        if ($name !== 'flow_preference' && $type !== 'card_on_file' && ! isset($given[$type])) {
            throw StripeError::refusedValue("{$name}[type]={$type} needs {$name}[{$type}].");
        }
        if ($name !== 'future_usage' && array_diff_key($given, ['type' => 1, $type => 1]) !== []) {
            throw StripeError::refusedValue("{$name}[type]={$type} takes only {$name}[{$type}].");
        }
    }

    /**
     * An authentication without the customer refers to one with them.
     *
     * @param  array<array-key, mixed>  $given
     */
    private function ensureFollows(array $given, bool $hasUsage, ?string $account): void
    {
        $id = is_string($given['previous_authentication'] ?? null) ? $given['previous_authentication'] : '';
        $previous = $this->library->record(self::KIND, $id, $account)
            ?? throw StripeError::noSuch(400, 'three_d_secure_authentication', $id, 'channel[three_r_i][previous_authentication]');
        if ($previous->text('outcome') !== 'authenticated') {
            throw StripeError::refusedValue("The customer did not authenticate with {$id}, so nothing can follow it.");
        }
        if (($given['type'] ?? null) === 'recurring' && ! $hasUsage) {
            throw StripeError::refusedValue('channel[three_r_i][type]=recurring needs future_usage.');
        }
    }

    private function card(RecordedRequest $request, ApiVersion $version): PaymentMethod
    {
        $params = Parameters::ofPage($request);
        $id = $params->string('payment_method');
        if ($id === null && ! $params->has('payment_method_data')) {
            throw StripeError::missingParameter('payment_method');
        }
        if ($params->has('payment_method_data')) {
            if ($id !== null) {
                throw StripeError::refusedValue('Send either payment_method or payment_method_data, not both.', 'payment_method');
            }

            $data = Parameters::inside($request, 'payment_method_data');
            $token = $data->nested(PaymentTypes::CARD, null)->string('token');

            return $token !== null ? $this->vault->makeCard(TestCards::fromToken($token) ?? throw StripeError::noSuch(400, 'token', $token, 'payment_method_data[card][token]'), $request->account()) : $this->vault->makeFromDetails(PaymentTypes::CARD, $request->account(), $data, $version);
        }
        $isKnown = TestCards::isKnown((string) $id) || $this->vault->card($id)?->account === $request->account();
        $card = $isKnown && ($this->vault->card($id) !== null || TestCards::isKnown((string) $id)) ? $this->vault->find((string) $id, $request->account(), $params) : null;

        return $card?->type() === PaymentTypes::CARD ? $card : throw StripeError::refusedValue('payment_method is not the ID of a card.');
    }

    /** @link https://docs.stripe.com/api/three_d_secure/authentications/submit */
    private function submit(RecordedRequest $request, ApiVersion $version, string $id): Response
    {
        $given = Input::read($request, $version, 'POST '.self::PATH.'/{id}/submit');
        $one = $this->find($id, $request);
        if ($one->text('status') === 'requires_challenge') {
            throw StripeError::refusedValue("{$id} was submitted before.");
        }
        $this->ensureOpen($one);
        $one->values = Input::merge($one->values, array_intersect_key($given, ['metadata' => 1]));
        $this->send($one);

        return new Response(200, $one->toArray($version));
    }

    /** @link https://docs.stripe.com/api/three_d_secure/authentications/cancel */
    private function cancel(RecordedRequest $request, ApiVersion $version, string $id): Response
    {
        $given = Input::read($request, $version, 'POST '.self::PATH.'/{id}/cancel');
        $one = $this->find($id, $request);
        $this->ensureOpen($one);
        $one->values = Input::merge($one->values, array_intersect_key($given, ['metadata' => 1]));
        $this->end($one, 'canceled', 'canceled', []);

        return new Response(200, $one->toArray($version));
    }

    private function ensureOpen(Record $one): void
    {
        if (! in_array($one->text('status'), ['requires_submission', 'requires_challenge'], true)) {
            throw StripeError::refusedValue("{$one->id} is over already. Its status is {$one->text('status')}.");
        }
    }

    /** The bank answers at once, or wants to ask the customer. */
    private function send(Record $one): void
    {
        $card = $this->vault->card($one->text('payment_method'))->testCard ?? '';
        $details = [
            'acs_transaction_id' => Id::uuid(),
            'ds_transaction_id' => Id::uuid(),
            'protocol_version' => self::VERSION,
            'requestor_challenge_indicator' => self::indicator($one),
            'three_ds_server_transaction_id' => Id::uuid(),
        ];
        if (str_ends_with($card, 'ProcessingError') && str_contains($card, 'threeDSecure')) {
            $this->end($one, 'error', 'processing_error', $details + ['ares_trans_status' => 'U', 'eci' => '', 'ares' => self::message('ARes', $details, ['transStatus' => 'U'])]);
        } elseif (! TestCards::isEnrolled($card)) {
            $proof = self::proof();
            $isDataOnly = $details['requestor_challenge_indicator'] === '02' && ($one->map('flow_preference')['type'] ?? null) === 'data_share'; // Mastercard only takes notice then, and vouches for nothing.
            $this->end($one, 'succeeded', $isDataOnly ? 'processing_error' : 'attempt_acknowledged', $details + [
                'ares_trans_status' => 'A', ...($isDataOnly ? [] : ['cryptogram' => $proof]), 'eci' => ThreeDSecure::ATTEMPTED,
                'ares' => self::message('ARes', $details, ['authenticationValue' => $proof, 'eci' => ThreeDSecure::ATTEMPTED, 'transStatus' => 'A']),
                ...($one->text('directory_server') === 'cartes_bancaires' ? ['network_details' => new stdClass] : []),
            ]);
        } elseif (self::isWithoutCustomer($one)) {
            $this->end($one, 'failed', 'rejected', $details + ['ares_trans_status' => 'N', 'eci' => '', 'ares' => self::message('ARes', $details, ['transStatus' => 'N'])]);
        } else {
            unset($one->values['fingerprinting_url']);
            $one->values['status'] = 'requires_challenge';
            $one->values['challenge_url'] = "https://stripe-fake.invalid/authenticate/{$one->id}";
            $one->values['_details'] = $details + ['ares_trans_status' => 'C', 'ares' => self::message('ARes', $details, ['acsChallengeMandated' => 'Y', 'authenticationType' => '01', 'transStatus' => 'C'])];
            $this->events->record(self::KIND.'.requires_challenge', $one);
        }
    }

    /** The customer opens the page of the bank. */
    public function open(Record $one): void
    {
        if ($one->text('status') === 'requires_challenge' && ! $one->is('_is_open')) {
            $one->values['_is_open'] = true;
            $this->events->record(self::KIND.'.challenge_started', $one);
        }
    }

    /** What the customer does on the page of the bank. */
    public function answer(string $id, bool $isApproved): void
    {
        $one = $this->library->onAnyAccount(self::KIND, $id) ?? throw new StripeFakeException("There is no 3D Secure authentication '{$id}'.");
        if ($one->text('status') !== 'requires_challenge') {
            throw new StripeFakeException("The bank does not ask the customer about {$id}. Its status is {$one->text('status')}.");
        }
        $this->open($one);
        $details = Library::named($one->map('_details'));
        $eci = $isApproved ? ThreeDSecure::VOUCHED : ThreeDSecure::NOT_VOUCHED;
        $proof = $isApproved ? self::proof() : null;
        $this->end($one, $isApproved ? 'succeeded' : 'failed', $isApproved ? 'authenticated' : 'denied', [
            ...$details,
            ...($proof === null ? [] : ['cryptogram' => $proof]),
            'eci' => $eci,
            'rreq' => self::message('RReq', $details, [
                'authenticationType' => '01', ...($proof === null ? ['challengeCancel' => '01'] : ['authenticationValue' => $proof]), 'eci' => $eci, 'interactionCounter' => '01',
                'messageCategory' => $one->text('message_category') === 'payment_authentication' ? '01' : '02', 'transStatus' => $isApproved ? 'Y' : 'N', ...($isApproved ? [] : ['transStatusReason' => '01']),
            ]),
            'rreq_trans_status' => $isApproved ? 'Y' : 'N',
        ]);
    }

    /** @param  array<string, mixed>  $details */
    private function end(Record $one, string $status, string $outcome, array $details): void
    {
        unset($one->values['fingerprinting_url'], $one->values['challenge_url']);
        if ($status === 'canceled' && isset($one->values['_details'])) { // Of a challenge that nobody answered.
            $details = array_diff_key(Library::named($one->map('_details')), ['ds_transaction_id' => 1]);
        }
        $one->values = [...$one->values, 'status' => $status, 'outcome' => $outcome, ...($details === [] ? [] : ['outcome_details' => $details])];
        $this->events->record(self::KIND.'.'.($status === 'error' ? 'errored' : $status), $one);
    }

    private static function isWithoutCustomer(Record $one): bool
    {
        return ($one->map('channel')['type'] ?? null) === 'three_r_i';
    }

    /** What the application would like, in a number of the protocol. */
    private static function indicator(Record $one): string
    {
        $wanted = $one->map('flow_preference');
        $type = $wanted['type'] ?? null;
        $kind = is_string($type) && is_array($wanted[$type] ?? null) ? $wanted[$type]['type'] ?? null : null;

        return match ($type) {
            'challenge' => $kind === 'mandated' ? '04' : '03',
            'data_share' => $kind === 'ds_specific' ? '02' : '06',
            'frictionless' => $kind === 'low_risk' ? '05' : '02',
            default => '01',
        };
    }

    /** What the bank vouches with. */
    private static function proof(): string
    {
        return base64_encode(random_bytes(20));
    }

    /**
     * A message of the protocol, as text.
     *
     * @param  array<string, mixed>  $details
     * @param  array<string, string>  $more
     */
    private static function message(string $type, array $details, array $more): string
    {
        $all = $more + [
            'acsTransID' => $details['acs_transaction_id'] ?? null, 'dsTransID' => $details['ds_transaction_id'] ?? null, 'messageType' => $type, 'messageVersion' => self::VERSION,
            ...($type === 'ARes' ? ['acsReferenceNumber' => 'acs_test_reference_number', 'dsReferenceNumber' => 'ds_test_reference_number'] : []),
        ];
        ksort($all);

        return json_encode(['threeDSServerTransID' => $details['three_ds_server_transaction_id'] ?? null] + $all, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    private function find(string $id, RecordedRequest $request): Record
    {
        return $this->library->record(self::KIND, $id, $request->account()) ?? throw StripeError::noSuch(404, 'threedsecureauthentication', $id, 'authentication');
    }
}
