<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * The products and prices that exist.
 *
 * @internal
 */
final class Catalogue
{
    /** What a price takes, both on its own and as default_price_data. */
    public const PRICE_DATA = ['currency', 'currency_options', 'custom_unit_amount', 'recurring', 'tax_behavior', 'unit_amount', 'unit_amount_decimal'];

    /** @link https://docs.stripe.com/api/prices/create "Maximum of three years interval allowed" */
    private const LONGEST_INTERVAL = ['day' => 1095, 'week' => 156, 'month' => 36, 'year' => 3];

    /** Unless Stripe allows more to an account. Checked in Stripe test mode on 2026-12-29 in GBP, EUR, USD and JPY. */
    public const MOST_CHOSEN = 1_000_000;

    public function __construct(private readonly Library $library, private readonly Usage $usage) {}

    /** @var array<string, Product> */
    private array $products = [];

    /** @var array<string, Price> */
    private array $prices = [];

    /** @var array<string, true> */
    private array $deletedProducts = [];

    public function add(Product|Price $object): void
    {
        if ($object instanceof Product) {
            $this->products[$this->slot($object->id, $object->account)] = $object;
        } else {
            $this->prices[$object->id] = $object;
        }
    }

    /** Each account sees only its own products. */
    public function product(string $id, ?string $account): ?Product
    {
        return $this->products[$this->slot($id, $account)] ?? null;
    }

    /**
     * @param  array{start: int, end: int}|null  $period  The current one when null.
     * @param  list<SubscriptionItem>|null  $items  Those whose period begins with that of the subscription when null.
     * @return list<InvoiceLine> What a subscription costs for a period.
     */
    public function invoiceLines(Subscription $subscription, ?array $period = null, ?array $items = null): array
    {
        return array_merge(...array_map(
            fn (SubscriptionItem $item): array => $item->isMetered()
                ? $this->usageLines($subscription, $item)
                : InvoiceLine::ofPeriod($subscription, $item, $this->nameOf($item->price), $period),
            $items ?? $subscription->startingItems(),
        ));
    }

    /** @return list<InvoiceLine> What was used before the current period of a subscription. */
    public function usageLines(Subscription $subscription, SubscriptionItem $item): array
    {
        return $this->usage->lines($subscription, $item, $this->nameOf($item->price));
    }

    /** How much was used in the current period until now, without what is billed already. */
    public function usedSoFar(Subscription $subscription, SubscriptionItem $item): int
    {
        return $this->usage->soFar($subscription, $item);
    }

    public function withUsageFromNow(Subscription $subscription, SubscriptionItem $item): SubscriptionItem
    {
        return $this->usage->startAgain($item, $subscription->now());
    }

    public function usageOfRemoved(Subscription $subscription, SubscriptionItem $item): InvoiceItem
    {
        return $this->usage->ofRemoved($subscription, $item, $this->nameOf($item->price));
    }

    /**
     * @param  int  $end  When the subscription ends.
     * @return list<InvoiceLine> What was used in its last period.
     */
    public function lastUsage(Subscription $subscription, int $end): array
    {
        return array_merge(...array_map(
            fn (SubscriptionItem $item): array => $this->usage->lastLines($subscription, $item, $this->nameOf($item->price), $end),
            array_values(array_filter($subscription->items, fn (SubscriptionItem $item): bool => $item->isMetered())),
        ));
    }

    /** What the product of a price is called. */
    public function nameOf(Price $price): string
    {
        return $this->product($price->product, $price->account)->name ?? '';
    }

    public function price(string $id, ?string $account): ?Price
    {
        $price = $this->prices[$id] ?? null;

        return $price?->account === $account ? $price : null;
    }

    /** @return array<string, Product> By ID, oldest first. */
    public function products(?string $account): array
    {
        $products = [];
        foreach ($this->products as $product) {
            if ($product->account === $account) {
                $products[$product->id] = $product;
            }
        }

        return $products;
    }

    /** @return array<string, Price> By ID, oldest first. */
    public function prices(?string $account): array
    {
        return array_filter($this->prices, fn (Price $price): bool => $price->account === $account);
    }

    public function deletePrice(Price $price): void
    {
        unset($this->prices[$price->id]);
    }

    public function delete(Product $product): void
    {
        $slot = $this->slot($product->id, $product->account);
        unset($this->products[$slot]);
        $this->deletedProducts[$slot] = true;
    }

    public function wasDeleted(string $id, ?string $account): bool
    {
        return isset($this->deletedProducts[$this->slot($id, $account)]);
    }

