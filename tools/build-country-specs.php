<?php

declare(strict_types=1);

/*
 * Rebuilds src/country-specs.php from the country specifications that an account in the United States sees.
 *
 *   STRIPE_SECRET_KEY=sk_test_... php tools/build-country-specs.php
 *   php tools/build-country-specs.php specs.json
 *
 * The second one reads a file with the list of objects instead. Run it by hand. The test suite never runs it.
 */

$specs = [];
if (isset($argv[1])) {
    $specs = json_decode((string) file_get_contents($argv[1]), true, flags: JSON_THROW_ON_ERROR);
} else {
    $context = stream_context_create(['http' => ['header' => 'Authorization: Bearer '.getenv('STRIPE_SECRET_KEY')]]);
    do {
        $after = $specs === [] ? '' : '&starting_after='.end($specs)['id'];
        $page = json_decode((string) file_get_contents("https://api.stripe.com/v1/country_specs?limit=100{$after}", false, $context), true, flags: JSON_THROW_ON_ERROR);
        $specs = [...$specs, ...$page['data']];
    } while ($page['has_more']);
}

// Most lists have the same entries in the same order, after the first few. So each one is its first entries and what it leaves out.
$write = function (array $list, array $all): string {
    $first = 0;
    while (array_slice($list, $first) !== array_values(array_intersect($all, array_slice($list, $first)))) {
        $first++;
    }
    $missing = array_values(array_diff($all, $list));

    return $first + count($missing) >= count($list)
        ? '='.implode(' ', $list)
        : implode(' ', array_slice($list, 0, $first)).'-'.implode(' ', $missing);
};
$allOf = fn (string $field): array => array_values(array_unique(array_merge(...array_column($specs, $field))));
$place = function (array $value, array &$known): int {
    $found = array_search($value, $known, true);
    if ($found === false) {
        $known[] = $value;
        $found = count($known) - 1;
    }

    return $found;
};

$currencies = $allOf('supported_payment_currencies');
$countries = $allOf('supported_transfer_countries');
$banks = $needs = $rows = [];
foreach ($specs as $spec) {
    $rows[$spec['id']] = [
        $spec['default_currency'],
        $write($spec['supported_payment_currencies'], $currencies),
        $write($spec['supported_transfer_countries'], $countries),
        $place(array_map(fn (array $of): string => implode(' ', $of), $spec['supported_bank_account_currencies']), $banks),
        $place(array_map(fn (array $of): array => array_map(fn (array $fields): string => implode(' ', $fields), $of), $spec['verification_fields']), $needs),
        implode(' ', $spec['supported_payment_methods']),
    ];
}

$export = function (mixed $value) use (&$export): string {
    if (! is_array($value)) {
        return var_export($value, true);
    }
    $parts = [];
    foreach ($value as $name => $one) {
        $parts[] = (array_is_list($value) ? '' : var_export($name, true).' => ').$export($one);
    }

    return '['.implode(', ', $parts).']';
};
$list = fn (array $rows): string => implode('', array_map(
    fn (int|string $name, array $row): string => '        '.(is_int($name) ? '' : "'{$name}' => ").$export($row).",\n", array_keys($rows), $rows,
));
file_put_contents(dirname(__DIR__).'/src/country-specs.php', "<?php

declare(strict_types=1);

// What Stripe supports in each country, as an account in the United States sees it. Read in Stripe test mode on 2026-12-30.
// A list is its first entries and, after the -, what it leaves out of all of them. With a = it is written out.
// tools/build-country-specs.php makes this file. See https://docs.stripe.com/api/country_specs

return [
    'currencies' => '".implode(' ', $currencies)."',
    'countries' => '".implode(' ', $countries)."',
    'banks' => [
{$list($banks)}    ],
    'needs' => [
{$list($needs)}    ],
    'specs' => [
{$list($rows)}    ],
];
");
