<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\PHPUnit;

use JonoBuilds\StripeFake\StripeFake;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\TestCase;

/**
 * What the Pest plugin and the PHPUnit trait both do after every test.
 *
 * @internal
 */
final class EndOfTest
{
    public static function cleanUp(TestCase $test): void
    {
        $problems = StripeFake::finish();
        if ($problems === []) {
            return;
        }

        $report = implode("\n\n", $problems);

        // PHPUnit drops a second failure, yet this problem is often the cause of the first. So print it.
        // Parallel runs discard what a worker prints, so there it only shows when the test is run on its own.
        if ($test->status()->isFailure() || $test->status()->isError()) {
            $name = str_replace('__pest_evaluable_', '', $test->name());
            fwrite(STDERR, "\n  '".(str_starts_with($name, 'test_') ? $name : str_replace('_', ' ', $name))."' also had a Stripe problem:\n\n{$report}\n\n");

            return;
        }

        Assert::fail($report);
    }
}
