## stripe-fake

`jonobuilds/stripe-fake` fakes Stripe in Pest and PHPUnit tests. The application keeps using the real `StripeClient`, and only stripe-php's HTTP client is replaced, so no request leaves the machine.

- In tests, call `StripeFake::install()` before the application talks to Stripe. Do not mock `StripeClient` or its services, and do not use `Http::fake()`, which stripe-php ignores.
- Payments, cards, refunds, prices, Checkout Sessions, subscriptions and invoices are remembered within a test. Plan an outcome only when it should differ from success.
- Assert on money with `toHaveCaptured()`, `toHaveCapturedOnce()` and `toHaveCapturedTimes()`, not on which methods were called.
- Use the `stripe-fake-testing` skill when writing or changing tests for payments, refunds, saved cards, Checkout, subscriptions, invoices, disputes or Stripe webhooks.

@verbatim
<code-snippet name="Test a declined card" lang="php">
use JonoBuilds\StripeFake\StripeFake;

it('does not mark the order as paid when the card is declined', function () {
    $stripe = StripeFake::install();
    $stripe->nextConfirmation()->declines('insufficient_funds');

    $this->post('/orders/1001/pay', ['payment_method' => 'pm_card_visa'])->assertSessionHasErrors();

    expect($stripe)->toHaveCapturedTimes(0);
});
</code-snippet>
@endverbatim