    /** For a new product with the ID of one that was deleted. */
    public function forgetDeleted(string $id, ?string $account): void
    {
        unset($this->deletedProducts[$this->slot($id, $account)]);
    }

    /** @link https://docs.stripe.com/api/prices/create */
    public function hasMeter(string $id, ?string $account): bool
    {
        return $this->library->record('billing.meter', $id, $account) !== null;
    }

    public function newPrice(Parameters $params, string $product, ?string $account, ?string $id = null): Price
    {
        $currency = strtolower($params->required('currency')); // Stripe test mode accepts capitals here, checked on 2026-12-28.
        if (preg_match('/^[a-z]{3}$/', $currency) !== 1) {
            throw $params->unsupported("the currency '{$currency}' (Stripe documents three-letter codes)");
        }

        $recurring = $params->has('recurring') ? $params->nested('recurring', ['interval', 'interval_count', 'usage_type', 'meter', 'aggregate_usage']) : null;
        $isMetered = $recurring?->oneOf('usage_type', ['licensed', 'metered']) === 'metered';
        $meter = $isMetered ? $this->meter($recurring, $account) : null;
        $aggregate = $recurring?->oneOf('aggregate_usage', ['last_during_period', 'last_ever', 'max', 'sum']);
        if (! $isMetered && ($aggregate !== null || $recurring?->has('meter') === true)) {
            throw StripeError::catalogueRule('Only a price with the usage_type metered takes aggregate_usage or meter.');
        }

        [$mode, $tiers] = $this->tiers($params);
        $amount = $this->decimal($params, 'unit_amount');
        $transform = $this->transform($params);
        if ($params->has('custom_unit_amount') && ($recurring !== null || $tiers !== [] || $amount !== null)) {
            throw StripeError::refusedValue('A price that the customer chooses is for one payment, and takes no other amount.', 'custom_unit_amount');
        }
        $custom = $this->custom($params, $currency);
        if ($tiers === [] && $amount === null && $custom === null) {
            throw StripeError::refusedValue('Prices require an `unit_amount` or `unit_amount_decimal` parameter to be set.', $params->has('billing_scheme') ? 'amount' : null);
        }
        if ($tiers !== [] && $amount !== null) {
            throw StripeError::refusedValue('A price with the billing_scheme tiered takes its amounts from the tiers.', 'amount');
        }

        $price = new Price(
            product: $product,
            currency: $currency,
            amount: $tiers === [] ? $amount : null,
            recurring: $recurring === null ? null : $this->recurring($recurring),
            taxBehaviour: $params->oneOf('tax_behavior', ['exclusive', 'inclusive', 'unspecified']) ?? 'unspecified',
            account: $account,
            id: $id,
            usageType: $isMetered ? 'metered' : 'licensed',
            meter: $meter?->id,
            aggregateUsage: $aggregate,
            tiersMode: $tiers === [] ? null : $mode,
            tiers: $tiers,
            transform: $transform,
            custom: $custom,
        );
        $formula = $meter?->map('default_aggregation')['formula'] ?? $aggregate;
        $price->counts = is_string($formula) ? $formula : 'sum';
        $this->readOptions($price, $params);

        return $price;
    }

    /**
     * What a price costs in other currencies. An update can add some, and change the tax_behavior of those that it has.
     *
     * The rules were checked in Stripe test mode on 2026-12-29. An update that leaves the tax_behavior out makes it unspecified again.
     *
     * @link https://docs.stripe.com/api/prices/create#create_price-currency_options
     */
    public function readOptions(Price $price, Parameters $params): void
    {
        if (! $params->has('currency_options')) {
            return;
        }
        if ($params->isEmpty('currency_options')) {
            throw StripeError::refusedValue('currency_options cannot be emptied.', 'currency_options');
        }
        $given = $params->nested('currency_options', null);
        $new = [];
        foreach (array_map(strval(...), array_keys($params->map('currency_options'))) as $currency) {
            CurrencyOptions::ensureKey($currency, $price->currency, $given->name($currency), $params);
            if ($given->isEmpty($currency)) {
                throw StripeError::emptyParameter($given->name($currency));
            }
            $new[$currency] = $this->readOption($price, $currency, $given->nested($currency, null));
            $this->ensureSame($price->options[$currency] ?? null, $new[$currency], $given->nested($currency, null), $given->name($currency));
        }
        foreach ($new as $currency => [$amount, $taxBehaviour, $tiers, $custom]) {
            if (isset($price->options[$currency])) {
                $price->options[$currency]->taxBehaviour = $taxBehaviour;
            } else {
                $price->setOption($currency, $amount, $taxBehaviour, $tiers, $custom);
            }
        }
    }

