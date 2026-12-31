---
description: Test Stripe code in Rust with the stripe-fake crate, from an axum application with webhooks to renewals, Checkout and Laravel Rust.
---

# Rust

## Introduction

The [`stripe-fake` crate](https://crates.io/crates/stripe-fake) gives each of your tests a Stripe of its own. It starts the [local server](/guide/local-server), makes up a key, and checks for problems at the end of the test. You need no Stripe account and no real key:

```rust
use stripe_fake::StripeFake;

#[test]
fn it_takes_a_payment() {
    let stripe = StripeFake::start();

    // Give your application stripe.url() and stripe.key(), then let it take a payment...

    assert_eq!(stripe.captured("gbp"), 1000);
}
```

## Installation

The crate uses the `stripe-fake` command from npm, or the one from Composer, so install that as well:

```bash
npm install --save-dev stripe-fake
cargo add --dev stripe-fake
```

It looks for the command in `node_modules/.bin` and `vendor/bin`, from your package's folder upwards, and then in your `PATH`. To use a server that runs already, set `STRIPE_FAKE_URL`.

## Your own price IDs <Badge type="info" text="Since 0.16.0" /> {#your-own-price-ids}

When your application has price IDs in its settings, [copy your products and prices](/guide/local-server#your-own-products-and-prices) from a Stripe sandbox into a file beside your `Cargo.toml`, and give it to a test:

```rust
stripe.call(json!([["hasCatalogue", "stripe-catalogue.json"]]));
```

This needs a version of the npm package after 0.6.0.

## Testing an application

Your application needs two settings that a test can change: the address of Stripe and the key. This [axum](https://github.com/tokio-rs/axum) application takes a payment, and marks the order as paid when the webhook arrives:

```toml [Cargo.toml]
[dependencies]
axum = "0.8"
hex = "0.4"
hmac = "0.12"
reqwest = { version = "0.13", default-features = false, features = ["form", "json"] }
serde_json = "1"
sha2 = "0.10"
tokio = { version = "1", features = ["full"] }

[dev-dependencies]
stripe-fake = "0.3"
```

```rust [src/lib.rs]
use std::sync::{Arc, Mutex};

use axum::extract::State;
use axum::http::{HeaderMap, StatusCode};
use axum::routing::post;
use axum::{Json, Router};
use hmac::{Hmac, Mac};
use serde_json::{Value, json};
use sha2::Sha256;

/// The settings that a test changes, and the order that the shop sells.
#[derive(Clone)]
pub struct Shop {
    pub stripe_url: String, // https://api.stripe.com in production
    pub stripe_key: String,
    pub webhook_secret: String,
    pub is_paid: Arc<Mutex<bool>>,
}

pub fn router(shop: Shop) -> Router {
    Router::new()
        .route("/order/pay", post(pay))
        .route("/stripe/webhook", post(webhook))
        .with_state(shop)
}

async fn pay(State(shop): State<Shop>) -> (StatusCode, Json<Value>) {
    let answer: Value = reqwest::Client::new()
        .post(format!("{}/v1/payment_intents", shop.stripe_url))
        .bearer_auth(&shop.stripe_key)
        .header("Idempotency-Key", "order-1001")
        .form(&[
            ("amount", "4500"),
            ("currency", "gbp"),
            ("payment_method", "pm_card_visa"),
            ("confirm", "true"),
            ("return_url", "https://shop.example/thanks"),
        ])
        .send()
        .await
        .expect("an answer from Stripe")
        .json()
        .await
        .expect("JSON from Stripe");

    match answer["error"]["decline_code"].as_str() {
        Some(code) => (StatusCode::PAYMENT_REQUIRED, Json(json!({ "declined": code }))),
        None => (StatusCode::OK, Json(json!({ "status": answer["status"] }))),
    }
}

async fn webhook(State(shop): State<Shop>, headers: HeaderMap, body: String) -> StatusCode {
    let signature = headers.get("stripe-signature").and_then(|value| value.to_str().ok());
    if !signature.is_some_and(|signature| is_from_stripe(signature, &body, &shop.webhook_secret)) {
        return StatusCode::BAD_REQUEST;
    }

    let event: Value = serde_json::from_str(&body).unwrap_or_default();
    if event["type"] == "payment_intent.succeeded" {
        *shop.is_paid.lock().unwrap() = true;
    }
    StatusCode::OK
}

/// See https://docs.stripe.com/webhooks#verify-manually. Check the age of `t` as well in production.
fn is_from_stripe(signature: &str, body: &str, secret: &str) -> bool {
    let part = |name: &str| signature.split(',').find_map(|part| part.strip_prefix(name));
    let (Some(time), Some(expected)) = (part("t="), part("v1=")) else {
        return false;
    };

    let mut mac = Hmac::<Sha256>::new_from_slice(secret.as_bytes()).unwrap();
    mac.update(format!("{time}.{body}").as_bytes());
    hex::decode(expected).is_ok_and(|expected| mac.verify_slice(&expected).is_ok())
}
```

The tests start it on a free port. The server sends it real, signed webhooks:

```rust [tests/order.rs]
use std::sync::{Arc, Mutex};

use serde_json::{Value, json};
use shop::{Shop, router};
use stripe_fake::StripeFake;

/// Starts the shop on a free port, and lets Stripe send its webhooks there.
async fn open(stripe: &StripeFake) -> (String, Shop) {
    let shop = Shop {
        stripe_url: stripe.url().to_owned(),
        stripe_key: stripe.key().to_owned(),
        webhook_secret: "whsec_test".to_owned(),
        is_paid: Arc::new(Mutex::new(false)),
    };
    let listener = tokio::net::TcpListener::bind("127.0.0.1:0").await.unwrap();
    let url = format!("http://{}", listener.local_addr().unwrap());
    tokio::spawn(axum::serve(listener, router(shop.clone())).into_future());

    stripe.send_webhooks_to(&format!("{url}/stripe/webhook"), "whsec_test");
    (url, shop)
}

async fn pay(url: &str) -> (u16, Value) {
    let answer = reqwest::Client::new().post(format!("{url}/order/pay")).send().await.unwrap();
    (answer.status().as_u16(), answer.json().await.unwrap())
}

#[tokio::test(flavor = "multi_thread")]
async fn a_customer_pays_for_an_order() {
    let stripe = StripeFake::start();
    let (url, shop) = open(&stripe).await;

    assert_eq!(pay(&url).await, (200, json!({ "status": "succeeded" })));
    assert_eq!(stripe.captured("gbp"), 4500);

    assert!(stripe.webhooks().iter().all(|webhook| webhook.delivered));
    assert!(*shop.is_paid.lock().unwrap());
}

#[tokio::test(flavor = "multi_thread")]
async fn a_declined_card_leaves_the_order_unpaid() {
    let stripe = StripeFake::start();
    let (url, shop) = open(&stripe).await;
    stripe.next_confirmation().declines("insufficient_funds");

    assert_eq!(pay(&url).await, (402, json!({ "declined": "insufficient_funds" })));

    stripe.webhooks();
    assert!(!*shop.is_paid.lock().unwrap());
    assert_eq!(stripe.times_captured(), 0);
}

#[tokio::test(flavor = "multi_thread")]
async fn a_customer_who_clicks_twice_pays_once() {
    let stripe = StripeFake::start();
    let (url, _) = open(&stripe).await;

    pay(&url).await;
    pay(&url).await;

    assert_eq!(stripe.times_captured(), 1);
}
```

`webhooks` waits until your application has answered them all. It blocks its thread, which is why these tests use `multi_thread`. `retry_webhooks` sends those that failed again.

## With async-stripe

[async-stripe](https://github.com/arlyon/async-stripe) takes the address when you build the client. This was tried with 1.0.0-rc.10:

```rust [tests/customer.rs]
use stripe::ClientBuilder;
use stripe_core::customer::CreateCustomer;
use stripe_fake::StripeFake;

#[tokio::test]
async fn it_creates_a_customer() {
    let stripe = StripeFake::start();
    let client = ClientBuilder::new(stripe.key()).url(stripe.url()).build().unwrap();

    let customer = CreateCustomer::new().email("ada@example.com").send(&client).await.unwrap();

    assert_eq!(customer.email.as_deref(), Some("ada@example.com"));
}
```

## Subscriptions

`create` makes something at Stripe before a test, and `get` reads it afterwards. These two functions make a price and a subscription:

```rust [tests/billing.rs]
use serde_json::{Value, json};
use stripe_fake::StripeFake;

fn id(object: &Value) -> &str {
    object["id"].as_str().expect("an ID")
}

fn monthly_price(stripe: &StripeFake) -> Value {
    stripe.create("/v1/prices", &[
        ("currency", "gbp"),
        ("unit_amount", "1500"),
        ("recurring[interval]", "month"),
        ("product_data[name]", "Video plan"),
    ])
}

fn subscribe(stripe: &StripeFake, options: &[(&str, &str)]) -> Value {
    let price = monthly_price(stripe);
    let customer = stripe.create("/v1/customers", &[
        ("payment_method", "pm_card_visa"),
        ("invoice_settings[default_payment_method]", "pm_card_visa"),
    ]);

    let mut params = vec![("customer", id(&customer)), ("items[0][price]", id(&price))];
    params.extend(options);
    stripe.create("/v1/subscriptions", &params)
}
```

Renewals happen when you say so:

```rust
#[test]
fn a_subscription_is_past_due_after_a_renewal_fails() {
    let stripe = StripeFake::start();
    let subscription = subscribe(&stripe, &[]);

    stripe.subscription(id(&subscription)).renews();
    assert_eq!(stripe.captured("gbp"), 3000);

    stripe.subscription(id(&subscription)).fails_to_renew("insufficient_funds");
    let now = stripe.get(&format!("/v1/subscriptions/{}", id(&subscription)));
    assert_eq!(now["status"], "past_due");
}
```

```rust
#[test]
fn a_trial_costs_nothing_until_it_ends() {
    let stripe = StripeFake::start();
    let subscription = subscribe(&stripe, &[("trial_period_days", "14")]);
    assert_eq!(stripe.captured("gbp"), 0);

    stripe.subscription(id(&subscription)).trial_ends();
    assert_eq!(stripe.captured("gbp"), 1500);
}
```

## Checkout

The `checkout` method acts for the customer on Stripe's page:

```rust
#[test]
fn a_customer_pays_on_a_checkout_page() {
    let stripe = StripeFake::start();
    let price = monthly_price(&stripe);
    let session = stripe.create("/v1/checkout/sessions", &[
        ("mode", "subscription"),
        ("line_items[0][price]", id(&price)),
        ("line_items[0][quantity]", "1"),
        ("success_url", "https://shop.example/thanks"),
    ]);

    stripe.checkout(id(&session)).completes();

    let session = stripe.get(&format!("/v1/checkout/sessions/{}", id(&session)));
    assert_eq!(session["payment_status"], "paid");
}
```

## Handlers without a port

When your test calls a handler directly, take the event yourself and sign it with your secret:

```rust
#[test]
fn a_signed_event_for_a_handler_without_a_port() {
    let stripe = StripeFake::start();
    subscribe(&stripe, &[]);

    let webhook = stripe.last_event("invoice.paid").signed_with("whsec_test");

    // Give webhook.payload and webhook.signature to your handler...
    assert!(webhook.payload.contains("invoice.paid"));
}
```

## Everything else

The crate has methods of its own for what most tests need. For all others, `call` takes the methods of the [API reference](/reference/api/), each as a list with its name and arguments:

```rust
#[test]
fn a_year_goes_by_and_a_refund_fails() {
    let stripe = StripeFake::start();
    subscribe(&stripe, &[]);

    stripe.call(json!([["timePasses", "370 days"]]));
    assert_eq!(stripe.times_captured(), 13);

    let charge = &stripe.get("/v1/charges?limit=1")["data"][0];
    let refund = stripe.create("/v1/refunds", &[("charge", id(charge))]);
    stripe.call(json!([["lastRefund"], ["fails", "lost_or_stolen_card"]]));

    let refund = stripe.get(&format!("/v1/refunds/{}", id(&refund)));
    assert_eq!(refund["status"], "failed");
}
```

| Method | What it does |
| --- | --- |
| `url`, `key` | The address and the secret key for your application. |
| `create`, `get` | Make something at Stripe, or read it. |
| `next_confirmation()` | `declines`, `requires_action`, `succeeds_but_loses_response`, or `succeeds_but_loses_responses(times)` for several |
| `browser(payment_intent)` | `completes_authentication`, `fails_authentication` |
| `subscription(id)` | `renews`, `fails_to_renew`, `trial_ends`, `days_pass`, `ends` |
| `checkout(id)` | `completes`, `completes_with(card)`, `declines`, `expires` |
| `time_passes("32 days")` | Lets time go by, with everything that is due in it. |
| `last_event(type)` | `signed_with` returns the `payload` and `signature`. |
| `send_webhooks_to`, `webhooks`, `retry_webhooks` | Send webhooks to your application, and tell how each went. |
| `captured`, `times_captured`, `refunded`, `times_refunded` | The money of the test. |
| `call` | Any method of the PHP class. |

When a `StripeFake` goes out of scope, the test fails if your application called something that the fake does not support, or if an outcome that you planned never happened.

## Laravel Rust

With the community package [laravel-cashier](https://crates.io/crates/laravel-cashier), set `STRIPE_API_BASE` to the address and `STRIPE_SECRET` to the key:

```rust
fn app(stripe: &StripeFake) -> Application {
    app::configure()
        .for_testing(env!("CARGO_MANIFEST_DIR"))
        .with_envs([
            ("DATABASE_URL", "sqlite::memory:"),
            ("STRIPE_SECRET", stripe.key()),
            ("STRIPE_API_BASE", stripe.url()),
            ("STRIPE_WEBHOOK_SECRET", "whsec_test"),
        ])
        .refresh_database()
        .create()
}
```

The repository has [the whole application with its tests](https://github.com/jonobuilds/stripe-fake/tree/main/rust/example-app): subscribing, renewing, cancelling, a declined card and a failed renewal.

## GitHub Actions

Nothing has to be set up apart from the command itself:

```yaml
- run: npm ci
- run: cargo test
```
