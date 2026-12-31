<?php

declare(strict_types=1);

/*
 * Rebuilds tests/Fixtures/openapi from Stripe's published specification (MIT licence).
 * Keeps only the schemas the fake returns, the parameter names of the endpoints it supports and what each object can expand.
 *
 * Also writes src/endpoint-parameters.php, the parameter names that the fake itself uses.
 *
 * Run it by hand: php -d memory_limit=-1 tools/build-openapi-fixtures.php
 * It needs the network, unless you name a folder with every specification, each called after its version. The test suite never runs it.
 */

/*
 * The specification of every API version that a supported stripe-php release sends, by its tag in stripe/openapi.
 *
 * Each release names its tag in the file OPENAPI_VERSION. That is the one used, from the last release with an API version, unless the
 * specification of that tag still describes an older API version. Then it is the last tag that describes the right one.
 */
$sources = [
    '2023-08-16' => 'v602',
    '2023-10-16' => 'v938',
    '2024-04-10' => 'v1077',
    '2024-06-20' => 'v1267',
    '2024-09-30.acacia' => 'v1268',
    '2024-10-28.acacia' => 'v1319',
    '2024-11-20.acacia' => 'v1347',
    '2024-12-18.acacia' => 'v1412',
    '2025-01-27.acacia' => 'v1455',
    '2025-02-24.acacia' => 'v1505',
    '2025-03-31.basil' => 'v1642',
    '2025-04-30.basil' => 'v1719',
    '2025-05-28.basil' => 'v1773',
    '2025-06-30.basil' => 'v1819',
    '2025-07-30.basil' => 'v1868',
    '2025-08-27.basil' => 'v1932',
    '2025-09-30.clover' => 'v2028',
    '2025-10-29.clover' => 'v2111',
    '2025-11-17.clover' => 'v2124',
    '2025-12-15.clover' => 'v2152',
    '2026-01-28.clover' => 'v2160',
    '2026-02-25.clover' => 'v2207',
    '2026-03-25.dahlia' => 'v2253',
    '2026-04-22.dahlia' => 'v2277',
    '2026-05-27.dahlia' => 'v2329',
    '2026-06-24.dahlia' => 'v2349',
    '2026-07-29.dahlia' => 'v2467',
    '2026-08-26.dahlia' => 'v2524',
    '2026-09-30.endive' => 'v2526',
    '2026-10-28.endive' => 'v2602',
    '2026-11-18.endive' => 'v2604',
    '2026-12-16.endive' => 'v2608',
];
// Only for these is a copy of the specification kept: the versions that GitHub Actions tests. Name others after --fixtures=
$fixtures = ['2023-08-16', '2023-10-16', '2024-04-10', '2024-06-20', '2025-02-24.acacia', '2025-08-27.basil', '2025-10-29.clover', '2026-02-25.clover', '2026-06-24.dahlia', '2026-08-26.dahlia', '2026-10-28.endive', '2026-11-18.endive', '2026-12-16.endive'];
$folder = null;
$isOnlyFixtures = false;
foreach (array_slice($argv, 1) as $argument) {
    if (str_starts_with($argument, '--fixtures=')) {
        $fixtures = explode(',', substr($argument, 11));
        $isOnlyFixtures = true; // The files in src/ stay as they are.
    } else {
        $folder = $argument;
    }
}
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
    '/v1/invoice_payments', '/v1/subscriptions/{subscription}/pause', '/v1/subscriptions/{subscription}/resume', '/v1/subscriptions/{subscription}/migrate', '/v1/customers/{customer}/discount', '/v1/subscriptions/{subscription_exposed_id}/discount', '/v1/apple_pay/domains',
    '/v1/payment_intents', '/v1/setup_intents', '/v1/refunds', '/v1/customers', '/v1/products/search', '/v1/prices/search', '/v1/subscriptions/search', '/v1/invoices/search', '/v1/country_specs', '/v1/tokens',
    '/v1/subscription_items/{subscription_item}/usage_records', '/v1/subscription_items/{subscription_item}/usage_record_summaries', '/v1/invoice_rendering_templates', '/v1/linked_accounts',
    '/v1/billing/credit_balance_summary', '/v1/billing/credit_balance_transactions', '/v1/billing/alerts', '/v1/billing/feedback_options', '/v1/product_catalog/trial_offers', '/v1/customers/{customer}/cash_balance_transactions', '/v1/test_helpers/customers', '/v1/customers/{customer}/funding_instructions',
    '/v1/tax_codes', '/v1/balance_settings', '/v1/apps/secrets', '/v1/apps/installs', '/v1/ephemeral_keys', '/v1/test_helpers/refunds', '/v1/test_helpers/confirmation_tokens', '/v1/invoices/{invoice}/add_lines', '/v1/invoices/{invoice}/update_lines',
    '/v2/billing', '/v2/core/event_destinations', '/v2/core/events', '/v2/core/accounts', '/v2/core/account_links', '/v2/core/account_tokens', '/v2/core/vault',
    '/v2/core/claimable_sandboxes', '/v2/money_management', '/v2/test_helpers/money_management', '/v2/commerce', '/v2/signals', '/v1/invoices/{invoice}/remove_lines', '/v1/invoices/{invoice}/lines', '/v1/invoices/{invoice}/attach_payment', '/v1/invoices/upcoming/lines',
    '/v1/three_d_secure', '/v1/terminal', '/v1/test_helpers/terminal', '/v1/identity', '/v1/issuing', '/v1/test_helpers/issuing', '/v1/climate', '/v1/financial_connections', '/v1/reporting', '/v1/sigma', '/v1/treasury', '/v1/test_helpers/treasury',
    '/v1/payment_records', '/v1/payment_attempt_records', '/v1/exchange_rates', '/v1/forwarding'];
