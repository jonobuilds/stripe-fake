<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * What Stripe says about a row of a file with products, stock, prices or promotions. Each of about 230 rows was checked in Stripe test mode on 2026-12-30,
 * and so was what Stripe accepts although its documentation does not, such as a sale price above the price.
 *
 * @internal
 *
 * @link https://docs.stripe.com/agentic-commerce/product-catalog
 */
final class CatalogueChecks
{
    /** The columns that every file needs, and every row a value in. */
    public const MANDATORY = [
        'product' => ['id'], 'inventory' => ['id', 'availability'], 'pricing' => ['id', 'price'],
        'promotion' => ['promotion_id', 'title', 'active_period', 'benefit_type', 'target_selection', 'application_type'],
    ];

    /** @link https://www.iso.org/iso-3166-country-codes.html */
    private const COUNTRIES = 'AD AE AF AG AI AL AM AO AQ AR AS AT AU AW AX AZ BA BB BD BE BF BG BH BI BJ BL BM BN BO BQ BR BS BT BV BW BY BZ CA CC CD CF CG CH CI CK CL CM CN CO CR CU CV CW CX CY CZ DE DJ DK DM DO DZ EC EE EG EH ER ES ET FI FJ FK FM FO FR GA GB GD GE GF GG GH GI GL GM GN GP GQ GR GS GT GU GW GY HK HM HN HR HT HU ID IE IL IM IN IO IQ IR IS IT JE JM JO JP KE KG KH KI KM KN KP KR KW KY '
        .'KZ LA LB LC LI LK LR LS LT LU LV LY MA MC MD ME MF MG MH MK ML MM MN MO MP MQ MR MS MT MU MV MW MX MY MZ NA NC NE NF NG NI NL NO NP NR NU NZ OM PA PE PF PG PH PK PL PM PN PR PS PT PW PY QA RE RO RS RU RW SA SB SC SD SE SG SH SI SJ SK SL SM SN SO SR SS ST SV SX SY SZ TC TD TF TG TH TJ TK TL TM TN TO TR TT TV TW TZ UA UG UM US UY UZ VA VC VE VG VI VN VU WF WS YE YT ZA ZM ZW';

    private const LABELS = ['custom_label_0', 'custom_label_1', 'custom_label_2', 'custom_label_3', 'custom_label_4'];

    private const RELATIONS = ['upsell', 'cross_sell', 'substitute', 'accessory'];

    private const TARGETS = ['target_ids', 'target_item_group_ids', 'excluded_ids', 'excluded_item_group_ids'];

    private const WARNINGS = ['legal_disclaimer', 'safety_warning', 'prop_65'];

    /** @var list<array{string, string}> The column and what is wrong with it. */
    private array $problems = [];

    /** An unknown country, which Stripe finds only after the rest. */
    private bool $isCountryWrong = false;

    /** @param  array<string, string>  $row */
    private function __construct(private readonly array $row) {}

    /**
     * @param  array<string, string>  $row  By column, without the spaces around a value.
     * @return list<array{string, string}>
     */
    public static function of(string $feed, array $row): array
    {
        $checks = new self($row);
        match ($feed) {
            'product' => $checks->product(),
            'inventory' => $checks->stock(false),
            'pricing' => $checks->prices(),
            default => $checks->promotion(),
        };

        return $checks->isCountryWrong ? [...$checks->problems, ['validation', 'Invalid country code']] : $checks->problems;
    }

    private function value(string $name): string
    {
        return $this->row[$name] ?? '';
    }

    private function has(string $name): bool
    {
        return $this->value($name) !== '';
    }

    private function add(string $name, string $why): void
    {
        $this->problems[] = [$name, $why];
    }

