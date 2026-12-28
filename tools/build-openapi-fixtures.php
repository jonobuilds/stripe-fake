<?php

declare(strict_types=1);

/*
 * Rebuilds tests/Fixtures/openapi from Stripe's published specification (MIT licence).
 * Keeps only the schemas the fake returns and the parameter names of the endpoints it supports.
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
    '/v1/payment_methods/{payment_method}/attach',
    '/v1/payment_methods/{payment_method}/detach',
    '/v1/setup_intents',
    '/v1/setup_intents/{intent}/confirm',
];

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

    $schemas = [];
    $queue = ['payment_intent', 'refund', 'customer', 'deleted_customer', 'payment_method', 'setup_intent', 'event', 'error'];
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
        $form = $spec['paths'][$endpoint]['post']['requestBody']['content']['application/x-www-form-urlencoded']['schema'];
        $names = array_keys($form['properties']);
        sort($names);
        $parameters['POST '.$endpoint] = $names;
    }

    file_put_contents(__DIR__."/../tests/Fixtures/openapi/{$version}.json", json_encode([
        'openapi' => '3.0.0',
        'info' => ['title' => 'Trimmed from '.$url, 'version' => $version],
        'paths' => new stdClass,
        'components' => ['schemas' => $schemas],
        'x-parameters' => $parameters,
    ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)."\n");
    echo "{$version}: ".count($schemas)." schemas\n";
}
