---
description: Test Stripe code in Python with the stripe-fake package and its pytest fixture, from a Flask application with webhooks to renewals, Checkout and Django.
---

# Python <Badge type="info" text="Since 0.16.0" />

## Introduction

The Python package `stripe-fake` gives each of your tests a Stripe of its own. It starts the [local server](/guide/local-server), makes up a key, and checks for problems at the end of the test. Your application keeps using [stripe-python](https://github.com/stripe/stripe-python). You need no Stripe account and no real key:

```python
import stripe


def test_a_customer_is_saved(stripe_fake):
    client = stripe.StripeClient(stripe_fake.key, **stripe_fake.options)

    client.v1.customers.create({"email": "ada@example.com"})

    assert len(client.v1.customers.list().data) == 1
```

pytest finds the fixture `stripe_fake` by itself, so there is nothing to import.

::: warning Experimental
Names can still change in any release.
:::

## Installation

The package uses the `stripe-fake` command from npm, or the one from Composer, so install that as well:

```bash
npm install --save-dev stripe-fake
pip install stripe-fake
```

It needs Python 3.9 or later. It looks for the command in `node_modules/.bin` and `vendor/bin`, from the current folder upwards, and then in your `PATH`. To use a server that runs already, set `STRIPE_FAKE_URL`.

## Testing an application

This [Flask](https://flask.palletsprojects.com) application takes a payment, and marks the order as paid when the webhook arrives. It gets its Stripe client from outside, so a test can pass in its own:

```python [shop.py]
import stripe
from flask import Flask, request


def create_app(client, webhook_secret, orders):
    app = Flask(__name__)

    @app.post("/orders/<order>/pay")
    def pay(order):
        try:
            payment = client.v1.payment_intents.create(
                {
                    "amount": orders[order]["total"],
                    "currency": "gbp",
                    "payment_method": request.json["payment_method"],
                    "metadata": {"order": order},
                    "confirm": True,
                    "return_url": f"https://shop.example/orders/{order}",
                },
                {"idempotency_key": f"order-{order}"},
            )
        except stripe.CardError:
            return {"error": "Your card was declined. Try another card."}, 402
        return {"status": payment.status}

    @app.post("/stripe/webhook")
    def webhook():
        try:
            event = client.construct_event(request.data, request.headers["Stripe-Signature"], webhook_secret)
        except stripe.SignatureVerificationError:
            return "", 400
        if event.type == "payment_intent.succeeded":
            orders[event.data.object.metadata["order"]]["status"] = "paid"
        return "", 200

    return app
```

Flask's test client calls the application without a port. So the test takes the event from the fake, signs it, and posts it:

```python [test_shop.py]
import pytest
import stripe

from shop import create_app


@pytest.fixture
def orders():
    return {"1001": {"total": 4500, "status": "new"}}


@pytest.fixture
def web(stripe_fake, orders):
    client = stripe.StripeClient(stripe_fake.key, **stripe_fake.options)
    return create_app(client, "whsec_test", orders).test_client()


def pay(web):
    return web.post("/orders/1001/pay", json={"payment_method": "pm_card_visa"})


def test_a_customer_pays_for_an_order(web, stripe_fake, orders):
    assert pay(web).status_code == 200
    assert stripe_fake.captured("gbp") == 4500

    webhook = stripe_fake.last_event("payment_intent.succeeded").signed_with("whsec_test")
    web.post("/stripe/webhook", data=webhook.payload, headers={"Stripe-Signature": webhook.signature})

    assert orders["1001"]["status"] == "paid"


def test_a_declined_card_leaves_the_order_as_it_was(web, stripe_fake, orders):
    stripe_fake.next_confirmation().declines("insufficient_funds")

    assert pay(web).status_code == 402
    assert orders["1001"]["status"] == "new"


def test_the_order_waits_for_the_bank(web, stripe_fake):
    stripe_fake.next_confirmation().requires_action()

    assert pay(web).json == {"status": "requires_action"}
    assert stripe_fake.times_captured() == 0


def test_a_customer_who_clicks_twice_pays_once(web, stripe_fake):
    pay(web)
    pay(web)

    assert stripe_fake.times_captured() == 1
```

At the end of each test, the fixture fails it when your application called something that the fake does not support, or when an outcome that you planned never happened.

## Sending webhooks to a port

When your application listens on a port during the test, the server can send every webhook by itself:

```python [test_webhooks.py]
import threading

import pytest
import stripe
from werkzeug.serving import make_server

from shop import create_app


@pytest.fixture
def client(stripe_fake):
    return stripe.StripeClient(stripe_fake.key, **stripe_fake.options)


def test_every_webhook_arrives(stripe_fake, client):
    server = make_server("127.0.0.1", 0, create_app(client, "whsec_test", {}))
    threading.Thread(target=server.serve_forever).start()
    stripe_fake.send_webhooks_to(f"http://127.0.0.1:{server.port}/stripe/webhook", "whsec_test")

    client.v1.customers.create({"email": "ada@example.com"})

    assert [webhook.status for webhook in stripe_fake.webhooks()] == [200]
    server.shutdown()
```

`webhooks` waits until your application has answered them all, and `retry_webhooks` sends those that failed again. In an async test, call it as `await asyncio.to_thread(stripe_fake.webhooks)`, so that your application can answer meanwhile.

## Subscriptions and Checkout

Renewals happen when you say so, or when time passes:

```python [test_billing.py]
import pytest
import stripe


@pytest.fixture
def client(stripe_fake):
    return stripe.StripeClient(stripe_fake.key, **stripe_fake.options)


@pytest.fixture
def price(client):
    return client.v1.prices.create({
        "currency": "gbp",
        "unit_amount": 1500,
        "recurring": {"interval": "month"},
        "product_data": {"name": "Video plan"},
    })


@pytest.fixture
def subscription(client, price):
    customer = client.v1.customers.create({
        "payment_method": "pm_card_visa",
        "invoice_settings": {"default_payment_method": "pm_card_visa"},
    })
    return client.v1.subscriptions.create({"customer": customer.id, "items": [{"price": price.id}]})


def test_a_subscription_is_past_due_after_a_renewal_fails(stripe_fake, client, subscription):
    stripe_fake.subscription(subscription.id).renews()
    assert stripe_fake.captured("gbp") == 3000

    stripe_fake.subscription(subscription.id).fails_to_renew("insufficient_funds")
    assert client.v1.subscriptions.retrieve(subscription.id).status == "past_due"


def test_a_year_goes_by(stripe_fake, subscription):
    stripe_fake.time_passes("370 days")

    assert stripe_fake.times_captured() == 13  # the first payment, and twelve renewals


def test_a_customer_pays_on_a_checkout_page(stripe_fake, client, price):
    session = client.v1.checkout.sessions.create({
        "mode": "subscription",
        "line_items": [{"price": price.id, "quantity": 1}],
        "success_url": "https://shop.example/thanks",
    })

    stripe_fake.checkout(session.id).completes()

    assert client.v1.checkout.sessions.retrieve(session.id).payment_status == "paid"
```

## An application with a global key

Many applications set `stripe.api_key` once and call `stripe.Customer.create`. Point the library at the fake for the test:

```python [conftest.py]
import pytest
import stripe


@pytest.fixture(autouse=True)
def global_stripe(stripe_fake, monkeypatch):
    monkeypatch.setattr(stripe, "api_key", stripe_fake.key)
    monkeypatch.setattr(stripe, "api_base", stripe_fake.url)
    monkeypatch.setattr(stripe, "connect_api_base", stripe_fake.url)
    monkeypatch.setattr(stripe, "meter_events_api_base", stripe_fake.url)
    monkeypatch.setattr(stripe, "upload_api_base", stripe_fake.url)
```

## Django and unittest

Without pytest, start the fake yourself, and end it when the test is over:

```python [test_unittest.py]
import unittest

import stripe
from stripe_fake import StripeFake


class PaymentTest(unittest.TestCase):  # or django.test.TestCase
    def setUp(self):
        self.stripe_fake = StripeFake.start()
        self.addCleanup(self.stripe_fake.end)

    def test_nothing_is_charged_yet(self):
        client = stripe.StripeClient(self.stripe_fake.key, **self.stripe_fake.options)
        client.v1.customers.create({"email": "ada@example.com"})

        self.assertEqual(self.stripe_fake.times_captured(), 0)
```

`with StripeFake.start() as stripe_fake:` ends by itself.

## Everything else {#everything-else}

The package has methods of its own for what most tests need. For all others, `call` takes the methods of the [API reference](/reference/api/), each as a list with its name and arguments. PHP's `$stripe->nextRefund()->staysPending()` becomes:

```python
stripe_fake.call(["nextRefund"], ["staysPending"])
```

| Method | What it does |
| --- | --- |
| `next_confirmation()` | `declines(code)`, `requires_action()` or `succeeds_but_loses_response(times)` |
| `browser(payment_intent)` | `completes_authentication()` or `fails_authentication()` |
| `subscription(id)` | `renews()`, `fails_to_renew(code)`, `trial_ends()`, `days_pass(days)` or `ends()` |
| `checkout(session)` | `completes(card)`, `declines(code)` or `expires()` |
| `time_passes("32 days")` | Lets time go by, with everything that is due in it. |
| `captured(currency)`, `times_captured()` | The money taken so far, and how many times. |
| `refunded(currency)`, `times_refunded()` | The same for refunds. |
| `last_event(type).signed_with(secret)` | The `payload` and `signature` of a webhook. |
| `send_webhooks_to(url, secret)`, `webhooks()`, `retry_webhooks()` | Webhooks that the server sends. |

## GitHub Actions

The tests start the server themselves, so only the command has to be installed:

```yaml
- run: npm ci
- run: pip install -r requirements-dev.txt
- run: pytest
```
