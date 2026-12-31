// Package stripefake gives each test a Stripe of its own, without a network or a Stripe account.
//
// It starts the stripe-fake command, so install that as well:
//
//	npm install --save-dev stripe-fake
//
// It looks for the command in node_modules/.bin and vendor/bin, from the folder of your package upwards, and then in
// the PATH. To use a server that runs already, set STRIPE_FAKE_URL.
//
// This is experimental, so names can still change.
package stripefake

import (
	"bytes"
	"crypto/rand"
	"encoding/hex"
	"encoding/json"
	"fmt"
	"net/http"
	"strings"
	"testing"
)

// Fake is a Stripe of its own for one test.
//
// Its methods end the test when the fake refuses what they ask for. As with [testing.T.FailNow], call them from the
// goroutine that runs the test.
type Fake struct {
	// URL takes the place of https://api.stripe.com.
	URL string
	// Key is the secret key for your application.
	Key string

	t testing.TB
}

// Step is a method of the PHP class and its arguments. See [Fake.Call].
type Step = []any

// Start makes a new and empty Stripe for a test. The first one also starts the server.
//
// When the test is over, it fails if your application called something that the fake does not support, or if an
// outcome that you planned never happened.
func Start(t testing.TB) *Fake {
	t.Helper()
	url, err := address()
	if err != nil {
		t.Fatalf("stripe-fake: %v", err)
	}
	random := make([]byte, 16)
	if _, err := rand.Read(random); err != nil {
		t.Fatal(err)
	}
	fake := &Fake{URL: url, Key: "sk_test_" + hex.EncodeToString(random), t: t}
	t.Cleanup(func() {
		t.Helper()
		var answer struct{ Problems []string }
		err := fake.send("DELETE", "/_fake", nil, &answer)
		if t.Failed() {
			return // What it planned may well not have happened.
		}
		if err != nil {
			t.Error(err)
		}
		if len(answer.Problems) > 0 {
			t.Errorf("stripe-fake: %s", strings.Join(answer.Problems, "\n"))
		}
	})
	return fake
}

// Call calls any method of the PHP class, for what has no method here, and returns its result as JSON.
//
// $stripe->subscription($id)->retries() is Call(Step{"subscription", id}, Step{"retries"}). All methods:
// https://jonobuilds.github.io/stripe-fake/reference/api/
func (f *Fake) Call(steps ...Step) json.RawMessage {
	f.t.Helper()
	var answer struct{ Result json.RawMessage }
	f.ask("POST", "/_fake", steps, &answer)
	return answer.Result
}

// NextConfirmation chooses how the next payment ends, whichever card is used.
func (f *Fake) NextConfirmation() NextConfirmation {
	return NextConfirmation{part{f, Step{"nextConfirmation"}}}
}

// Browser does what a customer does when their bank asks them to approve a payment.
func (f *Fake) Browser(paymentIntent string) Browser {
	return Browser{part{f, Step{"browser", paymentIntent}}}
}

// Subscription lets time pass for a subscription.
func (f *Fake) Subscription(id string) Subscription {
	return Subscription{part{f, Step{"subscription", id}}}
}

// Checkout does what a customer does on the page of a Checkout session.
func (f *Fake) Checkout(session string) Checkout {
	return Checkout{part{f, Step{"checkout", session}}}
}

// LastEvent is the last event of a type, such as invoice.payment_failed, to send to your application.
func (f *Fake) LastEvent(kind string) Event {
	return Event{part{f, Step{"lastEvent", kind}}}
}

// TimePasses lets time go by, such as "32 days", with everything that is due in it.
func (f *Fake) TimePasses(time string) {
	f.t.Helper()
	f.Call(Step{"timePasses", time})
}

// Captured is everything that was taken in one currency, in its smallest unit.
func (f *Fake) Captured(currency string) int64 {
	f.t.Helper()
	return f.number(Step{"captured", currency})
}

// TimesCaptured is how many times money was taken.
func (f *Fake) TimesCaptured() int64 {
	f.t.Helper()
	return f.number(Step{"timesCaptured"})
}

