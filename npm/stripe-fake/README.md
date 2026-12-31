# stripe-fake

A local server that behaves like Stripe, for tests in any language. It keeps track of customers, payments, subscriptions and invoices, and needs no network and no Stripe account.

**Experimental.** The commands and the `/_fake` address can still change.

```shell
npx stripe-fake
```

Point your Stripe library at `http://127.0.0.1:12111` and give it any test key. Every key has a Stripe of its own, so tests can run side by side.

To send every webhook to your application, signed with `whsec_test`, give its address:

```shell
npx stripe-fake --forward-to=http://localhost:3000/stripe/webhook
```

To use the price IDs that your application has already, copy your products and prices from a Stripe sandbox, whose secret key is in `STRIPE_SECRET_KEY`, and start the server with the file:

```shell
npx stripe-fake copy-catalogue stripe-catalogue.json
npx stripe-fake --catalogue=stripe-catalogue.json
```

Checkout, the customer portal and invoices are pages that open in your browser: follow the `url` in the answer, and pay with a Stripe test card. For card forms in your own application, the server has [a stand-in for Stripe.js](https://jonobuilds.github.io/stripe-fake/guide/card-forms).

It runs on Linux, macOS and Windows, and has everything it needs inside. The [documentation](https://jonobuilds.github.io/stripe-fake/guide/local-server) explains how to plan a declined card, renew a subscription and receive webhooks.
