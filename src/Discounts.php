<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * Gives coupons and promotion codes to customers, subscriptions and invoices, and takes them away again.
 *
 * The rules and the events were checked in Stripe test mode on 2026-12-28.
 *
 * @internal
 *
 * @link https://docs.stripe.com/billing/subscriptions/coupons
 */
final class Discounts
{
    /** @var array<string, Discount> By ID, oldest first. */
    private array $all = [];

    public function __construct(private readonly Library $library, private readonly Events $events) {}

    /** @return array<string, Discount> */
    public function all(?string $account): array
    {
        return array_filter($this->all, fn (Discount $discount): bool => $discount->account === $account);
    }

    /**
     * The entries of a "discounts" parameter.
     *
     * @param  list<Discount>  $current  What stays when the request does not name any.
     * @return list<Discount>
     */
    public function read(Parameters $params, Purchase $purchase, array $current = []): array
    {
        if (! $params->has('discounts')) {
            return $current;
        }
        $discounts = [];
        foreach ($params->isEmpty('discounts') ? [] : $params->each('discounts', ['coupon', 'discount', 'promotion_code']) as $given) {
            $discounts[] = $this->one($given, $purchase) ?? throw StripeError::refusedValue('Every discount needs a coupon, a promotion_code or a discount.', $params->name('discounts'));
        }

        return $discounts;
    }

    /**
     * The one of a code that a customer types, whatever the size of its letters.
     *
     * The rules were checked on Checkout pages in Stripe test mode on 2026-12-29.
     *
     * @link https://docs.stripe.com/payments/checkout/discounts#promotion-codes
     */
    public function typed(string $typed, Purchase $purchase): Discount
    {
        $found = null;
        foreach ($this->library->records('promotion_code', $purchase->account) as $code) {
            if (strcasecmp((string) $code->text('code'), $typed) === 0 && ($found === null || ! $found->is('active'))) {
                $found = $code;
            }
        }

        return $this->ofCode($found ?? throw StripeError::rule("There is no promotion code '{$typed}'. It takes the code itself, and not the ID.", 'promotion_code'), $purchase);
    }

    /**
     * What a subscription or customer gets. Before 2025-03-31.basil it can also be one coupon or promotion code by itself.
     *
     * @link https://docs.stripe.com/changelog/basil/2025-03-31/deprecate-singular-coupon-promotion-code
     *
     * @param  list<Discount>  $current
     * @param  bool  $isPreview  Whether it is for a preview, which ignores a coupon for a subscription with several discounts.
     * @return list<Discount>
     */
    public function readFor(Parameters $params, Purchase $purchase, ApiVersion $version, array $current = [], bool $isPreview = false): array
    {
        $isSingle = $params->has('coupon') || $params->has('promotion_code');
        if ($isSingle && $params->has('discounts')) { // This and the next one were checked in Stripe test mode on 2026-12-30.
            throw StripeError::refusedValue('A request takes discounts, or a coupon or promotion_code by itself.', $params->has('coupon') ? 'coupon' : 'promotion_code');
        }
        if ($isSingle && count($current) > 1) {
            return $isPreview ? $current : throw StripeError::billingRule('This subscription has several discounts, so it takes no coupon or promotion_code. Use discounts.');
        }
        if (! $isSingle) {
            return $this->read($params, $purchase, $current);
        }
        $discount = $this->one($params, $purchase);

        return $discount === null ? [] : [$discount];
    }

    /**
     * What a request changed: the new discounts begin, and the ones that it left out end.
     *
     * @param  list<Discount>  $before
     * @param  list<Discount>  $after
     * @param  bool  $isSwapped  Whether a new one takes the place of an old one, which has an event of its own.
     */
    public function replace(array $before, array $after, int $now, bool $isSwapped = false): void
    {
        $gone = array_values(array_filter($before, fn (Discount $discount): bool => ! in_array($discount, $after, true)));
        foreach ($after as $discount) {
            if (! $discount->hasBegun) {
                $this->begin($discount, $isSwapped ? array_shift($gone) : null, $now);
            }
        }
        foreach ($gone as $discount) {
            $this->end($discount, $now);
        }
    }

    /**
     * What a phase of a schedule changed about single items. The event names the item, but not its subscription. When the phase also adds an
     * amount with a discount, the classic billing mode shows the item's as a change of that one, and the flexible one says nothing about it.
     * Checked in Stripe test mode on 2026-12-31.
     *
     * @param  list<Discount>  $before
     * @param  list<Discount>  $after
     * @param  list<Discount>  $ofFees  The discounts of the amounts that the phase adds.
     */
    public function replaceInPhase(array $before, array $after, array $ofFees, bool $isClassic, int $now): void
    {
        $this->replace([], $ofFees, $now);
        $last = $ofFees === [] ? null : $ofFees[count($ofFees) - 1];
        foreach ($after as $discount) {
            if ($discount->hasBegun) {
                continue;
            }
            $discount->hasBegun = true;
            $this->all[$discount->id] = $discount;
            $this->redeem($discount);
            $shown = self::ofItemAlone($discount);
            if ($last === null) {
                $this->events->record('customer.discount.created', $shown);
            } elseif ($isClassic) {
                $this->events->changed('customer.discount.updated', $last, $shown);
            }
        }
        foreach ($before as $discount) {
            if (! in_array($discount, $after, true)) {
                $this->end(self::ofItemAlone($discount), $now);
            }
        }
    }

