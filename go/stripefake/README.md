# stripe-fake for Go

A Stripe that remembers, for the tests of Go applications: customers, payments, subscriptions, invoices and webhooks, without a network or a Stripe account.

**Experimental.** Names can still change.

```shell
npm install --save-dev stripe-fake   # or: composer require --dev jonobuilds/stripe-fake
go get github.com/jonobuilds/stripe-fake/go/stripefake
```

```go
func TestDeclinedCard(t *testing.T) {
	fake := stripefake.Start(t)
	// Give this to your application.
	client := stripe.NewClient(fake.Key, stripe.WithBackends(stripe.NewBackendsWithConfig(
		&stripe.BackendConfig{URL: stripe.String(fake.URL)},
	)))

	fake.NextConfirmation().Declines("insufficient_funds")
	// Let your application take a payment...

	if got := fake.Captured("gbp"); got != 0 {
		t.Errorf("captured %d", got)
	}
}
```

The first fake in a program of tests starts the `stripe-fake` command. It looks in `node_modules/.bin` and `vendor/bin`, from the folder of your package upwards, and then in your `PATH`. To use a server that runs already, set `STRIPE_FAKE_URL`.

Every fake has a key and a Stripe of its own, so tests can use `t.Parallel()`. When the test is over, it fails if your application called something that the fake does not support, or if an outcome that you planned never happened.

The [documentation](https://jonobuilds.github.io/stripe-fake/guide/go) shows webhooks, subscriptions and Checkout.