    private function product(): void
    {
        $this->text('id', 100);
        $this->needed('title');
        $this->text('title', 150);
        $this->needed('description');
        $this->text('description', 5000);
        $this->needed('link');
        $this->address('link');
        $this->text('brand', 70);
        $this->number();
        $this->text('mpn', 70);
        if (! $this->has('gtin') && ! $this->has('mpn')) {
            $this->add('mpn', 'mpn is required when gtin is missing or blank');
        }
        $this->needed('image_link');
        $this->address('image_link');
        foreach ($this->entries('additional_image_link') as $place => $url) {
            if (! self::isAddress($url)) {
                $this->add('additional_image_link', "additional_image_link URL {$place} must start with http:// or https://");
            }
        }
        $this->address('video_link');
        $this->address('model_3d_link');
        $this->oneOf('condition', ['new', 'refurbished', 'used']);
        if (! $this->has('google_product_category') && ! $this->has('product_category')) {
            $this->add('product_category', 'product_category is required when google_product_category is missing or blank');
        }
        $this->oneOf('age_group', ['newborn', 'infant', 'toddler', 'kids', 'adult']);
        $this->text('material', 100);
        foreach (['length', 'width', 'height'] as $name) {
            $this->shaped($name, '/^\d+(\.\d+)? (cm|in)$/D', "{$name} must be '<number> cm' or '<number> in'");
        }
        $this->shaped('weight', '/^\d+(\.\d+)? (lb|oz|g|kg)$/D', "weight must be '<number> lb|oz|g|kg'");
        $this->text('item_group_id', 70);
        $this->text('color', 100);
        $this->text('size', 20);
        if ($this->has('size_system')) {
            strlen($this->value('size_system')) === 2 ? $this->country($this->value('size_system')) : $this->add('size_system', 'size_system must be a 2-letter country code');
        }
        $this->oneOf('gender', ['male', 'female', 'unisex']);
        $this->variants();
        $this->stock();
        $this->shaped('expiration_date', '/^\d{4}-\d\d-\d\d$/D', 'expiration_date must be YYYY-MM-DD');
        $this->prices();
        $this->taxes();
        $this->fees();
        $this->shipping();
        $this->ratings();
        $this->lists();
        if (self::isNegative($this->value('age_restriction'))) {
            $this->add('age_restriction', 'age_restriction must be a non-negative integer');
        }
        foreach (self::LABELS as $name) {
            if (mb_strlen($this->value($name)) > 100) {
                $this->add($name, "{$name} must be 100 characters or fewer");
            }
        }
    }

    private function needed(string $name): void
    {
        $this->has($name) || $this->add($name, "{$name} is required");
    }

    private function text(string $name, int $most): void
    {
        if (mb_strlen($this->value($name)) > $most) {
            $this->add($name, "{$name} must be at most {$most} characters");
        }
    }

    private static function isAddress(string $url): bool
    {
        return mb_strlen($url) <= 2000 && preg_match('#^https?://[^\s/]+(/\S*)?$#Di', $url) === 1;
    }

    private function address(string $name): void
    {
        if ($this->has($name) && ! self::isAddress($this->value($name))) {
            $this->add($name, "{$name} must start with http:// or https://");
        }
    }

    /** @param  list<string>  $words */
    private function oneOf(string $name, array $words): void
    {
        if ($this->has($name) && ! in_array($this->value($name), $words, true)) {
            $this->add($name, "{$name} must be one of: ".implode(', ', $words));
        }
    }

    private function shaped(string $name, string $pattern, string $why): void
    {
        if ($this->has($name) && preg_match($pattern, $this->value($name)) !== 1) {
            $this->add($name, $why);
        }
    }

    /** @return array<int, string> What stands between the commas, from 1 on. */
    private function entries(string $name): array
    {
        $entries = $this->has($name) ? array_map(trim(...), explode(',', $this->value($name))) : [];

        return $entries === [] ? [] : array_combine(range(1, count($entries)), $entries);
    }

    /** Only a number below 0 is refused. Stripe took 1.5 and x. */
    private static function isNegative(string $value): bool
    {
        return is_numeric($value) && (float) $value < 0;
    }

    private static function isCountry(string $code): bool
    {
        return in_array($code, explode(' ', self::COUNTRIES), true);
    }

    private function country(string $country): void
    {
        $this->isCountryWrong = $this->isCountryWrong || ! self::isCountry($country);
    }

