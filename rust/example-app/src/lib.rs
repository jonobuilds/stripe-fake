//! A small Laravel Rust application that sells subscriptions through laravel-cashier.
//! Nothing in this file knows about stripe-fake.

use laravel::Application;
use laravel::foundation::ApplicationBuilder;
use laravel::model::model;
use laravel::prelude::*;
use laravel::time::Timestamp;
use laravel_cashier::{Billable, CashierServiceProvider};
use serde_json::{Value, json};

#[model]
pub struct User {
    pub id: i64,
    pub name: String,
    pub email: String,
    pub stripe_id: Option<String>,
    pub pm_type: Option<String>,
    pub pm_last_four: Option<String>,
    pub trial_ends_at: Option<Timestamp>,
    pub created_at: Option<Timestamp>,
    pub updated_at: Option<Timestamp>,
}

laravel_cashier::billable!(User);

laravel::db::migrations!(fn migrations = "database/migrations");

#[laravel::input]
#[validate(anyone)]
pub struct NewSubscription {
    #[validate(required)]
    pub price: String,
    #[validate(required)]
    pub payment_method: String,
}

pub async fn subscribe(
    mut user: User,
    Valid(input): Valid<NewSubscription>,
) -> laravel::Result<Json<Value>> {
    let subscription = user
        .new_subscription("default", input.price.as_str())
        .create(&input.payment_method)
        .await?;

    Ok(Json(
        json!({ "id": subscription.stripe_id, "status": subscription.stripe_status }),
    ))
}

pub async fn show(user: User) -> laravel::Result<Json<Value>> {
    let invoices = user.invoices(false, json!({})).await?;

    Ok(Json(json!({
        "subscribed": user.subscribed("default").await?,
        "invoices": invoices.iter().map(|invoice| invoice.total()).collect::<Vec<_>>(),
    })))
}

pub async fn cancel(user: User) -> laravel::Result<Json<Value>> {
    let mut subscription = user.subscription("default").await?.expect("a subscription");
    subscription.cancel().await?;

    Ok(Json(
        json!({ "on_grace_period": subscription.on_grace_period() }),
    ))
}

pub fn configure() -> ApplicationBuilder {
    Application::configure()
        .with_providers(|providers| {
            providers.add(CashierServiceProvider::<User>::new());
        })
        .with_migrations(migrations())
        .with_routing(|routing, _| {
            routing.api(|route: &mut Router| {
                route.post("/users/{user}/subscription", subscribe);
                route.get("/users/{user}/subscription", show);
                route.delete("/users/{user}/subscription", cancel);
            });
        })
}
