---
description: Test Stripe code in Go, Rust, JavaScript, Python, Ruby and other languages, with stripe-fake as a local server.
---

# Other languages

## Introduction

stripe-fake is written in PHP, but your application doesn't have to be. Run the fake as a [local server](/guide/local-server), and point the official Stripe library of your language at it. Your code stays the same, and only the address and the key change.

Five languages have a helper that starts the server for your tests, gives each test a Stripe of its own, and checks for problems at the end:

| Language | Install | Guide |
| --- | --- | --- |
| JavaScript, TypeScript | `npm install --save-dev stripe-fake` | [JavaScript and TypeScript](/guide/javascript) |
| Python | `pip install stripe-fake` | [Python](/guide/python) |
| Ruby | `bundle add stripe-fake --group test` | [Ruby](/guide/ruby) |
| Go | `go get github.com/jonobuilds/stripe-fake/go/stripefake` | [Go](/guide/go) |
| Rust | `cargo add --dev stripe-fake` | [Rust](/guide/rust) |

All but JavaScript also need the server itself, from npm or [from Composer](/guide/local-server#starting-the-server). There is also a [Docker image](/guide/docker), which the helpers use when you set `STRIPE_FAKE_URL` to its address. The program from npm needs no PHP, and runs on Linux, macOS and Windows:

```bash
npm install --save-dev stripe-fake
```

The helpers for JavaScript, Python, Ruby and Go are new in 0.16.0.

::: warning Experimental
The helpers, the command and the `/_fake` address can still change in any release.
:::

## The same test in each language

Each of these plans a declined card, lets your application take a payment, and checks that no money was taken. The names are the same everywhere, in the style of each language.

::: code-group

```js [JavaScript]
import Stripe from 'stripe';
import { StripeFake } from 'stripe-fake';

test('a declined card', async () => {
  const fake = await StripeFake.start();
  const stripe = new Stripe(fake.key, fake.options);
  await fake.nextConfirmation().declines('insufficient_funds');

  // Give stripe to your application, and let it take a payment...

  expect(await fake.captured('gbp')).toBe(0);
  await fake.end();
});
```

```python [Python]
import stripe


def test_a_declined_card(stripe_fake):
    client = stripe.StripeClient(stripe_fake.key, **stripe_fake.options)
    stripe_fake.next_confirmation().declines("insufficient_funds")

    # Give client to your application, and let it take a payment...

    assert stripe_fake.captured("gbp") == 0
```

```ruby [Ruby]
require "stripe"
require "stripe_fake"

def test_a_declined_card
  StripeFake.start do |fake|
    client = Stripe::StripeClient.new(fake.key, **fake.options)
    fake.next_confirmation.declines("insufficient_funds")

    # Give client to your application, and let it take a payment...

    assert_equal 0, fake.captured("gbp")
  end
end
```

```go [Go]
func TestDeclinedCard(t *testing.T) {
	fake := stripefake.Start(t)
	client := stripe.NewClient(fake.Key, stripe.WithBackends(stripe.NewBackendsWithConfig(
		&stripe.BackendConfig{URL: stripe.String(fake.URL)},
	)))
	fake.NextConfirmation().Declines("insufficient_funds")

	// Give client to your application, and let it take a payment...

	if got := fake.Captured("gbp"); got != 0 {
		t.Errorf("captured %d", got)
	}
}
```

```rust [Rust]
#[test]
fn a_declined_card() {
    let stripe = StripeFake::start();
    stripe.next_confirmation().declines("insufficient_funds");

    // Give your application stripe.url() and stripe.key(), and let it take a payment...

    assert_eq!(stripe.captured("gbp"), 0);
}
```

:::

## Any other language

You need a Stripe library that lets you change its address, or you can send the requests yourself:

| Library | Where to set the address |
| --- | --- |
| Java | `StripeClient.builder().setApiBase("http://127.0.0.1:12111")` |
| .NET | `new StripeClientOptions { ApiBase = "http://127.0.0.1:12111" }` |

Start the server before your tests with `npx stripe-fake`. Each test then takes these steps, which are also what the helpers do:

1. **Make up a key.** It needs no Stripe account, only `sk_test_` at the beginning. Every key has a Stripe of its own, which starts empty, so tests can run side by side.
2. **Give the library the address of the server.** It is `http://127.0.0.1:12111`.
3. **Choose what happens.** Send [steps](/guide/local-server#choosing-what-happens) to `/_fake`, with the same key.
4. **Run your code,** and check what it does with the answer.
5. **End the test.** `DELETE /_fake` answers with `problems`, such as a decline that you planned but that never happened. There should be none.

## Webhooks

The helpers can send every webhook to your application, or sign one for you to post. For any other language, the server sends them:

```bash
npx stripe-fake --forward-to=http://localhost:3000/stripe/webhook
```

[Receiving webhooks](/guide/local-server#receiving-webhooks) shows how to do that for a single test, and how to wait until your application has handled them.

## Uploading files

Most libraries have a separate address for uploads. The `options` of the Python and Ruby helpers set it as well. [Uploading files](/guide/local-server#uploading-files) shows how to set it yourself.

## Supported API versions

The fake answers in the Stripe API version that your library asks for, from 2023-08-16 to 2026-12-16.endive. Any other version gets an error that says so, and so does a [request that the fake does not cover](/reference/limits).