    /** @link https://www.gs1.org/services/how-calculate-check-digit-manually */
    private function number(): void
    {
        $number = $this->value('gtin');
        if ($number === '') {
            return;
        }
        if (! ctype_digit($number)) {
            $this->add('gtin', 'gtin must be numeric');

            return;
        }
        $this->text('gtin', 50);
        $sum = 0;
        foreach (str_split(strrev($number)) as $place => $digit) {
            $sum += (int) $digit * ($place % 2 === 0 ? 1 : 3);
        }
        if (! in_array(strlen($number), [8, 12, 13, 14], true) || $sum % 10 !== 0) {
            $this->add('gtin', 'The gtin provided is not a valid global standard number.');
        }
    }

    private function variants(): void
    {
        foreach ([1, 2, 3] as $number) {
            [$name, $value] = ["custom_variant_option_name_{$number}", "custom_variant_option_value_{$number}"];
            if ($this->has($name) && ! $this->has($value)) {
                $this->add($value, "{$value} is required when {$name} is provided");
            }
            if ($this->has($value) && ! $this->has($name)) {
                $this->add($name, "{$name} is required when {$value} is provided");
            }
            $before = $number - 1;
            if ($number > 1 && ($this->has($name) || $this->has($value)) && ! $this->has("custom_variant_option_name_{$before}")) {
                $this->add($name, "{$name} and {$value} require custom_variant_option_name_{$before} and custom_variant_option_value_{$before} to be defined first");
            }
        }
    }

    /** @param  bool  $isWhole  Whether the row has all of a product. In a file with stock only, Stripe takes one without a quantity. */
    private function stock(bool $isWhole = true): void
    {
        $this->needed('availability');
        $this->oneOf('availability', ['in_stock', 'out_of_stock', 'preorder', 'backorder']);
        if ($this->value('availability') === 'preorder' && ! $this->has('availability_date')) {
            $this->add('availability_date', "availability_date is required when availability is 'preorder'");
        }
        $this->shaped('availability_date', '/^\d{4}-\d\d-\d\d$/D', 'availability_date must be YYYY-MM-DD');
        $isNotTracked = strtolower($this->value('inventory_not_tracked')) === 'true';
        if ($isNotTracked && $this->has('inventory_quantity')) {
            $this->add('inventory_quantity', 'inventory_quantity must be blank when inventory_not_tracked is true');
        }
        if ($isWhole && ! $isNotTracked && ! $this->has('inventory_quantity')) {
            $this->add('inventory_quantity', 'inventory_quantity is required when inventory_not_tracked is false');
        }
        if (! $isNotTracked && self::isNegative($this->value('inventory_quantity'))) {
            $this->add('inventory_quantity', 'inventory_quantity must be a non-negative integer');
        }
    }

    private function prices(): void
    {
        $this->needed('price');
        $this->money('price', '15.00 USD');
        $this->money('sale_price', '12.99 USD');
        $this->shaped('sale_price_effective_date', '#^\d{4}-\d\d-\d\d/\d{4}-\d\d-\d\d$#D', "sale_price_effective_date must be 'YYYY-MM-DD/YYYY-MM-DD'");
    }

    private static function isMoney(string $value): bool
    {
        return preg_match('/^\d+(\.\d+)? [A-Z]{3}$/D', $value) === 1;
    }

    private function money(string $name, string $example): void
    {
        $value = $this->value($name);
        if ($value === '') {
            return;
        }
        if (! self::isMoney($value)) {
            $this->add($name, "{$name} must be 'amount CCC', e.g. '{$example}'");

            return;
        }
        [$amount, $currency] = explode(' ', $value);
        $most = ChargeLimits::decimals(strtolower($currency));
        if ($most === null) {
            $this->add($name, "{$name} currency {$currency} is not supported");
        } elseif (strlen(explode('.', $amount)[1] ?? '') > $most) {
            $this->add($name, "{$name} has more decimal places than {$currency} supports ({$most})");
        }
    }

