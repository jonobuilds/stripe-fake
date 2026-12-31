# frozen_string_literal: true

require "securerandom"

# A Stripe of its own for one test.
#
# Its methods wait for the server on this computer, which answers in about a millisecond. They raise StripeFake::Error
# when the fake refuses what a test asks for.
class StripeFake
  # The fake is not there, refuses what a test asks for, or has found a problem at the end of it.
  class Error < StandardError; end

  # A webhook request, ready to send to your application: the body, and the +Stripe-Signature+ header.
  SignedWebhook = Struct.new(:payload, :signature, keyword_init: true)

  # How a webhook reached your application.
  #
  # +event+ is the id of its event and +type+ its type, such as +invoice.paid+. +endpoint+ is the id of the endpoint that
  # your application registered, or nil for an address from +send_webhooks_to+. +delivered+ says whether your application
  # answered with a 2xx +status+, +error+ why there was no answer, and +attempts+ how many times it was sent.
  Delivery = Struct.new(:event, :type, :endpoint, :url, :delivered, :status, :error, :attempts, keyword_init: true) do
    alias_method :delivered?, :delivered
  end

  # Takes the place of +https://api.stripe.com+.
  attr_reader :url

  # The secret key for your application.
  attr_reader :key

  # Makes a new and empty Stripe. The first one in a process also starts the server, unless STRIPE_FAKE_URL has the
  # address of one that runs already.
  #
  # With a block, it gives the fake to the block and finishes it afterwards.
  def self.start
    fake = new(Server.address)
    return fake unless block_given?

    begin
      yield fake
    rescue Exception => error # The test has failed already, so what it planned may well not have happened.
      raise
    ensure # Also after a +return+ or a +break+ in the block.
      error ? fake.send(:forget) : fake.finish
    end
  end

  def initialize(url)
    @url = url
    @key = "sk_test_#{SecureRandom.hex}"
  end
  private_class_method :new

  # The settings that send stripe-ruby to the fake: <tt>Stripe::StripeClient.new(fake.key, **fake.options)</tt>.
  def options
    { api_base: url, connect_base: url, uploads_base: url, meter_events_base: url }
  end

  # Calls any method of the PHP class, for what has no method here.
  #
  # <tt>$stripe->subscription($id)->retries()</tt> is <tt>call(["subscription", id], ["retries"])</tt>. All methods:
  # https://jonobuilds.github.io/stripe-fake/reference/api/
  def call(*steps)
    request("POST", "/_fake", steps)["result"]
  end

  # Chooses how the next payment ends, whichever card is used.
  def next_confirmation = NextConfirmation.new(self, "nextConfirmation")

  # Does what a customer does when their bank asks them to approve a payment.
  def browser(payment_intent) = Browser.new(self, "browser", payment_intent)

  # Lets time pass for a subscription.
  def subscription(id) = Subscription.new(self, "subscription", id)

  # Does what a customer does on the page of a Checkout session.
  def checkout(session) = Checkout.new(self, "checkout", session)

  # The last event of a type, such as +invoice.payment_failed+, to send to your application.
  def last_event(type) = Event.new(self, "lastEvent", type)

  # Lets time go by, such as "32 days", with everything that is due in it.
  def time_passes(time)
    call(["timePasses", time])
    nil
  end

  # Everything that was taken in one currency, in its smallest unit.
  def captured(currency) = call(["captured", currency])

  # How many times money was taken.
  def times_captured = call(["timesCaptured"])

  # Everything that was refunded in one currency, in its smallest unit.
  def refunded(currency) = call(["refunded", currency])

  # How many refunds succeeded.
  def times_refunded = call(["timesRefunded"])

  # Sends every event from now on to an address of your application, signed with the secret that it checks with.
  #
  # Your application has to listen on a port for this. One that is only called within the test takes its events from
  # +last_event+.
  def send_webhooks_to(url, secret = "whsec_test")
    request("POST", "/_fake/webhooks", { url: url, secret: secret })
    nil
  end

  # Waits until your application has answered every webhook, and tells how each went.
  def webhooks = deliveries("GET", "/_fake/webhooks")

  # Sends every webhook that failed once more, as Stripe does some hours later, and waits as +webhooks+ does.
  def retry_webhooks = deliveries("POST", "/_fake/webhooks/retry")

  # Forgets this Stripe, and fails the test on what went wrong unseen: when your application called something that the
  # fake does not support, or when an outcome that you planned never happened.
  def finish
    problems = forget
    raise Error, "stripe-fake: #{problems.join("\n")}" unless problems.empty?
  end

  # Something of the fake that the first step of a call gives.
  class Part
    def initialize(fake, *first)
      @fake = fake
      @first = first
    end

    private

    def step(*step)
      @fake.call(@first, step)
      nil
    end
  end
  private_constant :Part

  # How the next payment ends.
  class NextConfirmation < Part
    # The bank refuses the card, with one of Stripe's decline codes: https://docs.stripe.com/declines/codes
    def declines(decline_code = "generic_decline") = step("declines", decline_code)

    # The customer has to authenticate first.
    def requires_action = step("requiresAction")

    # Stripe takes the money, but the answer never reaches your application.
    #
    # +times+ is how many answers get lost. stripe-ruby tries again as often as its +max_network_retries+ says, and then
    # gets the saved answer. With its 2 retries, 3 loses them all.
    def succeeds_but_loses_response(times = nil) = step("succeedsButLosesResponse", *times)
  end

  # The customer, whose bank asks them to approve a payment.
  class Browser < Part
    # The customer approves the payment.
    def completes_authentication = step("completesAuthentication")

    # The customer does not get past their bank.
    def fails_authentication = step("failsAuthentication")
  end

  # The time of a subscription.
  class Subscription < Part
    # The next period begins, and is paid.
    def renews = step("renews")

    # The next period begins, and the bank refuses the card.
    def fails_to_renew(decline_code = "generic_decline") = step("failsToRenew", decline_code)

    # The free trial is over, and the first period is paid.
    def trial_ends = step("trialEnds")

    # Days go by within the period.
    def days_pass(days) = step("daysPass", days)

    # The period of a cancelled subscription is over.
    def ends = step("ends")
  end

  # The page of a Checkout session.
  class Checkout < Part
    # The customer pays with a Visa card, or with another test card such as +pm_card_mastercard+.
    def completes(card = "pm_card_visa") = step("completes", card)

    # The bank refuses the customer's card.
    def declines(decline_code = "generic_decline") = step("declines", decline_code)

    # The customer never pays, and the session expires.
    def expires = step("expires")
  end

  # An event for your application.
  class Event < Part
    # Signs it as Stripe does, with the signing secret that your application checks with.
    def signed_with(secret)
      webhook = @fake.call(@first, ["signedWith", secret])
      SignedWebhook.new(payload: webhook["payload"], signature: webhook["signature"])
    end
  end

  private

  def forget = request("DELETE", "/_fake")["problems"]

  def deliveries(method, path)
    request(method, path)["webhooks"].map do |each|
      Delivery.new(**Delivery.members.to_h { |name| [name, each[name.to_s]] })
    end
  end

  def request(method, path, body = nil) = Server.send_request(url, key, method, path, body)
end

require_relative "stripe_fake/server"