// Refunded is everything that was refunded in one currency, in its smallest unit.
func (f *Fake) Refunded(currency string) int64 {
	f.t.Helper()
	return f.number(Step{"refunded", currency})
}

// TimesRefunded is how many refunds succeeded.
func (f *Fake) TimesRefunded() int64 {
	f.t.Helper()
	return f.number(Step{"timesRefunded"})
}

// SendWebhooksTo sends every event from now on to an address of your application, such as that of an
// [net/http/httptest.Server], signed with the secret that it checks with.
func (f *Fake) SendWebhooksTo(url, secret string) {
	f.t.Helper()
	f.ask("POST", "/_fake/webhooks", map[string]string{"url": url, "secret": secret}, nil)
}

// Webhooks waits until your application has answered every webhook, and tells how each went.
func (f *Fake) Webhooks() []Delivery {
	f.t.Helper()
	return f.deliveries("GET", "/_fake/webhooks")
}

// RetryWebhooks sends every webhook that failed once more, as Stripe does some hours later, and waits as
// [Fake.Webhooks] does.
func (f *Fake) RetryWebhooks() []Delivery {
	f.t.Helper()
	return f.deliveries("POST", "/_fake/webhooks/retry")
}

func (f *Fake) deliveries(method, path string) []Delivery {
	f.t.Helper()
	var answer struct{ Webhooks []Delivery }
	f.ask(method, path, nil, &answer)
	return answer.Webhooks
}

func (f *Fake) number(step Step) int64 {
	f.t.Helper()
	var number int64
	if err := json.Unmarshal(f.Call(step), &number); err != nil {
		f.t.Fatalf("stripe-fake: %v", err)
	}
	return number
}

func (f *Fake) ask(method, path string, body, answer any) {
	f.t.Helper()
	if err := f.send(method, path, body, answer); err != nil {
		f.t.Fatal(err)
	}
}

func (f *Fake) send(method, path string, body, answer any) error {
	sent := []byte{}
	if body != nil {
		var err error
		if sent, err = json.Marshal(body); err != nil {
			return fmt.Errorf("stripe-fake: %w", err)
		}
	}
	request, err := http.NewRequest(method, f.URL+path, bytes.NewReader(sent))
	if err != nil {
		return fmt.Errorf("stripe-fake: %w", err)
	}
	request.Header.Set("Authorization", "Bearer "+f.Key)
	request.Header.Set("Content-Type", "application/json")
	response, err := client.Do(request)
	if err != nil {
		return fmt.Errorf("stripe-fake did not answer: %w", err)
	}
	defer response.Body.Close()

	var whole json.RawMessage
	if err := json.NewDecoder(response.Body).Decode(&whole); err != nil {
		return fmt.Errorf("stripe-fake did not answer %s %s with JSON: %w", method, path, err)
	}
	var refusal struct{ Error *struct{ Message string } }
	if err := json.Unmarshal(whole, &refusal); err == nil && refusal.Error != nil {
		return fmt.Errorf("stripe-fake: %s", refusal.Error.Message)
	}
	if answer == nil {
		return nil
	}
	return json.Unmarshal(whole, answer)
}

// client is not the default one, which a test may have changed. The server is on this computer or near it, so a proxy
// has no part in this.
var client = &http.Client{Transport: &http.Transport{}}

// part is something of the fake that the first step of a call gives.
type part struct {
	fake  *Fake
	first Step
}

func (p part) call(step ...any) json.RawMessage {
	p.fake.t.Helper()
	return p.fake.Call(p.first, step)
}

// given has the first of the arguments that somebody may leave out.
func given[T any](values []T) []any {
	if len(values) == 0 {
		return nil
	}
	return []any{values[0]}
}

// NextConfirmation is how the next payment ends. See [Fake.NextConfirmation].
type NextConfirmation struct{ part }

// Declines makes the bank refuse the card, with one of Stripe's decline codes: https://docs.stripe.com/declines/codes
func (n NextConfirmation) Declines(declineCode string) {
	n.fake.t.Helper()
	n.call("declines", declineCode)
}

