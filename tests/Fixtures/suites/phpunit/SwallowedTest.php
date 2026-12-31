<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Tests\Fixtures\suites\phpunit;

use JonoBuilds\StripeFake\PHPUnit\CleansUpStripeFake;
use JonoBuilds\StripeFake\StripeFake;
use PHPUnit\Framework\TestCase;
use Stripe\StripeClient;
use Throwable;

/** Run in a separate process by tests/EndToEnd/CleanUpTest.php. Two of these tests are meant to fail. */
final class SwallowedTest extends TestCase
{
    use CleansUpStripeFake;

    public function test_unexpected_call_hidden_by_the_application(): void
    {
        StripeFake::install();

        try {
            (new StripeClient('sk_test_x'))->request('get', '/v1/capital/financing_offers', [], []);
        } catch (Throwable) {
        }

        $this->addToAssertionCount(1);
    }

    public function test_an_earlier_failure_is_still_the_one_reported(): void
    {
        StripeFake::install();

        try {
            (new StripeClient('sk_test_x'))->request('get', '/v1/capital/financing_offers', [], []);
        } catch (Throwable) {
        }

        self::fail('original failure');
    }

    public function test_clean_after_a_failing_test(): void
    {
        $stripe = StripeFake::install();
        (new StripeClient('sk_test_x'))->paymentIntents->create([
            'amount' => 1000, 'currency' => 'gbp', 'confirm' => true, 'payment_method' => 'pm_card_visa', 'off_session' => true,
        ]);

        self::assertSame(1000, $stripe->captured('gbp'));
        self::assertSame(1, $stripe->timesCaptured());
    }
}
