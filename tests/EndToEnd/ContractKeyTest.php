<?php

declare(strict_types=1);

const CONTRACT_KEYS = [
    'STRIPE_CONTRACT_TEST_KEY', 'STRIPE_SANDBOX_TEST_KEY',
    'STRIPE_SANDBOX_JP_TEST_KEY', 'STRIPE_SANDBOX_SG_TEST_KEY', 'STRIPE_SANDBOX_AU_TEST_KEY', 'STRIPE_SANDBOX_FR_TEST_KEY',
];

/** @return array{int, string} The exit code and output of the contract tests, run with this key for every account. */
function contractTestsWith(?string $key): array
{
    $before = array_map(getenv(...), array_combine(CONTRACT_KEYS, CONTRACT_KEYS));
    foreach (CONTRACT_KEYS as $name) {
        putenv($key === null ? $name : "{$name}={$key}");
    }

    try {
        exec('cd '.escapeshellarg(dirname(__DIR__, 2)).' && '.escapeshellarg(PHP_BINARY).' vendor/bin/pest tests/Contract --colors=never 2>&1', $output, $code);
    } finally {
        foreach ($before as $name => $value) {
            putenv($value === false ? $name : "{$name}={$value}");
        }
    }

    return [$code, implode("\n", $output)];
}

it('skips the contract tests without a key', function () {
    [$code, $output] = contractTestsWith(null);

    expect($code)->toBe(0)->and($output)->toContain('skipped')->not->toContain('passed');
});

it('refuses anything but a test key, without printing it', function (string $prefix) {
    [$code, $output] = contractTestsWith($prefix.'51HqLyjWDarjtT1zdp7dc');

    expect($code)->not->toBe(0)
        ->and($output)->toContain('STRIPE_CONTRACT_TEST_KEY must be a test key')->toContain('STRIPE_SANDBOX_TEST_KEY must be a test key')->not->toContain('passed')->not->toContain('HqLyjWDarjtT1zdp7dc');
})->with(['sk_live_', 'rk_live_', 'sk_org_live_', 'pk_test_']);
