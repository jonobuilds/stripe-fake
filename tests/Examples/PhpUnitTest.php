<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Tests\Examples;

// #region code
use JonoBuilds\StripeFake\PHPUnit\CleansUpStripeFake;
use JonoBuilds\StripeFake\StripeFake;
use PHPUnit\Framework\TestCase;
use Stripe\StripeClient;

final class PhpUnitTest extends TestCase
{
    use CleansUpStripeFake;

    public function test_it_takes_a_payment(): void
    {
        $stripe = StripeFake::install();

        // This would be your own code.
        (new StripeClient('sk_test_example'))->paymentIntents->create([
            'amount' => 10000,
            'currency' => 'gbp',
            'payment_method' => 'pm_card_visa',
            'confirm' => true,
            'return_url' => 'https://shop.example/thanks',
        ]);

        $this->assertSame(10000, $stripe->captured('gbp'));
        $this->assertSame(1, $stripe->timesCaptured());
    }
}
// #endregion code
