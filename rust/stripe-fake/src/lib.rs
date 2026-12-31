#![doc = include_str!("../README.md")]
#![warn(missing_docs)]

mod http;
mod server;

use std::sync::atomic::{AtomicU64, Ordering};

use serde_json::{json, Value};

/// A Stripe of its own for one test.
///
/// Its methods wait for the server on this computer, which answers in about a millisecond, so they are not async.
/// They panic when the fake refuses what a test asks for, as an assertion does.
#[derive(Debug)]
pub struct StripeFake {
    url: String,
    key: String,
}

impl StripeFake {
    /// Starts the server, unless a test before this one did, and makes a new and empty Stripe.
    #[track_caller]
    #[must_use]
    pub fn start() -> Self {
        static NEXT: AtomicU64 = AtomicU64::new(0);
        let now = std::time::SystemTime::now()
            .duration_since(std::time::UNIX_EPOCH)
            .map_or(0, |since| since.as_nanos());
        let next = NEXT.fetch_add(1, Ordering::Relaxed);

        Self {
            url: server::url(),
            key: format!("sk_test_{now:x}x{:x}x{next:x}", std::process::id()),
        }
    }

    /// Takes the place of `https://api.stripe.com`.
    #[must_use]
    pub fn url(&self) -> &str {
        &self.url
    }

    /// The secret key for your application.
    #[must_use]
    pub fn key(&self) -> &str {
        &self.key
    }

    /// Makes something in Stripe before a test, such as a price. The names are those of Stripe's API: `recurring[interval]`.
    #[track_caller]
    pub fn create(&self, path: &str, params: &[(&str, &str)]) -> Value {
        let body: Vec<String> = params
            .iter()
            .map(|(name, value)| format!("{}={}", http::encode(name), http::encode(value)))
            .collect();
        self.send(
            "POST",
            path,
            "application/x-www-form-urlencoded",
            &body.join("&"),
        )
    }

    /// Reads something from Stripe, such as `/v1/customers`.
    #[track_caller]
    pub fn get(&self, path: &str) -> Value {
        self.send("GET", path, "application/x-www-form-urlencoded", "")
    }

    /// Calls any method of the [PHP class](https://jonobuilds.github.io/stripe-fake/reference/api/), for what has no method here.
    ///
    /// `$stripe->subscription('sub_123')->renews()` is `call(json!([["subscription", "sub_123"], ["renews"]]))`.
    #[track_caller]
    pub fn call(&self, steps: Value) -> Value {
        self.send("POST", "/_fake", "application/json", &steps.to_string())["result"].take()
    }

    /// Chooses how the next payment ends, whichever card is used.
    #[must_use]
    pub fn next_confirmation(&self) -> NextConfirmation<'_> {
        NextConfirmation(self)
    }

    /// Does what a customer does when their bank asks them to approve a payment.
    #[must_use]
    pub fn browser(&self, payment_intent: &str) -> Browser<'_> {
        Browser(self, payment_intent.to_owned())
    }

    /// Lets time go by, such as `32 days`, with everything that is due in it.
    #[track_caller]
    pub fn time_passes(&self, time: &str) {
        self.call(json!([["timePasses", time]]));
    }

    /// Lets time pass for a subscription.
    #[must_use]
    pub fn subscription(&self, id: &str) -> Subscription<'_> {
        Subscription(self, id.to_owned())
    }

    /// Does what a customer does on the page of a Checkout session.
    #[must_use]
    pub fn checkout(&self, session: &str) -> Checkout<'_> {
        Checkout(self, session.to_owned())
    }

    /// The last event of a type, such as `invoice.payment_failed`, to send to your application.
    #[must_use]
    pub fn last_event(&self, kind: &str) -> Event<'_> {
        Event(self, kind.to_owned())
    }

    /// Sends every event from now on to an address of your application, such as `http://127.0.0.1:3000/stripe/webhook`,
    /// signed with the secret that it checks with.
    ///
    /// The server only reaches your computer and its private network. Your application has to listen on a port for this:
    /// one that is only called within the test takes its events from [`StripeFake::last_event`].
    #[track_caller]
    pub fn send_webhooks_to(&self, url: &str, secret: &str) {
        self.send(
            "POST",
            "/_fake/webhooks",
            "application/json",
            &json!({ "url": url, "secret": secret }).to_string(),
        );
    }

    /// Waits until your application has answered every webhook, and tells how each went.
    ///
    /// In an async test, call it where it does not block the thread that your application runs on, such as in
    /// `tokio::task::spawn_blocking`.
    #[track_caller]
    pub fn webhooks(&self) -> Vec<Delivery> {
        Delivery::all(&self.send("GET", "/_fake/webhooks", "application/json", ""))
    }

    /// Sends every webhook that failed once more, as Stripe does some hours later, and waits as [`StripeFake::webhooks`] does.
    #[track_caller]
    pub fn retry_webhooks(&self) -> Vec<Delivery> {
        Delivery::all(&self.send("POST", "/_fake/webhooks/retry", "application/json", ""))
    }

    /// Everything that was taken in one currency, in its smallest unit.
    #[track_caller]
    pub fn captured(&self, currency: &str) -> i64 {
        self.number(json!([["captured", currency]]))
    }

    /// How many times money was taken.
    #[track_caller]
    pub fn times_captured(&self) -> i64 {
        self.number(json!([["timesCaptured"]]))
    }

    /// Everything that was refunded in one currency, in its smallest unit.
    #[track_caller]
    pub fn refunded(&self, currency: &str) -> i64 {
        self.number(json!([["refunded", currency]]))
    }

    /// How many refunds succeeded.
    #[track_caller]
    pub fn times_refunded(&self) -> i64 {
        self.number(json!([["timesRefunded"]]))
    }

    #[track_caller]
    fn number(&self, steps: Value) -> i64 {
        self.call(steps)
            .as_i64()
            .expect("a number from stripe-fake")
    }

    #[track_caller]
    fn send(&self, method: &str, path: &str, kind: &str, body: &str) -> Value {
        let answer = match http::send(&self.url, method, path, &self.key, kind, body) {
            Ok(answer) => answer,
            Err(error) => panic!("stripe-fake did not answer {method} {path}: {error}"),
        };
        if let Some(error) = answer.get("error") {
            panic!(
                "stripe-fake: {}",
                error["message"].as_str().unwrap_or("unknown error")
            );
        }
        answer
    }
}