    private function taxes(): void
    {
        $code = $this->value('stripe_product_tax_code');
        if ($code !== '' && ! str_starts_with($code, 'txcd_')) {
            $this->add('stripe_product_tax_code', 'stripe_product_tax_code should have txcd_ prefix');
        } elseif ($code !== '' && ! isset(TaxCodes::all()[$code])) {
            $this->add('stripe_product_tax_code', 'stripe_product_tax_code is invalid');
        }
        if ($this->has('third_party_tax_code')) {
            [$provider, $other] = explode(':', $this->value('third_party_tax_code'), 2) + [1 => null];
            $why = match (true) {
                $other === null => "third_party_tax_code must be in format 'provider:tax_code'",
                ! in_array($provider, ['anrok', 'sphere'], true) => 'third_party_tax_code provider must be one of: anrok, sphere',
                $provider === 'anrok' && mb_strlen($other) > 120 => 'anrok product_id must be at most 120 characters',
                $provider === 'sphere' && ! ctype_digit($other) => 'sphere tax_code format is invalid',
                default => null,
            };
            $why === null || $this->add('third_party_tax_code', $why);
        }
        $this->oneOf('tax_behavior', ['inclusive', 'exclusive']);
    }

    private function fees(): void
    {
        foreach ($this->entries('applicable_fees') as $place => $entry) {
            $parts = array_map(trim(...), explode(':', $entry));
            if (! in_array(count($parts), [4, 5], true)) {
                $this->add('applicable_fees', "entry {$place} must be 'CC:region:fee_label:amount CCC'");

                continue;
            }
            if (! self::isMoney($parts[3])) {
                $this->add('applicable_fees', "fee_amount '{$parts[3]}' must be 'amount CCC'");
            }
            $basis = $parts[4] ?? 'per_item';
            if (! in_array($basis, ['per_item', 'per_order'], true)) {
                $this->add('applicable_fees', "entry {$place} fee_basis '{$basis}' must be 'per_item' or 'per_order'");
            }
            $this->country($parts[0]);
        }
    }

    private function shipping(): void
    {
        foreach ($this->entries('shipping') as $place => $entry) {
            $parts = array_map(trim(...), explode(':', $entry));
            if (! in_array(count($parts), [4, 5], true)) {
                $this->add('shipping', "entry {$place} must be either 'CC:delivery_option:service:speed_range:amount CCC' or 'CC:delivery_option:service:amount CCC'");

                continue;
            }
            $this->country($parts[0]);
            $this->area('shipping', $place, $parts[0], $parts[1]);
            if (isset($parts[4]) && preg_match('/^\d+-\d+$/D', $parts[3]) !== 1) {
                $this->add('shipping', "speed_range '{$parts[3]}' in entry {$place} must be 'min-max' days");
            }
            $price = $parts[4] ?? $parts[3];
            if (! self::isMoney($price)) {
                $this->add('shipping', "price '{$price}' in entry {$place} must be 'amount CCC'");
            }
        }
        $this->oneOf('shipping_cost_basis', ['per_order', 'per_item']);
        $this->oneOf('shipping_tax_behavior', ['inclusive', 'exclusive']);
        foreach ($this->entries('free_shipping_threshold') as $place => $entry) {
            $parts = array_map(trim(...), explode(':', $entry));
            if (count($parts) !== 4) {
                $this->add('free_shipping_threshold', "entry {$place} must be 'CC:region:service:amount CCC'");

                continue;
            }
            if (! self::isMoney($parts[3])) {
                $this->add('free_shipping_threshold', "price_threshold '{$parts[3]}' in entry {$place} must be 'amount CCC'");
            }
            $this->country($parts[0]);
        }
        foreach ($this->entries('shipping_exclusions') as $place => $entry) {
            $parts = array_map(trim(...), explode(':', $entry));
            if (! in_array(count($parts), [2, 3], true)) {
                $this->add('shipping_exclusions', "entry {$place} must be 'CC:delivery_area' or 'CC:delivery_area:service'");

                continue;
            }
            $this->area('shipping_exclusions', $place, $parts[0], $parts[1]);
        }
    }

