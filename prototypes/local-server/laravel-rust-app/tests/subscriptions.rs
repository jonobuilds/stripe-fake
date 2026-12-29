//! Start the fake first: `php prototypes/local-server/server.php`, or the packed program.

use app::User;
use laravel::http::client;
use laravel::model::create;
use laravel::testing::prelude::*;
use laravel_cashier::{Billable, StripeError};
use serde_json::{Value, json};

const WEBHOOK_SECRET: &str = "whsec_test";

/// A Stripe of its own for one test. This is all that a small Rust crate would have to hold.
struct StripeFake {
    url: String,
    key: String,
}

impl StripeFake {
    fn new() -> Self {
        Self {
            url: std::env::var("STRIPE_FAKE_URL")
                .unwrap_or_else(|_| "http://127.0.0.1:12111".into()),
            key: format!("sk_test_{}", laravel::str::uuid().simple()),
        }
    }

    fn app(&self) -> Application {
        app::configure()
            .for_testing(env!("CARGO_MANIFEST_DIR"))
            .with_envs([
                ("DATABASE_URL", "sqlite::memory:"),
                ("STRIPE_SECRET", self.key.as_str()),
                ("STRIPE_API_BASE", self.url.as_str()),
                ("STRIPE_WEBHOOK_SECRET", WEBHOOK_SECRET),
            ])
            .refresh_database()
            .create()
    }

    /// Any method of the PHP class: `call(json!([["subscription", id], ["renews"]]))`.
    async fn call(&self, steps: Value) -> laravel::Result<Value> {
        let response = client::post(format!("{}/_fake", self.url))
            .token(&self.key)
            .json(steps)
            .await?;
        let mut body: Value = response.json()?;
        assert!(body.get("error").is_none(), "{body}");
        Ok(body["result"].take())
    }

    async fn stripe(&self, path: &str, form: &[(&str, &str)]) -> laravel::Result<Value> {
        let form: Vec<(String, String)> = form
            .iter()
            .map(|(k, v)| (k.to_string(), v.to_string()))
            .collect();
        Ok(client::post(format!("{}{path}", self.url))
            .token(&self.key)
            .form(form)
            .await?
            .json()?)
    }

    async fn price(&self) -> laravel::Result<String> {
        let price = self
            .stripe(
                "/v1/prices",
                &[
                    ("currency", "gbp"),
                    ("unit_amount", "1000"),
                    ("recurring[interval]", "month"),
                    ("product_data[name]", "Pro"),
                ],
            )
            .await?;
        Ok(price["id"].as_str().expect("a price").to_owned())
    }

    /// Sends the last event of a type to the application, signed as Stripe signs it.
    async fn deliver(&self, app: &Application, kind: &str) -> laravel::Result<()> {
        let webhook = self
            .call(json!([["lastEvent", kind], ["signedWith", WEBHOOK_SECRET]]))
            .await?;
        app.post("/stripe/webhook")
            .header("content-type", "application/json")
            .header("stripe-signature", webhook["signature"].as_str().unwrap())
            .body(webhook["payload"].as_str().unwrap().to_owned())
            .await
            .assert_ok();
        Ok(())
    }
}

async fn user() -> laravel::Result<User> {
    create!(User {
        name: "Ada",
        email: "ada@example.com"
    })
    .await
}

#[laravel::test]
async fn a_customer_subscribes_renews_and_cancels() -> laravel::Result<()> {
    let stripe = StripeFake::new();
    let app = stripe.app();
    app.scope(async || {
        let user = user().await?;
        let url = format!("/api/users/{}/subscription", user.id);
        let price = stripe.price().await?;

        let made = app
            .post(&url)
            .json(json!({ "price": price, "payment_method": "pm_card_visa" }))
            .await;
        made.assert_ok().assert_json(json!({ "status": "active" }));
        let made: Value = made.json();
        assert_eq!(stripe.call(json!([["captured", "gbp"]])).await?, 1000);

        stripe
            .call(json!([["subscription", made["id"]], ["renews"]]))
            .await?;
        assert_eq!(stripe.call(json!([["captured", "gbp"]])).await?, 2000);
        app.get(&url)
            .await
            .assert_ok()
            .assert_json(json!({ "subscribed": true, "invoices": ["£10.00", "£10.00"] }));

        app.delete(&url)
            .await
            .assert_ok()
            .assert_json(json!({ "on_grace_period": true }));
        stripe
            .call(json!([["subscription", made["id"]], ["ends"]]))
            .await?;
        stripe
            .deliver(&app, "customer.subscription.deleted")
            .await?;
        app.get(&url)
            .await
            .assert_ok()
            .assert_json(json!({ "subscribed": false }));
        Ok(())
    })
    .await
}

