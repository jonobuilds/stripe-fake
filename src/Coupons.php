<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;
use JonoBuilds\StripeFake\Exceptions\UnsupportedRequest;

/**
 * Coupons, promotion codes and tax rates. What they change on an invoice is in Discounts and Taxes.
 *
 * The rules were checked in Stripe test mode on 2026-12-28.
 *
 * @internal
 *
 * @link https://docs.stripe.com/api/coupons
 * @link https://docs.stripe.com/api/promotion_codes
 * @link https://docs.stripe.com/api/tax_rates
 */
final readonly class Coupons implements Endpoints
{
    private const LETTERS = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    public function __construct(private Library $library, private Events $events) {}

    /** @return array<string, Closure(RecordedRequest, ApiVersion, string, string): Response> */
    public function routes(): array
    {
        $all = ['created', 'updated', 'deleted'];

        return [
            ...(new Resource($this->library, $this->events, 'coupon', '/v1/coupons', null, 'coupon', $this->coupon(...), $this->changeCoupon(...), announced: $all))->routes(),
            ...(new Resource(
                $this->library, $this->events, 'promotion_code', '/v1/promotion_codes', 'promo', 'promotion_code', $this->code(...), $this->changeCode(...),
                filters: ['active' => 'active', 'code' => '', 'coupon' => '', 'customer' => 'customer'], announced: $all, isListed: $this->isListed(...),
            ))->routes(),
            ...(new Resource($this->library, $this->events, 'tax_rate', '/v1/tax_rates', 'txr', 'tax_rate', $this->taxRate(...), filters: ['active' => 'active', 'inclusive' => 'inclusive'], announced: $all))->routes(),
        ];
    }

    /**
     * @link https://docs.stripe.com/api/coupons/create
     *
     * @param  array<string, mixed>  $given
     * @return array<string, mixed>
     */
    private function coupon(array $given, RecordedRequest $request): array
    {
        $refuse = fn (string $message, ?string $param = null): StripeError => StripeError::refusedValue($message, $param);
        $percent = $given['percent_off'] ?? null;
        $amount = $given['amount_off'] ?? null;
        $duration = $given['duration'] ?? 'once';
        if (($percent === null) === ($amount === null)) {
            throw $refuse('A coupon needs either percent_off or amount_off.');
        }
        foreach (['amount_off' => $amount, 'max_redemptions' => $given['max_redemptions'] ?? null, 'duration_in_months' => $given['duration_in_months'] ?? null] as $name => $number) {
            if ($number !== null && $number < 1) {
                throw StripeError::notAnInteger($name);
            }
        }
        if ($percent !== null && isset($given['currency_options'])) {
            throw $refuse('A coupon with percent_off takes no currency_options.', 'currency_options');
        }
        if ($percent !== null && $percent > 100) {
            throw StripeError::notAnInteger('percent_off');
        }
        if ($percent !== null && $percent <= 0) {
            throw $refuse('percent_off must be more than 0.', 'percent_off');
        }
        if (is_numeric($percent)) {
            $given['percent_off'] = (float) $percent; // Stripe always sends a fraction, such as 25.0. Checked in test mode on 2026-12-28.
        }
        if ($amount !== null && ! isset($given['currency'])) {
            throw $refuse('A coupon with amount_off needs a currency.', 'currency');
        }
        if (($duration === 'repeating') !== isset($given['duration_in_months'])) {
            throw $refuse('Only a coupon with the duration repeating has duration_in_months, and it needs one.', 'duration');
        }
        if (is_string($given['name'] ?? null) && mb_strlen($given['name']) > 40) {
            throw $refuse('The name of a coupon has at most 40 characters.', 'name');
        }
        if (is_int($given['redeem_by'] ?? null) && $given['redeem_by'] <= Clock::now()) {
            throw $refuse('redeem_by must be in the future.', 'redeem_by');
        }
        $products = is_array($given['applies_to'] ?? null) && is_array($given['applies_to']['products'] ?? null) ? $given['applies_to']['products'] : [];
        foreach ($products as $place => $product) {
            if (is_string($product) && $this->library->find('product', $product, $request->account()) === null) {
                throw StripeError::noSuch(400, 'product', $product, "applies_to[products][{$place}]");
            }
        }
        $id = $given['id'] ?? null;
        if (is_string($id) && $this->library->record('coupon', $id, $request->account()) !== null) {
            throw StripeError::rule('Coupon already exists.', code: 'resource_already_exists');
        }
        if (is_string($given['currency'] ?? null)) {
            $given['currency'] = strtolower($given['currency']);
            $given['currency_options'] = CurrencyOptions::added($given, $given['currency'], [$given['currency'] => ['amount_off' => $amount]], 'currency_options', 'amount_off');
        }

        return $given + ['duration' => $duration, 'metadata' => [], 'times_redeemed' => 0, 'valid' => true];
    }

    /**
     * An update can only add currencies.
     *
     * @link https://docs.stripe.com/api/coupons/update
     *
     * @param  array<string, mixed>  $given
     * @return array<string, mixed>
     */
    private function changeCoupon(array $given, Record $coupon): array
    {
        if (isset($given['currency_options'])) {
            $known = array_filter(Library::named($coupon->map('currency_options')), is_array(...));
            $given['currency_options'] = CurrencyOptions::added($given, (string) $coupon->text('currency'), $known, 'currency_options', 'amount_off');
        }

        return Input::merge($coupon->values, $given);
    }

    /**
     * @link https://docs.stripe.com/api/promotion_codes/create
     *
     * @param  array<string, mixed>  $given
     * @return array<string, mixed>
     */
    private function code(array $given, RecordedRequest $request, ApiVersion $version): array
    {
        $isOlder = $version->isBefore(ApiVersion::September2025);
        $promotion = is_array($given['promotion'] ?? null) ? $given['promotion'] : [];
        $named = $isOlder ? $given['coupon'] ?? null : $promotion['coupon'] ?? throw StripeError::missingParameter('promotion[coupon]');
        $coupon = is_string($named) ? $this->library->record('coupon', $named, $request->account()) : null;
        if ($coupon === null) {
            throw StripeError::noSuch(400, 'coupon', is_string($named) ? $named : '', 'promotion[coupon]');
        }
        $customer = $given['customer'] ?? null;
        if (is_string($customer) && $this->library->find('customer', $customer, $request->account()) === null) {
            throw StripeError::noSuchCustomer($customer, 400, 'customer');
        }
        if (is_int($given['expires_at'] ?? null) && $given['expires_at'] <= Clock::now()) {
            throw StripeError::refusedValue('expires_at must be in the future.', 'expires_at');
        }
        $code = $given['code'] ?? null;
        if (! is_string($code)) {
            $code = implode('', array_map(fn (): string => self::LETTERS[random_int(0, 31)], range(1, 8)));
        }
        if (preg_match('/^[A-Za-z0-9-]+$/', $code) !== 1) {
            throw StripeError::refusedValue('A promotion code has only letters, numbers and dashes.', 'code');
        }
        $limits = is_array($given['restrictions'] ?? null) ? $given['restrictions'] : [];
        if (isset($limits['minimum_amount']) !== isset($limits['minimum_amount_currency'])) {
            throw StripeError::refusedValue('minimum_amount and minimum_amount_currency need each other.', isset($limits['minimum_amount']) ? 'minimum_amount_currency' : 'minimum_amount');
        }
        $minimum = $limits['minimum_amount_currency'] ?? null;
        if (isset($limits['currency_options']) && ! is_string($minimum)) {
            throw UnsupportedRequest::detail($request->method, $request->path, 'restrictions[currency_options] without a minimum_amount');
        }
        $options = is_string($minimum) ? CurrencyOptions::added($limits, $minimum, [$minimum => ['minimum_amount' => $limits['minimum_amount']]], 'restrictions[currency_options]', 'minimum_amount') : null;
        unset($limits['currency_options']);
        $this->refuseSecond($code, $request->account());

        return [
            'code' => $code,
            'coupon' => $coupon,
            'promotion' => ['coupon' => $coupon->id, 'type' => 'coupon'],
            'restrictions.currency_options' => $options,
            'restrictions' => $limits + ['first_time_transaction' => false, 'minimum_amount' => null, 'minimum_amount_currency' => null],
        ] + $given + ['active' => true, 'metadata' => [], 'times_redeemed' => 0];
    }

    /**
     * @link https://docs.stripe.com/api/promotion_codes/update
     *
     * @param  array<string, mixed>  $given
     * @return array<string, mixed>
     */
    private function changeCode(array $given, Record $code): array
    {
        if (($given['active'] ?? false) === true && ! $code->is('active')) {
            $this->refuseSecond((string) $code->text('code'), $code->account);
        }

        $limits = is_array($given['restrictions'] ?? null) ? $given['restrictions'] : [];
        if (isset($limits['currency_options'])) {
            $known = array_filter(Library::named($code->map('restrictions.currency_options')), is_array(...));
            $own = $code->map('restrictions')['minimum_amount_currency'] ?? null;
            $given['restrictions.currency_options'] = CurrencyOptions::added($limits, is_string($own) ? $own : '', $known, 'restrictions[currency_options]', 'minimum_amount');
        }
        unset($given['restrictions']);

        return Input::merge($code->values, $given);
    }

    /** "The combination of code and customer must be unique across active promotion codes", whatever the size of its letters. */
    private function refuseSecond(string $code, ?string $account): void
    {
        foreach ($this->library->records('promotion_code', $account) as $other) {
            if ($other->is('active') && strcasecmp((string) $other->text('code'), $code) === 0) {
                throw StripeError::rule('An active promotion code with this code already exists.');
            }
        }
    }

    /**
     * @param  array<string, mixed>  $code
     * @param  array<string, mixed>  $given
     */
    private function isListed(array $code, array $given): bool
    {
        $coupon = is_array($code['promotion'] ?? null) ? $code['promotion']['coupon'] : (is_array($code['coupon'] ?? null) ? $code['coupon']['id'] ?? null : null);

        return (! is_string($given['coupon'] ?? null) || $given['coupon'] === $coupon)
            && (! is_string($given['code'] ?? null) || strcasecmp($given['code'], is_string($code['code'] ?? null) ? $code['code'] : '') === 0);
    }

    /**
     * @link https://docs.stripe.com/api/tax_rates/create
     *
     * @param  array<string, mixed>  $given
     * @return array<string, mixed>
     */
    private function taxRate(array $given): array
    {
        $percentage = $given['percentage'] ?? 0;
        if (! is_numeric($percentage) || $percentage < 0 || $percentage > 100 || round((float) $percentage, 4) !== (float) $percentage) {
            throw StripeError::refusedValue('percentage must be from 0 to 100, with at most four decimal places.', 'percentage');
        }

        PlaceRules::ensureTaxState($given['country'] ?? null, $given['state'] ?? null);

        return ['percentage' => (float) $percentage] + $given + ['active' => true, 'effective_percentage' => (float) $percentage, 'metadata' => [], 'rate_type' => 'percentage'];
    }
}
