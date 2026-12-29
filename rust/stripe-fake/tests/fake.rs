use std::io::{Read, Write};
use std::net::TcpListener;
use std::thread;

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

#[test]
fn webhooks_reach_an_application_and_are_sent_again_when_it_fails() {
    let application = TcpListener::bind("127.0.0.1:0").unwrap();
    let url = format!("http://{}/webhooks", application.local_addr().unwrap());
    let listening = thread::spawn(move || {
        ["500 Internal Server Error", "200 OK"].map(|status| {
            let (mut connection, _) = application.accept().unwrap();
            let mut request = String::new();
            let mut part = [0; 4096];
            while !request.ends_with('}') {
                let length = connection.read(&mut part).unwrap();
                request.push_str(std::str::from_utf8(&part[..length]).unwrap());
            }
            write!(connection, "HTTP/1.1 {status}\r\nContent-Length: 0\r\n\r\n").unwrap();
            request
        })
    });

    let stripe = StripeFake::start();
    stripe.send_webhooks_to(&url, "whsec_test");
    stripe.create("/v1/customers", &[("email", "ada@example.com")]);

    let failed = stripe.webhooks();
    assert_eq!(
        (failed.len(), failed[0].status, failed[0].delivered),
        (1, Some(500), false)
    );
    let again = stripe.retry_webhooks();
    assert_eq!(
        (again[0].status, again[0].delivered, again[0].attempts),
        (Some(200), true, 2)
    );

    for request in listening.join().unwrap() {
        assert!(request.starts_with("POST /webhooks ") && request.contains("Stripe-Signature: t="));
        assert!(request.contains("customer.created"));
    }
}
