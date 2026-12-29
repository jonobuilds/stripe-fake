---
description: Run stripe-fake as a local server, for tests in Rust, Go, JavaScript or any other language.
---

# Local server

## Introduction

In PHP, the fake lives inside your test. For any other language it can run as a server on your computer, which your Stripe library talks to in place of `https://api.stripe.com`. It is the same fake, so it knows the same payments, subscriptions and errors.

[Other languages](/guide/other-languages) has a complete test for Go, JavaScript, Python and Ruby. This page explains the server itself.

::: warning Experimental
The command and the `/_fake` address can still change in any release.
:::

## Starting the server

Install the command with npm, on Linux or on a Mac with Apple Silicon. It has everything it needs inside, so you don't need PHP:

```bash
npm install --save-dev stripe-fake
npx stripe-fake
```

It also comes with the Composer package, which needs PHP 8.3 or later, and which works on a Mac with an Intel processor too:

```bash
composer require --dev jonobuilds/stripe-fake
vendor/bin/stripe-fake
```

The server listens on `http://127.0.0.1:12111`, which only your own computer can reach. `--port=8080` chooses another port, and `--port=0` any that is free. The first line of the output has the address.

Now give your Stripe library that address and any test key:

```bash
curl http://127.0.0.1:12111/v1/customers -u sk_test_anything: -d email=ada@example.com
```

Live keys are refused.

## One key for each test

Every key has a Stripe of its own, which starts empty. When each test makes up a key, such as `sk_test_` and a random word, your tests can run side by side without seeing each other's customers.

## Choosing what happens

Send the methods of the [`StripeFake` class](/reference/api/) to `/_fake`, as a list of steps. Each step is a method and its arguments. This is `nextConfirmation()->declines('insufficient_funds')`:

```bash
curl http://127.0.0.1:12111/_fake -u sk_test_anything: \
    -d '[["nextConfirmation"], ["declines", "insufficient_funds"]]'
```

The answer has what the last method returned, as `result`:

| Steps | What it does |
| --- | --- |
| `[["subscription", "sub_123"], ["renews"]]` | Begins the next period, and charges for it. |
| `[["checkout", "cs_123"], ["completes"]]` | Pays on the page of a Checkout session. |
| `[["captured", "gbp"]]` | Answers with the money taken so far. |
| `[["lastEvent", "invoice.paid"], ["signedWith", "whsec_test"]]` | Answers with the `payload` and `signature` of a webhook. |

The server sends no webhooks itself. Ask for the one that you want, and post it to your application.

## Ending a test

Send a `DELETE` to `/_fake` with the key of the test. The server forgets that Stripe, and answers with its `problems`: requests that the fake does not support, and outcomes that you planned but that never happened. A test should fail when there are any.

## Rust

The [`stripe-fake` crate](https://crates.io/crates/stripe-fake) starts the server for your tests, gives each a key, and checks for problems at the end. It uses the command from npm or Composer, so install that as well:

```bash
npm install --save-dev stripe-fake
cargo add --dev stripe-fake
```

```rust
use stripe_fake::StripeFake;

let stripe = StripeFake::start();
// Give your application stripe.url() and stripe.key().

stripe.subscription(&id).fails_to_renew("insufficient_funds");
let webhook = stripe.last_event("customer.subscription.updated").signed_with("whsec_test");

assert_eq!(stripe.captured("gbp"), 1000);
```

In a Laravel Rust application with the community package [laravel-cashier](https://crates.io/crates/laravel-cashier), set `STRIPE_API_BASE` to the address and `STRIPE_SECRET` to the key. The repository has [an application with its tests](https://github.com/jonobuilds/stripe-fake/tree/main/rust/example-app).

## GitHub Actions

Nothing has to be set up for the crate, apart from the command itself:

```yaml
- run: npm ci
- run: cargo test
```

For another language, start the server in the background before your tests:

```yaml
- run: npm ci
- run: npx stripe-fake &
- run: go test ./...
```

## What is missing

- File uploads.
- Windows, where it has not been tried.
