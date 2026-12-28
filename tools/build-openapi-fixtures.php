<?php

declare(strict_types=1);

/*
 * Rebuilds tests/Fixtures/openapi from Stripe's published specification (MIT licence).
 * Keeps only the schemas the fake returns, the parameter names of the endpoints it supports and what each object can expand.
 *
 * Also writes src/endpoint-parameters.php, the parameter names that the fake itself uses.
 *
 * Run it by hand: php tools/build-openapi-fixtures.php
 * It needs the network, unless you name a folder with both specifications, each called after its version. The test suite never runs it.
 */

$sources = [
    '2023-08-16' => 'https://raw.githubusercontent.com/stripe/openapi/v602/openapi/spec3.json',
    '2026-12-16.endive' => 'https://raw.githubusercontent.com/stripe/openapi/v2608/latest/openapi.spec3.json',
];
$endpoints = [
    '/v1/payment_intents',
    '/v1/payment_intents/{intent}',
    '/v1/payment_intents/{intent}/cancel',
    '/v1/payment_intents/{intent}/confirm',
    '/v1/payment_intents/{intent}/capture',
    '/v1/refunds',
    '/v1/refunds/{refund}',
    '/v1/refunds/{refund}/cancel',
    '/v1/customers',
    '/v1/customers/{customer}',
    '/v1/customers/{customer}/payment_methods',
    '/v1/customers/{customer}/payment_methods/{payment_method}',
    '/v1/payment_methods',
    '/v1/payment_methods/{payment_method}',
    '/v1/payment_methods/{payment_method}/attach',
    '/v1/payment_methods/{payment_method}/detach',
    '/v1/setup_intents',
    '/v1/setup_intents/{intent}',
    '/v1/setup_intents/{intent}/cancel',
    '/v1/setup_intents/{intent}/confirm',
    '/v1/products',
    '/v1/products/{id}',
    '/v1/prices',
    '/v1/prices/{price}',
    '/v1/subscriptions',
    '/v1/subscriptions/{subscription_exposed_id}',
    '/v1/subscription_items',
    '/v1/subscription_items/{item}',
    '/v1/invoices',
    '/v1/invoices/{invoice}',
    '/v1/invoices/{invoice}/finalize',
    '/v1/invoices/{invoice}/mark_uncollectible',
    '/v1/invoices/{invoice}/pay',
    '/v1/invoices/{invoice}/send',
    '/v1/invoices/{invoice}/void',
    '/v1/invoices/create_preview',
    '/v1/invoiceitems',
    '/v1/invoiceitems/{invoiceitem}',
    '/v1/customers/{customer}/balance_transactions',
    '/v1/customers/{customer}/balance_transactions/{transaction}',
];
// The lists that the fake answers. Looking up one object takes only expand, so those are left out.
$lists = ['/v1/customers/{customer}/payment_methods', '/v1/payment_methods', '/v1/products', '/v1/prices', '/v1/subscriptions', '/v1/invoices',
    '/v1/subscription_items', '/v1/invoices/upcoming', '/v1/invoices/{invoice}/lines', '/v1/invoiceitems', '/v1/customers/{customer}/balance_transactions'];
