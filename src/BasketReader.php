<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * Reads the line_items of Checkout, payment links and quotes.
 *
 * The errors come from Stripe test mode, checked on 2026-12-28.
 *
 * @internal
 *
 * @link https://docs.stripe.com/api/checkout/sessions/create#create_checkout_session-line_items
 */
final readonly class BasketReader
{
    /** Of one line in Checkout. Checked in Stripe test mode on 2026-12-30. */
    private const MOST = 10_000_000_000;

    public function __construct(private Library $library, private Catalogue $catalogue) {}

    /** Null when there is no such price. */
    public function isRecurring(string $price, ?string $account): ?bool
    {
        $known = $this->catalogue->price($price, $account);

        return $known === null ? null : $known->recurring !== null;
    }

    /**
     * @param  array<array-key, mixed>  $given  What Input has read.
     * @param  bool  $isTrial  Whether plans cost nothing yet.
     * @param  array{}|null  $metadata  What a line without metadata shows.
     * @param  array<int, string>  $ids  Of the lines that were there before, by place.
     * @param  string|null  $wanted  The currency of everything. Null for that of the prices.
     * @param  int  $first  The place of the first line in the request, for the errors.
     */
    public function read(array $given, ?string $account, bool $isTrial = false, BasketKind $for = BasketKind::Checkout, ?array $metadata = [], array $ids = [], ?string $wanted = null, int $first = 0): Basket
    {
        $lines = $extras = [];
        $currency = null;
        foreach (array_values($given) as $position => $one) {
            $place = $position + $first;
            $one = is_array($one) ? $one : [];
            $price = $this->price($one, $account, $place, $for);
            if ($wanted !== null) {
                $price = $price->in($wanted) ?? throw StripeError::refusedValue("The price {$price->id} is in {$price->currency}, and has no option for {$wanted}.", "line_items[{$place}]".(isset($one['price']) ? '[price]' : '[price_data]'));
            }
            if ($currency !== null && $price->currency !== $currency) {
                throw StripeError::refusedValue("All prices need the same currency. {$price->id} is in {$price->currency}, not in {$currency}.", "line_items[{$place}]");
            }
            $currency = $price->currency;
            if ($price->custom !== null) {
                self::ensureChoosable($given, $for);
            }
            $count = $this->quantity(is_int($one['quantity'] ?? null) ? $one['quantity'] : null, $price, $for, "line_items[{$place}]");
            $item = new InvoiceItem('', $price, $count, $isTrial && $price->recurring !== null ? 0 : $price->custom['preset'] ?? $price->total($count), $account);
            $item->isInTrial = $isTrial && $price->recurring !== null;
            $item->description = $this->catalogue->nameOf($price);
            $item->taxRates = $this->rates($one['tax_rates'] ?? null, $account, "line_items[{$place}][tax_rates]");
            $lines[] = $line = InvoiceLine::ofItem($item, $ids[$position] ?? null);
            $adjustable = $one['adjustable_quantity'] ?? null;
            $extras[$line->id] = [
                'adjustable_quantity' => is_array($adjustable) ? Basket::adjustment($adjustable) : null,
                'metadata' => is_array($one['metadata'] ?? null) ? $one['metadata'] : $metadata,
            ];
        }

        return new Basket($lines, [], extras: $extras);
    }

    /**
     * A price that the customer chooses is the only thing that they buy.
     *
     * Checked in Stripe test mode on 2026-12-29.
     *
     * @link https://docs.stripe.com/payments/checkout/pay-what-you-want
     *
     * @param  array<array-key, mixed>  $given
     */
    private static function ensureChoosable(array $given, BasketKind $for): void
    {
        $line = array_values($given)[0] ?? null;
        $error = match (true) {
            $for === BasketKind::Quote => StripeError::refusedValue('A quote takes no price whose amount the customer chooses.'),
            count($given) > 1 => StripeError::refusedValue('A price whose amount the customer chooses has to be the only line.', 'line_items'),
            is_array($line) && ($line['quantity'] ?? 1) !== 1 => StripeError::refusedValue('A price whose amount the customer chooses takes a quantity of 1.', $for === BasketKind::PaymentLink ? 'line_items[0][quantity]' : 'line_items[0].quantity'),
            is_array($line) && isset($line['adjustable_quantity']) => StripeError::refusedValue('A price whose amount the customer chooses takes no adjustable_quantity.', 'line_items[0].adjustable_quantity'),
            default => null,
        };
        if ($error !== null) {
            throw $error;
        }
    }

    /**
     * How many a line has. A price that is billed by usage takes no quantity, not even zero.
     *
     * Checked in Stripe test mode on 2026-12-29, on 2023-10-16, 2025-08-27.basil and 2026-12-16.endive.
     *
     * @param  int|null  $sent  Null when the line names none.
     */
    private function quantity(?int $sent, Price $price, BasketKind $for, string $line): int
    {
        if ($for === BasketKind::Quote) {
            return match (true) {
                $sent !== null && $sent < 0 => throw StripeError::refusedValue('A quantity cannot be negative.', "{$line}[quantity]"),
                $sent !== null && $price->isMetered() => throw self::takesNoQuantity($line),
                default => $sent ?? 1, // Also of a price that is billed by usage.
            };
        }
        if ($sent === null) {
            return match (true) {
                $for === BasketKind::PaymentLink => throw StripeError::missingParameter("{$line}[quantity]"),
                $price->isMetered() => 0,
                default => throw StripeError::refusedValue('This line needs a quantity.', $line),
            };
        }

        return match (true) {
            $sent < 1 || $sent > self::MOST => throw StripeError::notAnInteger("{$line}[quantity]"),
            // A payment link does not sell such a price at all.
            $price->isMetered() => throw self::takesNoQuantity($for === BasketKind::PaymentLink ? "{$line}[price]" : $line),
            default => $sent,
        };
    }

    private static function takesNoQuantity(string $param): StripeError
    {
        return StripeError::refusedValue('A price that is billed by usage takes no quantity, and a payment link cannot sell one.', $param);
    }

    /**
     * Whether a line can be in a currency. One without a price that exists has an error of its own later.
     *
     * @param  array<array-key, mixed>  $line
     */
    public function isSoldIn(array $line, string $currency, ?string $account): bool
    {
        if (is_string($line['price'] ?? null)) {
            $price = $this->catalogue->price($line['price'], $account);

            return $price === null || $price->in($currency) !== null;
        }
        $given = is_array($line['price_data'] ?? null) ? $line['price_data']['currency'] ?? null : null;

        return ! is_string($given) || strtolower($given) === $currency;
    }

    /** @param  array<array-key, mixed>  $given */
    private function price(array $given, ?string $account, int $place, BasketKind $for): Price
    {
        $id = $given['price'] ?? null;
        if (is_string($id)) {
            $price = $this->catalogue->price($id, $account) ?? throw StripeError::noSuchPrice($id, "line_items[{$place}][price]");

            if ($this->catalogue->product($price->product, $account)?->isActive === false) { // Checked in Stripe test mode on 2026-12-31.
                throw match ($for) {
                    BasketKind::Quote => StripeError::rule("You cannot add deleted or archived products to a quote. Product {$price->product} is deleted or archived."),
                    BasketKind::PaymentLink => StripeError::refusedValue('Payment Links cannot include a price with an inactive product.', "line_items[{$place}][price]"),
                    BasketKind::Checkout => StripeError::refusedValue("Price `{$id}` is not available to be purchased because its product is not active.", "line_items[{$place}][price]"),
                };
            }

            return $price->isActive ? $price : throw StripeError::refusedValue("The price {$id} is not active.", "line_items[{$place}]");
        }
        $data = is_array($given['price_data'] ?? null) ? $given['price_data'] : throw match ($for) { // Checked in Stripe test mode on 2027-01-01.
            BasketKind::Quote => StripeError::refusedValue('When creating a new line item, you must specify either `price` or `price_data`.'),
            BasketKind::PaymentLink => StripeError::refusedValue('Must provide price or price_data.', code: 'parameter_missing'),
            BasketKind::Checkout => StripeError::refusedValue('You must provide one of `price` or `price_data` for each line item when using prices.', "line_items[{$place}]"),
        };
        $product = is_array($data['product_data'] ?? null) ? $this->product($data['product_data'], $account) : $data['product'] ?? null;
        if (! is_string($product)) {
            throw StripeError::refusedValue('price_data needs a product or product_data.', "line_items[{$place}][price_data]");
        }
        if ($this->catalogue->product($product, $account) === null) {
            throw StripeError::noSuchProduct($product, "line_items[{$place}][price_data][product]");
        }
        $amount = $data['unit_amount'] ?? $data['unit_amount_decimal'] ?? null;
        if (! is_numeric($amount) || $amount < 0) {
            throw StripeError::refusedValue('price_data needs a unit_amount or a unit_amount_decimal.', "line_items[{$place}][price_data]");
        }
        $recurring = is_array($data['recurring'] ?? null) && is_string($data['recurring']['interval'] ?? null) ? $data['recurring'] : null;
        $price = new Price(
            $product,
            strtolower(is_string($data['currency'] ?? null) ? $data['currency'] : ''),
            (string) $amount,
            $recurring === null ? null : ['interval' => $recurring['interval'], 'interval_count' => is_int($recurring['interval_count'] ?? null) ? $recurring['interval_count'] : 1],
            is_string($data['tax_behavior'] ?? null) ? $data['tax_behavior'] : 'unspecified',
            $account,
        );
        $price->isActive = false; // Checked in Stripe test mode on 2026-12-28.
        $this->catalogue->add($price);

        return $price;
    }

    /**
     * Stripe sends no event about it, and it cannot be used again.
     *
     * @param  array<array-key, mixed>  $data
     */
    private function product(array $data, ?string $account): string
    {
        $product = new Product(Id::make('prod'), is_string($data['name'] ?? null) ? $data['name'] : '', $account);
        $product->description = is_string($data['description'] ?? null) ? $data['description'] : null;
        $product->images = array_values(array_filter(is_array($data['images'] ?? null) ? $data['images'] : [], is_string(...)));
        $product->metadata = is_array($data['metadata'] ?? null) ? $data['metadata'] : [];
        $product->unitLabel = is_string($data['unit_label'] ?? null) ? $data['unit_label'] : null;
        $product->taxCode = is_string($data['tax_code'] ?? null) && $data['tax_code'] !== '' ? TaxCodes::ensure($data['tax_code']) : null;
        $product->isActive = false;
        $this->catalogue->add($product);

        return $product->id;
    }

    /** @return list<Record> */
    public function rates(mixed $given, ?string $account, string $param): array
    {
        $rates = [];
        foreach (is_array($given) ? array_values($given) : [] as $position => $id) {
            $id = is_string($id) ? $id : '';
            $rates[] = $this->library->record('tax_rate', $id, $account) ?? throw StripeError::noSuch(400, 'tax rate', $id, "{$param}[{$position}]");
        }

        return $rates;
    }
}
