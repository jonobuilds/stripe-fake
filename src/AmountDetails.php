<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * What the amount of a payment is made of, which can lower the fee of a card payment.
 *
 * Checked in Stripe test mode on 2026-12-30.
 *
 * @internal
 *
 * @link https://docs.stripe.com/payments/payment-line-items
 */
final readonly class AmountDetails
{
    private const NAME = 'amount_details';

    private const MOST_LINES = 200;

    /**
     * @param  array<string, mixed>  $parts  The discount, the tax and the shipping.
     * @param  list<Record>  $lines
     * @param  bool  $isStrict  Whether Stripe refuses an amount that is not the sum of the lines.
     */
    public function __construct(private array $parts = [], private array $lines = [], private bool $isStrict = true, private ?int $amount = null) {}

    /** After a request, which changes only the parts that it names. */
    public function with(Parameters $params, int $amount, ?string $account): self
    {
        if (! $params->has(self::NAME)) {
            return $this->ensured($amount);
        }
        if ($params->isEmpty(self::NAME)) {
            return new self;
        }
        $given = $params->typed(self::NAME, self::types($params)) ?? [];
        $isStrict = ($given['enforce_arithmetic_validation'] ?? true) !== false;
        $lines = $this->lines;
        if (array_key_exists('line_items', $given)) {
            $lines = [];
            foreach (is_array($given['line_items']) ? array_values($given['line_items']) : [] as $place => $line) {
                $lines[] = self::line(is_array($line) ? Library::named($line) : [], self::NAME."[line_items][{$place}]", $account);
            }
            if (count($lines) > self::MOST_LINES) {
                throw StripeError::refusedValue('A payment has at most '.self::MOST_LINES.' line items.', self::NAME.'[line_items]');
            }
        }
        $parts = array_filter(array_diff_key($given, ['enforce_arithmetic_validation' => 1, 'line_items' => 1]) + $this->parts, fn (mixed $part): bool => $part !== null);

        return (new self($parts, $lines, $isStrict))->ensured($amount);
    }

    /** Refuses an amount that is not the sum of the lines, unless the application said that Stripe should not. */
    public function ensured(int $amount): self
    {
        foreach (['discount_amount' => 'discount_amount', 'tax' => 'tax'] as $part => $ofLine) {
            if (isset($this->parts[$part]) && array_filter($this->lines, fn (Record $line): bool => isset($line->values[$ofLine])) !== []) {
                throw StripeError::refusedValue("Give the {$part} either for the whole payment or for its line items.", self::NAME);
            }
        }
        $sum = $this->sum();
        if ($this->isStrict && $sum !== null && $sum !== $amount) {
            throw StripeError::refusedValue("The line items, tax, shipping and discounts come to {$sum}, but the amount is {$amount}.", self::NAME);
        }

        return new self($this->parts, $this->lines, $this->isStrict, $amount);
    }

    /** @return array<string, mixed> As a payment shows it, without its lines. */
    public function toArray(): array
    {
        $shown = $this->parts;
        if (is_array($shown['shipping'] ?? null)) {
            $shown['shipping'] += ['amount' => null, 'from_postal_code' => null, 'to_postal_code' => null];
        }
        $sum = $this->sum();
        if ($sum !== null && $this->amount !== null && $sum !== $this->amount) {
            $shown['error'] = ['code' => 'amount_details_amount_mismatch', 'message' => "The line items, tax, shipping and discounts come to {$sum}, but the amount is {$this->amount}."];
        }

        return $shown;
    }

    /** @return list<Record> */
    public function lines(): array
    {
        return $this->lines;
    }

    /** @return array<string, mixed> The list that a payment shows only when a request expands it. */
    public function listed(string $payment, ApiVersion $version): array
    {
        return ['object' => 'list', 'data' => array_map(fn (Record $line): array => $line->toArray($version), $this->lines), 'has_more' => false, 'url' => "/v1/payment_intents/{$payment}/amount_details_line_items"];
    }

    /** What the amount should be, or null without lines. */
    private function sum(): ?int
    {
        if ($this->lines === []) {
            return null;
        }
        $shipping = $this->parts['shipping'] ?? null;
        $sum = self::whole(is_array($shipping) ? $shipping['amount'] ?? 0 : 0) + self::tax($this->parts['tax'] ?? null) - self::whole($this->parts['discount_amount'] ?? 0);
        foreach ($this->lines as $line) {
            $sum += $line->number('unit_cost') * $line->number('quantity') - $line->number('discount_amount') + self::tax($line->values['tax'] ?? null);
        }

        return $sum;
    }

    private static function tax(mixed $tax): int
    {
        return self::whole(is_array($tax) ? $tax['total_tax_amount'] ?? 0 : 0);
    }

    private static function whole(mixed $number): int
    {
        return is_int($number) ? $number : 0;
    }

    /** @param  array<string, mixed>  $given */
    private static function line(array $given, string $name, ?string $account): Record
    {
        if (self::whole($given['quantity'] ?? 0) < 1) {
            throw StripeError::refusedValue("{$name}[quantity] is at least 1.", "{$name}[quantity]");
        }
        foreach (['product_name' => 1024, 'product_code' => 12, 'unit_of_measure' => 12] as $part => $most) {
            if (is_string($given[$part] ?? null) && mb_strlen($given[$part]) > $most) {
                throw StripeError::refusedValue("{$name}[{$part}] has at most {$most} characters.", "{$name}[{$part}]");
            }
        }

        return new Record('payment_intent_amount_details_line_item', Id::make('uli'), $account, $given + ['discount_amount' => null, 'payment_method_options' => null, 'product_code' => null, 'tax' => null, 'unit_of_measure' => null]);
    }

    /** @return array<array-key, mixed>|null */
    private static function types(Parameters $params): ?array
    {
        $types = Specification::parameters('POST /v1/payment_intents', $params->version())[self::NAME] ?? null;

        return is_array($types) ? $types : null;
    }
}
