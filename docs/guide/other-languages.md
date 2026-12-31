---
description: Test Stripe code in Go, Rust, JavaScript, Python, Ruby and other languages, with stripe-fake as a local server.
---

# Other languages

## Introduction

stripe-fake is written in PHP, but your application doesn't have to be. Run the fake as a [local server](/guide/local-server), and point the official Stripe library of your language at it. Your code stays the same, and only the address and the key change.

The program from npm needs no PHP. Start it before your tests, on Linux, macOS or Windows:

```bash
npx stripe-fake
```

[Starting the server](/guide/local-server#starting-the-server) says which computers it runs on, and how to use the Composer package instead. There is also a [Docker image](/guide/docker).

::: warning Experimental
The command and the `/_fake` address can still change in any release.
:::

## How a test works

The examples below all test the same thing: a customer whose card has insufficient funds. Each takes these steps:

1. **Make up a key.** It needs no Stripe account, only `sk_test_` at the beginning. Every key has a Stripe of its own, which starts empty, so tests can run side by side.
2. **Give the library the address of the server.** It is `http://127.0.0.1:12111`.
3. **Choose what happens.** Send [steps](/guide/local-server#choosing-what-happens) to `/_fake`, with the same key.
4. **Run your code,** and check what it does with the answer. The examples call Stripe directly, where your test would call your application.
5. **End the test.** `DELETE /_fake` answers with `problems`, such as a decline that you planned but that never happened. There should be none.

## Go

With [stripe-go](https://github.com/stripe/stripe-go), set the `URL` of the backend:

```go
package shop

import (
	"context"
	"encoding/json"
	"errors"
	"net/http"
	"strings"
	"testing"

	"github.com/stripe/stripe-go/v87"
)

const server = "http://127.0.0.1:12111"

// fake sends a request to the fake itself, for the Stripe of this key.
func fake(t *testing.T, method, key, steps string) map[string]any {
	t.Helper()
	request, _ := http.NewRequest(method, server+"/_fake", strings.NewReader(steps))
	request.SetBasicAuth(key, "")
	response, err := http.DefaultClient.Do(request)
	if err != nil {
		t.Fatal(err)
	}
	defer response.Body.Close()
	var answer map[string]any
	if err := json.NewDecoder(response.Body).Decode(&answer); err != nil {
		t.Fatal(err)
	}
	return answer
}

func TestDeclinedCard(t *testing.T) {
	key := "sk_test_" + t.Name()
	client := stripe.NewClient(key, stripe.WithBackends(stripe.NewBackendsWithConfig(
		&stripe.BackendConfig{URL: stripe.String(server)},
	)))

	fake(t, "POST", key, `[["nextConfirmation"], ["declines", "insufficient_funds"]]`)

	_, err := client.V1PaymentIntents.Create(context.Background(), &stripe.PaymentIntentCreateParams{
		Amount:        stripe.Int64(1000),
		Currency:      stripe.String("gbp"),
		PaymentMethod: stripe.String("pm_card_visa"),
		Confirm:       stripe.Bool(true),
		ReturnURL:     stripe.String("https://example.com/return"),
	})

	var stripeErr *stripe.Error
	if !errors.As(err, &stripeErr) || stripeErr.DeclineCode != stripe.DeclineCodeInsufficientFunds {
		t.Fatalf("expected a declined card, got %v", err)
	}

	if problems := fake(t, "DELETE", key, "")["problems"].([]any); len(problems) > 0 {
		t.Fatal(problems)
	}
}
```

## Rust

The [`stripe-fake` crate](https://crates.io/crates/stripe-fake) starts the server by itself, makes up the keys and checks for problems at the end:

```bash
npm install --save-dev stripe-fake
cargo add --dev stripe-fake
```

```rust
use stripe_fake::StripeFake;

let stripe = StripeFake::start();
// Give your application stripe.url() and stripe.key().

stripe.subscription(&id).fails_to_renew("insufficient_funds");

assert_eq!(stripe.captured("gbp"), 1000);
```

[Rust](/guide/rust) has a whole application with its webhooks, subscriptions, Checkout, async-stripe and Laravel Rust.

## JavaScript and TypeScript

With [stripe-node](https://github.com/stripe/stripe-node), set `protocol`, `host` and `port`:

```js
import assert from 'node:assert/strict';
import { randomUUID } from 'node:crypto';
import { test } from 'node:test';
import Stripe from 'stripe';

const key = `sk_test_${randomUUID()}`;
const stripe = new Stripe(key, { protocol: 'http', host: '127.0.0.1', port: 12111 });

// Sends a request to the fake itself, for the Stripe of this key.
const fake = async (method, steps) => {
  const response = await fetch('http://127.0.0.1:12111/_fake', {
    method,
    headers: { Authorization: `Bearer ${key}` },
    body: steps && JSON.stringify(steps),
  });
  return response.json();
};

test('a declined card', async () => {
  await fake('POST', [['nextConfirmation'], ['declines', 'insufficient_funds']]);

  await assert.rejects(
    stripe.paymentIntents.create({
      amount: 1000,
      currency: 'gbp',
      payment_method: 'pm_card_visa',
      confirm: true,
      return_url: 'https://example.com/return',
    }),
    { decline_code: 'insufficient_funds' },
  );

  assert.deepEqual((await fake('DELETE')).problems, []);
});
```

[JavaScript and TypeScript](/guide/javascript) has a setup for Vitest, an Express application, Next.js and Playwright.

## Python

With [stripe-python](https://github.com/stripe/stripe-python), set `base_addresses`:

```python
import json
import urllib.request
import uuid

import pytest
import stripe

SERVER = "http://127.0.0.1:12111"


def fake(method, key, steps=None):
    """Sends a request to the fake itself, for the Stripe of this key."""
    request = urllib.request.Request(
        f"{SERVER}/_fake",
        method=method,
        headers={"Authorization": f"Bearer {key}"},
        data=json.dumps(steps).encode() if steps else None,
    )
    with urllib.request.urlopen(request) as response:
        return json.load(response)


def test_declined_card():
    key = f"sk_test_{uuid.uuid4().hex}"
    client = stripe.StripeClient(key, base_addresses={"api": SERVER})

    fake("POST", key, [["nextConfirmation"], ["declines", "insufficient_funds"]])

    with pytest.raises(stripe.CardError) as error:
        client.v1.payment_intents.create({
            "amount": 1000,
            "currency": "gbp",
            "payment_method": "pm_card_visa",
            "confirm": True,
            "return_url": "https://example.com/return",
        })
    assert error.value.error.decline_code == "insufficient_funds"

    assert fake("DELETE", key)["problems"] == []
```

## Ruby

With [stripe-ruby](https://github.com/stripe/stripe-ruby), set `api_base`:

```ruby
require "json"
require "minitest/autorun"
require "net/http"
require "securerandom"
require "stripe"

SERVER = URI("http://127.0.0.1:12111")

class PaymentTest < Minitest::Test
  # Sends a request to the fake itself, for the Stripe of this key.
  def fake(method, key, steps = nil)
    body = steps && JSON.generate(steps)
    response = Net::HTTP.start(SERVER.host, SERVER.port) do |http|
      http.send_request(method, "/_fake", body, "Authorization" => "Bearer #{key}")
    end
    JSON.parse(response.body)
  end

  def test_declined_card
    key = "sk_test_#{SecureRandom.hex}"
    client = Stripe::StripeClient.new(key, api_base: SERVER.to_s)

    fake("POST", key, [["nextConfirmation"], ["declines", "insufficient_funds"]])

    error = assert_raises(Stripe::CardError) do
      client.v1.payment_intents.create(
        amount: 1000,
        currency: "gbp",
        payment_method: "pm_card_visa",
        confirm: true,
        return_url: "https://example.com/return"
      )
    end
    assert_equal "insufficient_funds", error.error.decline_code

    assert_empty fake("DELETE", key)["problems"]
  end
end
```

## Webhooks

The server can send signed webhooks to your application by itself, whatever language it is in:

```bash
npx stripe-fake --forward-to=http://localhost:3000/stripe/webhook
```

[Receiving webhooks](/guide/local-server#receiving-webhooks) shows how to do that for a single test, and how to wait until your application has handled them.

## Uploading files

Most libraries have a separate address for uploads. [Uploading files](/guide/local-server#uploading-files) shows how to set it.

## Any other language

You need a Stripe library that lets you change its address, or you can send the requests yourself:

| Library | Where to set the address |
| --- | --- |
| Java | `StripeClient.builder().setApiBase("http://127.0.0.1:12111")` |
| .NET | `new StripeClientOptions { ApiBase = "http://127.0.0.1:12111" }` |

## Supported API versions

The fake answers in the Stripe API version that your library asks for, from 2023-08-16 to 2026-12-16.endive. Any other version gets an error that says so, and so does a [request that the fake does not cover](/reference/limits).
