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
    assert!(failed[0].event.starts_with("evt_") && failed[0].endpoint.is_none());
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

#[test]
fn a_customer_approves_or_refuses_a_payment() {
    let stripe = StripeFake::start();
    for (approves, status) in [(true, "succeeded"), (false, "requires_payment_method")] {
        let payment = stripe.create(
            "/v1/payment_intents",
            &[
                ("amount", "1000"),
                ("currency", "gbp"),
                ("payment_method", "pm_card_authenticationRequired"),
                ("return_url", "https://example.com/return"),
                ("confirm", "true"),
            ],
        );
        assert_eq!(payment["status"], "requires_action");
        let id = payment["id"].as_str().unwrap();
        if approves {
            stripe.browser(id).completes_authentication();
        } else {
            stripe.browser(id).fails_authentication();
        }
        assert_eq!(
            stripe.get(&format!("/v1/payment_intents/{id}"))["status"],
            status
        );
    }
}

#[test]
fn time_passes_and_a_customer_pays_with_the_card_they_choose() {
    let stripe = StripeFake::start();
    let session = stripe.create(
        "/v1/checkout/sessions",
        &[
            ("mode", "subscription"),
            ("success_url", "https://example.com/thanks"),
            ("line_items[0][quantity]", "1"),
            ("line_items[0][price_data][currency]", "gbp"),
            ("line_items[0][price_data][unit_amount]", "1500"),
            ("line_items[0][price_data][recurring][interval]", "month"),
            ("line_items[0][price_data][product_data][name]", "Tea"),
        ],
    );
    stripe
        .checkout(session["id"].as_str().unwrap())
        .completes_with("pm_card_mastercard");
    stripe.time_passes("32 days");

    assert_eq!(stripe.captured("gbp"), 3000);
    let charge = &stripe.get("/v1/charges")["data"][0];
    assert_eq!(
        charge["payment_method_details"]["card"]["brand"],
        "mastercard"
    );
}

#[test]
fn as_many_answers_get_lost_as_a_test_says() {
    let stripe = StripeFake::start();
    stripe.next_confirmation().succeeds_but_loses_responses(2);
    for _ in 0..2 {
        assert!(std::panic::catch_unwind(std::panic::AssertUnwindSafe(|| pay(&stripe))).is_err());
    }

    assert_eq!(stripe.times_captured(), 2);
}

/// Runs itself as another program, with a server that is gone or an address that is empty.
#[test]
fn a_server_that_is_gone_at_the_end_fails_the_test() {
    if std::env::var_os("SERVER_LEAVES").is_some() {
        let stripe = StripeFake::start();
        assert_eq!(stripe.captured("gbp"), 0);
        return;
    }
    let server = TcpListener::bind("127.0.0.1:0").unwrap();
    let url = format!("http://{}", server.local_addr().unwrap());
    let answering = thread::spawn(move || {
        let (mut connection, _) = server.accept().unwrap();
        let _ = connection.read(&mut [0; 4096]).unwrap();
        write!(connection, "HTTP/1.1 200 OK\r\n\r\n{{\"result\":0}}").unwrap();
    });
    let run = std::process::Command::new(std::env::current_exe().unwrap())
        .args([
            "a_server_that_is_gone_at_the_end_fails_the_test",
            "--exact",
            "--nocapture",
        ])
        .env("SERVER_LEAVES", "1")
        .env("STRIPE_FAKE_URL", url)
        .output()
        .unwrap();
    answering.join().unwrap();

    assert!(!run.status.success());
    assert!(String::from_utf8_lossy(&run.stderr).contains("did not answer at the end of the test"));
}

#[test]
fn an_empty_address_is_as_good_as_none() {
    if std::env::var_os("STRIPE_FAKE_URL").is_some_and(|url| url.is_empty()) {
        assert_eq!(StripeFake::start().captured("gbp"), 0);
        return;
    }
    let run = std::process::Command::new(std::env::current_exe().unwrap())
        .args(["an_empty_address_is_as_good_as_none", "--exact"])
        .env("STRIPE_FAKE_URL", "")
        .status()
        .unwrap();

    assert!(run.success());
}
