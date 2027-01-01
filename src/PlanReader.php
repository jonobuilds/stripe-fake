<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * Reads the items of a subscription from a request, and checks the rules that Stripe has for them.
 *
 * The errors come from Stripe test mode, checked on 2026-12-28. Most of them have no code.
 *
 * @internal
 */
final readonly class PlanReader
{
    private const PRORATIONS = ['always_invoice', 'create_prorations', 'none'];

    private const PAYMENTS = ['allow_incomplete', 'default_incomplete', 'error_if_incomplete', 'pending_if_incomplete'];

    public function __construct(private Catalogue $catalogue, private Discounts $discounts, private TaxRates $taxRates, private Library $library) {}

    /**
     * The items of a new subscription.
     *
     * @param  string|null  $currency  Of all prices. Null when the request itself names it, or for that of the first price.
     * @param  bool  $isPreview  Whether a preview asks, which takes parameters for items that exist too.
     * @return non-empty-list<SubscriptionItem>
     */
    public function newItems(Parameters $params, Customer $customer, int $now, BillingMode $mode, string $name = 'items', ?string $currency = null, bool $isPreview = false): array
    {
        if ($params->isEmpty($name)) {
            throw StripeError::emptyParameter($name);
        }
        $account = $customer->account;
        $currency ??= $params->string('currency');
        $currency = $currency === null ? null : strtolower($currency);
        $items = [];
        foreach ($params->each($name, ['billing_thresholds', 'current_trial', 'discounts', 'metadata', 'plan', 'price', 'price_data', 'quantity', 'tax_rates', ...($isPreview ? ['clear_usage', 'deleted', 'id'] : [])]) as $given) {
            if ($isPreview) {
                self::ensureNew($given, $mode);
            }
            $trial = $this->trialOffer($given, $account, $currency, $now, $mode);
            $price = $trial[0] ?? $this->price($given, $account, $currency);
            $currency = $price->currency;
            $quantity = $this->quantity($given, $price, 1);
            $discounts = $this->discounts->read($given, new Purchase($customer->id, $account, $currency, $price->total($quantity), $now));
            $items[] = new SubscriptionItem($price, $quantity, Metadata::merge([], $given->metadata()), $now, discounts: $discounts, taxRates: $this->taxRates->read($given, 'tax_rates', $account), usageThreshold: $this->threshold($given), trial: $trial[1] ?? null);
            $this->ensureFit($items, $mode);
        }

        $this->ensureOneTrial($items, $params, 'trial_end');

        return $items === [] ? throw StripeError::missingParameter($name) : $items;
    }

    /** An item of a subscription that does not exist yet. Checked in Stripe test mode on 2026-12-31. */
    private static function ensureNew(Parameters $given, BillingMode $mode): void
    {
        if ($given->has('clear_usage') && $mode !== BillingMode::Classic) {
            throw StripeError::billingRule('With `billing_mode.type=flexible` set on a subscription, the following parameters are not supported: clear_usage.');
        }
        if ($given->notEmpty('id') !== null) {
            throw StripeError::billingRule('An item of a subscription can only change together with that subscription.');
        }
        if ($given->boolean('deleted')) {
            throw StripeError::billingRule('The subscription has no item with this ID.');
        }
        if ($given->boolean('clear_usage')) {
            throw StripeError::billingRule('clear_usage is for an item with a metered price that is taken away.');
        }
    }

    /**
     * What a new subscription costs only once.
     *
     * @link https://docs.stripe.com/api/subscriptions/create#create_subscription-add_invoice_items
     *
     * @return list<InvoiceItem>
     */
    public function fees(Parameters $params, Subscription $subscription): array
    {
        $fees = [];
        foreach ($params->each('add_invoice_items', ['discountable', 'discounts', 'metadata', 'period', 'price', 'price_data', 'quantity', 'tax_rates']) as $given) {
            $id = $given->string('price');
            $price = $given->has('price_data')
                ? $this->catalogue->priceFromData($given->nested('price_data', ['currency', 'product', 'tax_behavior', 'unit_amount', 'unit_amount_decimal']), $subscription->account)
                : $this->catalogue->price((string) $id, $subscription->account) ?? throw StripeError::noSuchPrice((string) $id, $given->name('price'));
            if ($price->recurring !== null) {
                throw StripeError::refusedValue("The price {$price->id} is recurring. add_invoice_items takes prices for one payment.", $given->name('price'));
            }
            if ($price->custom !== null) {
                throw StripeError::billingRule("The amount of the price {$price->id} is for a customer to choose, in Checkout or with a payment link. A subscription cannot have it."); // Checked in Stripe test mode on 2026-12-30.
            }
            $price = $price->in($subscription->currency) ?? $price;
            $quantity = $this->count($given, 'quantity') ?? 1;
            $fees[] = $fee = new InvoiceItem($subscription->customer, $price, $quantity, $price->total($quantity), $subscription->account, $subscription->now());
            $fee->description = $this->catalogue->nameOf($price);
            $fee->metadata = Metadata::merge([], $given->metadata());
            $fee->isDiscountable = ! $given->has('discountable') || $given->boolean('discountable');
            $fee->chosenPeriod = $this->periodOfFee($given);
            $fee->taxRates = $this->taxRates->read($given, 'tax_rates', $subscription->account);
            $fee->discounts = $this->discounts->read($given, new Purchase($subscription->customer, $subscription->account, $price->currency, $fee->amount, $subscription->now()));
            array_map(fn (Discount $discount): string => $discount->invoiceItem = $fee->id, $fee->discounts);
        }

        return $fees;
    }

    /**
     * The time that a fee is for, when the request says it. Null for the current period, which the other types stand for too, but for now.
     *
     * Checked in Stripe test mode on 2026-12-30.
     *
     * @link https://docs.stripe.com/api/subscriptions/create#create_subscription-add_invoice_items-period
     *
     * @return array{start: int|null, end: int|null, isFromNow: bool}|null
     */
    private function periodOfFee(Parameters $given): ?array
    {
        if ($given->isEmpty('period')) {
            throw StripeError::emptyParameter($given->name('period'));
        }
        if (! $given->has('period')) {
            return null;
        }
        $period = $given->nested('period', ['end', 'start']);
        $times = $types = [];
        foreach (['start' => ['max_item_period_start', 'now', 'timestamp'], 'end' => ['min_item_period_end', 'timestamp']] as $side => $allowed) {
            if (! $period->has($side)) {
                throw StripeError::missingParameter($period->name($side));
            }
            $one = $period->nested($side, ['timestamp', 'type']);
            $one->required('type');
            $types[$side] = $one->choice('type', $allowed);
            $times[$side] = $types[$side] === 'timestamp' ? $this->count($one, 'timestamp') ?? throw StripeError::refusedValue('type=timestamp needs a timestamp.', $one->name('timestamp')) : null;
        }
        if (($times['start'] === null) !== ($times['end'] === null)) {
            throw StripeError::refusedValue('type=timestamp is for both the start and the end of a period, or for neither.', $period->name($times['start'] === null ? 'end' : 'start'));
        }

        return [...$times, 'isFromNow' => $types['start'] === 'now'];
    }

    /**
     * What an update of a subscription changes about its items.
     *
     * @link https://docs.stripe.com/api/subscriptions/update#update_subscription-items
     *
     * @param  string  $prefix  What the names of the parameters begin with.
     */
    public function change(Subscription $subscription, Parameters $params, ApiVersion $version, string $prefix = ''): PlanChange
    {
        if ($params->isEmpty("{$prefix}items")) {
            throw StripeError::emptyParameter($params->name("{$prefix}items"));
        }
        $items = $subscription->items;
        foreach ($params->each("{$prefix}items", ['billing_thresholds', 'clear_usage', 'current_trial', 'deleted', 'discounts', 'id', 'metadata', 'plan', 'price', 'price_data', 'quantity', 'tax_rates']) as $given) {
            $id = $given->string('id');
            $isRemoved = $given->boolean('deleted');
            if ($given->boolean('clear_usage')) {
                $this->clearUsage($subscription, $isRemoved ? $id : null);
            } elseif ($isRemoved) {
                $this->ensureCleared($subscription, $id);
            }
            if ($id === null) {
                $items[] = $this->added($subscription, $given);

                continue;
            }
            $position = array_search($id, array_column($items, 'id'), true);
            if ($position === false) {
                throw StripeError::billingRule("The subscription has no item '{$id}'.");
            }
            if ($isRemoved) {
                array_splice($items, $position, 1);
            } else {
                $items[$position] = $this->changed($items[$position], $subscription, $given);
            }
        }

        return $this->withOptions($subscription, array_values($items), $params, $version, $prefix);
    }

    /**
     * With the classic billing mode, the usage of an item that is taken away is not billed, with or without clear_usage.
     *
     * Checked in Stripe test mode on 2026-12-29.
     *
     * @link https://docs.stripe.com/api/subscriptions/update#update_subscription-items-clear_usage
     *
     * @param  string|null  $id  The item that is taken away. Null when it stays.
     */
    public function clearUsage(Subscription $subscription, ?string $id): void
    {
        if (! $subscription->isClassic()) {
            throw StripeError::billingRule('With `billing_mode.type=flexible` set on a subscription, the following parameters are not supported: clear_usage.');
        }
        foreach ($subscription->items as $item) {
            if ($item->id === $id && $item->isMetered()) {
                return;
            }
        }

        throw StripeError::billingRule('clear_usage is for an item with a metered price that is taken away.');
    }

    /**
     * An item with usage records needs clear_usage, even when nothing was used. One with a meter does not.
     *
     * Checked in Stripe test mode on 2026-12-29, on 2024-06-20.
     *
     * @link https://docs.stripe.com/api/subscription_items/delete?api-version=2024-06-20#delete_subscription_item-clear_usage
     */
    public function ensureCleared(Subscription $subscription, ?string $id): void
    {
        foreach ($subscription->items as $item) {
            if ($item->id === $id && $item->isMetered() && $item->price->meter === null) {
                throw StripeError::billingRule("The item {$id} has a metered price, so taking it away also needs clear_usage=true.");
            }
        }
    }

    /** The item that a request of its own describes. */
    public function added(Subscription $subscription, Parameters $given): SubscriptionItem
    {
        $trial = $this->trialOffer($given, $subscription->account, $subscription->currency, $subscription->now(), $subscription->mode);
        $price = $trial[0] ?? $this->price($given, $subscription->account, $subscription->currency);
        $quantity = $this->quantity($given, $price, 1);

        return new SubscriptionItem(
            $price, $quantity, Metadata::merge([], $given->metadata()), $subscription->now(),
            discounts: $this->discounts->read($given, $this->purchase($subscription, $price, $quantity)),
            taxRates: $this->taxRates->read($given, 'tax_rates', $subscription->account),
            usageThreshold: $this->threshold($given),
            trial: $trial[1] ?? null,
        );
    }

    /** A new price starts with a quantity of one. Checked in Stripe test mode on 2026-12-28. */
    public function changed(SubscriptionItem $item, Subscription $subscription, Parameters $given): SubscriptionItem
    {
        $trial = $this->trialOffer($given, $subscription->account, $subscription->currency, $subscription->now(), $subscription->mode);
        $price = $trial[0] ?? null;
        $price ??= $given->has('price') || $given->has('plan') || $given->has('price_data') ? $this->price($given, $subscription->account, $subscription->currency, $item->price) : $item->price;

        $this->ensureSameRecords($item, $price);
        $quantity = $this->quantity($given, $price, $price === $item->price ? $item->quantity : 1);

        $changed = $item->changedTo(
            $price, $quantity, Metadata::merge($item->metadata, $given->metadata()),
            $this->discounts->read($given, $this->purchase($subscription, $price, $quantity), $item->discounts),
            $this->taxRates->read($given, 'tax_rates', $subscription->account, $item->taxRates),
        )->billedFrom($this->threshold($given, $item->usageThreshold));

        $changed = $trial === null ? $changed : $changed->inTrial($trial[1]);

        return $price === $item->price ? $changed : $this->catalogue->withUsageFromNow($subscription, $changed);
    }

    /** How much use of an item makes an invoice at once. Checked in Stripe test mode on 2026-12-30. */
    private function threshold(Parameters $given, ?int $before = null): ?int
    {
        if (! $given->has('billing_thresholds')) {
            return $before;
        }
        if ($given->isEmpty('billing_thresholds')) {
            return null;
        }
        $threshold = $given->nested('billing_thresholds', ['usage_gte']);
        $usage = $this->count($threshold, 'usage_gte') ?? throw StripeError::missingParameter($threshold->name('usage_gte'));

        return $usage < 1 ? throw StripeError::notAnInteger($threshold->name('usage_gte')) : $usage;
    }

    /** A price with usage records and one without them do not take each other's place. Checked in Stripe test mode on 2026-12-29, on 2024-06-20. */
    private function ensureSameRecords(SubscriptionItem $item, Price $price): void
    {
        $metered = $price->isMetered() ? $price : $item->price;
        if ($price->isMetered() !== $item->isMetered() && $metered->meter === null) {
            throw StripeError::billingRule("The item {$item->id} cannot change between a price that is billed by usage and one that is not. Take it away and add another one.");
        }
    }

    private function purchase(Subscription $subscription, Price $price, int $quantity): Purchase
    {
        return new Purchase($subscription->customer, $subscription->account, $subscription->currency, $price->total($quantity), $subscription->now());
    }

    /** @param  list<SubscriptionItem>  $items */
    public function withOptions(Subscription $subscription, array $items, Parameters $params, ApiVersion $version, string $prefix = ''): PlanChange
    {
        if ($items === []) {
            throw StripeError::billingRule('A subscription needs at least one item. Cancel the subscription to end it.');
        }
        $this->ensureFit($items, $subscription->mode);

        $proration = $params->string("{$prefix}proration_behavior") ?? 'create_prorations';
        if (! in_array($proration, self::PRORATIONS, true)) {
            throw StripeError::refusedValue('proration_behavior takes '.implode(', ', self::PRORATIONS).'.', $params->name("{$prefix}proration_behavior"));
        }
        $payment = $params->string('payment_behavior') ?? 'allow_incomplete';
        if (! in_array($payment, self::PAYMENTS, true)) {
            throw StripeError::refusedValue('payment_behavior takes '.implode(', ', self::PAYMENTS).'.', 'payment_behavior');
        }
        $from = $params->boolean("{$prefix}cancel_now") ? null : $this->count($params, "{$prefix}proration_date"); // A preview of an end now ignores it. Checked in Stripe test mode on 2026-12-30.
        if ($from !== null && ($from < $subscription->periodStart || $from > $subscription->periodEnd)) {
            throw StripeError::billingRule('The proration date is outside the current period of the subscription.', $params->name("{$prefix}proration_date"));
        }
        [$trialEnd, $endsTrial] = $this->trialEnd($subscription, $params, "{$prefix}trial_end");
        $this->ensureOneTrial($items, $params, "{$prefix}trial_end");
        // Another price ends a trial offer, and begins a new period. Checked in Stripe test mode on 2026-12-30.
        $before = array_column(array_filter($subscription->items, fn (SubscriptionItem $item): bool => $item->trial !== null), 'id');
        $leavesOffer = array_filter($items, fn (SubscriptionItem $item): bool => $item->trial === null && in_array($item->id, $before, true)) !== [];

        return new PlanChange(
            items: $items,
            proration: $proration,
            from: $from,
            restarts: $this->restarts($params, $version, "{$prefix}billing_cycle_anchor") || $leavesOffer,
            trialEnd: $trialEnd,
            endsTrial: $endsTrial,
            payment: $payment,
            isOffSession: $params->boolean('off_session'),
        );
    }

    /** How a paused subscription goes on: from now, unless the request says otherwise. */
    public function resumption(Subscription $subscription, Parameters $params, ApiVersion $version): PlanChange
    {
        $proration = $params->string('proration_behavior') ?? 'create_prorations';
        $restarts = ! $params->has('billing_cycle_anchor') || $this->restarts($params, $version, 'billing_cycle_anchor');
        $from = $this->count($params, 'proration_date');
        if ($restarts && $from !== null) { // Checked in Stripe test mode on 2026-12-30.
            throw StripeError::billingRule('A subscription that goes on with a new period from now takes no proration_date.');
        }

        return new PlanChange(
            items: $subscription->items,
            proration: match ($proration) {
                'always_invoice', 'create_prorations', 'none' => $proration,
                default => throw StripeError::refusedValue('proration_behavior takes '.implode(', ', self::PRORATIONS).'.', 'proration_behavior'),
            },
            from: $from,
            restarts: $restarts,
        );
    }

    /**
     * Newer API versions take an object. Checked in Stripe test mode on 2026-12-28.
     *
     * @link https://docs.stripe.com/billing/subscriptions/billing-cycle#changing
     */
    private function restarts(Parameters $params, ApiVersion $version, string $name): bool
    {
        if (! $params->has($name)) {
            return false;
        }
        if ($version->isBefore(ApiVersion::September2026)) {
            $value = $params->string($name);
        } else {
            $value = $params->isPlain($name)
                ? throw StripeError::refusedValue("{$name} takes an object with a type.", $params->name($name))
                : $params->nested($name, ['type'])->string('type');
        }

        return in_array($value, ['now', 'unchanged'], true)
            ? $value === 'now'
            : throw StripeError::refusedValue("{$name} takes now or unchanged.", $params->name($name));
    }

    /**
     * @link https://docs.stripe.com/billing/subscriptions/trials
     *
     * @return array{int|null, bool}
     */
    private function trialEnd(Subscription $subscription, Parameters $params, string $name): array
    {
        if (! $params->has($name)) {
            return [null, false];
        }
        if ($subscription->status === 'paused') { // Checked in Stripe test mode on 2026-12-30.
            throw StripeError::billingRule('A paused subscription does not take trial_end. Resume it first.');
        }
        $isInTrial = $subscription->status === 'trialing';
        if ($params->string($name) === 'now') {
            return [null, $isInTrial];
        }
        $end = $this->count($params, $name) ?? 0;
        if ($end <= $subscription->now()) {
            throw StripeError::refusedValue('trial_end has to be in the future.', $params->name($name));
        }
        if ($subscription->status === 'incomplete') {
            throw StripeError::firstPaymentIsOpen();
        }

        return [$isInTrial && $end === $subscription->trialEnd ? null : $end, false];
    }

    /**
     * The price and the times of a trial offer.
     *
     * The errors come from Stripe test mode, checked on 2026-12-30.
     *
     * @link https://docs.stripe.com/api/subscriptions/create#create_subscription-items-current_trial
     *
     * @return array{Price, OfferedTrial}|null
     */
    private function trialOffer(Parameters $given, ?string $account, ?string $currency, int $now, BillingMode $mode): ?array
    {
        if (! $given->has('current_trial')) {
            return null;
        }
        if ($given->has('price') || $given->has('price_data') || $given->has('plan')) {
            throw StripeError::refusedValue('An item takes current_trial or a price, not both.', $given->name('current_trial'));
        }
        if ($mode === BillingMode::Classic) {
            throw StripeError::billingRule('Trial offers need the flexible billing mode.');
        }
        $trial = $given->nested('current_trial', ['trial_offer']);
        $id = $trial->notEmpty('trial_offer') ?? throw StripeError::missingParameter($trial->name('trial_offer'));
        $offer = $this->library->record(TrialOffers::KIND, $id, $account) ?? throw StripeError::noSuch(400, 'trial offer', $id, $trial->name('trial_offer'));
        if ($offer->values['active'] !== true) {
            throw StripeError::billingRule("The trial offer {$id} is not active.");
        }
        $named = fn (string $price): Price => $this->catalogue->price($price, $account) ?? throw StripeError::noSuchPrice($price, $trial->name('trial_offer'));
        [$price, $next] = [$named((string) $offer->text('price')), $named((string) self::inside($offer->map('end_behavior'), 'transition', 'price'))];
        if ($currency !== null && $price->currency !== $currency) {
            throw StripeError::billingRule("The trial offer {$id} is in {$price->currency}, not in {$currency}.");
        }

        return [$price, new OfferedTrial($id, $price, $next, $now, (int) self::inside($offer->map('duration'), 'relative', 'iterations'))];
    }

    /** @param  array<array-key, mixed>  $values */
    private static function inside(array $values, string $name, string $field): string
    {
        $value = is_array($values[$name] ?? null) ? $values[$name][$field] ?? '' : '';

        return is_scalar($value) ? (string) $value : '';
    }

    /** @param  Price|null  $current  One that the item has already, which may have been archived since. */
    private function price(Parameters $given, ?string $account, ?string $currency, ?Price $current = null): Price
    {
        $isNew = $given->has('price_data');
        if ($isNew && $given->has('price')) { // Checked in Stripe test mode on 2026-12-30.
            throw StripeError::refusedValue('An item takes price or price_data, not both.', $given->name('price'));
        }
        $named = $given->has('plan') ? 'plan' : 'price'; // The older name of the same thing.
        $param = $given->name($isNew ? 'price_data' : $named);
        if ($isNew) {
            $price = $this->catalogue->priceFromData($given->nested('price_data', ['currency', 'product', 'recurring', 'tax_behavior', 'unit_amount', 'unit_amount_decimal']), $account);
            $id = $price->id;
        } else {
            $id = $given->string($named) ?? throw StripeError::refusedValue(str_contains($param, 'add_invoice_items') ? 'You must pass either a price or price_data.' : 'You must pass one of plan, price, or price_data.');
            $price = $this->catalogue->price($id, $account) ?? throw StripeError::noSuchPrice($id, $param);
        }
        $chosen = $currency === null ? $price : $price->in($currency) ?? $price;
        if ($chosen === $current) {
            return $chosen;
        }
        if ($price->recurring === null) {
            throw StripeError::refusedValue("The price {$id} is for one payment. A subscription takes recurring prices.", $param);
        }
        if (! $price->isActive && ! $isNew && ! $price->isOfSchedule) {
            throw StripeError::billingRule("The price {$id} is not active, so it cannot be used for a new subscription.", $param);
        }
        if ($this->catalogue->product($price->product, $account)?->isActive === false) {
            throw StripeError::billingRule("The product {$price->product} is not active, so its prices cannot be used for a new subscription.");
        }
        if ($currency !== null && $chosen->currency !== $currency) {
            throw StripeError::refusedValue("The price {$id} is in {$price->currency}, and has no option for {$currency}.", $param);
        }

        return $chosen;
    }

    /** @param  list<SubscriptionItem>  $items */
    private function ensureOneTrial(array $items, Parameters $params, string $name): void
    {
        $hasOffer = array_filter($items, fn (SubscriptionItem $item): bool => $item->trial !== null) !== [];
        if ($hasOffer && ($params->has($name) || $params->has('trial_period_days'))) {
            throw StripeError::billingRule('A subscription has a trial of its own, or trial offers, not both.');
        }
    }

    /**
     * How many items a subscription has at most. Checked in Stripe test mode on 2026-12-31.
     *
     * @link https://docs.stripe.com/billing/subscriptions/quantities#multiple-subscription-items
     */
    private const MOST_ITEMS = ['classic' => 20, 'flexible' => 100, 'itemized' => 100];

    /** @param  list<SubscriptionItem>  $items */
    private function ensureFit(array $items, BillingMode $mode): void
    {
        if ($items === []) {
            return;
        }
        $most = self::MOST_ITEMS[$mode->value];
        if (count($items) > $most) {
            throw StripeError::billingRule("A subscription has at most {$most} items.");
        }
        Price::ensureCounted(array_sum(array_map(fn (SubscriptionItem $item): int => $item->price->total($item->quantity), $items)), $items[array_key_first($items)]->price->currency);
        $shortest = Subscription::shortestOf($items)->price;
        foreach ($items as $position => $item) {
            foreach (array_slice($items, 0, $position) as $other) {
                if ($other->price === $item->price) {
                    throw StripeError::refusedValue("The price {$item->price->id} is in this subscription twice. Use quantity instead.", 'plan');
                }
                if ($mode === BillingMode::Classic && $other->price->recurring !== $item->price->recurring) {
                    throw StripeError::refusedValue('All prices of a subscription need the same interval and interval_count.');
                }
            }
            if (! $item->price->isMultipleOf($shortest)) { // Checked in Stripe test mode on 2026-12-30.
                throw StripeError::refusedValue('The interval of every price in a subscription has to be a multiple of the shortest one.');
            }
        }
    }

    private function quantity(Parameters $given, Price $price, int $default): int
    {
        if ($price->isMetered()) {
            // Checked in Stripe test mode on 2026-12-28.
            return $given->has('quantity') ? throw StripeError::refusedValue('A price that is billed by usage takes no quantity.', $given->name('quantity')) : 0;
        }

        return $this->count($given, 'quantity') ?? $default;
    }

    public function count(Parameters $params, string $name): ?int
    {
        $given = $params->string($name);

        return match (true) {
            $given === null => null,
            preg_match('/^[0-9]{1,19}$/', $given) === 1 && (float) $given < 2 ** 63 && (string) (int) $given === (ltrim($given, '0') ?: '0') => (int) $given,
            preg_match('/^-[0-9]+$/', $given) === 1 => throw StripeError::refusedValue("{$params->name($name)} cannot be negative.", $params->name($name)),
            default => throw StripeError::notAnInteger($params->name($name)),
        };
    }
}
