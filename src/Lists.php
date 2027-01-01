<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;

/**
 * The lists that show what there is, the newest first, and take filters for that.
 *
 * @internal
 *
 * @link https://docs.stripe.com/api/pagination
 */
final readonly class Lists implements Endpoints
{
    /** What each list contains, and which field each filter looks at. */
    private const LISTS = [
        '/v1/balance_transactions' => ['balance_transaction', ['currency' => 'currency', 'payout' => '', 'source' => 'source', 'type' => 'type']],
        '/v1/charges' => ['charge', ['customer' => 'customer', 'payment_intent' => 'payment_intent', 'transfer_group' => 'transfer_group']],
        '/v1/customers' => ['customer', ['email' => 'email', 'test_clock' => 'test_clock']],
        '/v1/invoice_payments' => ['invoice_payment', ['invoice' => 'invoice', 'status' => 'status', 'payment' => 'payment']],
        '/v1/payment_intents' => ['payment_intent', ['customer' => 'customer']],
        '/v1/refunds' => ['refund', ['charge' => 'charge', 'payment_intent' => 'payment_intent']],
        '/v1/setup_attempts' => ['setup_attempt', ['setup_intent' => 'setup_intent']],
        '/v1/setup_intents' => ['setup_intent', ['attach_to_self' => '', 'customer' => 'customer', 'payment_method' => 'payment_method']],
    ];

    /** Filters that name another object, which has to exist. The status of the error. Checked in Stripe test mode on 2026-12-28. */
    private const NAMES = ['charge' => 400, 'customer' => 400, 'payment_intent' => 404, 'setup_intent' => 400];

    /** Where such an object need not exist, and the list is empty then. Checked in Stripe test mode on 2027-01-01. */
    private const UNCHECKED = ['charge' => ['payment_intent'], 'checkout.session' => ['payment_intent'], 'dispute' => ['charge']];

    /** The same for the lists of Issuing. Checked in Stripe test mode on 2027-01-01. */
    private const ISSUED = ['card' => 'issuing card', 'cardholder' => 'issuing cardholder', 'personalization_design' => 'issuing personalization design', 'transaction' => 'issuing transaction'];

    /** Filters that are a time or a range of times. */
    private const TIMES = ['arrival_date', 'canceled_at', 'completed_at', 'created', 'due_date', 'effective_at'];

    public function __construct(private Library $library) {}

    /** @return array<string, Closure(RecordedRequest, ApiVersion, string, string): Response> */
    public function routes(): array
    {
        $routes = [];
        foreach (self::LISTS as $path => [$kind, $filters]) {
            $routes["GET {$path}"] = fn (RecordedRequest $request, ApiVersion $version): Response => $this->list(
                $request, $version, "GET {$path}", $kind, $filters,
                // Only the filter knows which payout has the money of a transaction.
                fn (array $object, array $given): bool => (! isset($given['payout']) || $this->library->record($kind, is_string($object['id']) ? $object['id'] : '', $request->account())?->text('payout') === $given['payout'])
                    && (! isset($given['attach_to_self']) || ($object['attach_to_self'] ?? false) === $given['attach_to_self']),
            );
        }
        $routes['GET /v1/charges/{id}/refunds'] = fn (RecordedRequest $request, ApiVersion $version, string $id): Response => $this->list(
            $request, $version, 'GET /v1/charges/{id}/refunds', 'refund', [], fn (array $refund): bool => $refund['charge'] === $id,
        );

        return $routes;
    }

    /**
     * @param  array<string, string>  $filters  The field that each parameter looks at. Empty when $isWanted looks at it.
     * @param  (Closure(array<string, mixed>, array<string, mixed>): bool)|null  $isWanted  Given the object, and the parameters.
     * @param  (Closure(array<string, mixed>, array<string, mixed>): mixed)|null  $order  The time by which the list is in order, when that is not the one at which the objects were made.
     * @param  string|null  $owner  The connected account that has them, when the path names it.
     */
    public function list(RecordedRequest $request, ApiVersion $version, string $endpoint, string $kind, array $filters, ?Closure $isWanted = null, ?string $owner = null, ?Closure $order = null): Response
    {
        $given = Input::read($request, $version, $endpoint);
        $all = [];
        foreach (array_reverse($this->library->all($kind, $owner ?? $request->account())) as $id => $object) {
            if (! $object instanceof Record || (! $object->is('_isByStripe') && ! $object->is(TaxRates::OF_LINES))) { // Like the tax rates of automatic tax.
                $all[$id] = (object) Library::show($object, $version);
            }
        }
        foreach ($given as $name => $value) {
            if (! isset($filters[$name]) && ! in_array($name, [...Page::PARAMETERS, 'created'], true)) {
                throw Exceptions\UnsupportedRequest::detail($request->method, $request->path, "the {$name} parameter");
            }
            if ($name === 'payment_link' && is_string($value) && $this->library->record($name, $value, $request->account()) === null) {
                throw StripeError::noSuch(400, 'payment link', $value, $name);
            }
            if (str_starts_with($kind, 'issuing.') && isset(self::ISSUED[$name]) && is_string($value) && $this->library->record("issuing.{$name}", $value, $request->account()) === null) {
                throw StripeError::noSuch(400, self::ISSUED[$name], $value, $name);
            }
            if (isset(self::NAMES[$name]) && is_string($value) && $this->library->find($name, $value, $request->account()) === null && ! in_array($name, self::UNCHECKED[$kind] ?? [], true)) {
                throw StripeError::noSuch(self::NAMES[$name], $name, $value, $name);
            }
        }

        foreach (self::TIMES as $name) {
            self::range(Parameters::ofPage($request), $name);
        }
        if ($order !== null) {
            $time = fn (object $shown): mixed => $order(Library::named((array) $shown), $given);
            uasort($all, fn (object $one, object $other): int => $time($other) <=> $time($one)); // Keeps the newest first where the time is the same.
        }

        return Page::inOrder(
            $all,
            function (object $shown) use ($given, $filters, $isWanted, $kind): bool {
                $object = Library::named((array) $shown);
                foreach (array_filter(array_intersect_key($filters, $given)) as $name => $field) {
                    if (! self::matches($given[$name], $object[$field] ?? null)) {
                        return false;
                    }
                }

                // Those of a test clock are only listed for that or for their customer. Checked in Stripe test mode on 2026-12-30.
                if (in_array($kind, ['customer', 'subscription_schedule'], true) && isset($object['test_clock']) && ! isset($given['test_clock']) && ! isset($given['customer'])) {
                    return false;
                }

                return ! isset($object['deleted']) && self::isWithin($given['created'] ?? null, $object['created'] ?? null) && ($isWanted === null || $isWanted($object, $given));
            },
            fn (object $shown): array => Library::named((array) $shown),
            Parameters::ofPage($request),
            $request->path,
            fn (string $id, string $name): StripeError => StripeError::noSuch(400, str_replace(['issuing.', '_'], ['issuing ', str_starts_with($kind, 'issuing.') ? ' ' : '_'], $kind), $id, $name),
        );
    }

    public static function matches(mixed $wanted, mixed $value): bool
    {
        if (is_array($wanted) && is_array($value)) {
            foreach ($wanted as $name => $entry) {
                if (! self::matches($entry, $value[$name] ?? null)) {
                    return false;
                }
            }

            return true;
        }

        return $wanted === $value;
    }

    /**
     * A filter for a time: one, or a range. Checked in Stripe test mode on 2026-12-30.
     *
     * @return array<string, int>|int|null
     */
    public static function range(Parameters $params, string $name): array|int|null
    {
        if (! $params->has($name)) {
            return null;
        }
        $read = fn (mixed $value, string $param): int => is_string($value) && preg_match('/^-?[0-9]{1,12}$/', $value) === 1 ? (int) $value : throw StripeError::notAnInteger($param, is_string($value) ? $value : null);
        if ($params->isPlain($name)) {
            return $read($params->string($name), "{$params->name($name)}[eq]");
        }
        $given = $params->nested($name, null);
        $given->ensureOnly(['gt', 'gte', 'lt', 'lte']);
        $range = [];
        foreach ($params->map($name) as $limit => $value) {
            $range[(string) $limit] = $read($value, $given->name((string) $limit));
        }

        return $range;
    }

    /** @param  mixed  $range  A time, or gt, gte, lt and lte. */
    public static function isWithin(mixed $range, mixed $time): bool
    {
        if ($range === null || ! is_int($time)) {
            return true;
        }
        if (! is_array($range)) {
            return is_numeric($range) && (int) $range === $time;
        }
        foreach ($range as $name => $limit) {
            $limit = is_numeric($limit) ? (int) $limit : 0;
            $isIn = match ($name) {
                'gt' => $time > $limit,
                'gte' => $time >= $limit,
                'lt' => $time < $limit,
                default => $time <= $limit,
            };
            if (! $isIn) {
                return false;
            }
        }

        return true;
    }
}
