<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;
use JonoBuilds\StripeFake\Exceptions\StripeFakeException;

/**
 * Payments that were made without Stripe, which an application reports, and those that Stripe reports by itself: of a shared payment token, and
 * of an invoice that was paid outside Stripe. A record shows what its last attempt says.
 *
 * Checked in Stripe test mode on 2026-12-30.
 *
 * @internal
 *
 * @link https://docs.stripe.com/payments/payment-records
 */
final class PaymentRecords implements Endpoints
{
    public const RECORD = 'payment_record';

    public const ATTEMPT = 'payment_attempt_record';

    private const PATH = '/v1/payment_records';

    private const ATTEMPTS = '/v1/payment_attempt_records';

    private const ADDRESS = ['city', 'country', 'line1', 'line2', 'postal_code', 'state'];

    private const CONTACT = ['email', 'name', 'phone'];

    /** When each outcome happened. */
    private const OUTCOMES = ['guaranteed' => 'guaranteed_at', 'failed' => 'failed_at', 'canceled' => 'canceled_at'];

    /** What a record shows that is not the last attempt's. */
    private const OWN = ['payment_record' => 1];

    /** @var array<string, string> What the custom payment methods of the account are called, by ID. */
    private array $custom = [];

    public function __construct(private readonly Library $library, private readonly PaymentIntents $payments, private readonly Billing $billing) {}

    /** @return array<string, Closure(RecordedRequest, ApiVersion, string, string): Response> */
    public function routes(): array
    {
        $routes = [
            'GET '.self::PATH => $this->all(...),
            'GET '.self::PATH.'/{id}' => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => $this->retrieve($request, $version, $id, self::RECORD, self::PATH),
            'GET '.self::ATTEMPTS => $this->attempts(...),
            'GET '.self::ATTEMPTS.'/{id}' => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => $this->retrieve($request, $version, $id, self::ATTEMPT, self::ATTEMPTS),
            'POST '.self::PATH.'/report_payment' => $this->report(...),
            'POST '.self::PATH.'/{id}/report_payment_attempt' => $this->tryAgain(...),
            'POST '.self::PATH.'/{id}/report_payment_attempt_informational' => $this->inform(...),
            'POST '.self::PATH.'/{id}/report_refund' => $this->refund(...),
        ];
        foreach (self::OUTCOMES as $outcome => $moment) {
            $routes['POST '.self::PATH."/{id}/report_payment_attempt_{$outcome}"] = fn (RecordedRequest $request, ApiVersion $version, string $id): Response => $this->finish($request, $version, $id, $outcome, $moment);
        }

        return $routes;
    }

    /** A kind of payment that you made in the Dashboard, such as cheques. */
    public function name(string $id, string $name): void
    {
        if (! str_starts_with($id, 'cpmt_') || $name === '') {
            throw new StripeFakeException("The ID of a custom payment method starts with cpmt_, which '{$id}' does not, and it has a name.");
        }
        $this->custom[$id] = $name;
        $this->library->add(new Record(PaymentTypes::CUSTOM_KIND, $id, null, ['name' => $name]));
    }

    /** @return array<string, Record> By ID, oldest first. */
    public function records(?string $account): array
    {
        $all = $this->library->records(self::RECORD, $account);
        foreach ($this->payments->all($account) as $payment) {
            $attempts = $this->ofStripe($payment);
            if ($attempts !== []) {
                $all[(string) $payment->recordId] = $this->summary((string) $payment->recordId, $attempts);
            }
        }
        uasort($all, fn (Record $one, Record $other): int => $one->created <=> $other->created);

        return $all;
    }

    /** @return array<string, Record> By ID, oldest first. */
    public function allAttempts(?string $account): array
    {
        $all = $this->library->records(self::ATTEMPT, $account);
        foreach ($this->payments->all($account) as $payment) {
            $all += $this->ofStripe($payment);
        }
        uasort($all, fn (Record $one, Record $other): int => $one->created <=> $other->created);

        return $all;
    }

