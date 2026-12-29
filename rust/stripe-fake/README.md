# stripe-fake for Rust

A Stripe that remembers, for the tests of Rust applications: customers, payments, subscriptions, invoices and webhooks, without a network or a Stripe account.

**Experimental.** Names can still change.

```shell
npm install --save-dev stripe-fake   # or: composer require --dev jonobuilds/stripe-fake
cargo add --dev stripe-fake
```

```rust,ignore
let stripe = StripeFake::start();
// Give your application stripe.url() and stripe.key(), in place of Stripe's address and your key.

stripe.subscription(&id).fails_to_renew("insufficient_funds");
let webhook = stripe.last_event("customer.subscription.updated").signed_with("whsec_test");
// Post webhook.payload to your application, with webhook.signature as its Stripe-Signature header.
// Or let the server send every webhook: stripe.send_webhooks_to("http://127.0.0.1:3000/stripe/webhook", "whsec_test").

assert_eq!(stripe.captured("gbp"), 1000);
```

`StripeFake::start()` starts the `stripe-fake` command once for all tests of a program. It looks in `node_modules/.bin` and `vendor/bin`, from your package's folder upwards, and then in your `PATH`. To use a server that runs already, set `STRIPE_FAKE_URL`.

Every `StripeFake` has a key and a Stripe of its own, so tests can run side by side. When it goes out of scope, the test fails if your application called something that the fake does not support, or if an outcome that you planned never happened.