/// Forgets this Stripe, and fails the test on what went wrong unseen.
impl Drop for StripeFake {
    fn drop(&mut self) {
        let answer = http::send(
            &self.url,
            "DELETE",
            "/_fake",
            &self.key,
            "application/json",
            "",
        );
        if std::thread::panicking() {
            return;
        }
        // Without an answer nobody knows what went wrong, so that is not a pass.
        let answer = match answer {
            Ok(answer) => answer,
            Err(error) => panic!("stripe-fake did not answer at the end of the test: {error}"),
        };
        let problems: Vec<String> = answer["problems"]
            .as_array()
            .unwrap_or_else(|| panic!("stripe-fake: {answer}"))
            .iter()
            .filter_map(|problem| problem.as_str().map(str::to_owned))
            .collect();
        assert!(problems.is_empty(), "stripe-fake: {}", problems.join("\n"));
    }
}

/// How the next payment ends. See [`StripeFake::next_confirmation`].
#[derive(Debug)]
pub struct NextConfirmation<'a>(&'a StripeFake);

impl NextConfirmation<'_> {
    /// The bank refuses the card, with one of [Stripe's decline codes](https://docs.stripe.com/declines/codes).
    #[track_caller]
    pub fn declines(&self, decline_code: &str) {
        self.0
            .call(json!([["nextConfirmation"], ["declines", decline_code]]));
    }

    /// The customer has to authenticate first.
    #[track_caller]
    pub fn requires_action(&self) {
        self.0
            .call(json!([["nextConfirmation"], ["requiresAction"]]));
    }

    /// Stripe takes the money, but the answer never reaches your application.
    #[track_caller]
    pub fn succeeds_but_loses_response(&self) {
        self.0
            .call(json!([["nextConfirmation"], ["succeedsButLosesResponse"]]));
    }

    /// The same for several answers, for an application whose Stripe library tries again by itself: otherwise its next
    /// try gets the saved answer.
    #[track_caller]
    pub fn succeeds_but_loses_responses(&self, times: u32) {
        self.0.call(json!([
            ["nextConfirmation"],
            ["succeedsButLosesResponse", times]
        ]));
    }
}

/// The customer, whose bank asks them to approve a payment. See [`StripeFake::browser`].
#[derive(Debug)]
pub struct Browser<'a>(&'a StripeFake, String);

impl Browser<'_> {
    /// The customer approves the payment.
    #[track_caller]
    pub fn completes_authentication(&self) {
        self.0
            .call(json!([["browser", self.1], ["completesAuthentication"]]));
    }

    /// The customer does not get past their bank.
    #[track_caller]
    pub fn fails_authentication(&self) {
        self.0
            .call(json!([["browser", self.1], ["failsAuthentication"]]));
    }
}