    /** The money for an invoice that was paid without Stripe. */
    public function outOfBand(Invoice $invoice, int $amount): Record
    {
        $customer = $invoice->customer;
        $record = $this->begin($invoice->account, [
            'customer_details' => ['customer' => $customer->id, 'email' => $customer->email, 'name' => $customer->name, 'phone' => $customer->phone],
            'description' => "Out of band payment for invoice {$invoice->number}",
            'payment_method_details' => ['billing_details' => null, 'custom' => ['display_name' => 'Paid out of band', 'type' => null], 'payment_method' => null, 'type' => 'custom'],
            'processor_details' => ['custom' => ['payment_reference' => "Out of band payment for {$invoice->id}"], 'type' => 'custom'],
            '_requested' => $amount,
            '_currency' => $invoice->currency,
            '_initiated' => Clock::now(),
            '_state' => 'guaranteed',
            '_at' => Clock::now(),
        ]);

        return $record;
    }

    /** What one of its refunds gave back, by the reference that the application chose. Null when there is none. */
    public static function refunded(Record $record, string $reference): ?int
    {
        $amount = $record->map('_refunds')["r:{$reference}"] ?? null;

        return is_int($amount) ? $amount : null;
    }

    private function all(RecordedRequest $request, ApiVersion $version): Response
    {
        $given = self::read($request, $version, 'GET '.self::PATH);
        $after = is_int($given['created_after'] ?? null) ? $given['created_after'] : null;
        $before = is_int($given['created_before'] ?? null) ? $given['created_before'] : null;

        return Page::inOrder(
            array_reverse($this->records($request->account())),
            fn (Record $record): bool => ($after === null || $record->created >= $after) && ($before === null || $record->created < $before),
            fn (Record $record): array => $record->toArray($version),
            Parameters::ofPage($request), $request->path,
            fn (string $id, string $name): StripeError => StripeError::noSuch(404, 'payment record', $id, $name),
        );
    }

    private function attempts(RecordedRequest $request, ApiVersion $version): Response
    {
        $given = self::read($request, $version, 'GET '.self::ATTEMPTS);
        $record = $given['payment_record'] ?? null;
        $of = is_string($record) ? $record : throw StripeError::missingParameter('payment_record');
        if (! isset($this->records($request->account())[$of])) {
            throw StripeError::noSuch(404, 'payment record', $of, null);
        }

        return Page::inOrder(
            array_reverse(array_filter($this->allAttempts($request->account()), fn (Record $attempt): bool => $attempt->text('payment_record') === $of)),
            fn (): bool => true,
            fn (Record $attempt): array => $attempt->toArray($version),
            Parameters::ofPage($request), $request->path,
            fn (string $id, string $name): StripeError => StripeError::noSuch(404, 'payment attempt record', $id, $name),
        );
    }

    private function retrieve(RecordedRequest $request, ApiVersion $version, string $id, string $kind, string $path): Response
    {
        self::read($request, $version, "GET {$path}/{id}");
        $found = $this->library->find($kind, $id, $request->account()) ?? throw StripeError::noSuch(404, str_replace('_', ' ', $kind), $id, null);

        return new Response(200, Library::show($found, $version));
    }

    /** @link https://docs.stripe.com/api/payment-record/report-payment */
    private function report(RecordedRequest $request, ApiVersion $version): Response
    {
        $given = self::read($request, $version, 'POST '.self::PATH.'/report_payment');
        $amount = self::object($given, 'amount_requested');
        $value = self::amount($amount, 'amount_requested');
        $currency = strtolower(is_string($amount['currency'] ?? null) ? $amount['currency'] : '');
        if (! ChargeLimits::isCurrency($currency)) {
            throw StripeError::refusedValue("'{$currency}' is not a currency that Stripe knows.", 'amount_requested[currency]');
        }
        if (! isset($given['processor_details'])) {
            throw StripeError::missingParameter('processor_details');
        }
        $reference = self::object(self::object($given, 'processor_details'), 'custom')['payment_reference'] ?? throw StripeError::missingParameter('processor_details[custom]');
        $initiated = is_int($given['initiated_at'] ?? null) ? $given['initiated_at'] : 0;
        $outcome = self::outcome($given, $initiated);
        if ($initiated > Clock::now() && $outcome['_state'] === 'open') {
            throw StripeError::refusedValue('The payment cannot begin in the future.', 'initiated_at');
        }

        $record = $this->begin($request->account(), [
            'customer_details' => $this->customer($given, $request->account()),
            'customer_presence' => $given['customer_presence'] ?? null,
            'description' => $given['description'] ?? null,
            'metadata' => self::metadata([], $given),
            'payment_method_details' => $this->method($given, $request->account()),
            'processor_details' => ['custom' => ['payment_reference' => $reference], 'type' => 'custom'],
            'shipping_details' => self::shipping($given),
            '_requested' => $value,
            '_currency' => $currency,
            '_initiated' => $initiated,
            ...$outcome,
        ]);
        // One that is canceled later takes another attempt. Checked in Stripe test mode on 2026-12-30.
        $record->values['_isOver'] = $outcome['_state'] === 'canceled';

        return new Response(200, $record->toArray($version));
    }

