<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * A coupon in use: by a customer, a subscription, one of its items, an invoice or an invoice item.
 *
 * @internal
 *
 * @link https://docs.stripe.com/api/discounts/object
 */
final class Discount
{
    public readonly string $id;

    public ?int $end;

    public ?string $subscription = null;

    public ?string $subscriptionItem = null;

    public ?string $invoice = null;

    /** Only of a payment. Checked in Stripe test mode on 2026-12-29. */
    public ?string $checkoutSession = null;

    public ?string $invoiceItem = null;

    /** Whether Stripe has counted it. A preview uses discounts that nobody gets. */
    public bool $hasBegun = false;

    /** Whether an invoice has used it up, when it is for one invoice only. */
    public bool $isUsed = false;

    /** Whether a quote has already counted it as a use of its coupon. */
    public bool $isCounted = false;

    /** Whether the event about its promotion code does not say what changed. */
    public bool $isCountedSilently = false;

    public bool $isDeleted = false;

    public function __construct(
        public readonly Record $coupon,
        public readonly ?Record $code,
        public readonly string $customer,
        public readonly ?string $account,
        public readonly int $start,
        /** Checkout shows what somebody will get before they have it. */
        private readonly bool $isEstimate = false,
    ) {
        $this->id = Id::make($isEstimate ? 'di_estimated' : 'di');
        $this->end = $coupon->text('duration') === 'repeating' ? Price::monthsAfter($start, $coupon->number('duration_in_months')) : null;
    }

    public function estimated(): self
    {
        return new self($this->coupon, $this->code, $this->customer, $this->account, $this->start, isEstimate: true);
    }

    /** The same for the one who has bought something with it. */
    public function for(string $customer): self
    {
        return new self($this->coupon, $this->code, $customer, $this->account, Clock::now());
    }

    public function isOnce(): bool
    {
        return $this->coupon->text('duration') === 'once';
    }

    /**
     * @param  list<self>  $discounts
     * @return list<self> Those that are not for one invoice only.
     */
    public static function lasting(array $discounts): array
    {
        return array_values(array_filter($discounts, fn (self $discount): bool => ! $discount->isOnce()));
    }

    public function appliesAt(int $time): bool
    {
        return $this->end === null || $this->end > $time;
    }

    /** @link https://docs.stripe.com/api/coupons/object#coupon_object-applies_to */
    public function appliesTo(string $product): bool
    {
        $only = $this->coupon->map('applies_to')['products'] ?? [];

        return ! is_array($only) || $only === [] || in_array($product, $only, true);
    }

    /** What it takes off a sum, which is never more than that. */
    public function of(int $sum, string $currency): int
    {
        $percent = $this->coupon->values['percent_off'] ?? null;

        return is_numeric($percent) ? Rounding::nearest($sum * $percent / 100) : min($sum, self::amountOff($this->coupon, $currency) ?? 0);
    }

    /**
     * What it takes off a part of a price: its percentage of what is left of it, or that part of its own amount.
     *
     * @param  int  $left  What earlier discounts leave of the part.
     * @param  int  $off  What it takes off the whole price.
     */
    public function ofPart(int $left, int $off, int $part, int $whole): int
    {
        $percent = $this->coupon->values['percent_off'] ?? null;

        return is_numeric($percent) ? Rounding::nearest($left * $percent / 100) : Periods::share($off, $part, $whole);
    }

    /**
     * What a coupon takes off in one currency, or null when it is not for that currency.
     *
     * @link https://docs.stripe.com/api/coupons/object#coupon_object-currency_options
     */
    public static function amountOff(Record $coupon, string $currency): ?int
    {
        $option = $coupon->map('currency_options')[$currency] ?? null;
        $amount = is_array($option) ? $option['amount_off'] ?? null : null;

        return is_int($amount) ? $amount : ($coupon->text('currency') === $currency ? $coupon->number('amount_off') : null);
    }

    /** @return array<string, mixed> */
    public function toArray(ApiVersion $version): array
    {
        $discount = Specification::only('discount', [
            'id' => $this->id,
            'object' => 'discount',
            'checkout_session' => $this->checkoutSession,
            'customer' => $this->isEstimate ? null : $this->customer,
            'end' => $this->end,
            'invoice' => $this->invoice,
            'invoice_item' => $this->invoiceItem,
            'promotion_code' => $this->code?->id,
            'start' => $this->start,
            'subscription' => $this->subscription,
            'coupon' => $this->coupon->toArray($version),
            'customer_account' => null,
            'source' => ['coupon' => $this->coupon->id, 'type' => 'coupon'],
            'subscription_item' => $this->subscriptionItem,
        ], $version);

        // A deleted one says so in the place of its end.
        return $this->isDeleted
            ? array_combine(array_map(fn (string $name): string => $name === 'end' ? 'deleted' : $name, array_keys($discount)), array_replace($discount, ['end' => true]))
            : $discount;
    }
}