/// The time of a subscription. See [`StripeFake::subscription`].
#[derive(Debug)]
pub struct Subscription<'a>(&'a StripeFake, String);

impl Subscription<'_> {
    #[track_caller]
    fn call(&self, step: Value) {
        self.0.call(json!([["subscription", self.1], step]));
    }

    /// The next period begins, and is paid.
    #[track_caller]
    pub fn renews(&self) {
        self.call(json!(["renews"]));
    }

    /// The next period begins, and the bank refuses the card.
    #[track_caller]
    pub fn fails_to_renew(&self, decline_code: &str) {
        self.call(json!(["failsToRenew", decline_code]));
    }

    /// The free trial is over, and the first period is paid.
    #[track_caller]
    pub fn trial_ends(&self) {
        self.call(json!(["trialEnds"]));
    }

    /// Days go by within the period.
    #[track_caller]
    pub fn days_pass(&self, days: u32) {
        self.call(json!(["daysPass", days]));
    }

    /// The period of a cancelled subscription is over.
    #[track_caller]
    pub fn ends(&self) {
        self.call(json!(["ends"]));
    }
}

/// A Checkout page. See [`StripeFake::checkout`].
#[derive(Debug)]
pub struct Checkout<'a>(&'a StripeFake, String);

impl Checkout<'_> {
    /// The customer pays with a Visa card.
    #[track_caller]
    pub fn completes(&self) {
        self.0.call(json!([["checkout", self.1], ["completes"]]));
    }

    /// The customer pays with another test card, such as `pm_card_mastercard`.
    #[track_caller]
    pub fn completes_with(&self, card: &str) {
        self.0
            .call(json!([["checkout", self.1], ["completes", card]]));
    }

    /// The bank refuses the customer's card.
    #[track_caller]
    pub fn declines(&self, decline_code: &str) {
        self.0
            .call(json!([["checkout", self.1], ["declines", decline_code]]));
    }

    /// The customer never pays, and the session expires.
    #[track_caller]
    pub fn expires(&self) {
        self.0.call(json!([["checkout", self.1], ["expires"]]));
    }
}

/// An event for your application. See [`StripeFake::last_event`].
#[derive(Debug)]
pub struct Event<'a>(&'a StripeFake, String);

impl Event<'_> {
    /// Signs it as Stripe does, with the signing secret that your application checks with.
    #[track_caller]
    #[must_use]
    pub fn signed_with(&self, secret: &str) -> SignedWebhook {
        let webhook = self
            .0
            .call(json!([["lastEvent", self.1], ["signedWith", secret]]));
        let text = |name: &str| webhook[name].as_str().unwrap_or_default().to_owned();

        SignedWebhook {
            payload: text("payload"),
            signature: text("signature"),
        }
    }
}

/// A webhook request, ready to send to your application.
#[derive(Debug, Clone)]
pub struct SignedWebhook {
    /// The body. Any change to it breaks the signature.
    pub payload: String,
    /// The `Stripe-Signature` header.
    pub signature: String,
}

/// How a webhook reached your application. See [`StripeFake::webhooks`].
#[derive(Debug, Clone, PartialEq, Eq)]
#[non_exhaustive]
pub struct Delivery {
    /// The ID of its event.
    pub event: String,
    /// The type of its event, such as `invoice.paid`.
    pub kind: String,
    /// The ID of the endpoint that your application registered, or `None` for an address from [`StripeFake::send_webhooks_to`].
    pub endpoint: Option<String>,
    /// Where it went.
    pub url: String,
    /// Whether your application answered with a 2xx status.
    pub delivered: bool,
    /// The status that your application answered with.
    pub status: Option<u16>,
    /// Why there was no answer.
    pub error: Option<String>,
    /// How many times it was sent.
    pub attempts: u64,
}

impl Delivery {
    fn all(answer: &Value) -> Vec<Self> {
        let text = |value: &Value| value.as_str().map(str::to_owned);

        answer["webhooks"]
            .as_array()
            .into_iter()
            .flatten()
            .map(|one| Self {
                event: text(&one["event"]).unwrap_or_default(),
                endpoint: text(&one["endpoint"]),
                kind: text(&one["type"]).unwrap_or_default(),
                url: text(&one["url"]).unwrap_or_default(),
                delivered: one["delivered"].as_bool().unwrap_or_default(),
                status: one["status"]
                    .as_u64()
                    .and_then(|status| status.try_into().ok()),
                error: text(&one["error"]),
                attempts: one["attempts"].as_u64().unwrap_or_default(),
            })
            .collect()
    }
}