// A cancellation takes parameters too. Other deletions take none.
$cancellations = ['/v1/subscriptions/{subscription_exposed_id}', '/v1/subscription_items/{item}'];
$objects = ['payment_intent', 'charge', 'refund', 'customer', 'payment_method', 'setup_intent', 'product', 'price', 'subscription', 'subscription_item', 'invoice', 'line_item', 'invoice_payment', 'invoiceitem', 'customer_balance_transaction'];
// What the fake keeps as plain records: every path below these, and the objects that they return.
$recordPaths = ['/v1/balance', '/v1/balance_transactions', '/v1/setup_attempts', '/v1/charges', '/v1/coupons', '/v1/promotion_codes', '/v1/tax_rates',
    '/v1/checkout/sessions', '/v1/payment_links', '/v1/billing_portal', '/v1/shipping_rates', '/v1/subscription_schedules', '/v1/credit_notes', '/v1/quotes',
    '/v1/accounts', '/v1/account_links', '/v1/account_sessions', '/v1/transfers', '/v1/application_fees', '/v1/payouts', '/v1/topups', '/v1/disputes', '/v1/events',
    '/v1/webhook_endpoints', '/v1/files', '/v1/file_links', '/v1/tax_ids', '/v1/customers/{customer}/tax_ids', '/v1/plans', '/v1/billing/meters', '/v1/billing/meter_events',
    '/v1/billing/meter_event_adjustments', '/v1/billing/credit_grants', '/v1/entitlements', '/v1/products/{product}/features', '/v1/reviews', '/v1/radar', '/v1/test_helpers/test_clocks',
    '/v1/payment_method_domains', '/v1/payment_method_configurations', '/v1/mandates', '/v1/confirmation_tokens', '/v1/customer_sessions', '/v1/customers/{customer}/cash_balance', '/v1/tax',
    '/v1/invoice_payments', '/v1/subscriptions/{subscription}/resume', '/v1/customers/{customer}/discount', '/v1/subscriptions/{subscription_exposed_id}/discount', '/v1/apple_pay/domains',
    '/v1/payment_intents', '/v1/setup_intents', '/v1/refunds', '/v1/customers', '/v1/products/search', '/v1/prices/search', '/v1/subscriptions/search', '/v1/invoices/search', '/v1/country_specs', '/v1/tokens',
    '/v1/subscription_items/{subscription_item}/usage_records', '/v1/subscription_items/{subscription_item}/usage_record_summaries', '/v1/invoice_rendering_templates', '/v1/linked_accounts',
    '/v1/billing/credit_balance_summary', '/v1/billing/credit_balance_transactions', '/v1/billing/alerts', '/v1/customers/{customer}/cash_balance_transactions', '/v1/test_helpers/customers', '/v1/customers/{customer}/funding_instructions',
    '/v1/tax_codes', '/v1/balance_settings', '/v1/apps/secrets', '/v1/ephemeral_keys', '/v1/test_helpers/refunds', '/v1/test_helpers/confirmation_tokens', '/v1/invoices/{invoice}/add_lines', '/v1/invoices/{invoice}/update_lines',
    '/v1/invoices/{invoice}/remove_lines', '/v1/invoices/{invoice}/lines', '/v1/invoices/{invoice}/attach_payment', '/v1/invoices/upcoming/lines'];
$recordObjects = ['invoice_payment', 'balance', 'balance_transaction', 'setup_attempt', 'coupon', 'promotion_code', 'tax_rate', 'discount', 'checkout.session', 'item', 'payment_link', 'billing_portal.configuration', 'billing_portal.session',
    'shipping_rate', 'subscription_schedule', 'credit_note', 'credit_note_line_item', 'quote', 'account', 'account_link', 'login_link', 'account_session', 'person', 'capability', 'bank_account', 'card', 'transfer', 'transfer_reversal',
    'application_fee', 'fee_refund', 'payout', 'topup', 'dispute', 'webhook_endpoint', 'file', 'file_link', 'tax_id', 'plan', 'billing.meter', 'billing.meter_event', 'billing.meter_event_adjustment', 'billing.meter_event_summary',
    'billing.credit_grant', 'entitlements.feature', 'entitlements.active_entitlement', 'product_feature', 'review', 'radar.value_list', 'radar.value_list_item', 'radar.early_fraud_warning', 'test_helpers.test_clock',
    'payment_method_domain', 'payment_method_configuration', 'mandate', 'confirmation_token', 'customer_session', 'cash_balance', 'tax.settings', 'tax.registration', 'tax.calculation', 'tax.calculation_line_item', 'tax.transaction',
    'apple_pay_domain', 'country_spec', 'token', 'usage_record', 'usage_record_summary', 'invoice_rendering_template', 'billing.credit_balance_summary', 'billing.credit_balance_transaction', 'billing.alert',
    'customer_cash_balance_transaction', 'funding_instructions', 'tax_code', 'balance_settings', 'apps.secret', 'ephemeral_key', 'tax.transaction_line_item', 'tax.location', 'tax.association'];
$objects = array_values(array_unique([...$objects, ...$recordObjects]));

// An expandable field is only a string ID unless the request expands it, so drop the expanded branches.
function trim_schema(mixed $node): mixed
{
    if (! is_array($node)) {
        return $node;
    }
    if (isset($node['x-expansionResources'], $node['anyOf'])) {
        $plain = array_values(array_filter($node['anyOf'], fn (array $option): bool => ! isset($option['$ref'])));
        unset($node['anyOf']);
        $node += count($plain) === 1 ? $plain[0] : ['anyOf' => $plain];
    }
    $trimmed = [];
    foreach ($node as $key => $value) {
        if (is_string($key) && (str_starts_with($key, 'x-') || ($key === 'description' && is_string($value)))) {
            continue;
        }
        $trimmed[$key] = trim_schema($value);
    }

    return $trimmed;
}

/** One schema instead of a reference to it. */
function followed(array $schema, array $spec): array
{
    while (isset($schema['$ref'])) {
        $schema = $spec['components']['schemas'][basename($schema['$ref'])];
    }

    return $schema;
}