    /** @link https://docs.stripe.com/api/payment-record/report-payment-attempt */
    private function tryAgain(RecordedRequest $request, ApiVersion $version, string $id): Response
    {
        $given = self::read($request, $version, 'POST '.self::PATH.'/{id}/report_payment_attempt');
        $record = $this->find($id, $request);
        $before = $this->last($record);
        if ($record->is('_isOver')) {
            throw StripeError::rule('The payment was canceled from the start, so it takes no new attempt.');
        }
        if ($before->text('_state') === 'guaranteed') {
            throw StripeError::rule('The money for this payment is guaranteed, so it takes no new attempt.');
        }
        $initiated = is_int($given['initiated_at'] ?? null) ? $given['initiated_at'] : 0;
        $changed = array_filter([
            'description' => $given['description'] ?? null,
            'metadata' => isset($given['metadata']) ? self::metadata([], $given) : null,
            'payment_method_details' => isset($given['payment_method_details']) ? $this->method($given, $request->account()) : null,
            'shipping_details' => self::shipping($given),
        ], fn (mixed $value): bool => $value !== null);
        $this->attempt($record, ['_initiated' => $initiated, ...self::outcome($given, $initiated), ...$changed] + $before->values);
        $this->billing->recordChanged($record);

        return new Response(200, $record->toArray($version));
    }

    /** @param  'canceled'|'failed'|'guaranteed'  $outcome */
    private function finish(RecordedRequest $request, ApiVersion $version, string $id, string $outcome, string $moment): Response
    {
        $given = self::read($request, $version, 'POST '.self::PATH."/{id}/report_payment_attempt_{$outcome}");
        $record = $this->find($id, $request);
        $attempt = $this->last($record);
        $state = $attempt->text('_state');
        if ($state !== 'open') {
            throw StripeError::rule("The last attempt of this payment is {$state} already.");
        }
        $at = is_int($given[$moment] ?? null) ? $given[$moment] : 0;
        if ($at < $attempt->number('_initiated')) {
            throw StripeError::refusedValue("{$moment} is before the attempt began.", $moment);
        }
        $this->change($record, $attempt, ['_state' => $outcome, '_at' => $at, 'metadata' => self::metadata($attempt->map('metadata'), $given)]);
        $this->billing->recordChanged($record);

        return new Response(200, $record->toArray($version));
    }

    /** @link https://docs.stripe.com/api/payment-record/report-payment-attempt-informational */
    private function inform(RecordedRequest $request, ApiVersion $version, string $id): Response
    {
        $given = self::read($request, $version, 'POST '.self::PATH.'/{id}/report_payment_attempt_informational');
        $record = $this->find($id, $request);
        $attempt = $this->last($record);
        $values = ['metadata' => self::metadata($attempt->map('metadata'), $given)];
        if (array_key_exists('description', $given)) {
            $values['description'] = $given['description'];
        }
        if (array_key_exists('shipping_details', $given)) {
            $values['shipping_details'] = self::shipping($given) ?? ['address' => null, 'name' => null, 'phone' => null];
        }
        if (isset($given['customer_details'])) {
            if (is_array($attempt->values['customer_details'] ?? null)) {
                throw StripeError::rule('This payment says who the customer is already.');
            }
            $values['customer_details'] = $this->customer($given, $request->account());
        }
        $this->change($record, $attempt, $values);

        return new Response(200, $record->toArray($version));
    }