$recordObjects = ['invoice_payment', 'balance', 'balance_transaction', 'setup_attempt', 'coupon', 'promotion_code', 'tax_rate', 'discount', 'checkout.session', 'item', 'payment_link', 'billing_portal.configuration', 'billing_portal.session',
    'shipping_rate', 'subscription_schedule', 'credit_note', 'credit_note_line_item', 'quote', 'account', 'account_link', 'login_link', 'account_session', 'person', 'capability', 'bank_account', 'card', 'transfer', 'transfer_reversal',
    'application_fee', 'fee_refund', 'payout', 'topup', 'source', 'dispute', 'webhook_endpoint', 'file', 'file_link', 'tax_id', 'plan', 'billing.meter', 'billing.meter_event', 'billing.meter_event_adjustment', 'billing.meter_event_summary',
    'billing.credit_grant', 'entitlements.feature', 'entitlements.active_entitlement', 'product_feature', 'review', 'radar.value_list', 'radar.value_list_item', 'radar.early_fraud_warning', 'test_helpers.test_clock',
    'payment_method_domain', 'payment_method_configuration', 'mandate', 'confirmation_token', 'customer_session', 'cash_balance', 'tax.settings', 'tax.registration', 'tax.calculation', 'tax.calculation_line_item', 'tax.transaction',
    'apple_pay_domain', 'country_spec', 'token', 'usage_record', 'usage_record_summary', 'invoice_rendering_template', 'billing.credit_balance_summary', 'billing.credit_balance_transaction', 'billing.alert', 'billing.feedback_option', 'product_catalog.trial_offer',
    'customer_cash_balance_transaction', 'funding_instructions', 'tax_code', 'balance_settings', 'apps.secret', 'apps.install', 'application', 'ephemeral_key', 'tax.transaction_line_item', 'tax.location', 'tax.association',
    'v2.billing.meter_event', 'v2.billing.meter_event_adjustment', 'v2.billing.meter_event_session', 'v2.core.event_destination',
    'v2.core.account', 'v2.core.account_person', 'v2.core.account_link', 'v2.core.account_token', 'v2.core.account_person_token',
    'v2.core.vault.gb_bank_account', 'v2.core.vault.us_bank_account', 'v2.core.claimable_sandbox', 'v2.commerce.product_catalog_import', 'v2.signals.account_signal', 'v2.signals.account_evaluation', 'v2.signals.account_activity',
    'identity.verification_session', 'identity.verification_report', 'three_d_secure.authentication', 'payment_intent_amount_details_line_item',
    ...array_map(fn (string $name): string => "issuing.{$name}", ['authorization', 'card', 'cardholder', 'dispute', 'personalization_design', 'physical_bundle', 'settlement', 'token', 'transaction']),
    'payment_record', 'payment_attempt_record', 'exchange_rate', 'radar.payment_evaluation', 'forwarding.request',
    'climate.order', 'climate.product', 'climate.supplier', 'reporting.report_run', 'reporting.report_type', 'scheduled_query_run', 'sigma.sigma_api_query',
    ...array_map(fn (string $name): string => "financial_connections.{$name}", ['account', 'account_owner', 'account_ownership', 'session', 'transaction']),
    ...array_map(fn (string $name): string => "treasury.{$name}", ['credit_reversal', 'debit_reversal', 'financial_account', 'financial_account_features', 'inbound_transfer', 'outbound_payment', 'outbound_transfer', 'received_credit', 'received_debit', 'transaction', 'transaction_entry']),
    ...array_map(fn (string $name): string => "terminal.{$name}", ['configuration', 'connection_token', 'deploy_plan', 'device_asset', 'device_asset_version', 'device_deploy_group', 'location', 'onboarding_link', 'reader']),
    ...array_map(fn (string $name): string => "v2.money_management.{$name}", ['adjustment', 'financial_account', 'financial_address', 'financial_address_credit_simulation', 'inbound_transfer', 'outbound_payment',
        'outbound_setup_intent', 'payout_intent', 'payout_method', 'payout_methods_bank_account_spec', 'received_credit', 'recipient_verification', 'transaction', 'transaction_entry'])];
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