/**
 * The fields of an object. Each has a letter: n for one that can be null, a for a list, m for a map such as metadata, r for one that always has a
 * value, o for one that can be missing. Fields of an object inside follow the letter.
 */
function fields(array $schema, array $spec, array $inside = []): array
{
    $fields = [];
    foreach ($schema['properties'] ?? [] as $name => $property) {
        $isLink = isset($property['x-expansionResources']);
        $isNullable = $property['nullable'] ?? false;
        $options = $isLink ? [] : array_map(fn (array $option): array => followed($option, $spec), $property['anyOf'] ?? [$property]);
        $objects = array_values(array_filter($options, fn (array $option): bool => ($option['type'] ?? null) === 'object' && isset($option['properties'])));
        $type = $options[0]['type'] ?? 'string';
        $items = $type === 'array' ? followed($options[0]['items'], $spec) : [];
        $letter = match (true) {
            $isNullable => 'n', // The specification does not call these required, but Stripe always has them.
            ! in_array($name, $schema['required'] ?? [], true) => 'o',
            $type === 'array' => 'a',
            $type === 'object' && isset($options[0]['additionalProperties']) => 'm',
            default => 'r',
        };
        $nested = count($objects) === 1 ? $objects[0] : (isset($items['properties']) ? $items : null);
        $title = $nested['title'] ?? $name;
        // An object of its own, such as a price, and a list of them, describes itself.
        $isOwn = $nested === null || isset($nested['properties']['object']) || in_array($title, $inside, true) || $name === 'payment_method_options' || count($inside) > 5;
        $fields[$name] = $isOwn ? $letter : [$letter, fields($nested, $spec, [...$inside, $title])];
    }
    ksort($fields);

    return $fields;
}

/** What a parameter takes: s for text, i for a whole number, d for a number, b for true or false, one of several words, x for anything else, or a list of what is inside. */
function parameter(array $schema, array $spec, int $depth = 0): array|string
{
    $options = $schema['anyOf'] ?? [$schema];
    $canBeEmpty = array_filter($options, fn (array $option): bool => ($option['enum'] ?? null) === ['']) !== [];
    $options = array_values(array_filter($options, fn (array $option): bool => ($option['enum'] ?? null) !== ['']));
    $schema = array_values(array_filter($options, fn (array $option): bool => ($option['type'] ?? null) === 'object'))[0] ?? $options[0] ?? ['type' => 'string'];
    $isMixed = count($options) > 1 && count(array_unique(array_map(fn (array $option): string => $option['type'] ?? 's', $options))) > 1;
    $type = $schema['type'] ?? 'string';
    $empty = $canBeEmpty || in_array('', $schema['enum'] ?? [], true) ? '?' : '';
    if ($isMixed || $depth > 7) {
        return 'x';
    }
    if ($type === 'object') {
        if (! isset($schema['properties'])) {
            $each = $schema['additionalProperties'] ?? [];

            return is_array($each) && isset($each['properties']) ? ['*' => parameter($each, $spec, $depth + 1)] : 'm'.$empty;
        }

        return ($canBeEmpty ? ['?' => true] : []) + parameters($schema, $spec, $depth + 1);
    }
    if ($type === 'array') {
        return ($canBeEmpty ? ['?' => true] : []) + ['*' => parameter($schema['items'], $spec, $depth + 1)];
    }
    if (isset($schema['enum'])) {
        return 'e'.$empty.':'.implode('|', array_filter($schema['enum'], fn (string $word): bool => $word !== ''));
    }

    return ['integer' => 'i', 'number' => 'd', 'boolean' => 'b', 'string' => ($schema['format'] ?? null) === 'decimal' ? 'd' : 's'][$type].$empty;
}

function parameters(array $schema, array $spec, int $depth = 0): array
{
    $all = [];
    foreach ($schema['properties'] ?? [] as $name => $property) {
        $all[$name] = $name === 'payment_method_options' ? 'x' : parameter($property, $spec, $depth);
    }
    ksort($all);
    $required = array_values(array_diff($schema['required'] ?? [], ['expand']));

    return ($required === [] ? [] : ['!' => $required]) + $all;
}

/** What an endpoint returns, with [] after it for a list. */
function answered(array $operation, array $spec): array
{
    $schema = $operation['responses']['200']['content']['application/json']['schema'] ?? [];
    $reference = $schema['$ref'] ?? $schema['anyOf'][0]['$ref'] ?? null;
    if ($reference !== null && ! isset(followed($schema, $spec)['properties']['data']['items'])) {
        return ['>' => basename($reference)];
    }
    $items = followed($schema, $spec)['properties']['data']['items'] ?? [];
    $reference = $items['$ref'] ?? $items['anyOf'][0]['$ref'] ?? null;

    return $reference === null ? [] : ['>' => basename($reference).'[]'];
}