    /** @link https://docs.stripe.com/api/payment-record/report-refund */
    private function refund(RecordedRequest $request, ApiVersion $version, string $id): Response
    {
        $given = self::read($request, $version, 'POST '.self::PATH.'/{id}/report_refund');
        $record = $this->find($id, $request);
        $attempt = $this->last($record);
        $at = self::object($given, 'refunded')['refunded_at'] ?? throw StripeError::missingParameter('refunded');
        $reference = self::object(self::object($given, 'processor_details'), 'custom')['refund_reference'] ?? throw StripeError::missingParameter('processor_details[custom]');
        $left = ($attempt->text('_state') === 'guaranteed' ? $attempt->number('_requested') : 0) - $attempt->number('_refunded');
        $amount = isset($given['amount']) ? self::object($given, 'amount') : null;
        $value = $amount === null ? $left : self::amount($amount, 'amount');
        if ($amount !== null && strtolower(is_string($amount['currency'] ?? null) ? $amount['currency'] : '') !== $attempt->text('_currency')) {
            throw StripeError::rule("The payment is in {$attempt->text('_currency')}, so the refund is too.");
        }
        if ($value > $left || $left === 0) {
            throw StripeError::rule("Only {$left} of this payment can still be refunded.");
        }
        if (($given['initiated_at'] ?? $at) < $attempt->number('_initiated')) {
            throw StripeError::refusedValue('The refund is from before the payment began.', 'refund_initiated_at');
        }
        $refunds = $attempt->map('_refunds');
        $name = 'r:'.(is_string($reference) ? $reference : '');
        if (isset($refunds[$name])) {
            throw StripeError::rule('This payment has a refund with that refund_reference already.');
        }
        $this->change($record, $attempt, [
            '_refunded' => $attempt->number('_refunded') + $value,
            '_refunds' => [...$refunds, $name => $value],
            '_occurred' => $at,
            'metadata' => self::metadata($attempt->map('metadata'), $given),
        ]);

        return new Response(200, $record->toArray($version));
    }

    /**
     * Every version that has payment records takes what came later too, such as the list and the outcome canceled. Checked in Stripe test mode
     * on 2026-12-30.
     *
     * @return array<string, mixed>
     */
    private static function read(RecordedRequest $request, ApiVersion $version, string $endpoint): array
    {
        return Input::read($request, Specification::parameters('POST '.self::PATH.'/report_payment', $version) === null ? $version : ApiVersion::newest(), $endpoint);
    }

    /** @param  array<string, mixed>  $values */
    private function begin(?string $account, array $values): Record
    {
        $record = $this->library->add(new Record(self::RECORD, Id::make('pr_test'), $account));
        $this->attempt($record, $values);

        return $record;
    }

    /** @param  array<string, mixed>  $values */
    private function attempt(Record $record, array $values): void
    {
        $attempt = $this->library->add(new Record(self::ATTEMPT, Id::make('par_test'), $record->account, ['payment_record' => $record->id, 'reported_by' => 'self']));
        $record->values['latest_payment_attempt_record'] = $attempt->id;
        $this->change($record, $attempt, $values);
    }

    /** @param  array<string, mixed>  $values */
    private function change(Record $record, Record $attempt, array $values): void
    {
        $values += ['_updated' => Clock::now()] + $attempt->values;
        $attempt->values = $values;
        $requested = $attempt->number('_requested');
        $amounts = match ($attempt->text('_state')) {
            'guaranteed' => ['amount' => $requested, 'amount_authorized' => $requested, 'amount_guaranteed' => $requested, 'amount_refunded' => $attempt->number('_refunded')],
            'failed' => ['amount' => $requested, 'amount_failed' => $requested],
            'canceled' => ['amount_canceled' => $requested],
            default => ['amount' => $requested],
        };
        $attempt->values = self::amounts(['amount_requested' => $requested] + $amounts, (string) $attempt->text('_currency')) + $values;
        $record->values = array_diff_key($attempt->values, self::OWN) + ['latest_payment_attempt_record' => $attempt->id, '_isOver' => $record->is('_isOver')];
    }

    /**
     * @param  array<string, int>  $amounts
     * @return array<string, array{currency: string, value: int}>
     */
    private static function amounts(array $amounts, string $currency): array
    {
        $all = [];
        foreach (['amount', 'amount_authorized', 'amount_canceled', 'amount_failed', 'amount_guaranteed', 'amount_refunded', 'amount_requested'] as $name) {
            $all[$name] = ['currency' => $currency, 'value' => $amounts[$name] ?? 0];
        }

        return $all;
    }