    /** A postal code is one with a digit in it, and only the United States have them here. */
    private function area(string $name, int $place, string $country, string $area): void
    {
        if ($country !== 'US' && preg_match('/\d/', $area) === 1 && self::isCountry($country)) {
            $this->add($name, "postal code '{$area}' in entry {$place} can only be used with country code 'US', got '{$country}'");
        }
    }

    private function ratings(): void
    {
        foreach (['popularity_score' => 5, 'return_rate' => 100] as $name => $most) {
            $value = $this->value($name);
            if (is_numeric($value) && ((float) $value < 0 || (float) $value > $most)) {
                $this->add($name, "{$name} must be between 0 and {$most}");
            }
        }
        $count = $this->value('product_review_count');
        $rating = $this->value('product_review_rating');
        if (self::isNegative($count)) {
            $this->add('product_review_count', 'product_review_count must be a non-negative integer');
        }
        if (is_numeric($count) && (float) $count > 0 && $rating === '') {
            $this->add('product_review_rating', 'product_review_rating is required when product_review_count > 0');
        }
        if ($rating !== '' && (! is_numeric($rating) || (float) $rating < 1 || (float) $rating > 5)) {
            $this->add('product_review_rating', 'product_review_rating must be between 1 and 5');
        }
    }

    private function lists(): void
    {
        foreach ($this->json('product_reviews') as $place => $entry) {
            $review = is_array($entry) ? $entry : [];
            $rating = $review['rating'] ?? null;
            if ($rating === null) {
                $this->add('product_reviews', "entry {$place} rating is required");
            } elseif (! is_int($rating) || $rating < 1 || $rating > 5) {
                $this->add('product_reviews', "entry {$place} rating must be an integer between 1 and 5");
            }
            $this->part('product_reviews', $place, $review, 'title', 150);
            $this->part('product_reviews', $place, $review, 'content', 1000);
        }
        foreach ($this->json('question_and_answer') as $place => $entry) {
            $this->part('question_and_answer', $place, is_array($entry) ? $entry : [], 'q', 1000);
            $this->part('question_and_answer', $place, is_array($entry) ? $entry : [], 'a', 1000);
        }
        foreach ($this->json('product_highlight') as $place => $entry) {
            $text = is_scalar($entry) ? trim((string) $entry) : '';
            if ($text === '') {
                $this->add('product_highlight', "entry {$place} must not be blank");
            } elseif (mb_strlen($text) > 150) {
                $this->add('product_highlight', "entry {$place} must be at most 150 characters");
            }
        }
        $this->relations();
        foreach ($this->entries('product_warning') as $place => $entry) {
            [$type, $message] = explode(':', $entry, 2) + [1 => null];
            $why = match (true) {
                $message === null => "entry {$place} must be in format 'type:message'",
                ! in_array($type, self::WARNINGS, true) => "entry {$place} type '{$type}' must be one of: ".implode(', ', self::WARNINGS),
                mb_strlen($message) > 1000 => "entry {$place} message must be at most 1000 characters",
                default => null,
            };
            $why === null || $this->add('product_warning', $why);
        }
    }

    /** @return array<int, mixed> What is in the list, from 1 on. */
    private function json(string $name): array
    {
        $list = $this->has($name) ? json_decode($this->value($name)) : [];
        $why = match (true) {
            $list === null => "{$name} must be valid JSON",
            ! is_array($list) => "{$name} must be a JSON array",
            count($list) > 30 => "{$name} must have at most 30 entries",
            default => null,
        };
        if ($why !== null) {
            $this->add($name, $why);
        }
        $list = $why === null ? array_map(fn (mixed $entry): mixed => is_object($entry) ? (array) $entry : $entry, $list) : [];

        return $list === [] ? [] : array_combine(range(1, count($list)), $list);
    }

    /** @param  array<array-key, mixed>  $entry */
    private function part(string $name, int $place, array $entry, string $part, int $most): void
    {
        $text = $entry[$part] ?? null;
        if (! is_string($text) || $text === '') {
            $this->add($name, "entry {$place} {$part} is required");
        } elseif (mb_strlen($text) > $most) {
            $this->add($name, "entry {$place} {$part} must be at most {$most} characters");
        }
    }