    private static function ofItemAlone(Discount $discount): Discount
    {
        $shown = clone $discount;
        $shown->subscription = null;

        return $shown;
    }

    /**
     * Counts a discount that somebody now has.
     *
     * @param  Discount|null  $instead  The one that it replaces.
     */
    public function begin(Discount $discount, ?Discount $instead = null, ?int $now = null): void
    {
        if ($discount->hasBegun) {
            return;
        }
        $discount->hasBegun = true;
        $this->all[$discount->id] = $discount;
        $this->redeem($discount);
        if ($instead === null) {
            $this->events->record('customer.discount.created', $discount);

            return;
        }
        $this->events->changed('customer.discount.updated', $instead, $discount);
        $this->end($instead, $now);
    }

    /** A quote uses its coupons as soon as it has them. Checked in Stripe test mode on 2026-12-28. */
    public function redeem(Discount $discount): void
    {
        if ($discount->isCounted) {
            return;
        }
        $discount->isCounted = true;
        $this->count($discount->coupon, 'coupon.updated', 'valid');
        if ($discount->code !== null) {
            $this->count($discount->code, 'promotion_code.updated', 'active', $discount->isCountedSilently);
        }
    }

    /** @param  int|null  $now  Null when it ends by itself. */
    public function end(Discount $discount, ?int $now = null): Discount
    {
        $ended = clone $discount;
        $ended->end = $now ?? $ended->end;
        $this->events->record('customer.discount.deleted', $ended);

        return $ended;
    }

    /** A coupon for one invoice is used up by the first one that it takes something off. */
    public function use(Invoice $invoice): void
    {
        foreach ($invoice->sums()->totalDiscounts() as ['discount' => $discount, 'amount' => $amount]) {
            if ($discount->isOnce() && $amount > 0 && ! $discount->isUsed) {
                $discount->isUsed = true;
                $this->takeAway($invoice, $discount);
            }
        }
    }

    /** The first invoice of a subscription that is billed on another day has the discount in its amounts already. Checked in Stripe test mode on 2026-12-29. */
    public function useAtStart(Invoice $invoice, Subscription $subscription): void
    {
        foreach ($subscription->isPartial() ? $subscription->allDiscounts() : [] as $discount) {
            $isTaken = array_filter($subscription->items, fn (SubscriptionItem $item): bool => ! $item->isMetered() && $item->costs() > 0 && $discount->appliesTo($item->price->product)) !== [];
            if ($isTaken && $discount->isOnce() && ! $discount->isUsed) {
                $discount->isUsed = true;
                $this->takeAway($invoice, $discount);
            }
        }
    }

    /** The months of a coupon are over. */
    public function expire(Subscription $subscription, Customer $customer, int $now): void
    {
        foreach ([...$subscription->discounts, ...$customer->discounts()] as $discount) {
            if (! $discount->appliesAt($now)) {
                $subscription->discounts = self::without($discount, $subscription->discounts);
                $customer->discount = $customer->discount === $discount ? null : $customer->discount;
                $this->end($discount);
            }
        }
        foreach ($subscription->items as $item) {
            foreach ($item->discounts as $discount) {
                if (! $discount->appliesAt($now)) {
                    $subscription->items = self::itemsWithout($discount, $subscription->items);
                    $this->end($discount);
                }
            }
        }
    }

    private function takeAway(Invoice $invoice, Discount $discount): void
    {
        $subscription = $invoice->subscription;
        $isTheirs = $invoice->customer->discount === $discount;
        if ($isTheirs) {
            $invoice->customer->discount = null;
        }
        if ($subscription !== null) {
            $isTheirs = $isTheirs || in_array($discount, $subscription->discounts, true) || in_array($discount, array_merge(...array_column($subscription->items, 'discounts')), true);
            $subscription->discounts = self::without($discount, $subscription->discounts);
            $subscription->items = self::itemsWithout($discount, $subscription->items);
        }
        if (($isTheirs || $subscription === null) && ! $invoice->isPaidInCheckout) { // No event then. Checked in Stripe test mode on 2026-12-28.
            $this->end($discount);
        }
    }

    /**
     * @param  list<Discount>  $discounts
     * @return list<Discount>
     */
    private static function without(Discount $discount, array $discounts): array
    {
        return array_values(array_filter($discounts, fn (Discount $other): bool => $other !== $discount));
    }

    /**
     * @param  non-empty-list<SubscriptionItem>  $items
     * @return non-empty-list<SubscriptionItem>
     */
    private static function itemsWithout(Discount $discount, array $items): array
    {
        return array_map(fn (SubscriptionItem $item): SubscriptionItem => $item->withDiscounts(self::without($discount, $item->discounts)), $items);
    }

