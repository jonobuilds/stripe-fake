# stripe-fake for Ruby

A Stripe that remembers, for the tests of Ruby applications: customers, payments, subscriptions, invoices and webhooks, without a network or a Stripe account.

**Experimental.** Names can still change.

```shell
npm install --save-dev stripe-fake   # or: composer require --dev jonobuilds/stripe-fake
bundle add stripe-fake --group test
```

```ruby
require "stripe_fake"

class PaymentTest < Minitest::Test
  def setup = @fake = StripeFake.start
  def teardown = @fake.finish

  def test_a_declined_card
    client = Stripe::StripeClient.new(@fake.key, **@fake.options) # Give this to your application.

    @fake.next_confirmation.declines("insufficient_funds")
    # Let your application take a payment...

    assert_equal 0, @fake.captured("gbp")
  end
end
```

In RSpec, call the same two methods in `before` and `after`. `StripeFake.start { |fake| ... }` finishes by itself.

The first fake in a process starts the `stripe-fake` command. It looks in `node_modules/.bin` and `vendor/bin`, from the current folder upwards, and then in your `PATH`. To use a server that runs already, set `STRIPE_FAKE_URL`.

Every fake has a key and a Stripe of its own, so tests can run side by side, also with `parallelize` in Rails. `finish` fails the test if your application called something that the fake does not support, or if an outcome that you planned never happened.

The [documentation](https://jonobuilds.github.io/stripe-fake/guide/ruby) shows webhooks, subscriptions, Checkout and Rails.