    private function relations(): void
    {
        $entries = $this->entries('related_products');
        if (count($entries) > 10) {
            $this->add('related_products', 'related_products must have at most 10 entries, got '.count($entries));

            return;
        }
        $targets = [];
        foreach ($entries as $place => $entry) {
            [$type, $target] = explode(':', $entry, 2) + [1 => null];
            $why = match (true) {
                $target === null => "entry {$place} must be of format 'relationship_type:target_product_id'",
                ! in_array($type, self::RELATIONS, true) => "entry {$place} relationship_type '{$type}' must be one of: ".implode(', ', self::RELATIONS),
                $target === $this->value('id') => "entry {$place} target_product_id must not be the same as the product's own id",
                default => null,
            };
            $why === null || $this->add('related_products', $why);
            $targets[] = $target;
        }
        if (count(array_unique($targets)) < count($targets)) {
            $this->add('related_products', 'related_products must not contain duplicate target_product_id (each related product can only be specified once)');
        }
    }

    private function promotion(): void
    {
        $this->text('promotion_id', 100);
        $this->text('title', 150);
        $this->address('link');
        $this->period();
        $benefit = $this->value('benefit_type');
        $this->oneOf('benefit_type', ['percent_off', 'amount_off', 'free_shipping']);
        foreach (['percent_off', 'amount_off'] as $name) {
            if ($benefit === $name && ! $this->has($name)) {
                $this->add($name, "{$name} is required when benefit_type is {$name}");
            }
            if ($benefit !== $name && $this->has($name)) {
                $this->add($name, "{$name} must be blank when benefit_type is not {$name}");
            }
        }
        $percent = $this->value('percent_off');
        if ($benefit === 'percent_off' && $percent !== '' && (! ctype_digit($percent) || (int) $percent > 100)) {
            $this->add('percent_off', 'percent_off must be an integer between 0 and 100');
        }
        if ($benefit === 'amount_off') {
            $this->money('amount_off', '10.00 USD');
        }
        $this->money('minimum_order_amount', '50.00 USD');
        $this->oneOf('target_selection', ['all_products', 'specific_products']);
        $targets = array_filter(self::TARGETS, $this->has(...));
        if ($this->value('target_selection') === 'specific_products' && $targets === []) {
            $this->add('target_ids', 'target_ids, target_item_group_ids, excluded_ids, or excluded_item_group_ids is required when target_selection is specific_products');
        }
        foreach ($this->value('target_selection') === 'all_products' ? $targets : [] as $name) {
            $this->add($name, "{$name} must be blank when target_selection is all_products");
        }
        $this->oneOf('application_type', ['automatic', 'promotion_code']);
        $code = $this->value('promotion_code');
        if ($code === '' && $this->value('application_type') === 'promotion_code') {
            $this->add('promotion_code', 'promotion_code is required when application_type is promotion_code');
        } elseif ($code === '' && $benefit === 'free_shipping') {
            $this->add('promotion_code', 'promotion_code is required when benefit_type is free_shipping');
        }
        $this->text('promotion_code', 20);
        $this->shaped('promotion_code', '/^[\w-]+$/D', 'promotion_code must contain only letters (A-Z, a-z), digits (0-9), hyphens (-), and underscores (_)');
    }

    private function period(): void
    {
        $parts = explode('/', $this->value('active_period'));
        $moments = array_filter($parts, fn (string $moment): bool => preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d(:\d\d(\.\d+)?)?(Z|[+-]\d\d:?\d\d)$/D', $moment) === 1);
        $why = match (true) {
            count($parts) !== 2 => "active_period must be 'ISO8601_TIMESTAMP/ISO8601_TIMESTAMP'",
            count($moments) !== 2 => 'active_period start and end must be valid ISO 8601 timestamps',
            strtotime($parts[0]) >= strtotime($parts[1]) => 'active_period start must be before end',
            default => null,
        };
        $why === null || $this->add('active_period', $why);
    }
}