#[laravel::test]
async fn a_declined_card_leaves_the_subscription_incomplete() -> laravel::Result<()> {
    let stripe = StripeFake::new();
    let app = stripe.app();
    app.scope(async || {
        let user = user().await?;
        let url = format!("/api/users/{}/subscription", user.id);
        let price = stripe.price().await?;

        stripe
            .call(json!([
                ["nextConfirmation"],
                ["declines", "insufficient_funds"]
            ]))
            .await?;
        let made = app
            .post(&url)
            .json(json!({ "price": price, "payment_method": "pm_card_visa" }))
            .await;
        assert!(!made.status().is_success(), "{}", made.status());

        assert_eq!(stripe.call(json!([["timesCaptured"]])).await?, 0);
        app.get(&url)
            .await
            .assert_ok()
            .assert_json(json!({ "subscribed": false }));
        Ok(())
    })
    .await
}

#[laravel::test]
async fn a_failed_renewal_reaches_the_application_by_webhook() -> laravel::Result<()> {
    let stripe = StripeFake::new();
    let app = stripe.app();
    app.scope(async || {
        let user = user().await?;
        let url = format!("/api/users/{}/subscription", user.id);
        let price = stripe.price().await?;
        let made: Value = app
            .post(&url)
            .json(json!({ "price": price, "payment_method": "pm_card_visa" }))
            .await
            .json();

        stripe
            .call(json!([
                ["subscription", made["id"]],
                ["failsToRenew", "insufficient_funds"]
            ]))
            .await?;
        app.get(&url)
            .await
            .assert_json(json!({ "subscribed": true }));
        stripe
            .deliver(&app, "customer.subscription.updated")
            .await?;
        app.get(&url)
            .await
            .assert_json(json!({ "subscribed": false }));
        Ok(())
    })
    .await
}

#[laravel::test]
async fn the_rest_of_cashier_works_too() -> laravel::Result<()> {
    let stripe = StripeFake::new();
    let app = stripe.app();
    app.scope(async || {
        let mut user = user().await?;
        let monthly = stripe.price().await?;
        let other = stripe.price().await?;
        let coupon = stripe
            .stripe(
                "/v1/coupons",
                &[("percent_off", "50"), ("duration", "once")],
            )
            .await?;

        user.create_as_stripe_customer(json!({ "metadata": { "plan": "pro" } }))
            .await?;
        assert_eq!(
            user.as_stripe_customer(&[]).await?["metadata"]["plan"],
            "pro"
        );
        user.update_default_payment_method("pm_card_visa").await?;
        assert_eq!(user.pm_last_four.as_deref(), Some("4242"));

        let mut subscription = user
            .new_subscription("default", monthly.as_str())
            .trial_days(7)
            .with_coupon(coupon["id"].as_str().unwrap())
            .add()
            .await?;
        assert!(subscription.on_trial());
        subscription.end_trial().await?;
        assert_eq!(stripe.call(json!([["captured", "gbp"]])).await?, 500);
        subscription
            .changes()
            .update_quantity_for(&monthly, 3)
            .await?;
        subscription.always_invoice().swap(other.as_str()).await?;
        assert!(subscription.has_price(&other));
        assert!(subscription.upcoming_invoice(json!({})).await?.is_some());
        subscription.cancel().await?;
        subscription.resume().await?;
        subscription.cancel_now().await?;
        assert!(subscription.ended());

        let payment = user
            .charge(
                2500,
                "pm_card_visa",
                json!({ "return_url": "https://example.com" }),
            )
            .await?;
        user.refund(payment.id(), json!({})).await?;
        assert_eq!(
            stripe
                .call(json!([["refunded", "gbp"]]))
                .await?
                .as_i64()
                .unwrap_or(0)
                + stripe
                    .call(json!([["refunded", "usd"]]))
                    .await?
                    .as_i64()
                    .unwrap_or(0),
            2500
        );

        let checkout = user
            .new_subscription("second", monthly.as_str())
            .checkout(json!({ "success_url": "https://example.com" }), json!({}))
            .await?;
        stripe
            .call(json!([["checkout", checkout.id()], ["completes"]]))
            .await?;
        stripe
            .deliver(&app, "customer.subscription.created")
            .await?;
        assert!(user.subscribed("second").await?);

        let url = user
            .billing_portal_url(Some("https://example.com"), json!({}))
            .await?;
        assert!(url.starts_with("https://"));

        // Stripe's own errors arrive as errors of Cashier.
        let error = user
            .new_subscription("third", "price_missing")
            .add()
            .await
            .unwrap_err();
        assert_eq!(
            error.downcast_ref::<StripeError>().unwrap().code.as_deref(),
            Some("resource_missing")
        );
        Ok(())
    })
    .await
}
