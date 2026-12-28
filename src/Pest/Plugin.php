<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Pest;

use JonoBuilds\StripeFake\PHPUnit\EndOfTest;
use Pest\Contracts\Plugins\Bootable;
use Pest\TestSuite;

/** @internal */
final class Plugin implements Bootable
{
    public function boot(): void
    {
        Expectations::register();

        $suite = TestSuite::getInstance();

        pest()->afterEach(function (): void {
            // @phpstan-ignore argument.type (Pest binds this closure to the running test case)
            EndOfTest::cleanUp($this);
        })->in($suite->rootPath.DIRECTORY_SEPARATOR.$suite->testPath);
    }
}