    /**
     * Refuses another amount in a currency that a price has already, and another tax_behavior once there is one.
     *
     * Checked in Stripe test mode on 2026-12-29, on 2023-08-16, 2025-08-27.basil and 2026-12-16.endive.
     *
     * @param  array{string|null, string, list<Tier>, array{maximum: int|null, minimum: int|null, preset: int|null}|null}  $new
     */
    private function ensureSame(?Price $option, array $new, Parameters $given, string $param): void
    {
        if ($option === null) {
            return;
        }
        [$amount, $taxBehaviour, $tiers, $custom] = $new;
        if ($amount !== $option->amount || $custom !== $option->custom || $tiers != $option->tiers) { // Tiers are objects.
            throw CurrencyOptions::cannotChange($param.match (true) {
                $custom !== null => '.custom_unit_amount',
                $tiers !== [] => '.tiers',
                default => $given->has('unit_amount') ? '.unit_amount' : '.unit_amount_decimal',
            });
        }
        if ($given->has('tax_behavior') && $option->taxBehaviour !== 'unspecified' && $taxBehaviour !== $option->taxBehaviour) {
            throw StripeError::refusedValue('The tax_behavior of a currency cannot change once it is set.', "{$param}.tax_behavior");
        }
    }

    /** @return array{string|null, string, list<Tier>, array{maximum: int|null, minimum: int|null, preset: int|null}|null} */
    private function readOption(Price $price, string $currency, Parameters $given): array
    {
        $given->ensureOnly(['custom_unit_amount', 'tax_behavior', 'tiers', 'unit_amount', 'unit_amount_decimal']);
        $tiers = [];
        foreach ($given->each('tiers') as $one) {
            $tiers[] = $this->tier($one, $tiers === [] ? null : $tiers[count($tiers) - 1]);
        }
        $amount = $this->decimal($given, 'unit_amount');
        $custom = $this->custom($given, $currency);
        if ($amount === null && $tiers === [] && $custom === null) {
            throw StripeError::refusedValue('Every currency needs a unit_amount.', $given->name('unit_amount'));
        }
        if (($price->tiers !== []) !== ($tiers !== []) || ($price->custom !== null) !== ($custom !== null) || ($price->amount !== null) !== ($amount !== null)) {
            throw StripeError::refusedValue('The price needs the same kind of amount in every currency.', match (true) {
                $price->custom !== null || $custom !== null => 'custom_unit_amount',
                default => $price->tiers === [] ? 'unit_amount' : 'tiers',
            });
        }
        if ($tiers !== [] && $tiers[count($tiers) - 1]->upTo !== null) {
            throw StripeError::refusedValue('The last tier needs an up_to of inf.', $given->name('tiers'));
        }

        return [$amount, $given->oneOf('tax_behavior', ['exclusive', 'inclusive', 'unspecified']) ?? 'unspecified', $tiers, $custom];
    }

    /**
     * What the customer can choose to pay.
     *
     * @link https://docs.stripe.com/api/prices/create#create_price-custom_unit_amount
     *
     * @return array{maximum: int|null, minimum: int|null, preset: int|null}|null
     */
    private function custom(Parameters $params, string $currency): ?array
    {
        if (! $params->has('custom_unit_amount')) {
            return null;
        }
        $given = $params->nested('custom_unit_amount', null);
        $given->ensureOnly(['enabled', 'maximum', 'minimum', 'preset']);
        $given->required('enabled');
        if (! $given->boolean('enabled')) {
            throw StripeError::refusedValue('custom_unit_amount[enabled] can only be true. Leave custom_unit_amount out otherwise.');
        }
        $limits = [];
        foreach (['maximum', 'minimum', 'preset'] as $name) {
            $value = $given->string($name);
            $limits[$name] = $value === null ? null : (preg_match('/^[0-9]{1,18}$/', $value) === 1 ? (int) $value : throw StripeError::notAnInteger($given->name($name)));
        }
        ['maximum' => $most, 'minimum' => $least, 'preset' => $preset] = $limits;
        $refuse = fn (string $why, ?string $param = null): StripeError => StripeError::refusedValue("What a customer can choose to pay {$why}.", $param);
        if ($least !== null && ChargeLimits::isTooSmall($least, $currency)) {
            throw $refuse('has a minimum that is too small to charge');
        }
        if ($most !== null && $most > self::MOST_CHOSEN) {
            throw $refuse('is at most '.self::MOST_CHOSEN, $params->name('custom_unit_amount').'.maximum');
        }
        if ($most !== null && $least !== null && $least >= $most) {
            throw $refuse('has a minimum below its maximum', $params->name('custom_unit_amount'));
        }
        if ($preset !== null && ChargeLimits::isTooSmall($preset, $currency)) {
            throw StripeError::rule('The preset amount is too small to charge.', code: 'amount_too_small');
        }
        if ($preset !== null && ($preset < ($least ?? 0) || $preset > ($most ?? self::MOST_CHOSEN))) {
            throw $refuse('has a preset amount from its minimum to its maximum', $params->name('custom_unit_amount'));
        }

        return ['maximum' => $most, 'minimum' => $least, 'preset' => $preset];
    }