    private function last(Record $record): Record
    {
        return $this->library->record(self::ATTEMPT, (string) $record->text('latest_payment_attempt_record'), $record->account) ?? throw StripeError::rule('Stripe reports this payment by itself, so nobody else can.');
    }

    private function find(string $id, RecordedRequest $request): Record
    {
        $record = $this->library->find(self::RECORD, $id, $request->account());

        return $record instanceof Record ? $record : throw StripeError::noSuch(404, 'payment record', $id, 'id');
    }

    /**
     * @param  array<string, mixed>  $given
     * @return array<string, mixed>
     */
    private static function outcome(array $given, int $initiated): array
    {
        $outcome = is_string($given['outcome'] ?? null) ? $given['outcome'] : null;
        $details = array_intersect_key($given, self::OUTCOMES);
        if ($outcome === null && $details !== []) {
            throw StripeError::missingParameter('outcome');
        }
        if ($outcome === null) {
            return ['_state' => 'open', '_at' => null, '_refunded' => 0, '_refunds' => []];
        }
        if (count($details) > 1) {
            throw StripeError::refusedValue('A payment has one outcome.', 'outcome');
        }
        if ($details !== [] && ! isset($details[$outcome])) {
            $other = (string) array_key_first($details);

            throw StripeError::refusedValue("{$other} does not go with the outcome {$outcome}.", $other);
        }
        $moment = self::OUTCOMES[$outcome] ?? '';
        $at = self::object($given, $outcome)[$moment] ?? throw StripeError::missingParameter($outcome);
        if ($at < $initiated) {
            throw StripeError::refusedValue("{$moment} is before the attempt began.", $moment);
        }

        return ['_state' => $outcome, '_at' => $at, '_refunded' => 0, '_refunds' => []];
    }

    /**
     * @param  array<array-key, mixed>  $amount
     */
    private static function amount(array $amount, string $name): int
    {
        $value = $amount['value'] ?? null;

        return is_int($value) && $value > 0 ? $value : throw StripeError::notAnInteger("{$name}[value]");
    }

    /**
     * @param  array<array-key, mixed>  $given
     * @return array<array-key, mixed>
     */
    private static function object(array $given, string $name): array
    {
        return is_array($given[$name] ?? null) ? $given[$name] : [];
    }

    /**
     * @param  array<array-key, mixed>  $old
     * @param  array<string, mixed>  $given
     * @return array<array-key, mixed>
     */
    private static function metadata(array $old, array $given): array
    {
        return ! array_key_exists('metadata', $given) ? $old : Metadata::merge($old, is_array($given['metadata']) ? $given['metadata'] : '');
    }

    /**
     * @param  array<string, mixed>  $given
     * @return array<string, mixed>|null
     */
    private function customer(array $given, ?string $account): ?array
    {
        if (! isset($given['customer_details'])) {
            return null;
        }
        $details = self::object($given, 'customer_details');
        $id = is_string($details['customer'] ?? null) ? $details['customer'] : null;
        if ($id === null) {
            self::ensureContact($details, 'customer_details');

            return array_replace(['customer' => null] + array_fill_keys(self::CONTACT, null), array_intersect_key($details, array_flip(self::CONTACT)));
        }
        if (count($details) > 1) {
            throw StripeError::refusedValue('customer_details takes a customer or the details of one, and not both.', 'customer_details[customer]');
        }
        $customer = $this->library->find('customer', $id, $account);
        if (! $customer instanceof Customer) {
            throw StripeError::noSuch(400, 'customer', $id, 'customer_details[customer]');
        }

        return ['customer' => $id, 'email' => $customer->email, 'name' => $customer->name, 'phone' => $customer->phone];
    }

    /** @param  array<array-key, mixed>  $details */
    private static function ensureContact(array $details, string $name): void
    {
        $email = $details['email'] ?? null;
        if (is_string($email) && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw StripeError::invalidEmail($email, "{$name}[email]");
        }
        $phone = $details['phone'] ?? null;
        if (is_string($phone) && preg_match('/^\+[1-9][0-9 ()-]{6,18}$/D', $phone) !== 1) {
            throw StripeError::refusedValue('Write the phone number with its country, such as +447700900123.', "{$name}[phone]");
        }
    }

