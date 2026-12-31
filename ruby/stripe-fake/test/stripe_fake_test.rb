# frozen_string_literal: true

require "minitest/autorun"
require "socket"
require "stripe"
require "stripe-fake"
require "tmpdir"

Stripe.max_network_retries = 0

class StripeFakeTest < Minitest::Test
  def setup = @fake = StripeFake.start
  def teardown = @fake.finish

  def client(fake = @fake) = Stripe::StripeClient.new(fake.key, **fake.options)

  def pay
    client.v1.payment_intents.create(
      amount: 1000, currency: "gbp", payment_method: "pm_card_visa", confirm: true,
      return_url: "https://example.com/return"
    )
  end

  def monthly
    client.v1.prices.create(
      currency: "gbp", unit_amount: 1500, recurring: { interval: "month" }, product_data: { name: "Tea" }
    ).id
  end

  def subscribe(**more)
    customer = client.v1.customers.create(
      payment_method: "pm_card_visa", invoice_settings: { default_payment_method: "pm_card_visa" }
    )
    client.v1.subscriptions.create(customer: customer.id, items: [{ price: monthly }], **more).id
  end

  def test_it_takes_and_refunds_a_payment_and_signs_its_event
    client.v1.refunds.create(payment_intent: pay.id, amount: 400)

    assert_equal [1000, 1], [@fake.captured("gbp"), @fake.times_captured]
    assert_equal [400, 1], [@fake.refunded("gbp"), @fake.times_refunded]

    webhook = @fake.last_event("payment_intent.succeeded").signed_with("whsec_other")
    event = Stripe::Webhook.construct_event(webhook.payload, webhook.signature, "whsec_other")
    assert_equal "payment_intent.succeeded", event.type
  end

  def test_every_test_has_a_stripe_of_its_own
    client.v1.customers.create(email: "ada@example.com")

    assert_equal 1, client.v1.customers.list.data.size
    assert_equal 0, StripeFake.start { |other| client(other).v1.customers.list.data.size }
  end

  def test_it_plans_how_a_payment_ends
    @fake.next_confirmation.declines("insufficient_funds")
    assert_equal "insufficient_funds", assert_raises(Stripe::CardError) { pay }.error.decline_code

    { completes_authentication: "succeeded", fails_authentication: "requires_payment_method" }.each do |does, status|
      @fake.next_confirmation.requires_action
      payment = pay
      assert_equal "requires_action", payment.status
      @fake.browser(payment.id).public_send(does)
      assert_equal status, client.v1.payment_intents.retrieve(payment.id).status
    end

    @fake.next_confirmation.succeeds_but_loses_response
    assert_raises(Stripe::APIConnectionError) { pay }
    assert_equal 2, @fake.times_captured

    @fake.next_confirmation.succeeds_but_loses_response(2)
    2.times { assert_raises(Stripe::APIConnectionError) { pay } }
    assert_equal 4, @fake.times_captured
  end

  def test_time_passes_for_a_subscription
    id = subscribe(trial_period_days: 14)
    subscription = @fake.subscription(id)
    subscription.days_pass(3)
    subscription.trial_ends
    subscription.renews
    assert_equal 3000, @fake.captured("gbp")
    @fake.time_passes("32 days")
    assert_equal 4500, @fake.captured("gbp")

    subscription.fails_to_renew("insufficient_funds")
    assert_equal "past_due", client.v1.subscriptions.retrieve(id).status

    cancelled = subscribe(cancel_at_period_end: true)
    @fake.subscription(cancelled).ends
    assert_equal "canceled", client.v1.subscriptions.retrieve(cancelled).status
  end

  def test_a_customer_uses_checkout
    sessions = client.v1.checkout.sessions
    paid, left = Array.new(2) do
      sessions.create(
        mode: "subscription", line_items: [{ price: monthly, quantity: 1 }], success_url: "https://example.com/thanks"
      ).id
    end
    @fake.checkout(paid).declines("insufficient_funds")
    @fake.checkout(paid).completes
    @fake.checkout(left).expires

    assert_equal "paid", sessions.retrieve(paid).payment_status
    assert_equal "expired", sessions.retrieve(left).status
  end

  def test_webhooks_reach_an_application_and_are_sent_again
    server = TCPServer.new("127.0.0.1", 0)
    application = Thread.new do
      ["500 Internal Server Error", "200 OK"].map do |status|
        connection = server.accept
        headers = {}
        while (line = connection.gets.chomp) != ""
          name, value = line.split(": ", 2)
          headers[name.downcase] = value
        end
        body = connection.read(headers["content-length"].to_i)
        connection.write("HTTP/1.1 #{status}\r\nContent-Length: 0\r\n\r\n")
        connection.close
        Stripe::Webhook.construct_event(body, headers["stripe-signature"], "whsec_test").type
      end
    end
    @fake.send_webhooks_to("http://127.0.0.1:#{server.addr[1]}/webhooks")
    client.v1.customers.create(email: "ada@example.com")

    failed = @fake.webhooks
    assert_equal [["customer.created", 500, false]], (failed.map { |each| [each.type, each.status, each.delivered?] })
    again = @fake.retry_webhooks
    assert_equal [[200, true, 2]], (again.map { |each| [each.status, each.delivered?, each.attempts] })
    assert_equal %w[customer.created customer.created], application.value
  ensure
    server&.close
  end

  def test_it_says_what_the_fake_refuses
    assert_match "no public method", assert_raises(StripeFake::Error) { @fake.call(["noSuchMethod"]) }.message
  end

  def test_a_plan_that_never_happens_fails_the_test
    error = assert_raises(StripeFake::Error) { StripeFake.start { |fake| fake.next_confirmation.requires_action } }
    assert_match "requiresAction() was never used", error.message
  end

  def test_a_return_from_the_block_does_not_skip_the_check
    assert_match "requiresAction() was never used", assert_raises(StripeFake::Error) { leaves_early }.message
  end

  def leaves_early
    StripeFake.start do |fake|
      fake.next_confirmation.requires_action
      return :early
    end
  end

  def test_an_error_in_the_block_stays_the_error
    assert_raises(ZeroDivisionError) do
      StripeFake.start do |fake|
        fake.next_confirmation.requires_action
        1 / 0
      end
    end
  end

  def test_it_says_how_to_install_the_server
    script = 'begin; StripeFake.start; rescue StripeFake::Error => e; puts e.message; end'
    lib = File.expand_path("../lib", __dir__)
    said = Dir.mktmpdir do |folder|
      IO.popen({ "PATH" => "", "STRIPE_FAKE_URL" => nil }, [RbConfig.ruby, "-I", lib, "-rstripe_fake", "-e", script], chdir: folder, &:read)
    end
    assert_match "npm install --save-dev stripe-fake", said
  end
end
