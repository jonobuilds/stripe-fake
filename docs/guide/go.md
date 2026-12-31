---
description: Test Stripe code in Go with the stripefake package, from an HTTP handler with webhooks to renewals and Checkout.
---

# Go <Badge type="info" text="Since 0.16.0" />

## Introduction

The Go package `stripefake` gives each of your tests a Stripe of its own. It starts the [local server](/guide/local-server), makes up a key, and checks for problems at the end of the test. Your application keeps using [stripe-go](https://github.com/stripe/stripe-go). You need no Stripe account and no real key:

```go
func TestPayment(t *testing.T) {
	fake := stripefake.Start(t)

	// Give your application fake.URL and fake.Key, then let it take a payment...

	if got := fake.Captured("gbp"); got != 1000 {
		t.Errorf("captured %d", got)
	}
}
```

::: warning Experimental
Names can still change in any release.
:::

## Installation

The package uses the `stripe-fake` command from npm, or the one from Composer, so install that as well:

```bash
npm install --save-dev stripe-fake
go get github.com/jonobuilds/stripe-fake/go/stripefake
```

It has no other dependencies, and works with any version of stripe-go. It looks for the command in `node_modules/.bin` and `vendor/bin`, from the folder of your package upwards, and then in your `PATH`. To use a server that runs already, set `STRIPE_FAKE_URL`.

## Testing an application

This application takes a payment, and marks the order as paid when the webhook arrives. It gets its Stripe client from outside, so a test can pass in its own:

```go [shop.go]
package shop

import (
	"errors"
	"io"
	"net/http"
	"sync/atomic"

	"github.com/stripe/stripe-go/v87"
	"github.com/stripe/stripe-go/v87/webhook"
)

type Shop struct {
	Stripe        *stripe.Client
	WebhookSecret string
	IsPaid        atomic.Bool
}

func (s *Shop) Handler() http.Handler {
	mux := http.NewServeMux()
	mux.HandleFunc("POST /order/pay", s.pay)
	mux.HandleFunc("POST /stripe/webhook", s.webhook)
	return mux
}

func (s *Shop) pay(w http.ResponseWriter, r *http.Request) {
	params := &stripe.PaymentIntentCreateParams{
		Amount:        stripe.Int64(4500),
		Currency:      stripe.String("gbp"),
		PaymentMethod: stripe.String("pm_card_visa"),
		Confirm:       stripe.Bool(true),
		ReturnURL:     stripe.String("https://shop.example/orders/1001"),
	}
	params.SetIdempotencyKey("order-1001")
	_, err := s.Stripe.V1PaymentIntents.Create(r.Context(), params)

	var refusal *stripe.Error
	if errors.As(err, &refusal) && refusal.Type == stripe.ErrorTypeCard {
		http.Error(w, "Your card was declined. Try another card.", http.StatusPaymentRequired)
	} else if err != nil {
		http.Error(w, "Something went wrong.", http.StatusInternalServerError)
	}
}

func (s *Shop) webhook(w http.ResponseWriter, r *http.Request) {
	body, err := io.ReadAll(r.Body)
	if err != nil {
		w.WriteHeader(http.StatusBadRequest)
		return
	}
	event, err := webhook.ConstructEvent(body, r.Header.Get("Stripe-Signature"), s.WebhookSecret)
	if err != nil {
		w.WriteHeader(http.StatusBadRequest)
		return
	}
	if event.Type == stripe.EventTypePaymentIntentSucceeded {
		s.IsPaid.Store(true)
	}
}
```

The tests start it with `httptest`. The server sends it real, signed webhooks:

```go [shop_test.go]
package shop

import (
	"net/http"
	"net/http/httptest"
	"testing"

	"github.com/jonobuilds/stripe-fake/go/stripefake"
	"github.com/stripe/stripe-go/v87"
)

// client sends stripe-go to the fake.
func client(fake *stripefake.Fake) *stripe.Client {
	return stripe.NewClient(fake.Key, stripe.WithBackends(stripe.NewBackendsWithConfig(
		&stripe.BackendConfig{URL: stripe.String(fake.URL)},
	)))
}

// open starts the shop, and lets Stripe send its webhooks there.
func open(t *testing.T) (*stripefake.Fake, *Shop, string) {
	fake := stripefake.Start(t)
	shop := &Shop{Stripe: client(fake), WebhookSecret: "whsec_test"}
	server := httptest.NewServer(shop.Handler())
	t.Cleanup(server.Close)
	fake.SendWebhooksTo(server.URL+"/stripe/webhook", "whsec_test")
	return fake, shop, server.URL
}

func pay(t *testing.T, url string) int {
	t.Helper()
	response, err := http.Post(url+"/order/pay", "", nil)
	if err != nil {
		t.Fatal(err)
	}
	response.Body.Close()
	return response.StatusCode
}

func TestACustomerPaysForAnOrder(t *testing.T) {
	t.Parallel()
	fake, shop, url := open(t)

	if status := pay(t, url); status != http.StatusOK {
		t.Errorf("status %d", status)
	}
	if got := fake.Captured("gbp"); got != 4500 {
		t.Errorf("captured %d", got)
	}

	fake.Webhooks() // Wait until the application has handled them.
	if !shop.IsPaid.Load() {
		t.Error("the order is not paid")
	}
}

func TestADeclinedCardLeavesTheOrderUnpaid(t *testing.T) {
	t.Parallel()
	fake, shop, url := open(t)
	fake.NextConfirmation().Declines("insufficient_funds")

	if status := pay(t, url); status != http.StatusPaymentRequired {
		t.Errorf("status %d", status)
	}

	fake.Webhooks()
	if shop.IsPaid.Load() {
		t.Error("the order is paid")
	}
}

func TestACustomerWhoClicksTwicePaysOnce(t *testing.T) {
	t.Parallel()
	fake, _, url := open(t)

	pay(t, url)
	pay(t, url)

	if times := fake.TimesCaptured(); times != 1 {
		t.Errorf("captured %d times", times)
	}
}
```

When a test is over, it fails if your application called something that the fake does not support, or if an outcome that you planned never happened. `RetryWebhooks` sends the webhooks that failed again.

A test that calls your handler directly can take an event and sign it itself:

```go
signed := fake.LastEvent("payment_intent.succeeded").SignedWith("whsec_test")
request := httptest.NewRequest("POST", "/stripe/webhook", strings.NewReader(signed.Payload))
request.Header.Set("Stripe-Signature", signed.Signature)
```

## Subscriptions and Checkout

Renewals happen when you say so, or when time passes:

```go [billing_test.go]
package shop

import (
	"context"
	"testing"

	"github.com/jonobuilds/stripe-fake/go/stripefake"
	"github.com/stripe/stripe-go/v87"
)

func monthlyPrice(t *testing.T, client *stripe.Client) string {
	t.Helper()
	price, err := client.V1Prices.Create(context.Background(), &stripe.PriceCreateParams{
		Currency:    stripe.String("gbp"),
		UnitAmount:  stripe.Int64(1500),
		Recurring:   &stripe.PriceCreateRecurringParams{Interval: stripe.String("month")},
		ProductData: &stripe.PriceCreateProductDataParams{Name: stripe.String("Video plan")},
	})
	if err != nil {
		t.Fatal(err)
	}
	return price.ID
}

func TestASubscriptionIsPastDueAfterARenewalFails(t *testing.T) {
	fake := stripefake.Start(t)
	client := client(fake)
	customer, err := client.V1Customers.Create(context.Background(), &stripe.CustomerCreateParams{
		PaymentMethod:   stripe.String("pm_card_visa"),
		InvoiceSettings: &stripe.CustomerCreateInvoiceSettingsParams{DefaultPaymentMethod: stripe.String("pm_card_visa")},
	})
	if err != nil {
		t.Fatal(err)
	}
	subscription, err := client.V1Subscriptions.Create(context.Background(), &stripe.SubscriptionCreateParams{
		Customer: stripe.String(customer.ID),
		Items:    []*stripe.SubscriptionCreateItemParams{{Price: stripe.String(monthlyPrice(t, client))}},
	})
	if err != nil {
		t.Fatal(err)
	}

	fake.TimePasses("32 days")
	if got := fake.Captured("gbp"); got != 3000 {
		t.Errorf("captured %d", got)
	}

	fake.Subscription(subscription.ID).FailsToRenew("insufficient_funds")
	now, err := client.V1Subscriptions.Retrieve(context.Background(), subscription.ID, nil)
	if err != nil || now.Status != stripe.SubscriptionStatusPastDue {
		t.Errorf("%v, %v", now.Status, err)
	}
}

func TestACustomerPaysOnACheckoutPage(t *testing.T) {
	fake := stripefake.Start(t)
	client := client(fake)
	session, err := client.V1CheckoutSessions.Create(context.Background(), &stripe.CheckoutSessionCreateParams{
		Mode: stripe.String("subscription"),
		LineItems: []*stripe.CheckoutSessionCreateLineItemParams{
			{Price: stripe.String(monthlyPrice(t, client)), Quantity: stripe.Int64(1)},
		},
		SuccessURL: stripe.String("https://shop.example/thanks"),
	})
	if err != nil {
		t.Fatal(err)
	}

	fake.Checkout(session.ID).Completes()

	if got := fake.Captured("gbp"); got != 1500 {
		t.Errorf("captured %d", got)
	}
}
```

## Everything else {#everything-else}

The package has methods of its own for what most tests need. For all others, `Call` takes the methods of the [API reference](/reference/api/), each as a `Step` with its name and arguments, and returns the result as JSON. PHP's `$stripe->nextRefund()->staysPending()` becomes:

```go
fake.Call(stripefake.Step{"nextRefund"}, stripefake.Step{"staysPending"})
```

| Method | What it does |
| --- | --- |
| `NextConfirmation()` | `Declines(code)`, `RequiresAction()` or `SucceedsButLosesResponse(times)` |
| `Browser(paymentIntent)` | `CompletesAuthentication()` or `FailsAuthentication()` |
| `Subscription(id)` | `Renews()`, `FailsToRenew(code)`, `TrialEnds()`, `DaysPass(days)` or `Ends()` |
| `Checkout(session)` | `Completes(card)`, `Declines(code)` or `Expires()` |
| `TimePasses("32 days")` | Lets time go by, with everything that is due in it. |
| `Captured(currency)`, `TimesCaptured()` | The money taken so far, and how many times. |
| `Refunded(currency)`, `TimesRefunded()` | The same for refunds. |
| `LastEvent(type).SignedWith(secret)` | The `Payload` and `Signature` of a webhook. |
| `SendWebhooksTo(url, secret)`, `Webhooks()`, `RetryWebhooks()` | Webhooks that the server sends. |

## GitHub Actions

The tests start the server themselves, so only the command has to be installed:

```yaml
- run: npm ci
- run: go test ./...
```
