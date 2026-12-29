use app::User;
use laravel::model::create;
use laravel::testing::prelude::*;
use laravel_cashier::{Billable, StripeError};
use serde_json::{Value, json};
use stripe_fake::StripeFake;

const WEBHOOK_SECRET: &str = "whsec_test";

fn app(stripe: &StripeFake) -> Application {
    app::configure()
        .for_testing(env!("CARGO_MANIFEST_DIR"))
        .with_envs([
            ("DATABASE_URL", "sqlite::memory:"),
            ("STRIPE_SECRET", stripe.key()),
            ("STRIPE_API_BASE", stripe.url()),
            ("STRIPE_WEBHOOK_SECRET", WEBHOOK_SECRET),
        ])
        .refresh_database()
        .create()
}

fn price(stripe: &StripeFake) -> String {
    let price = stripe.create(
        "/v1/prices",
        &[
            ("currency", "gbp"),
            ("unit_amount", "1000"),
            ("recurring[interval]", "month"),
            ("product_data[name]", "Pro"),
        ],
    );
    price["id"].as_str().expect("a price").to_owned()
}

/// Sends the last event of a type to the application, as Stripe would.
async fn deliver(stripe: &StripeFake, app: &Application, kind: &str) {
    let webhook = stripe.last_event(kind).signed_with(WEBHOOK_SECRET);
    app.post("/stripe/webhook")
        .header("content-type", "application/json")
        .header("stripe-signature", webhook.signature)
        .body(webhook.payload)
        .await
        .assert_ok();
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
    let stripe = StripeFake::start();
    let app = app(&stripe);
    app.scope(async || {
        let user = user().await?;
        let url = format!("/api/users/{}/subscription", user.id);
        let price = price(&stripe);

        let made = app
            .post(&url)
            .json(json!({ "price": price, "payment_method": "pm_card_visa" }))
            .await;
        made.assert_ok().assert_json(json!({ "status": "active" }));
        let made: Value = made.json();
        assert_eq!(stripe.captured("gbp"), 1000);

        stripe.subscription(made["id"].as_str().unwrap()).renews();
        assert_eq!(stripe.captured("gbp"), 2000);
        app.get(&url)
            .await
            .assert_ok()
            .assert_json(json!({ "subscribed": true, "invoices": ["£10.00", "£10.00"] }));

        app.delete(&url)
            .await
            .assert_ok()
            .assert_json(json!({ "on_grace_period": true }));
        stripe.subscription(made["id"].as_str().unwrap()).ends();
        deliver(&stripe, &app, "customer.subscription.deleted").await;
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
    let stripe = StripeFake::start();
    let app = app(&stripe);
    app.scope(async || {
        let user = user().await?;
        let url = format!("/api/users/{}/subscription", user.id);
        let price = price(&stripe);

        stripe.next_confirmation().declines("insufficient_funds");
        let made = app
            .post(&url)
            .json(json!({ "price": price, "payment_method": "pm_card_visa" }))
            .await;
        assert!(!made.status().is_success(), "{}", made.status());

        assert_eq!(stripe.times_captured(), 0);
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
    let stripe = StripeFake::start();
    let app = app(&stripe);
    app.scope(async || {
        let user = user().await?;
        let url = format!("/api/users/{}/subscription", user.id);
        let price = price(&stripe);
        let made: Value = app
            .post(&url)
            .json(json!({ "price": price, "payment_method": "pm_card_visa" }))
            .await
            .json();

        stripe
            .subscription(made["id"].as_str().unwrap())
            .fails_to_renew("insufficient_funds");
        app.get(&url)
            .await
            .assert_json(json!({ "subscribed": true }));
        deliver(&stripe, &app, "customer.subscription.updated").await;
        app.get(&url)
            .await
            .assert_json(json!({ "subscribed": false }));
        Ok(())
    })
    .await
}

#[laravel::test]
async fn the_rest_of_cashier_works_too() -> laravel::Result<()> {
    let stripe = StripeFake::start();
    let app = app(&stripe);
    app.scope(async || {
        let mut user = user().await?;
        let monthly = price(&stripe);
        let other = price(&stripe);
        let coupon = stripe.create(
            "/v1/coupons",
            &[("percent_off", "50"), ("duration", "once")],
        );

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
        assert_eq!(stripe.captured("gbp"), 500);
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
        assert_eq!(stripe.refunded("gbp") + stripe.refunded("usd"), 2500);

        let checkout = user
            .new_subscription("second", monthly.as_str())
            .checkout(json!({ "success_url": "https://example.com" }), json!({}))
            .await?;
        stripe.checkout(checkout.id()).completes();
        deliver(&stripe, &app, "customer.subscription.created").await;
        assert!(user.subscribed("second").await?);

        let url = user
            .billing_portal_url(Some("https://example.com"), json!({}))
            .await?;
        assert!(url.starts_with(stripe.url())); // The page of the local server.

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