    /**
     * @param  array<string, mixed>  $given
     * @return array<string, mixed>
     */
    private function method(array $given, ?string $account): array
    {
        $details = self::object($given, 'payment_method_details');
        $id = is_string($details['payment_method'] ?? null) ? $details['payment_method'] : null;
        if (($id === null) === ! isset($details['type'])) {
            throw StripeError::refusedValue('payment_method_details takes a payment_method or a type.', 'payment_method_details[payment_method]');
        }
        if ($id !== null) {
            if ($this->library->find('payment_method', $id, $account) === null) {
                throw StripeError::noSuch(400, 'payment method', $id, 'payment_method_details[payment_method]');
            }

            throw StripeError::refusedValue('A payment record only takes a custom payment method.', 'payment_method_details[payment_method]');
        }
        if (! isset($details['custom'])) {
            throw StripeError::missingParameter('payment_method_details[custom]');
        }
        $custom = self::object($details, 'custom');
        $type = is_string($custom['type'] ?? null) ? $custom['type'] : null;
        if (($type === null) === ! isset($custom['display_name'])) {
            throw StripeError::refusedValue('A custom payment method takes a display_name or a type.', 'payment_method_details[custom][display_name]');
        }
        if ($type !== null && ! isset($this->custom[$type])) {
            throw StripeError::noSuch(400, 'custom payment method type', $type, 'payment_method_details[custom][type]');
        }
        $billing = null;
        if (isset($details['billing_details'])) {
            $given = self::object($details, 'billing_details');
            self::ensureContact($given, 'payment_method_details[billing_details]');
            $billing = ['address' => self::address($given, 'payment_method_details[billing_details]')] + array_replace(array_fill_keys(self::CONTACT, null), array_intersect_key($given, array_flip(self::CONTACT)));
        }

        return [
            'billing_details' => $billing,
            'custom' => $type === null ? ['display_name' => $custom['display_name'], 'type' => 'custom'] : ['display_name' => $this->custom[$type], 'type' => $type],
            'payment_method' => null,
            'type' => 'custom',
        ];
    }

    /**
     * @param  array<string, mixed>  $given
     * @return array<string, mixed>|null
     */
    private static function shipping(array $given): ?array
    {
        if (! isset($given['shipping_details'])) {
            return null;
        }
        $details = self::object($given, 'shipping_details');

        return ['address' => self::address($details, 'shipping_details'), 'name' => $details['name'] ?? null, 'phone' => $details['phone'] ?? null];
    }

    /**
     * @param  array<array-key, mixed>  $given
     * @return array<string, mixed>|null
     */
    private static function address(array $given, string $name): ?array
    {
        if (! isset($given['address'])) {
            return null;
        }
        $address = self::object($given, 'address');
        $country = $address['country'] ?? null;
        if (is_string($country) && ! CountrySpecs::isCountry($country)) {
            throw StripeError::refusedValue("'{$country}' is not the code of a country.", "{$name}[address][country]");
        }

        return array_replace(array_fill_keys(self::ADDRESS, null), array_intersect_key($address, array_flip(self::ADDRESS)));
    }

    /**
     * What Stripe reports about a payment with a shared payment token: an attempt for every time that the card was asked.
     *
     * @return array<string, Record> By ID, oldest first.
     */
    private function ofStripe(PaymentIntent $payment): array
    {
        if ($payment->recordId === null) {
            return [];
        }
        $attempts = array_values($payment->charges);
        $isWaiting = in_array($payment->status, ['requires_action', 'requires_confirmation'], true) || ($payment->status === 'canceled' && $attempts === []);
        $records = [];
        foreach ([...$attempts, ...($isWaiting ? [null] : [])] as $place => $charge) {
            $id = 'par_test_'.substr(hash('sha256', "{$payment->id}:{$place}"), 0, 24);
            $records[$id] = new Record(self::ATTEMPT, $id, $payment->account, [
                ...self::amounts(self::amountsOf($payment, $charge), $payment->currency),
                'customer_details' => $this->customerOf($payment),
                'customer_presence' => $payment->isUnattended ? 'off_session' : null,
                'description' => $payment->description,
                'metadata' => $payment->metadata,
                'payment_method_details' => $this->cardOf($payment, $charge),
                'payment_record' => $payment->recordId,
                'processor_details' => ['type' => 'stripe'],
                'reported_by' => 'stripe',
                'shipping_details' => $payment->shipping === null ? null : array_intersect_key($payment->shipping, ['address' => 1, 'name' => 1, 'phone' => 1]),
                '_charge' => $charge?->id,
                '_payment' => $payment->id,
                '_token' => $payment->sharedToken?->id,
            ], $charge->created ?? $payment->created);
        }

        return $records;
    }