/**
 * What the parts of an object can expand, by the path to each part. A part is an object without an ID.
 *
 * @return array<string, array<string, string|null>>
 */
function nestedLinks(string $path, array $schema, array $spec, int $depth = 0): array
{
    $all = [];
    foreach ($depth > 4 ? [] : $schema['properties'] ?? [] as $name => $property) {
        $property = $property['items'] ?? $property;
        $reference = $property['$ref'] ?? (count($property['anyOf'] ?? []) === 1 ? $property['anyOf'][0]['$ref'] ?? null : null);
        $part = $reference === null ? $property : $spec['components']['schemas'][basename($reference)];
        if (! isset($part['properties']) || isset($part['x-resourceId']) || isset($part['properties']['id'], $part['properties']['object'])) {
            continue;
        }
        $links = [];
        foreach ($part['x-expandableFields'] ?? [] as $field) {
            $to = array_map(fn (array $link): string => basename($link['$ref']), $part['properties'][$field]['x-expansionResources']['oneOf'] ?? []);
            $to = array_filter($to, fn (string $link): bool => ! str_starts_with($link, 'deleted_'));
            $links[$field] = $to === [] ? null : implode('|', $to);
        }
        if ($links !== []) {
            ksort($links);
            $all["{$path}.{$name}"] = $links;
        }
        $all += nestedLinks("{$path}.{$name}", $part, $spec, $depth + 1);
    }

    return $all;
}