    /** @param  'active'|'valid'  $field  What it no longer is after its last use. */
    private function count(Record $record, string $event, string $field, bool $isSilent = false): void
    {
        $before = clone $record;
        $record->values['times_redeemed'] = $record->number('times_redeemed') + 1;
        $most = $record->number('max_redemptions');
        if ($most > 0 && $record->number('times_redeemed') >= $most) {
            $record->values[$field] = false;
        }
        if ($isSilent) {
            $this->events->record($event, $record);

            return;
        }
        // Stripe sends nothing about a coupon that can still be used.
        if ($record->kind !== 'coupon' || $record->values[$field] !== $before->values[$field]) {
            $this->events->changed($event, $before, $record);
        }
    }

    /** Null when the request empties it. */
    private function one(Parameters $given, Purchase $purchase): ?Discount
    {
        $current = $given->string('discount');
        if ($current !== null) {
            return $this->all($purchase->account)[$current] ?? throw StripeError::noSuch(400, 'discount', $current, $given->name('discount'));
        }
        $id = $given->string('promotion_code');
        if ($id !== null && $id !== '') {
            $code = $this->library->record('promotion_code', $id, $purchase->account) ?? throw StripeError::noSuch(400, 'promotion code', $id, $given->name('promotion_code'));

            return $this->ofCode($code, $purchase);
        }
        $id = $given->string('coupon');
        if ($id === null || $id === '') {
            return null;
        }

        return $this->made($this->library->record('coupon', $id, $purchase->account) ?? throw StripeError::noSuch(400, 'coupon', $id, $given->name('coupon')), null, $purchase);
    }

    /** Whether something can still have a discount that it was promised. */
    public function ensureStillValid(Discount $discount, Purchase $purchase): void
    {
        $discount->code === null ? $this->made($discount->coupon, null, $purchase) : $this->ofCode($discount->code, $purchase);
    }

    private function ofCode(Record $code, Purchase $purchase): Discount
    {
        $this->ensureCanUse($code, $purchase);
        $coupon = $code->values['coupon'];
        assert($coupon instanceof Record);

        return $this->made($coupon, $code, $purchase);
    }

    private function made(Record $coupon, ?Record $code, Purchase $purchase): Discount
    {
        if (! $coupon->is('valid') || ($coupon->number('redeem_by') !== 0 && $coupon->number('redeem_by') <= $purchase->now)) {
            throw StripeError::rule("The coupon {$coupon->id} can no longer be used.", 'discounts');
        }
        $currency = $coupon->text('currency');
        if ($currency !== null && $purchase->currency !== null && Discount::amountOff($coupon, $purchase->currency) === null) {
            throw StripeError::rule("The coupon {$coupon->id} is in {$currency}, not in {$purchase->currency}.", 'coupon');
        }

        return new Discount($coupon, $code, $purchase->customer, $purchase->account, $purchase->now);
    }

    /** @link https://docs.stripe.com/billing/subscriptions/coupons#promotion-codes */
    private function ensureCanUse(Record $code, Purchase $purchase): void
    {
        $refuse = fn (string $why): StripeError => StripeError::rule("The promotion code {$code->id} {$why}.", 'promotion_code');
        $limits = $code->map('restrictions');
        if (! $code->is('active') || ($code->number('expires_at') !== 0 && $code->number('expires_at') <= $purchase->now)) {
            throw $refuse('is no longer active');
        }
        if ($code->text('customer') !== null && $code->text('customer') !== $purchase->customer) {
            throw $refuse('is for another customer');
        }
        if ($purchase->isOfInvoice && is_int($limits['minimum_amount'] ?? null)) { // Checked in Stripe test mode on 2026-12-31.
            throw StripeError::rule('This promotion code cannot be redeemed on an invoice item because it uses the `minimum_amount` restriction and the amount may change. See https://docs.stripe.com/billing/subscriptions/coupons#restrictions.');
        }
        $least = $code->map('restrictions.currency_options')[$purchase->currency ?? ''] ?? null;
        if (is_int($limits['minimum_amount'] ?? null) && $purchase->amount !== null && (! is_array($least) || $purchase->amount < $least['minimum_amount'])) {
            throw $refuse('needs a larger amount');
        }
        if (($limits['first_time_transaction'] ?? false) === true && $this->hasPaid($purchase)) {
            throw StripeError::rule('This promotion code cannot be redeemed because the associated customer has prior transactions.', 'promotion_code');
        }
    }

    /**
     * "First-time" means neither a payment nor an invoice that is not void, also a draft and that of a trial. Checked in Stripe test mode on 2026-12-29 and 2026-12-31.
     *
     * @link https://docs.stripe.com/billing/subscriptions/coupons#restrictions
     */
    private function hasPaid(Purchase $purchase): bool
    {
        foreach ($this->library->all('invoice', $purchase->account) as $invoice) {
            if ($invoice instanceof Invoice && $invoice->customer->id === $purchase->customer && $invoice->status !== 'void') {
                return true;
            }
        }
        foreach ($this->library->all('payment_intent', $purchase->account) as $payment) {
            if ($payment instanceof PaymentIntent && $payment->customer === $purchase->customer && $payment->status === 'succeeded') {
                return true;
            }
        }

        return false;
    }
}
