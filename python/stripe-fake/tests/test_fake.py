from __future__ import annotations

import threading
from http.server import BaseHTTPRequestHandler, HTTPServer

import pytest
import stripe

from stripe_fake import StripeFake, StripeFakeError

pytest_plugins = ["pytester"]


def client(fake: StripeFake) -> stripe.StripeClient:
    return stripe.StripeClient(fake.key, max_network_retries=0, **fake.options)


def pay(fake: StripeFake) -> stripe.PaymentIntent:
    return client(fake).v1.payment_intents.create({
        "amount": 1000,
        "currency": "gbp",
        "payment_method": "pm_card_visa",
        "confirm": True,
        "return_url": "https://example.com/return",
    })


def monthly(fake: StripeFake) -> str:
    price = client(fake).v1.prices.create({
        "currency": "gbp",
        "unit_amount": 1500,
        "recurring": {"interval": "month"},
        "product_data": {"name": "Tea"},
    })
    return price.id


def subscribe(fake: StripeFake, **more: object) -> str:
    customer = client(fake).v1.customers.create({
        "payment_method": "pm_card_visa",
        "invoice_settings": {"default_payment_method": "pm_card_visa"},
    })
    params = {"customer": customer.id, "items": [{"price": monthly(fake)}], **more}
    return client(fake).v1.subscriptions.create(params).id  # type: ignore[arg-type]


def test_it_takes_and_refunds_a_payment_and_signs_its_event(stripe_fake: StripeFake) -> None:
    payment = pay(stripe_fake)
    client(stripe_fake).v1.refunds.create({"payment_intent": payment.id, "amount": 400})

    assert (stripe_fake.captured("gbp"), stripe_fake.times_captured()) == (1000, 1)
    assert (stripe_fake.refunded("gbp"), stripe_fake.times_refunded()) == (400, 1)

    webhook = stripe_fake.last_event("payment_intent.succeeded").signed_with("whsec_other")
    event = stripe.Webhook.construct_event(webhook.payload, webhook.signature, "whsec_other")
    assert event.type == "payment_intent.succeeded"


def test_every_test_has_a_stripe_of_its_own() -> None:
    with StripeFake.start() as one, StripeFake.start() as other:
        client(one).v1.customers.create({"email": "ada@example.com"})

        assert len(client(one).v1.customers.list().data) == 1
        assert client(other).v1.customers.list().data == []


def test_it_plans_how_a_payment_ends(stripe_fake: StripeFake) -> None:
    stripe_fake.next_confirmation().declines("insufficient_funds")
    with pytest.raises(stripe.CardError) as error:
        pay(stripe_fake)
    assert error.value.error and error.value.error.decline_code == "insufficient_funds"

    for approves in (True, False):
        stripe_fake.next_confirmation().requires_action()
        payment = pay(stripe_fake)
        assert payment.status == "requires_action"
        browser = stripe_fake.browser(payment.id)
        browser.completes_authentication() if approves else browser.fails_authentication()
        status = client(stripe_fake).v1.payment_intents.retrieve(payment.id).status
        assert status == ("succeeded" if approves else "requires_payment_method")

    stripe_fake.next_confirmation().succeeds_but_loses_response()
    with pytest.raises(stripe.APIConnectionError):
        pay(stripe_fake)
    assert stripe_fake.times_captured() == 2

    stripe_fake.next_confirmation().succeeds_but_loses_response(times=2)
    for _ in range(2):
        with pytest.raises(stripe.APIConnectionError):
            pay(stripe_fake)
    assert stripe_fake.times_captured() == 4


def test_time_passes_for_a_subscription(stripe_fake: StripeFake) -> None:
    id = subscribe(stripe_fake, trial_period_days=14)
    subscription = stripe_fake.subscription(id)
    subscription.days_pass(3)
    subscription.trial_ends()
    subscription.renews()
    assert stripe_fake.captured("gbp") == 3000
    stripe_fake.time_passes("32 days")
    assert stripe_fake.captured("gbp") == 4500

    subscription.fails_to_renew("insufficient_funds")
    assert client(stripe_fake).v1.subscriptions.retrieve(id).status == "past_due"

    cancelled = subscribe(stripe_fake, cancel_at_period_end=True)
    stripe_fake.subscription(cancelled).ends()
    assert client(stripe_fake).v1.subscriptions.retrieve(cancelled).status == "canceled"


def test_a_customer_uses_checkout(stripe_fake: StripeFake) -> None:
    sessions = client(stripe_fake).v1.checkout.sessions
    paid, left = (
        sessions.create({
            "mode": "subscription",
            "line_items": [{"price": monthly(stripe_fake), "quantity": 1}],
            "success_url": "https://example.com/thanks",
        }).id
        for _ in range(2)
    )
    stripe_fake.checkout(paid).declines("insufficient_funds")
    stripe_fake.checkout(paid).completes()
    stripe_fake.checkout(left).expires()

    assert sessions.retrieve(paid).payment_status == "paid"
    assert sessions.retrieve(left).status == "expired"


def test_webhooks_reach_an_application_and_are_sent_again(stripe_fake: StripeFake) -> None:
    received = []

    class Application(BaseHTTPRequestHandler):
        def do_POST(self) -> None:
            body = self.rfile.read(int(self.headers["Content-Length"]))
            received.append(stripe.Webhook.construct_event(body, self.headers["Stripe-Signature"], "whsec_test"))
            self.send_response(500 if len(received) == 1 else 200)
            self.end_headers()

        def log_message(self, *_: object) -> None:
            pass

    with HTTPServer(("127.0.0.1", 0), Application) as server:
        threading.Thread(target=server.serve_forever, daemon=True).start()
        stripe_fake.send_webhooks_to(f"http://127.0.0.1:{server.server_port}/webhooks")
        client(stripe_fake).v1.customers.create({"email": "ada@example.com"})

        [failed] = stripe_fake.webhooks()
        assert (failed.type, failed.status, failed.delivered) == ("customer.created", 500, False)
        [again] = stripe_fake.retry_webhooks()
        assert (again.status, again.delivered, again.attempts) == (200, True, 2)
        server.shutdown()

    assert [event.type for event in received] == ["customer.created", "customer.created"]


def test_it_says_what_the_fake_refuses(stripe_fake: StripeFake) -> None:
    with pytest.raises(StripeFakeError, match="no public method"):
        stripe_fake.call(["noSuchMethod"])


def test_an_error_in_a_with_statement_stays_the_error() -> None:
    with pytest.raises(ZeroDivisionError), StripeFake.start() as fake:
        fake.next_confirmation().requires_action()
        raise ZeroDivisionError


def test_a_plan_that_never_happens_fails_the_test(pytester: pytest.Pytester, monkeypatch: pytest.MonkeyPatch) -> None:
    with StripeFake.start() as fake:
        monkeypatch.setenv("STRIPE_FAKE_URL", fake.url)
        pytester.makepyfile("def test_it(stripe_fake): stripe_fake.next_confirmation().requires_action()")
        result = pytester.runpytest_subprocess()

    result.assert_outcomes(passed=1, errors=1)
    result.stdout.fnmatch_lines(["*requiresAction() was never used*"])


def test_it_says_how_to_install_the_server(pytester: pytest.Pytester, monkeypatch: pytest.MonkeyPatch) -> None:
    monkeypatch.delenv("STRIPE_FAKE_URL", raising=False)
    monkeypatch.setenv("PATH", "")
    pytester.makepyfile("def test_it(stripe_fake): pass")

    pytester.runpytest_subprocess().stdout.fnmatch_lines(["*Run `npm install --save-dev stripe-fake`*"])