    /** @return array<string, int> */
    private static function amountsOf(PaymentIntent $payment, ?Charge $charge): array
    {
        $amount = $charge?->amount() ?? $payment->amount;
        $isLast = $charge === null || $charge === $payment->latestCharge;
        $taken = $payment->amountReceived;

        return ['amount_requested' => $amount] + match (true) {
            $charge === null => $payment->status === 'canceled' ? ['amount_canceled' => $amount] : ['amount' => $amount],
            $charge->hasFailed() || ! $isLast => ['amount' => $amount, 'amount_failed' => $amount],
            $payment->status === 'canceled' => ['amount_authorized' => $amount, 'amount_canceled' => $amount],
            $payment->status === 'requires_capture' => ['amount' => $amount, 'amount_authorized' => $amount],
            default => ['amount' => $taken, 'amount_authorized' => $amount, 'amount_canceled' => max(0, $amount - $taken), 'amount_guaranteed' => $taken, 'amount_refunded' => $charge->amountRefunded()],
        };
    }

    /** @return array<string, mixed>|null */
    private function customerOf(PaymentIntent $payment): ?array
    {
        $customer = $payment->customer === null ? null : $this->library->find('customer', $payment->customer, $payment->account);

        return $customer instanceof Customer ? ['customer' => $customer->id, 'email' => $customer->email, 'name' => $customer->name, 'phone' => $customer->phone] : null;
    }

    /** @return array<string, mixed>|null */
    private function cardOf(PaymentIntent $payment, ?Charge $charge): ?array
    {
        $method = $charge?->method() ?? $this->library->find('payment_method', (string) $payment->paymentMethod, $payment->account);
        if (! $method instanceof PaymentMethod) {
            return null;
        }
        $version = ApiVersion::newest();
        $card = $method->toArray($version)['card'] ?? [];
        $card = is_array($card) ? $card : [];
        $details = $charge?->toArray($version)['payment_method_details'] ?? [];
        $charged = is_array($details) && is_array($details['card'] ?? null) ? $details['card'] : [];
        $checks = is_array($charged['checks'] ?? null) ? $charged['checks'] : [];
        $billing = $method->billingDetails->toArray($version);

        return [
            'billing_details' => array_intersect_key($billing, ['address' => 1, 'email' => 1, 'name' => 1, 'phone' => 1]),
            'card' => [
                'authorization_code' => $charged['authorization_code'] ?? null,
                'brand' => $card['brand'] ?? null,
                ...($charge?->hasFailed() === false && $payment->captureFor(PaymentTypes::CARD) === 'manual' ? ['capture_before' => $charge->capturesBefore()] : []),
                'checks' => $charge === null ? null : $checks + ['address_line1_check' => null, 'address_postal_code_check' => null, 'cvc_check' => null],
                'country' => $card['country'] ?? null,
                'exp_month' => $card['exp_month'] ?? null,
                'exp_year' => $card['exp_year'] ?? null,
                'fingerprint' => $card['fingerprint'] ?? null,
                'funding' => $card['funding'] ?? null,
                'installments' => null,
                'last4' => $card['last4'] ?? null,
                'network' => $charge === null ? null : $charged['network'] ?? $card['brand'] ?? null,
                'network_advice_code' => $charged['network_advice_code'] ?? null,
                'network_decline_code' => $charge?->hasFailed() === true ? $charged['network_decline_code'] ?? '01' : null,
                'network_token' => $charge === null ? null : ['used' => false],
                'network_transaction_id' => $charged['network_transaction_id'] ?? null,
                'stored_credential_usage' => null,
                'three_d_secure' => null,
                'wallet' => null,
            ],
            'payment_method' => $method->id,
            'type' => 'card',
        ];
    }

    /** @param  non-empty-array<string, Record>  $attempts */
    private function summary(string $id, array $attempts): Record
    {
        $last = $attempts[array_key_last($attempts)];

        return new Record(self::RECORD, $id, $last->account, array_diff_key($last->values, self::OWN) + ['latest_payment_attempt_record' => $last->id], $attempts[array_key_first($attempts)]->created);
    }
}