    /** From 2025-03-31.basil on, Stripe bills usage only by what a meter counts. Checked in Stripe test mode on 2026-12-28. */
    private function meter(Parameters $recurring, ?string $account): ?Record
    {
        $id = $recurring->string('meter');
        if ($id === null) {
            return $this->usage->hasRecords() ? null : throw StripeError::catalogueRule('A price with the usage_type metered needs a meter.');
        }

        return $this->library->record('billing.meter', $id, $account) ?? throw StripeError::noSuch(400, 'meter', $id, $recurring->name('meter'));
    }

    /**
     * The price that Stripe makes from price_data, for a product that exists.
     *
     * @link https://docs.stripe.com/products-prices/manage-prices#create-price-inline
     */
    public function priceFromData(Parameters $params, ?string $account): Price
    {
        $product = $params->required('product');
        if ($this->product($product, $account) === null) {
            throw StripeError::noSuchProduct($product, $params->name('product'));
        }
        $price = $this->newPrice($params, $product, $account);
        $price->isActive = false; // Checked in Stripe test mode on 2026-12-28.
        $this->add($price);

        return $price;
    }

    /** The codes and params come from Stripe test mode, checked on 2026-12-28. */
    private function decimal(Parameters $params, string $name): ?string
    {
        $whole = $params->string($name);
        $decimal = $params->string("{$name}_decimal");
        if ($whole !== null && $decimal !== null) {
            throw StripeError::refusedValue("A price takes {$name} or {$name}_decimal, not both.", $params->name($name));
        }
        if ($whole !== null) {
            return match (true) {
                preg_match('/^[0-9]{1,18}$/', $whole) === 1 => (string) (int) $whole,
                preg_match('/^-[0-9]+$/', $whole) === 1 => throw StripeError::refusedValue("{$name} cannot be negative.", $params->name($name)),
                default => throw StripeError::notAnInteger($params->name($name)),
            };
        }
        if ($decimal === null) {
            return null;
        }
        if (preg_match('/^([0-9]{1,18})(?:\.([0-9]{1,12}))?$/', $decimal, $match) !== 1) {
            throw StripeError::refusedValue("{$name}_decimal takes a positive number with at most 12 decimal places.", $params->name("{$name}_decimal"));
        }
        $fraction = rtrim($match[2] ?? '', '0');

        return (int) $match[1].($fraction === '' ? '' : ".{$fraction}");
    }

    /**
     * Stripe ignores tiers without a billing_scheme. The errors come from Stripe test mode, checked on 2026-12-28.
     *
     * @link https://docs.stripe.com/api/prices/create#create_price-tiers
     *
     * @return array{'graduated'|'volume'|null, list<Tier>}
     */
    private function tiers(Parameters $params): array
    {
        $scheme = $params->string('billing_scheme');
        $mode = $params->string('tiers_mode');
        if (! in_array($scheme, ['per_unit', 'tiered', null], true)) {
            throw StripeError::refusedValue('billing_scheme takes per_unit or tiered.', 'billing_scheme');
        }
        if (! in_array($mode, ['graduated', 'volume', null], true)) {
            throw StripeError::refusedValue('tiers_mode takes graduated or volume.', 'tiers_mode');
        }
        if ($params->isEmpty('tiers')) {
            throw StripeError::emptyParameter('tiers');
        }
        $tiers = [];
        foreach ($params->each('tiers') as $given) {
            $tiers[] = $this->tier($given, $tiers === [] ? null : $tiers[count($tiers) - 1]);
        }
        // Checked in Stripe test mode on 2026-12-29 for a plan, which has the other name.
        if ($tiers !== [] && ($params->has('transform_quantity') || $params->has('transform_usage'))) {
            throw StripeError::refusedValue('A price takes tiers or packages, not both.', 'tiers');
        }
        if ($scheme === null) {
            return [null, []];
        }
        if ($scheme === 'per_unit') {
            return $tiers === [] && $mode === null
                ? [null, []]
                : throw StripeError::refusedValue('A price with the billing_scheme per_unit takes no tiers.', $tiers === [] ? 'tiers_mode' : 'tiers');
        }
        if ($tiers === [] || $mode === null) {
            $missing = $tiers === [] ? 'tiers' : 'tiers_mode';
            throw StripeError::refusedValue("A price with the billing_scheme tiered needs {$missing}.", $missing);
        }
        if ($tiers[count($tiers) - 1]->upTo !== null) {
            throw StripeError::refusedValue('The last tier needs an up_to of inf.', 'tiers['.(count($tiers) - 1).'][up_to]');
        }
        if (! $params->has('recurring')) {
            throw StripeError::refusedValue('A price for one payment cannot have tiers.', 'interval');
        }

        return [$mode, $tiers];
    }

