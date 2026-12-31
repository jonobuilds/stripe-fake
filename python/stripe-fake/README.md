# stripe-fake for Python

A Stripe that remembers, for the tests of Python applications: customers, payments, subscriptions, invoices and webhooks, without a network or a Stripe account.

**Experimental.** Names can still change.

```shell
npm install --save-dev stripe-fake   # or: composer require --dev jonobuilds/stripe-fake
pip install stripe-fake
```

pytest finds the fixture `stripe_fake` by itself:

```python
import stripe


def test_a_declined_card(stripe_fake):
    client = stripe.StripeClient(stripe_fake.key, **stripe_fake.options)  # Give this to your application.

    stripe_fake.next_confirmation().declines("insufficient_funds")
    # Let your application take a payment...

    assert stripe_fake.captured("gbp") == 0
```

With another test framework, use `with StripeFake.start() as stripe_fake:`, or call `stripe_fake.end()` when the test is over.

The first fake in a process starts the `stripe-fake` command. It looks in `node_modules/.bin` and `vendor/bin`, from the current folder upwards, and then in your `PATH`. To use a server that runs already, set `STRIPE_FAKE_URL`.

Every fake has a key and a Stripe of its own, so tests can run side by side, also with pytest-xdist. At the end, the test fails if your application called something that the fake does not support, or if an outcome that you planned never happened.

The [documentation](https://jonobuilds.github.io/stripe-fake/guide/python) shows webhooks, subscriptions, Checkout and Django.
