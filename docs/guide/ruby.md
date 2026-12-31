---
description: Test Stripe code in Ruby with the stripe-fake gem, in Minitest and RSpec, from a Rails application with webhooks to renewals and Checkout.
---

# Ruby <Badge type="info" text="Since 0.16.0" />

## Introduction

The gem `stripe-fake` gives each of your tests a Stripe of its own. It starts the [local server](/guide/local-server), makes up a key, and checks for problems at the end of the test. Your application keeps using [stripe-ruby](https://github.com/stripe/stripe-ruby). You need no Stripe account and no real key:

```ruby [test/customer_test.rb]
require "minitest/autorun"
require "stripe"
require "stripe_fake"

class CustomerTest < Minitest::Test
  def setup = @fake = StripeFake.start
  def teardown = @fake.finish

  def test_a_customer_is_saved
    client = Stripe::StripeClient.new(@fake.key, **@fake.options)

    client.v1.customers.create(email: "ada@example.com")

    assert_equal 1, client.v1.customers.list.data.size
  end
end
```

::: warning Experimental
Names can still change in any release.
:::

## Installation

The gem uses the `stripe-fake` command from npm, or the one from Composer, so install that as well:

```bash
npm install --save-dev stripe-fake
bundle add stripe-fake --group test
```

It needs Ruby 3.1 or later. It looks for the command in `node_modules/.bin` and `vendor/bin`, from the current folder upwards, and then in your `PATH`. To use a server that runs already, set `STRIPE_FAKE_URL`.

## Testing a Rails application

This controller takes a payment, and marks the order as paid when the webhook arrives. It uses the global key, as most Rails applications do:

```ruby [app/controllers/payments_controller.rb]
class PaymentsController < ActionController::API
  def create
    order = Order.find(params[:order_id])
    payment = Stripe::PaymentIntent.create(
      {
        amount: order.total,
        currency: "gbp",
        payment_method: params[:payment_method],
        metadata: { order: order.id },
        confirm: true,
        return_url: "https://shop.example/orders/#{order.id}"
      },
      { idempotency_key: "order-#{order.id}" }
    )
    render json: { status: payment.status }
  rescue Stripe::CardError
    render json: { error: "Your card was declined. Try another card." }, status: 402
  end

  def webhook
    event = Stripe::Webhook.construct_event(
      request.raw_post, request.headers["Stripe-Signature"], ENV.fetch("STRIPE_WEBHOOK_SECRET", "whsec_test")
    )
    if event.type == "payment_intent.succeeded"
      Order.find(event.data.object.metadata.order).update!(status: "paid")
    end
    head :ok
  rescue Stripe::SignatureVerificationError
    head :bad_request
  end
end
```

Point the library at the fake before each test:

```ruby [test/stripe_fake_helper.rb]
require "stripe_fake"

module StripeFakeHelper
  def before_setup
    super
    @fake = StripeFake.start
    Stripe.api_key = @fake.key
    Stripe.api_base = @fake.url
    Stripe.connect_base = @fake.url
    Stripe.meter_events_base = @fake.url
    Stripe.uploads_base = @fake.url
  end

  def after_teardown
    @fake.finish
  ensure
    super
  end
end
```

An integration test calls the application without a port. So it takes the event from the fake, signs it, and posts it:

```ruby [test/integration/payments_test.rb]
require "test_helper"
require "stripe_fake_helper"

class PaymentsTest < ActionDispatch::IntegrationTest
  include StripeFakeHelper

  setup { @order = Order.create!(total: 4500, status: "new") }

  def pay
    post "/orders/#{@order.id}/pay", params: { payment_method: "pm_card_visa" }
  end

  test "a customer pays for an order" do
    pay
    assert_response :ok
    assert_equal 4500, @fake.captured("gbp")

    webhook = @fake.last_event("payment_intent.succeeded").signed_with("whsec_test")
    post "/stripe/webhook", params: webhook.payload,
      headers: { "Stripe-Signature" => webhook.signature, "Content-Type" => "application/json" }

    assert_equal "paid", @order.reload.status
  end

  test "a declined card leaves the order as it was" do
    @fake.next_confirmation.declines("insufficient_funds")

    pay

    assert_response :payment_required
    assert_equal "new", @order.reload.status
  end

  test "a customer who clicks twice pays once" do
    2.times { pay }

    assert_equal 1, @fake.times_captured
  end
end
```

`finish` fails the test when your application called something that the fake does not support, or when an outcome that you planned never happened. Tests with `parallelize` work too, in processes. With threads they would share the global key, so give each its own `Stripe::StripeClient` there.

## RSpec

Start and finish the fake around each example:

```ruby [spec/billing_spec.rb]
require "stripe"
require "stripe_fake"

RSpec.describe "Billing" do
  around do |example|
    @fake = StripeFake.start
    example.run
    @fake.finish unless example.exception
  end

  let(:client) { Stripe::StripeClient.new(@fake.key, **@fake.options) }
  let(:price) do
    client.v1.prices.create(
      currency: "gbp", unit_amount: 1500, recurring: { interval: "month" }, product_data: { name: "Video plan" }
    )
  end
  let(:subscription) do
    customer = client.v1.customers.create(
      payment_method: "pm_card_visa", invoice_settings: { default_payment_method: "pm_card_visa" }
    )
    client.v1.subscriptions.create(customer: customer.id, items: [{ price: price.id }])
  end

  it "is past due after a renewal fails" do
    @fake.subscription(subscription.id).renews
    expect(@fake.captured("gbp")).to eq(3000)

    @fake.subscription(subscription.id).fails_to_renew("insufficient_funds")
    expect(client.v1.subscriptions.retrieve(subscription.id).status).to eq("past_due")
  end

  it "charges for a whole year" do
    subscription

    @fake.time_passes("370 days")

    expect(@fake.times_captured).to eq(13) # the first payment, and twelve renewals
  end

  it "takes a payment on a Checkout page" do
    session = client.v1.checkout.sessions.create(
      mode: "subscription", line_items: [{ price: price.id, quantity: 1 }], success_url: "https://shop.example/thanks"
    )

    @fake.checkout(session.id).completes

    expect(client.v1.checkout.sessions.retrieve(session.id).payment_status).to eq("paid")
  end
end
```

## Sending webhooks to a port

When your application listens on a port during the test, as in a system test with Capybara, the server can send every webhook by itself:

```ruby
@fake.send_webhooks_to("http://127.0.0.1:#{Capybara.current_session.server.port}/stripe/webhook", "whsec_test")

# Click through your application...

assert @fake.webhooks.all?(&:delivered?)
```

`webhooks` waits until your application has answered them all, and `retry_webhooks` sends those that failed again.

## Everything else {#everything-else}

The gem has methods of its own for what most tests need. For all others, `call` takes the methods of the [API reference](/reference/api/), each as an array with its name and arguments. PHP's `$stripe->nextRefund()->staysPending()` becomes:

```ruby
@fake.call(["nextRefund"], ["staysPending"])
```

| Method | What it does |
| --- | --- |
| `next_confirmation` | `declines(code)`, `requires_action` or `succeeds_but_loses_response(times)` |
| `browser(payment_intent)` | `completes_authentication` or `fails_authentication` |
| `subscription(id)` | `renews`, `fails_to_renew(code)`, `trial_ends`, `days_pass(days)` or `ends` |
| `checkout(session)` | `completes(card)`, `declines(code)` or `expires` |
| `time_passes("32 days")` | Lets time go by, with everything that is due in it. |
| `captured(currency)`, `times_captured` | The money taken so far, and how many times. |
| `refunded(currency)`, `times_refunded` | The same for refunds. |
| `last_event(type).signed_with(secret)` | The `payload` and `signature` of a webhook. |
| `send_webhooks_to(url, secret)`, `webhooks`, `retry_webhooks` | Webhooks that the server sends. |

## GitHub Actions

The tests start the server themselves, so only the command has to be installed:

```yaml
- run: npm ci
- run: bundle exec rake test
```
