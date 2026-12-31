// Package tests uses stripefake as an application would. It is a module of its own, so that stripefake needs no version of stripe-go.
package tests

import (
	"context"
	"errors"
	"fmt"
	"io"
	"net/http"
	"net/http/httptest"
	"os"
	"os/exec"
	"strings"
	"testing"

	"github.com/jonobuilds/stripe-fake/go/stripefake"
	"github.com/stripe/stripe-go/v87"
	"github.com/stripe/stripe-go/v87/webhook"
)

var ctx = context.Background()

func client(fake *stripefake.Fake) *stripe.Client {
	return stripe.NewClient(fake.Key, stripe.WithBackends(stripe.NewBackendsWithConfig(&stripe.BackendConfig{
		URL:               stripe.String(fake.URL),
		MaxNetworkRetries: stripe.Int64(0),
	})))
}

func pay(fake *stripefake.Fake) (*stripe.PaymentIntent, error) {
	return client(fake).V1PaymentIntents.Create(ctx, &stripe.PaymentIntentCreateParams{
		Amount:        stripe.Int64(1000),
		Currency:      stripe.String("gbp"),
		PaymentMethod: stripe.String("pm_card_visa"),
		Confirm:       stripe.Bool(true),
		ReturnURL:     stripe.String("https://example.com/return"),
	})
}

func must[T any](value T, err error) func(testing.TB) T {
	return func(t testing.TB) T {
		t.Helper()
		if err != nil {
			t.Fatal(err)
		}
		return value
	}
}

func equal[T comparable](t testing.TB, got, want T) {
	t.Helper()
	if got != want {
		t.Errorf("got %v, want %v", got, want)
	}
}

func monthly(t testing.TB, fake *stripefake.Fake) *string {
	return &must(client(fake).V1Prices.Create(ctx, &stripe.PriceCreateParams{
		Currency:    stripe.String("gbp"),
		UnitAmount:  stripe.Int64(1500),
		Recurring:   &stripe.PriceCreateRecurringParams{Interval: stripe.String("month")},
		ProductData: &stripe.PriceCreateProductDataParams{Name: stripe.String("Tea")},
	}))(t).ID
}

func subscribe(t testing.TB, fake *stripefake.Fake, params stripe.SubscriptionCreateParams) string {
	customer := must(client(fake).V1Customers.Create(ctx, &stripe.CustomerCreateParams{
		PaymentMethod:   stripe.String("pm_card_visa"),
		InvoiceSettings: &stripe.CustomerCreateInvoiceSettingsParams{DefaultPaymentMethod: stripe.String("pm_card_visa")},
	}))(t)
	params.Customer = &customer.ID
	params.Items = []*stripe.SubscriptionCreateItemParams{{Price: monthly(t, fake)}}
	return must(client(fake).V1Subscriptions.Create(ctx, &params))(t).ID
}

func TestTakesAndRefundsAPaymentAndSignsItsEvent(t *testing.T) {
	t.Parallel()
	fake := stripefake.Start(t)
	payment := must(pay(fake))(t)
	must(client(fake).V1Refunds.Create(ctx, &stripe.RefundCreateParams{PaymentIntent: &payment.ID, Amount: stripe.Int64(400)}))(t)

	equal(t, fake.Captured("gbp"), 1000)
	equal(t, fake.TimesCaptured(), 1)
	equal(t, fake.Refunded("gbp"), 400)
	equal(t, fake.TimesRefunded(), 1)

	signed := fake.LastEvent("payment_intent.succeeded").SignedWith("whsec_other")
	event := must(webhook.ConstructEvent([]byte(signed.Payload), signed.Signature, "whsec_other"))(t)
	equal(t, event.Type, stripe.EventTypePaymentIntentSucceeded)
}

func TestEveryTestHasAStripeOfItsOwn(t *testing.T) {
	t.Parallel()
	one, other := stripefake.Start(t), stripefake.Start(t)
	must(pay(one))(t)

	equal(t, one.TimesCaptured(), 1)
	equal(t, other.TimesCaptured(), 0)
}

func TestPlansHowAPaymentEnds(t *testing.T) {
	t.Parallel()
	fake := stripefake.Start(t)
	fake.NextConfirmation().Declines("insufficient_funds")
	_, err := pay(fake)
	var refusal *stripe.Error
	if !errors.As(err, &refusal) || refusal.DeclineCode != stripe.DeclineCodeInsufficientFunds {
		t.Errorf("expected a declined card, got %v", err)
	}

	for want, does := range map[stripe.PaymentIntentStatus]func(stripefake.Browser){
		stripe.PaymentIntentStatusSucceeded:             stripefake.Browser.CompletesAuthentication,
		stripe.PaymentIntentStatusRequiresPaymentMethod: stripefake.Browser.FailsAuthentication,
	} {
		fake.NextConfirmation().RequiresAction()
		payment := must(pay(fake))(t)
		equal(t, payment.Status, stripe.PaymentIntentStatusRequiresAction)
		does(fake.Browser(payment.ID))
		equal(t, must(client(fake).V1PaymentIntents.Retrieve(ctx, payment.ID, nil))(t).Status, want)
	}

	fake.NextConfirmation().SucceedsButLosesResponse()
	if _, err := pay(fake); err == nil {
		t.Error("expected the answer to get lost")
	}
	equal(t, fake.TimesCaptured(), 2)

	fake.NextConfirmation().SucceedsButLosesResponse(2)
	for range 2 {
		if _, err := pay(fake); err == nil {
			t.Error("expected the answer to get lost")
		}
	}
	equal(t, fake.TimesCaptured(), 4)
}

