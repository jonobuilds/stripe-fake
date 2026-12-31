<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Pest;

use JonoBuilds\StripeFake\PHPUnit\CleansUpStripeFake;
use Pest\Contracts\Plugins\Bootable;
use Pest\TestSuite;

/** @internal */
final class Plugin implements Bootable
{
    public function boot(): void
    {
        Expectations::register();

        $suite = TestSuite::getInstance();

        // Not with afterEach(), which would run before that of the test file: what that sends would then go to the real Stripe.
        pest()->use(CleansUpStripeFake::class)->in($suite->rootPath.DIRECTORY_SEPARATOR.$suite->testPath);
    }
}
