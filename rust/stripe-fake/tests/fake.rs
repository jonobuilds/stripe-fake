use serde_json::json;
use stripe_fake::StripeFake;

fn pay(stripe: &StripeFake) -> serde_json::Value {
    stripe.create(
        "/v1/payment_intents",
        &[
            ("amount", "1000"),
            ("currency", "gbp"),
            ("payment_method", "pm_card_visa"),
            ("automatic_payment_methods[enabled]", "true"),
            ("automatic_payment_methods[allow_redirects]", "never"),
            ("confirm", "true"),
        ],
    )
}

#[test]
fn it_takes_a_payment_and_signs_its_event() {
    let stripe = StripeFake::start();

    assert_eq!(pay(&stripe)["status"], "succeeded");
    assert_eq!(
        (
            stripe.captured("gbp"),
            stripe.times_captured(),
            stripe.times_refunded()
        ),
        (1000, 1, 0)
    );

    let webhook = stripe
        .last_event("payment_intent.succeeded")
        .signed_with("whsec_test");
    assert!(
        webhook.payload.contains("payment_intent.succeeded") && webhook.signature.starts_with("t=")
    );
}

#[test]
fn every_test_has_a_stripe_of_its_own() {
    let (one, other) = (StripeFake::start(), StripeFake::start());
    one.create("/v1/customers", &[("email", "ada+test@example.com")]);

    assert_eq!(
        one.get("/v1/customers")["data"][0]["email"],
        "ada+test@example.com"
    );
    assert_eq!(other.get("/v1/customers")["data"], json!([]));
}

#[test]
#[should_panic(expected = "insufficient funds")]
fn a_planned_decline_happens() {
    let stripe = StripeFake::start();
    stripe.next_confirmation().declines("insufficient_funds");
    pay(&stripe);
}

#[test]
#[should_panic(expected = "nextConfirmation()->requiresAction()")]
fn a_plan_that_never_happens_fails_the_test() {
    let stripe = StripeFake::start();
    stripe.next_confirmation().requires_action();
}