/** The first tag that has the specification in the folder latest. */
const FIRST_IN_LATEST = 2158;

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

/** What a parameter takes: s for text, t for a moment as text, i for a whole number, d for a number, b for true or false, one of several words, x for anything else, or a list of what is inside. */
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

    if (($schema['format'] ?? null) === 'date-time') {
        return 't'.$empty; // Only below /v2.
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
        $choices = array_filter(array_column($property['anyOf'] ?? [], '$ref'), fn (string $choice): bool => ! str_ends_with($choice, '_client')); // What a browser sees of it.
        $reference = $property['$ref'] ?? (count($choices) === 1 && count($property['anyOf'] ?? []) <= 2 && array_filter($property['anyOf'] ?? [], fn (array $choice): bool => ! isset($choice['$ref'])) === [] ? $choices[array_key_first($choices)] : null);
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

/**
 * How long each text in a request can be, where that is not the usual 5,000 characters. A star stands for a place in a list.
 *
 * @param  array<string, mixed>  $schema
 * @return array<string, int>
 */
function textLengths(array $schema, string $name = ''): array
{
    $all = [];
    foreach ([$schema, ...$schema['anyOf'] ?? []] as $one) {
        if (($one['type'] ?? '') === 'string' && ! isset($one['enum']) && ($one['maxLength'] ?? 5000) !== 5000) {
            $all[$name] = max($all[$name] ?? 0, $one['maxLength']);
        }
        $parts = ($one['properties'] ?? []) + (isset($one['items']) ? ['*' => $one['items']] : []) + (is_array($one['additionalProperties'] ?? null) ? ['*' => $one['additionalProperties']] : []);
        foreach ($parts as $part => $of) {
            foreach (textLengths($of, $name === '' ? (string) $part : "{$name}.{$part}") as $text => $length) {
                $all[$text] = max($all[$text] ?? 0, $length);
            }
        }
    }

    return $all;
}

// Where a request says something about each type of payment method. It is long, and few requests have it, so it gets a file of its own.
$optionPaths = ['/v1/payment_intents', '/v1/payment_intents/{intent}', '/v1/setup_intents', '/v1/checkout/sessions'];
$allFields = $allLinks = $allRecordParameters = $allOptions = [];
$allParameters = [];
foreach ($isOnlyFixtures ? array_intersect_key($sources, array_flip($fixtures)) : $sources as $version => $tag) {
    // Newer tags have the specification in another folder.
    $path = (int) substr($tag, 1) >= FIRST_IN_LATEST ? 'latest/openapi.spec3.json' : 'openapi/spec3.json';
    $url = "https://raw.githubusercontent.com/stripe/openapi/{$tag}/{$path}";
    $spec = json_decode((string) file_get_contents($folder === null ? $url : "{$folder}/{$version}.json"), true, 512, JSON_THROW_ON_ERROR);
    // An invoice only has this when a request expands it: https://docs.stripe.com/changelog/dahlia/2026-05-27/invoice-object-amount-paid-off-stripe-property
    $spec['components']['schemas']['invoice']['required'] = array_values(array_diff($spec['components']['schemas']['invoice']['required'] ?? [], ['amount_paid_off_stripe']));
    // Stripe shows one of them only: the list, until countries leaves the API. Checked in Stripe test mode on 2026-12-29.
    if (isset($spec['components']['schemas']['bank_connections_resource_link_account_session_filters']['properties']['countries'])) {
        unset($spec['components']['schemas']['bank_connections_resource_link_account_session_filters']['properties']['country']);
    }
    if ($spec['info']['version'] < $version) {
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

    foreach ($objects as $object) {
        if (isset($spec['components']['schemas'][$object])) {
            $allFields[$object][$version] = fields($spec['components']['schemas'][$object], $spec);
            $allLinks[$object][$version] = $everyLink[$object] ?? [];
            ksort($allLinks[$object][$version]);
            foreach (nestedLinks($object, $spec['components']['schemas'][$object], $spec) as $part => $links) {
                $allLinks[$part][$version] = $links;
            }
        }
    }
    $allLengths = []; // Of the newest version, for all of them.
    foreach ($spec['paths'] as $path => $methods) {
        $lengths = str_starts_with($path, '/v1/') ? textLengths(array_values($methods['post']['requestBody']['content'] ?? [])[0]['schema'] ?? []) : [];
        if ($lengths !== []) {
            $allLengths[preg_replace('/\{[^}]+\}/', '*', $path)] = $lengths;
        }
    }
    foreach ($optionPaths as $path) {
        $form = array_values($spec['paths'][$path]['post']['requestBody']['content'])[0]['schema']['properties'];
        $allOptions['POST '.preg_replace('/\{[^}]+\}/', '{id}', $path)][$version] = array_map(fn (array $type): array|string => parameter($type, $spec), $form['payment_method_options']['properties']);
    }
    foreach ($spec['paths'] as $path => $methods) {
        $isRecord = array_filter($recordPaths, fn (string $start): bool => $path === $start || str_starts_with($path, "{$start}/")) !== [];
        foreach ($isRecord ? $methods : [] as $method => $operation) {
            $body = array_values($operation['requestBody']['content'] ?? [])[0]['schema'] ?? [];
            $query = array_filter($operation['parameters'] ?? [], fn (array $parameter): bool => $parameter['in'] === 'query');
            $body['properties'] = array_diff_key(($body['properties'] ?? []) + array_column($query, 'schema', 'name'), ['expand' => 1]);
            $body['required'] = [...$body['required'] ?? [], ...array_column(array_filter($query, fn (array $parameter): bool => $parameter['required'] ?? false), 'name')];
            if ($path === '/v1/billing/meter_events') {
                // The specification of 2023-10-16 asks for the timestamp too, but Stripe does not. Checked in Stripe test mode on 2026-12-28.
                $body['required'] = array_values(array_diff($body['required'], ['timestamp']));
            }
            // These follow what Stripe did in test mode on 2026-12-29, where a specification says something else about what is required.
            $body['required'] = match (true) {
                $path === '/v1/identity/verification_sessions' && $method === 'post' => array_values(array_diff($body['required'], ['type'])),
                $path === '/v1/terminal/locations' && $method === 'post' => array_values(array_diff($body['required'], ['address'])),
                $path === '/v1/terminal/readers/{reader}/process_setup_intent' && $version === '2024-06-20' => ['customer_consent_collected', ...$body['required']],
                default => $body['required'],
            };
            if ($path === '/v1/financial_connections/sessions' && $version === '2023-08-16') {
                $body['properties']['prefetch']['items']['enum'][] = 'transactions'; // Stripe takes it in this version too. Checked in Stripe test mode on 2026-12-29.
            }
            if ($path === '/v1/entitlements/features' && $method === 'get') {
                // The specification of 2023-10-16 leaves it out, but Stripe takes it. Checked in Stripe test mode on 2026-12-29.
                $body['properties'] += ['lookup_key' => ['type' => 'string']];
            }
            $allRecordParameters[strtoupper($method).' '.preg_replace('/\{[^}]+\}/', '{id}', $path)][$version] = parameters($body, $spec) + answered($operation, $spec);
        }
    }

    in_array($version, $fixtures, true) && file_put_contents(__DIR__."/../tests/Fixtures/openapi/{$version}.json", json_encode([
        'openapi' => '3.0.0',
        'info' => ['title' => 'Trimmed from '.$url, 'version' => $version],
        'paths' => new stdClass,
        'components' => ['schemas' => $schemas],
        'x-parameters' => $parameters,
        'x-expandable' => $expandable,
    ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)."\n");
    echo "{$version}: ".count($schemas)." schemas\n";
}

if ($isOnlyFixtures) {
    exit(0);
}

/** As PHP code, on as few lines as is still easy to compare. */
function code(mixed $value): string
{
    if (! is_array($value)) {
        return var_export($value, true) === 'NULL' ? 'null' : var_export($value, true);
    }
    $isList = array_is_list($value);

    return '['.implode(', ', array_map(fn (int|string $key, mixed $entry): string => ($isList ? '' : var_export($key, true).' => ').code($entry), array_keys($value), $value)).']';
}

/**
 * What something is from each API version on: a version is only named when it brought a change. Null is for one that does not have it.
 *
 * @param  array<string, mixed>  $of  By API version.
 * @param  list<string>  $versions
 * @return array<string, mixed>
 */
function changes(array $of, array $versions): array
{
    $changes = [];
    $last = null;
    foreach ($versions as $version) {
        $now = $of[$version] ?? null;
        if ($now !== $last) {
            $changes[$version] = $now;
        }
        $last = $now;
    }

    return $changes;
}

/**
 * The same for every part on its own, because a version changes few of them. The part without a name is whether there is anything at all.
 *
 * @param  array<string, array<string, mixed>>  $of  By API version.
 * @param  list<string>  $versions
 * @return array<string, array<string, mixed>>
 */
function changesOfParts(array $of, array $versions): array
{
    $parts = ['' => changes(array_map(fn (): bool => true, $of), $versions)];
    foreach (array_keys(array_merge(...array_values($of))) as $name) {
        // Null means something in object-links.php, so it is written as false there.
        $parts[$name] = changes(array_map(fn (array $values): mixed => array_key_exists($name, $values) ? $values[$name] ?? false : null, $of), $versions);
    }

    return $parts;
}

$versions = array_keys($sources);

// The specification has /v2 since 2026-01-28.clover, but stripe-php since 16.0.0, with the same parameters and fields for these. Checked in its
// 16.0.0, 17.6.1 and 19.0.0: https://github.com/stripe/stripe-php/tree/v16.0.0/lib/Service/V2/Billing
const V2_SINCE = '2024-09-30.acacia';
const V2_SPECIFIED_SINCE = '2026-01-28.clover';
foreach (array_filter($versions, fn (string $version): bool => $version >= V2_SINCE && $version < V2_SPECIFIED_SINCE) as $version) {
    foreach (array_filter(array_keys($allFields), fn (string $object): bool => preg_match('/^v2\.(billing\.|core\.event)/', $object) === 1) as $object) {
        $allFields[$object][$version] = $allFields[$object][V2_SPECIFIED_SINCE];
        $allLinks[$object][$version] = $allLinks[$object][V2_SPECIFIED_SINCE];
    }
    foreach (array_filter(array_keys($allRecordParameters), fn (string $endpoint): bool => preg_match('# /v2/(billing/|core/event)#', $endpoint) === 1) as $endpoint) {
        $allRecordParameters[$endpoint][$version] = $allRecordParameters[$endpoint][V2_SPECIFIED_SINCE];
    }
    // Checked in Stripe test mode with every version in between on 2026-12-29.
    if ($version < '2025-10-29.clover') {
        unset($allRecordParameters['GET /v2/core/events'][$version]['types'], $allRecordParameters['GET /v2/core/events'][$version]['created']);
    }
}
// stripe-php has accounts below /v2 since 19.1.0, one version before the specification, without the phone number and the date of registration:
// https://github.com/stripe/stripe-php/blob/v19.1.0/lib/Service/V2/Core/AccountService.php
const V2_ACCOUNTS_SINCE = '2025-12-15.clover';
foreach (array_filter(array_keys($allFields), fn (string $object): bool => str_starts_with($object, 'v2.core.account')) as $object) {
    $allFields[$object][V2_ACCOUNTS_SINCE] = $allFields[$object][V2_SPECIFIED_SINCE];
    $allLinks[$object][V2_ACCOUNTS_SINCE] = $allLinks[$object][V2_SPECIFIED_SINCE];
}
foreach (array_filter(array_keys($allRecordParameters), fn (string $endpoint): bool => str_contains($endpoint, ' /v2/core/account') && isset($allRecordParameters[$endpoint][V2_SPECIFIED_SINCE])) as $endpoint) {
    $taken = $allRecordParameters[$endpoint][V2_SPECIFIED_SINCE];
    unset($taken['contact_phone'], $taken['identity']['business_details']['registration_date']);
    $allRecordParameters[$endpoint][V2_ACCOUNTS_SINCE] = $taken;
}
unset($allFields['v2.core.account'][V2_ACCOUNTS_SINCE]['contact_phone']);
$byEndpoint = [];
foreach ($allParameters as $version => $parameters) {
    foreach ($parameters as $endpoint => $names) {
        $byEndpoint[$endpoint][$version] = array_fill_keys($names, true);
    }
}
$written = [
    'endpoint-parameters.php' => [$byEndpoint, 'The names of the parameters that every endpoint takes'],
    'object-fields.php' => [$allFields, 'The fields of the objects that the fake returns'],
    'object-links.php' => [$allLinks, 'What such an object can expand'],
    'record-parameters.php' => [$allRecordParameters, 'What the endpoints of records take'],
    'payment-method-options.php' => [$allOptions, 'What payment_method_options takes for each type of payment method'],
];
ksort($allLengths);
file_put_contents(__DIR__.'/../src/text-lengths.php', "<?php\n\ndeclare(strict_types=1);\n\n/*\n * How long a text in a request can be where that is not 5,000 characters, from Stripe's OpenAPI specification of the newest version.\n * Written by tools/build-openapi-fixtures.php, so do not change it by hand.\n */\n\nreturn [\n".implode('', array_map(
    fn (string $path, array $lengths): string => "    '{$path}' => ".code($lengths).",\n", array_keys($allLengths), $allLengths,
))."];\n");
foreach ($written as $file => [$all, $about]) {
    ksort($all);
    $code = '';
    foreach ($all as $name => $of) {
        $code .= "    '{$name}' => ".code(changesOfParts($of, $versions)).",\n";
    }
    file_put_contents(__DIR__."/../src/{$file}", <<<PHP
<?php

declare(strict_types=1);

/*
 * {$about}, from Stripe's OpenAPI specification.
 * Each part says what holds from an API version on, until the next version in it. Null means that such a version does not have it.
 * The part without a name is whether there is anything at all.
 * Written by tools/build-openapi-fixtures.php, so do not change it by hand.
 */

return [
{$code}];

PHP);
}
