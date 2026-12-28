<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\PHPUnit;

use PHPUnit\Framework\Attributes\After;

/** For PHPUnit test cases, and for Pest tests kept outside the main tests directory. */
trait CleansUpStripeFake
{
    #[After]
    protected function cleanUpStripeFake(): void
    {
        EndOfTest::cleanUp($this);
    }
}
