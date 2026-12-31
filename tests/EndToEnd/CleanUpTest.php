<?php

declare(strict_types=1);

/*
 * Runs real Pest and PHPUnit processes, because what happens at the end of a test cannot be seen from inside it.
 */

/** @return array<string, string> The failure message by test name, empty when the test passed, and all output under "output". */
function resultsOf(string $command): array
{
    $log = tempnam(sys_get_temp_dir(), 'junit');
    $php = escapeshellarg(PHP_BINARY);
    $root = escapeshellarg(dirname(__DIR__, 2));
    exec("cd {$root} && {$php} {$command} --log-junit ".escapeshellarg($log).' 2>&1', $output);

    $report = simplexml_load_string((string) file_get_contents($log));
    unlink($log);
    if ($report === false) {
        throw new RuntimeException(implode("\n", $output));
    }

    $results = [];
    foreach ($report->xpath('//testcase') as $case) {
        $results[(string) $case['name']] = trim((string) ($case->failure ?? '').(string) ($case->error ?? ''));
    }

    return $results + ['output' => implode("\n", $output)];
}

it('fails a Pest test for a problem that the application hid', function (string $parallel) {
    $results = resultsOf("vendor/bin/pest --test-directory=tests/Fixtures/suites/pest tests/Fixtures/suites/pest {$parallel}");

    expect($results)->toHaveCount(7)
        ->and($results['unexpected call hidden by the application'])->toContain('GET /v1/capital/financing_offers')->toContain('respondTo')
        ->and($results['live key hidden by the application'])->toContain('live Stripe key')->not->toContain('HqLyjWDarjtT1zdp7dc')
        ->and($results['planned outcome never used'])->toContain('nextCapture()->isRejected()')
        ->and($results['an earlier failure is still the one reported'])->toContain('two strings are identical')->not->toContain('/v1/capital/financing_offers')
        ->and($results['clean after a failing test'])->toBe('')
        ->and($results['a decline that the application handles is not a problem'])->toBe('');
})->with(['one process' => '', 'in parallel' => '--parallel --processes=2']);

it('prints a hidden problem when the test had already failed', function () {
    $results = resultsOf('vendor/bin/pest --test-directory=tests/Fixtures/suites/pest tests/Fixtures/suites/pest --filter="earlier failure"');

    expect($results['output'])->toContain("'an earlier failure is still the one reported' also had a Stripe problem")->toContain('GET /v1/capital/financing_offers');
});

it('does the same for PHPUnit with the trait', function () {
    $results = resultsOf('vendor/bin/phpunit --no-configuration --bootstrap vendor/autoload.php tests/Fixtures/suites/phpunit');

    expect($results)->toHaveCount(4)
        ->and($results['test_unexpected_call_hidden_by_the_application'])->toContain('GET /v1/capital/financing_offers')
        ->and($results['test_an_earlier_failure_is_still_the_one_reported'])->toContain('original failure')->not->toContain('/v1/capital/financing_offers')
        ->and($results['output'])->toContain("'test_an_earlier_failure_is_still_the_one_reported' also had a Stripe problem")
        ->and($results['test_clean_after_a_failing_test'])->toBe('');
});