// RequiresAction makes the customer authenticate first.
func (n NextConfirmation) RequiresAction() {
	n.fake.t.Helper()
	n.call("requiresAction")
}

// SucceedsButLosesResponse lets Stripe take the money, but the answer never reaches your application.
//
// times is how many answers get lost, and 1 when you leave it out. stripe-go tries again as often as its
// MaxNetworkRetries says, and then gets the saved answer. With its 2 retries, 3 loses them all.
func (n NextConfirmation) SucceedsButLosesResponse(times ...int) {
	n.fake.t.Helper()
	n.call(append([]any{"succeedsButLosesResponse"}, given(times)...)...)
}

// Browser is the customer, whose bank asks them to approve a payment. See [Fake.Browser].
type Browser struct{ part }

// CompletesAuthentication approves the payment.
func (b Browser) CompletesAuthentication() {
	b.fake.t.Helper()
	b.call("completesAuthentication")
}

// FailsAuthentication does not get past the bank.
func (b Browser) FailsAuthentication() {
	b.fake.t.Helper()
	b.call("failsAuthentication")
}

// Subscription is the time of a subscription. See [Fake.Subscription].
type Subscription struct{ part }

// Renews begins the next period, which is paid.
func (s Subscription) Renews() {
	s.fake.t.Helper()
	s.call("renews")
}

// FailsToRenew begins the next period, and the bank refuses the card.
func (s Subscription) FailsToRenew(declineCode string) {
	s.fake.t.Helper()
	s.call("failsToRenew", declineCode)
}

// TrialEnds ends the free trial, and the first period is paid.
func (s Subscription) TrialEnds() {
	s.fake.t.Helper()
	s.call("trialEnds")
}

// DaysPass lets days go by within the period.
func (s Subscription) DaysPass(days int) {
	s.fake.t.Helper()
	s.call("daysPass", days)
}

// Ends ends the period of a cancelled subscription.
func (s Subscription) Ends() {
	s.fake.t.Helper()
	s.call("ends")
}

// Checkout is the page of a Checkout session. See [Fake.Checkout].
type Checkout struct{ part }

// Completes pays with a Visa card, or with another test card such as pm_card_mastercard.
func (c Checkout) Completes(card ...string) {
	c.fake.t.Helper()
	c.call(append([]any{"completes"}, given(card)...)...)
}

// Declines makes the bank refuse the customer's card.
func (c Checkout) Declines(declineCode string) {
	c.fake.t.Helper()
	c.call("declines", declineCode)
}

// Expires ends the session of a customer who never pays.
func (c Checkout) Expires() {
	c.fake.t.Helper()
	c.call("expires")
}

// Event is an event for your application. See [Fake.LastEvent].
type Event struct{ part }

// SignedWith signs it as Stripe does, with the signing secret that your application checks with.
func (e Event) SignedWith(secret string) SignedWebhook {
	e.fake.t.Helper()
	var webhook SignedWebhook
	if err := json.Unmarshal(e.call("signedWith", secret), &webhook); err != nil {
		e.fake.t.Fatalf("stripe-fake: %v", err)
	}
	return webhook
}

// SignedWebhook is a webhook request, ready to send to your application.
type SignedWebhook struct {
	// Payload is the body. Any change to it breaks the signature.
	Payload string
	// Signature is the Stripe-Signature header.
	Signature string
}

// Delivery is how a webhook reached your application. See [Fake.Webhooks].
type Delivery struct {
	// Event is the ID of its event.
	Event string
	// Type is the type of its event, such as invoice.paid.
	Type string
	// Endpoint is the ID of the endpoint that your application registered, or empty for an address from SendWebhooksTo.
	Endpoint string
	// URL is where it went.
	URL string
	// Delivered says whether your application answered with a 2xx status.
	Delivered bool
	// Status is what your application answered with, or 0 without an answer.
	Status int
	// Error is why there was no answer.
	Error string
	// Attempts is how many times it was sent.
	Attempts int
}