$allFields = $allLinks = $allRecordParameters = [];
$allParameters = [];
foreach ($sources as $version => $url) {
    $spec = json_decode((string) file_get_contents(isset($argv[1]) ? "{$argv[1]}/{$version}.json" : $url), true, 512, JSON_THROW_ON_ERROR);
    if ($spec['info']['version'] !== $version) {
        fwrite(STDERR, "{$url} describes {$spec['info']['version']}, not {$version}\n");
        exit(1);
    }

    $known = array_values(array_filter($objects, fn (string $object): bool => isset($spec['components']['schemas'][$object])));
    $schemas = [];
    $queue = [...$known, ...array_filter(array_map(fn (string $object): string => "deleted_{$object}", $known), fn (string $name): bool => isset($spec['components']['schemas'][$name])), 'deleted_customer', 'deleted_product', 'deleted_invoice', 'deleted_invoiceitem', 'deleted_subscription_item', 'event', 'error'];
    while ($queue !== []) {
        $name = array_pop($queue);
        if (isset($schemas[$name])) {
            continue;
        }
        $schemas[$name] = trim_schema($spec['components']['schemas'][$name]);
        array_walk_recursive($schemas[$name], function (mixed $value, int|string $key) use (&$queue): void {
            if ($key === '$ref') {
                $queue[] = basename((string) $value);
            }
        });
    }
    ksort($schemas);

    $parameters = [];
    foreach ($endpoints as $endpoint) {
        $form = $spec['paths'][$endpoint]['post']['requestBody']['content']['application/x-www-form-urlencoded']['schema'] ?? null;
        if ($form !== null) {
            $names = array_keys($form['properties']);
            sort($names);
            $parameters['POST '.$endpoint] = $names;
        }
    }
    foreach ($lists as $endpoint) {
        if (! isset($spec['paths'][$endpoint]['get'])) {
            continue; // Not in this version.
        }
        $names = array_column(array_filter($spec['paths'][$endpoint]['get']['parameters'], fn (array $parameter): bool => $parameter['in'] === 'query'), 'name');
        sort($names);
        $parameters['GET '.$endpoint] = $names;
    }

    foreach ($cancellations as $endpoint) {
        $names = array_keys($spec['paths'][$endpoint]['delete']['requestBody']['content']['application/x-www-form-urlencoded']['schema']['properties']);
        sort($names);
        $parameters['DELETE '.$endpoint] = $names;
    }

    ksort($parameters);
    $allParameters[$version] = $parameters;

    // What "expand" accepts for each object. A value is the object that an ID stands for, or null when there is none to fetch.
    $expandable = $everyLink = [];
    foreach ($known as $object) {
        $schema = $spec['components']['schemas'][$object];
        foreach ($schema['x-expandableFields'] ?? [] as $field) {
            $links = array_map(fn (array $link): string => basename($link['$ref']), $schema['properties'][$field]['x-expansionResources']['oneOf'] ?? []);
            $links = array_values(array_filter($links, fn (string $link): bool => ! str_starts_with($link, 'deleted_')));
            $expandable[$object][$field] = $links[0] ?? null;
            $everyLink[$object][$field] = $links === [] ? null : implode('|', $links);
        }
        $expandable[$object] ??= [];
        ksort($expandable[$object]);
    }

    foreach ($recordObjects as $object) {
        if (isset($spec['components']['schemas'][$object])) {
            $allFields[$object][$version] = fields($spec['components']['schemas'][$object], $spec);
            $allLinks[$object][$version] = $everyLink[$object] ?? [];
            ksort($allLinks[$object][$version]);
            foreach (nestedLinks($object, $spec['components']['schemas'][$object], $spec) as $part => $links) {
                $allLinks[$part][$version] = $links;
            }
        }
    }
    foreach ($spec['paths'] as $path => $methods) {
        $isRecord = array_filter($recordPaths, fn (string $start): bool => $path === $start || str_starts_with($path, "{$start}/")) !== [];
        foreach ($isRecord ? $methods : [] as $method => $operation) {
            $body = array_values($operation['requestBody']['content'] ?? [])[0]['schema'] ?? [];
            $query = array_filter($operation['parameters'] ?? [], fn (array $parameter): bool => $parameter['in'] === 'query');
            $body['properties'] = array_diff_key(($body['properties'] ?? []) + array_column($query, 'schema', 'name'), ['expand' => 1]);
            $body['required'] = [...$body['required'] ?? [], ...array_column(array_filter($query, fn (array $parameter): bool => $parameter['required'] ?? false), 'name')];
            $allRecordParameters[strtoupper($method).' '.preg_replace('/\{[^}]+\}/', '{id}', $path)][$version] = parameters($body, $spec) + answered($operation, $spec);
        }
    }

    file_put_contents(__DIR__."/../tests/Fixtures/openapi/{$version}.json", json_encode([
        'openapi' => '3.0.0',
        'info' => ['title' => 'Trimmed from '.$url, 'version' => $version],
        'paths' => new stdClass,
        'components' => ['schemas' => $schemas],
        'x-parameters' => $parameters,
        'x-expandable' => $expandable,
    ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)."\n");
    echo "{$version}: ".count($schemas)." schemas\n";
}

$quoted = fn (array $names): string => implode(', ', array_map(fn (string $name): string => "'{$name}'", $names));
$code = '';
foreach (array_unique(array_merge(...array_map(array_keys(...), array_values($allParameters)))) as $endpoint) {
    $lines = '';
    $both = array_values(array_intersect(...array_map(fn (array $parameters): array => $parameters[$endpoint] ?? [], array_values($allParameters))));
    foreach ($allParameters as $version => $parameters) {
        $lines .= "        '{$version}' => [".$quoted(array_diff($parameters[$endpoint] ?? [], $both))."],\n";
    }
    $code .= "    '{$endpoint}' => [\n        'both' => [".$quoted($both)."],\n{$lines}    ],\n";
}
file_put_contents(__DIR__.'/../src/endpoint-parameters.php', <<<PHP
<?php

declare(strict_types=1);

/*
 * The parameters that every endpoint takes, from Stripe's OpenAPI specification.
 * Written by tools/build-openapi-fixtures.php, so do not change it by hand.
 */

return [
{$code}];

PHP);

/** As PHP code, on as few lines as is still easy to compare. */
function code(mixed $value): string
{
    if (! is_array($value)) {
        return var_export($value, true) === 'NULL' ? 'null' : var_export($value, true);
    }
    $isList = array_is_list($value);

    return '['.implode(', ', array_map(fn (int|string $key, mixed $entry): string => ($isList ? '' : var_export($key, true).' => ').code($entry), array_keys($value), $value)).']';
}
$versions = array_keys($sources);
$written = ['object-fields.php' => [$allFields, 'The fields of the objects that the fake keeps as records'], 'object-links.php' => [$allLinks, 'What such an object can expand'], 'record-parameters.php' => [$allRecordParameters, 'What their endpoints take']];
foreach ($written as $file => [$all, $about]) {
    ksort($all);
    $code = '';
    foreach ($all as $name => $of) {
        $isSame = count($of) === count($versions) && count(array_unique(array_map(serialize(...), $of))) === 1;
        $code .= "    '{$name}' => ".($isSame ? "['both' => ".code(reset($of)).']' : code($of)).",\n";
    }
    file_put_contents(__DIR__."/../src/{$file}", <<<PHP
<?php

declare(strict_types=1);

/*
 * {$about}, from Stripe's OpenAPI specification.
 * Written by tools/build-openapi-fixtures.php, so do not change it by hand.
 */

return [
{$code}];

PHP);
}