    private function tier(Parameters $given, ?Tier $previous): Tier
    {
        $given->ensureOnly(['flat_amount', 'flat_amount_decimal', 'unit_amount', 'unit_amount_decimal', 'up_to']);
        $upTo = $given->required('up_to');
        if ($upTo !== 'inf' && preg_match('/^-?[0-9]{1,18}$/', $upTo) !== 1) {
            throw StripeError::refusedValue('The up_to of a tier is a whole number or inf.', $given->name('up_to'));
        }
        $end = $upTo === 'inf' ? null : (int) $upTo;
        if ($end !== null && $end < 1) {
            throw StripeError::notAnInteger($given->name('up_to'));
        }
        if ($previous !== null && ($previous->upTo === null || ($end !== null && $end <= $previous->upTo))) {
            throw StripeError::refusedValue('Every tier has to end after the one before it, and only the last one with inf.', $given->name('up_to'));
        }
        $unit = $this->decimal($given, 'unit_amount');
        $flat = $this->decimal($given, 'flat_amount');
        if ($unit === null && $flat === null) {
            throw StripeError::refusedValue('A tier needs a unit_amount or a flat_amount.', 'amount');
        }
        if ($flat !== null && Price::whole($flat) === null) {
            throw StripeError::refusedValue('The flat amount of a tier is a whole number of the smallest currency unit.', 'flat_amount_decimal');
        }

        return new Tier($end, $unit, Price::whole($flat));
    }

    /**
     * A plan has another name for it.
     *
     * @link https://docs.stripe.com/api/prices/create#create_price-transform_quantity
     *
     * @return array{divide_by: int, round: string}|null
     */
    private function transform(Parameters $params): ?array
    {
        $name = $params->has('transform_usage') ? 'transform_usage' : 'transform_quantity';
        if (! $params->has($name)) {
            return null;
        }
        if ($params->isEmpty($name)) {
            throw StripeError::emptyParameter($name);
        }
        $given = $params->nested($name, null);
        $given->ensureOnly(['divide_by', 'round']);
        $by = $given->required('divide_by');
        $round = $given->required('round');
        if (preg_match('/^-?[0-9]{1,18}$/', $by) !== 1) {
            throw StripeError::notAnInteger($given->name('divide_by'));
        }
        if ((int) $by < 2) {
            throw StripeError::refusedValue('divide_by is 2 or more.', $given->name('divide_by'));
        }
        if (! in_array($round, ['down', 'up'], true)) {
            throw StripeError::refusedValue('round takes up or down.', $given->name('round'));
        }

        return ['divide_by' => (int) $by, 'round' => $round];
    }

    /**
     * @link https://docs.stripe.com/api/prices/create#create_price-recurring
     *
     * @return array{interval: string, interval_count: int}
     */
    private function recurring(Parameters $params): array
    {
        $interval = $params->required('interval');
        $longest = self::LONGEST_INTERVAL[$interval]
            ?? throw StripeError::refusedValue('The interval of a price is day, week, month or year.', $params->name('interval'));
        $count = $params->amount('interval_count', $params->string('interval_count') ?? '1');
        if ($count > $longest) {
            throw StripeError::refusedValue("A price with the interval {$interval} can have an interval_count of at most {$longest}.", $params->name('interval_count'));
        }

        return ['interval' => $interval, 'interval_count' => $count];
    }

    /** Products can have an ID of your own, so two accounts can use the same one. */
    private function slot(string $id, ?string $account): string
    {
        return $account.' '.$id;
    }
}
