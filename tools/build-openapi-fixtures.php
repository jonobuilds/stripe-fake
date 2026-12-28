<?php

declare(strict_types=1);

/*
 * Rebuilds tests/Fixtures/openapi from Stripe's published specification (MIT licence).
 * Keeps only the schemas the fake returns, the parameter names of the endpoints it supports and what each object can expand.
 *
 * Run it by hand: php tools/build-openapi-fixtures.php
 * It needs the network. The test suite never runs it.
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
];
// The lists that the fake answers. Looking up one object takes only expand, so those are left out.
$lists = ['/v1/customers/{customer}/payment_methods', '/v1/payment_methods', '/v1/products', '/v1/prices', '/v1/subscriptions', '/v1/invoices'];
// A cancellation takes parameters too. Other deletions take none.
$cancellations = ['/v1/subscriptions/{subscription_exposed_id}'];
$objects = ['payment_intent', 'charge', 'refund', 'customer', 'payment_method', 'setup_intent', 'product', 'price', 'subscription', 'subscription_item', 'invoice', 'line_item', 'invoice_payment'];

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

foreach ($sources as $version => $url) {
    $spec = json_decode((string) file_get_contents($url), true, 512, JSON_THROW_ON_ERROR);
    if ($spec['info']['version'] !== $version) {
        fwrite(STDERR, "{$url} describes {$spec['info']['version']}, not {$version}\n");
        exit(1);
    }

    $known = array_values(array_filter($objects, fn (string $object): bool => isset($spec['components']['schemas'][$object])));
    $schemas = [];
    $queue = [...$known, 'deleted_customer', 'deleted_product', 'event', 'error'];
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
        $names = array_column(array_filter($spec['paths'][$endpoint]['get']['parameters'], fn (array $parameter): bool => $parameter['in'] === 'query'), 'name');
        sort($names);
        $parameters['GET '.$endpoint] = $names;
    }

    foreach ($cancellations as $endpoint) {
        $names = array_keys($spec['paths'][$endpoint]['delete']['requestBody']['content']['application/x-www-form-urlencoded']['schema']['properties']);
        sort($names);
        $parameters['DELETE '.$endpoint] = $names;
    }

    // What "expand" accepts for each object. A value is the object that an ID stands for, or null when there is none to fetch.
    $expandable = [];
    foreach ($known as $object) {
        $schema = $spec['components']['schemas'][$object];
        foreach ($schema['x-expandableFields'] ?? [] as $field) {
            $links = array_map(fn (array $link): string => basename($link['$ref']), $schema['properties'][$field]['x-expansionResources']['oneOf'] ?? []);
            $expandable[$object][$field] = array_values(array_filter($links, fn (string $link): bool => ! str_starts_with($link, 'deleted_')))[0] ?? null;
        }
        $expandable[$object] ??= [];
        ksort($expandable[$object]);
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