func TestTimePassesForASubscription(t *testing.T) {
	t.Parallel()
	fake := stripefake.Start(t)
	id := subscribe(t, fake, stripe.SubscriptionCreateParams{TrialPeriodDays: stripe.Int64(14)})
	subscription := fake.Subscription(id)
	subscription.DaysPass(3)
	subscription.TrialEnds()
	subscription.Renews()
	equal(t, fake.Captured("gbp"), 3000)
	fake.TimePasses("32 days")
	equal(t, fake.Captured("gbp"), 4500)

	subscription.FailsToRenew("insufficient_funds")
	equal(t, must(client(fake).V1Subscriptions.Retrieve(ctx, id, nil))(t).Status, stripe.SubscriptionStatusPastDue)

	cancelled := subscribe(t, fake, stripe.SubscriptionCreateParams{CancelAtPeriodEnd: stripe.Bool(true)})
	fake.Subscription(cancelled).Ends()
	equal(t, must(client(fake).V1Subscriptions.Retrieve(ctx, cancelled, nil))(t).Status, stripe.SubscriptionStatusCanceled)
}

func TestACustomerUsesCheckout(t *testing.T) {
	t.Parallel()
	fake := stripefake.Start(t)
	open := func() string {
		return must(client(fake).V1CheckoutSessions.Create(ctx, &stripe.CheckoutSessionCreateParams{
			Mode:       stripe.String("subscription"),
			LineItems:  []*stripe.CheckoutSessionCreateLineItemParams{{Price: monthly(t, fake), Quantity: stripe.Int64(1)}},
			SuccessURL: stripe.String("https://example.com/thanks"),
		}))(t).ID
	}
	paid, left := open(), open()
	fake.Checkout(paid).Declines("insufficient_funds")
	fake.Checkout(paid).Completes("pm_card_mastercard")
	fake.Checkout(left).Expires()

	equal(t, must(client(fake).V1CheckoutSessions.Retrieve(ctx, paid, nil))(t).PaymentStatus, stripe.CheckoutSessionPaymentStatusPaid)
	equal(t, must(client(fake).V1CheckoutSessions.Retrieve(ctx, left, nil))(t).Status, stripe.CheckoutSessionStatusExpired)
}

func TestWebhooksReachAnApplicationAndAreSentAgain(t *testing.T) {
	t.Parallel()
	attempts := 0
	application := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		body, _ := io.ReadAll(r.Body)
		if _, err := webhook.ConstructEvent(body, r.Header.Get("Stripe-Signature"), "whsec_test"); err != nil {
			t.Error(err)
		}
		if attempts++; attempts == 1 {
			w.WriteHeader(http.StatusInternalServerError)
		}
	}))
	defer application.Close()

	fake := stripefake.Start(t)
	fake.SendWebhooksTo(application.URL, "whsec_test")
	must(client(fake).V1Customers.Create(ctx, &stripe.CustomerCreateParams{Email: stripe.String("ada@example.com")}))(t)

	failed := fake.Webhooks()
	equal(t, len(failed), 1)
	equal(t, fmt.Sprint(failed[0].Type, failed[0].Status, failed[0].Delivered), "customer.created500 false")
	again := fake.RetryWebhooks()
	equal(t, fmt.Sprint(again[0].Status, again[0].Delivered, again[0].Attempts), "200 true 2")
}

// These run once more on their own, because a test that fails cannot be part of a run that passes.
func TestFailsTheTest(t *testing.T) {
	if name := os.Getenv("FAILING"); name != "" {
		fake := stripefake.Start(t)
		switch name {
		case "requiresAction() was never used":
			fake.NextConfirmation().RequiresAction()
		case "no public method":
			fake.Call(stripefake.Step{"noSuchMethod"})
		}
		return
	}
	for _, message := range []string{"requiresAction() was never used", "no public method", "npm install --save-dev stripe-fake"} {
		run := exec.Command(os.Args[0], "-test.run=^TestFailsTheTest$")
		run.Env = append(os.Environ(), "FAILING="+message)
		if strings.HasPrefix(message, "npm") {
			run.Dir = t.TempDir()
			run.Env = append(run.Env, "PATH=", "STRIPE_FAKE_URL=")
		}
		said, err := run.CombinedOutput()
		if err == nil || !strings.Contains(string(said), message) {
			t.Errorf("expected a failure with %q, got %v: %s", message, err, said)
		}
	}
}
