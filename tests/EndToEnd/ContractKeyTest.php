<?php

declare(strict_types=1);

/** @return array{int, string} The exit code and output of the contract tests, run with this key. */
function contractTestsWith(?string $key): array
{
    $before = getenv('STRIPE_CONTRACT_TEST_KEY');
    putenv($key === null ? 'STRIPE_CONTRACT_TEST_KEY' : "STRIPE_CONTRACT_TEST_KEY={$key}");

    try {
        exec('cd '.escapeshellarg(dirname(__DIR__, 2)).' && '.escapeshellarg(PHP_BINARY).' vendor/bin/pest tests/Contract --colors=never 2>&1', $output, $code);
    } finally {
        putenv($before === false ? 'STRIPE_CONTRACT_TEST_KEY' : "STRIPE_CONTRACT_TEST_KEY={$before}");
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
        ->and($output)->toContain('must be a test key')->not->toContain('passed')->not->toContain('HqLyjWDarjtT1zdp7dc');
})->with(['sk_live_', 'rk_live_', 'sk_org_live_', 'pk_test_']);
