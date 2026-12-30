---
description: Methods for Terminal, Identity, Issuing, Climate, Financial Connections, reports and Sigma.
outline: deep
pageClass: api-reference
---

# Other products

What customers, banks and Stripe do in the products around payments. Each section links to the page that explains the product. [Treasury](/guide/treasury) has only [`banksWith()`](#banks-with), because Stripe's own test helpers do the rest.

A method that does not fit the state of the object **throws** a [`StripeFakeException`](./exceptions#stripe-fake-exception) that says why.

Most methods return the [`WebhookEvent`](./events#webhook-event) that Stripe would send.

## Payments in person

### reader() <Badge type="info" text="Since 0.12.0" /> {#reader}

The `reader` method finds a card reader of [Terminal](/guide/terminal). Pass it the ID of the reader, and call one of the methods below on what it returns:

```php
$stripe->reader($reader->id)->presentsCard();
```

```php [Signature]
public function reader(string $id): ReaderTimes
```

### reader()->presentsCard() <Badge type="info" text="Since 0.12.0" /> {#reader-presents-card}

The `presentsCard` method holds a card against the reader. Your code has to send the reader a payment or a setup first:

```php
$stripe->reader($reader->id)->presentsCard('5555555555554444', tip: 200);
```

```php [Signature]
public function presentsCard(?string $card = null, int $tip = 0, ?string $network = null): WebhookEvent
```

`$card` is the number of one of [Stripe's test cards](https://docs.stripe.com/terminal/references/testing#simulated-test-cards), and some of them decline. Without it the card is a Visa card, or the one of Interac when nothing else can pay or be refunded. `$tip` is what the customer adds to the amount, and `$network` what they choose for an Australian card of [two networks](/guide/terminal#two-networks-in-australia): `eftpos_au`, `visa` or `mastercard`.

Returns `terminal.reader.action_succeeded` or `terminal.reader.action_failed`. After `collectPaymentMethod()` it is `terminal.reader.action_updated`, and the reader waits for your code to confirm the payment.

### reader()->typesCard() <Badge type="info" text="Since 0.14.0" /> {#reader-types-card}

The `typesCard` method types in the card of a customer who [orders by phone or mail](/guide/terminal#orders-by-phone-or-mail). The action has to have `process_config[moto]`:

```php
$stripe->reader($reader->id)->typesCard('5555555555554444');
```

```php [Signature]
public function typesCard(string $number = '4242424242424242'): WebhookEvent
```

Returns `terminal.reader.action_succeeded`, or `terminal.reader.action_failed` for a test card that is declined.

### reader()->declines() <Badge type="info" text="Since 0.12.0" /> {#reader-declines}

The `declines` method holds a card against the reader, and the bank says no:

```php
$stripe->reader($reader->id)->declines('insufficient_funds');
```

```php [Signature]
public function declines(string $declineCode = 'generic_decline'): WebhookEvent
```

`$declineCode` is one of the [decline codes](./planned-outcomes#decline-codes).

### reader()->cancels() <Badge type="info" text="Since 0.12.0" /> {#reader-cancels}

The `cancels` method presses the cancel button on the reader, which is there when your request had `enable_customer_cancellation`:

```php
$stripe->reader($reader->id)->cancels();
```

```php [Signature]
public function cancels(): WebhookEvent
```

### reader()->losesConnection() <Badge type="info" text="Since 0.12.0" /> {#reader-loses-connection}

The `losesConnection` method breaks the connection while the reader asks the bank:

```php
$stripe->reader($reader->id)->losesConnection();
```

```php [Signature]
public function losesConnection(): WebhookEvent
```

### reader()->entersInputs() <Badge type="info" text="Since 0.12.0" /> {#reader-enters-inputs}

The `entersInputs` method answers what the reader asks with `collectInputs()`:

```php
$stripe->reader($reader->id)->entersInputs(['large', null]);
```

```php [Signature]
public function entersInputs(array $answers = []): WebhookEvent
```

`$answers` are in the order of the questions. Each is a text, the ID of a choice, or null to skip the question. A question without an answer here gets one of the reader's own.

### reader()->timesOut() <Badge type="info" text="Since 0.12.0" /> {#reader-times-out}

The `timesOut` method lets the questions of `collectInputs()` go unanswered:

```php
$stripe->reader($reader->id)->timesOut();
```

```php [Signature]
public function timesOut(): WebhookEvent
```

### reader()->goesOffline() <Badge type="info" text="Since 0.12.0" /> {#reader-goes-offline}

The `goesOffline` method takes the reader's power or internet away. Every request to it then fails with `terminal_reader_offline`. Stripe sends no event:

```php
$stripe->reader($reader->id)->goesOffline();
```

```php [Signature]
public function goesOffline(): void
```

### reader()->comesOnline() <Badge type="info" text="Since 0.12.0" /> {#reader-comes-online}

The `comesOnline` method brings the reader back:

```php
$stripe->reader($reader->id)->comesOnline();
```

```php [Signature]
public function comesOnline(): void
```

### reader()->isBusy() <Badge type="info" text="Since 0.14.0" /> {#reader-is-busy}

The `isBusy` method makes the next request to the reader fail with `terminal_reader_busy`. The one after that works again:

```php
$stripe->reader($reader->id)->isBusy();
```

```php [Signature]
public function isBusy(): void
```

### reader()->answersTooLate() <Badge type="info" text="Since 0.14.0" /> {#reader-answers-too-late}

The `answersTooLate` method makes the next request to the reader fail with `terminal_reader_timeout`:

```php
$stripe->reader($reader->id)->answersTooLate();
```

```php [Signature]
public function answersTooLate(): void
```

### appReview() <Badge type="info" text="Since 0.14.0" /> {#app-review}

The `appReview` method finds a version of an app for your readers, which Stripe reviews before you can install it. Pass it the ID of the device asset version:

```php
$stripe->appReview($version->id)->approves();
```

```php [Signature]
public function appReview(string $id): AppReview
```

### appReview()->approves() <Badge type="info" text="Since 0.14.0" /> {#app-review-approves}

The `approves` method lets the version into deploy plans. Stripe sends no event:

```php
$stripe->appReview($version->id)->approves();
```

```php [Signature]
public function approves(): void
```

### appReview()->rejects() <Badge type="info" text="Since 0.14.0" /> {#app-review-rejects}

The `rejects` method keeps the version out of deploy plans. Stripe sends no event:

```php
$stripe->appReview($version->id)->rejects();
```

```php [Signature]
public function rejects(): void
```

## Identity checks

### verificationFlow() <Badge type="info" text="Since 0.14.0" /> {#verification-flow}

The `verificationFlow` method makes a [verification flow](https://docs.stripe.com/identity/verification-flows), as you do in the Dashboard, and returns its ID:

```php
$flow = $stripe->verificationFlow([
    'document' => ['require_matching_selfie' => true],
    'email' => ['require_verification' => true],
]);

$client->identity->verificationSessions->create(['verification_flow' => $flow]);
```

```php [Signature]
public function verificationFlow(array $checks): string
```

`$checks` can have `document`, `email`, `id_number` and `phone`, each with its options. An empty array is a check without options.

### verification() <Badge type="info" text="Since 0.12.0" /> {#verification}

The `verification` method finds a verification session of [Identity](/guide/identity). Pass it the ID of the session, and call one of the methods below on what it returns:

```php
$stripe->verification($session->id)->verifies();
```

```php [Signature]
public function verification(string $id): VerificationTimes
```

### verification()->submits() <Badge type="info" text="Since 0.12.0" /> {#verification-submits}

The `submits` method sends in the document, and Stripe is still checking it:

```php
$stripe->verification($session->id)->submits();
```

```php [Signature]
public function submits(): WebhookEvent
```

Returns `identity.verification_session.processing`.

### verification()->verifies() <Badge type="info" text="Since 0.12.0" /> {#verification-verifies}

The `verifies` method makes every check of the session pass:

```php
$stripe->verification($session->id)->verifies(['first_name' => 'Ada', 'last_name' => 'Lovelace']);
```

```php [Signature]
public function verifies(array $outputs = []): WebhookEvent
```

`$outputs` can have `first_name`, `last_name`, `dob`, `address`, `email`, `id_number`, `id_number_type`, `phone` and `sex`. An email address and a phone number need a [verification flow](#verification-flow) that checks them. Whatever you leave out comes from Jenny Rosen of Stripe's documentation.

Returns `identity.verification_session.verified`.

### verification()->fails() <Badge type="info" text="Since 0.12.0" /> {#verification-fails}

The `fails` method makes a check fail, so that the session waits for the person again:

```php
$stripe->verification($session->id)->fails('document_expired');
```

```php [Signature]
public function fails(string $code = 'document_unverified_other'): WebhookEvent
```

Returns `identity.verification_session.requires_input`. `$code` is one of these:

- **For a document**: `document_expired`, `document_type_not_supported`, `document_unverified_other`
- **For a selfie**: `selfie_document_missing_photo`, `selfie_face_mismatch`, `selfie_manipulated`, `selfie_unverified_other`
- **For an ID number**: `id_number_insufficient_document_data`, `id_number_mismatch`, `id_number_unverified_other`
- **For an email address or a phone number**: `email_unverified_other`, `email_verification_declined`, `phone_unverified_other`, `phone_verification_declined`
- **For the person**: `abandoned`, `consent_declined`, `country_not_supported`, `device_not_supported`, `under_supported_age`

### verification()->isAbandoned() <Badge type="info" text="Since 0.14.0" /> {#verification-is-abandoned}

The `isAbandoned` method lets the person leave before the end. It is the same as `fails('abandoned')`:

```php
$stripe->verification($session->id)->isAbandoned();
```

```php [Signature]
public function isAbandoned(): WebhookEvent
```

### verification()->isRedacted() <Badge type="info" text="Since 0.14.0" /> {#verification-is-redacted}

The `isRedacted` method finishes what your code asked for with `redact()`, which takes Stripe up to seven days. Stripe sent the event when you asked:

```php
$stripe->verification($session->id)->isRedacted();
```

```php [Signature]
public function isRedacted(): void
```

## Issued cards

### issuedCard() <Badge type="info" text="Since 0.12.0" /> {#issued-card}

The `issuedCard` method finds a card that your application issued with [Issuing](/guide/issuing). Pass it the ID of the card, and call one of the methods below on what it returns:

```php
$stripe->issuedCard($card->id)->requests(5000);
```

```php [Signature]
public function issuedCard(string $id): IssuedCardTimes
```

### issuedCard()->requests() <Badge type="info" text="Since 0.12.0" /> {#issued-card-requests}

The `requests` method pays with the card, so that Stripe asks your application whether that is all right:

```php
$stripe->issuedCard($card->id)->requests(5000, ['merchant_data' => ['category' => 'bakeries']]);
```

```php [Signature]
public function requests(int $amount, array $details = []): WebhookEvent
```

`$details` takes the other parameters of Stripe's test helper for [creating an authorisation](https://docs.stripe.com/api/issuing/authorizations/test_mode_create), such as `merchant_data` and `is_amount_controllable`.

Returns `issuing_authorization.request`. When the card is inactive or a spending control says no, Stripe does not ask, and it returns `issuing_authorization.created` with a declined authorisation.

### issuedCard()->answers() <Badge type="info" text="Since 0.12.0" /> {#issued-card-answers}

The `answers` method tells the fake what your application said to that event:

```php
$stripe->issuedCard($card->id)->answers(approved: true);
```

```php [Signature]
public function answers(bool $approved, ?int $amount = null, bool $sendsFraudChallenge = false): WebhookEvent
```

`$amount` is a lower amount that it approved, for a request with `is_amount_controllable`. `$sendsFraudChallenge` is for an answer that declines with `send_fraud_challenges`, so that Stripe asks the cardholder in a text message.

Returns `issuing_authorization.created`.

### issuedCard()->timesOut() <Badge type="info" text="Since 0.12.0" /> {#issued-card-times-out}

The `timesOut` method lets the two seconds go by that your application has for its answer. Stripe then decides:

```php
$stripe->issuedCard($card->id)->timesOut();
```

```php [Signature]
public function timesOut(bool $isApproved = false): WebhookEvent
```

`$isApproved` is what your settings at Stripe say about requests without an answer.

### issuedCard()->isDeclined() <Badge type="info" text="Since 0.12.0" /> {#issued-card-is-declined}

The `isDeclined` method pays with the card, and Stripe or the card network says no without asking your application:

```php
$stripe->issuedCard($card->id)->isDeclined(5000, 'insufficient_funds');
```

```php [Signature]
public function isDeclined(int $amount, string $reason = 'insufficient_funds'): WebhookEvent
```

`$reason` is `account_disabled`, `cardholder_verification_required`, `insecure_authorization_method`, `insufficient_funds`, `network_fallback`, `not_allowed`, `pin_blocked`, `suspected_fraud` or `verification_failed`.

### issuedCard()->isAddedTo() <Badge type="info" text="Since 0.12.0" /> {#issued-card-is-added-to}

The `isAddedTo` method adds the card to the wallet of a phone:

```php
$stripe->issuedCard($card->id)->isAddedTo('google_pay');
```

```php [Signature]
public function isAddedTo(string $wallet = 'apple_pay'): WebhookEvent
```

`$wallet` is `apple_pay`, `google_pay` or `samsung_pay`. Returns `issuing_token.created`.

### asksAboutPurchases() <Badge type="info" text="Since 0.14.0" /> {#asks-about-purchases}

The `asksAboutPurchases` method makes every purchase ask your application by itself, also those of Stripe's test helpers. Send the event to your webhook route in the function, and return the answer:

```php
$stripe->asksAboutPurchases(fn ($event) => ['approved' => $event->decoded()->data->object->pending_request->amount < 10000]);
```

```php [Signature]
public function asksAboutPurchases(Closure|bool|null $answer): void
```

Return `null` when your application does not answer in time. Pass `null` or `false` instead of a function to switch it off. On the [local server](/guide/local-server), pass `true`: it sends the event to your webhook endpoint, and reads the answer from the response.

### issuedCard()->entersPin() <Badge type="info" text="Since 0.14.0" /> {#issued-card-enters-pin}

The `entersPin` method pays with the card and its [PIN](/guide/issuing#pins):

```php
$stripe->issuedCard($card->id)->entersPin(5000, isRight: false);
```

```php [Signature]
public function entersPin(int $amount, bool $isRight = true, bool $isOffline = false, array $details = []): ?WebhookEvent
```

The third wrong PIN in a row blocks the card. With `$isOffline`, the terminal checks the PIN, and the third wrong one blocks only the PIN. `$details` are parameters of the test helper that creates an authorisation. Returns the event of the authorisation, or null when Stripe never heard of it.

### checksCardholders() <Badge type="info" text="Since 0.14.0" /> {#checks-cardholders}

The `checksCardholders` method makes Stripe look for the name of a person and their acceptance of the terms, before their cards work:

```php
$stripe->checksCardholders();
```

```php [Signature]
public function checksCardholders(): void
```

What is missing is in `requirements.past_due` of the cardholder.

### challengesFraud() <Badge type="info" text="Since 0.14.0" /> {#challenges-fraud}

The `challengesFraud` method switches on [fraud challenges](https://docs.stripe.com/issuing/controls/fraud-challenges). A purchase with a high risk of fraud is declined, and Stripe asks the cardholder in a text message:

```php
$stripe->challengesFraud();
```

```php [Signature]
public function challengesFraud(): void
```

### issuedCardholder() <Badge type="info" text="Since 0.14.0" /> {#issued-cardholder}

The `issuedCardholder` method finds a person who has a card. While something is wrong with them, all their cards are declined:

```php
$stripe->issuedCardholder($cardholder->id)->needs('individual.verification.document');
```

```php [Signature]
public function issuedCardholder(string $id): IssuedCardholderTimes
```

### issuedCardholder()->needs() <Badge type="info" text="Since 0.14.0" /> {#issued-cardholder-needs}

The `needs` method makes Stripe ask for more information. An update of the cardholder with all of it ends that:

```php
$stripe->issuedCardholder($cardholder->id)->needs('individual.dob.day', 'individual.dob.month', 'individual.dob.year');
```

```php [Signature]
public function needs(string ...$fields): WebhookEvent
```

The names are those that Stripe has in `requirements.past_due`. Returns `issuing_cardholder.updated`.

### issuedCardholder()->isUnderReview() <Badge type="info" text="Since 0.14.0" /> {#issued-cardholder-is-under-review}

The `isUnderReview` method lets Stripe look at the cardholder by hand:

```php
$stripe->issuedCardholder($cardholder->id)->isUnderReview();
```

```php [Signature]
public function isUnderReview(): WebhookEvent
```

### issuedCardholder()->isListed() <Badge type="info" text="Since 0.14.0" /> {#issued-cardholder-is-listed}

The `isListed` method says that the cardholder may be on a list of people that nobody may do business with:

```php
$stripe->issuedCardholder($cardholder->id)->isListed();
```

```php [Signature]
public function isListed(bool $isRejected = false): WebhookEvent
```

With `isRejected: true`, Stripe is sure, and it cannot be undone.

### issuedCardholder()->isCleared() <Badge type="info" text="Since 0.14.0" /> {#issued-cardholder-is-cleared}

The `isCleared` method ends whatever Stripe wanted:

```php
$stripe->issuedCardholder($cardholder->id)->isCleared();
```

```php [Signature]
public function isCleared(): WebhookEvent
```

### issuedDispute() <Badge type="info" text="Since 0.12.0" /> {#issued-dispute}

The `issuedDispute` method finds a dispute that your application made about a purchase. Pass it the ID of the dispute, and call one of the methods below on what it returns:

```php
$stripe->issuedDispute($dispute->id)->isWon();
```

```php [Signature]
public function issuedDispute(string $id): IssuedDisputeTimes
```

### issuedDispute()->isWon() <Badge type="info" text="Since 0.12.0" /> {#issued-dispute-is-won}

The `isWon` method gives the money back. Stripe sends `issuing_dispute.funds_reinstated` and `issuing_dispute.closed`:

```php
$stripe->issuedDispute($dispute->id)->isWon();
```

```php [Signature]
public function isWon(): void
```

### issuedDispute()->isLost() <Badge type="info" text="Since 0.12.0" /> {#issued-dispute-is-lost}

The `isLost` method lets the seller keep the money. Stripe sends `issuing_dispute.closed`:

```php
$stripe->issuedDispute($dispute->id)->isLost('refund_issued');
```

```php [Signature]
public function isLost(string $reason = 'transaction_authorized'): void
```

`$reason` is one of these:

- `cardholder_authentication_issuer_liability`
- `eci5_token_transaction_with_tavv`
- `excess_disputes_in_timeframe`
- `has_not_met_the_minimum_dispute_amount_requirements`
- `invalid_duplicate_dispute`
- `invalid_incorrect_amount_dispute`
- `invalid_no_authorization`
- `invalid_use_of_disputes`
- `merchandise_delivered_or_shipped`
- `merchandise_or_service_as_described`
- `not_cancelled`
- `other`
- `refund_issued`
- `submitted_beyond_allowable_time_limit`
- `transaction_3ds_required`
- `transaction_approved_after_prior_fraud_dispute`
- `transaction_authorized`
- `transaction_electronically_read`
- `transaction_qualifies_for_visa_easy_payment_service`
- `transaction_unattended`

### issuedDispute()->expires() <Badge type="info" text="Since 0.12.0" /> {#issued-dispute-expires}

The `expires` method ends a dispute that your application did not submit within 110 days. Stripe sends `issuing_dispute.closed`:

```php
$stripe->issuedDispute($dispute->id)->expires();
```

```php [Signature]
public function expires(): void
```

## Financial accounts

### banksWith() <Badge type="info" text="Since 0.14.0" /> {#banks-with}

The `banksWith` method makes a financial account of [Treasury](/guide/treasury) the bank account of your own Stripe account. Payouts then arrive there, and top-ups come from there:

```php
$stripe->banksWith($financialAccount->id);
```

```php [Signature]
public function banksWith(string $financialAccount): string
```

Returns the ID of the bank account. For a connected account, create an external account with the account number of its financial account instead.

## Bank connections

### connectBank() <Badge type="info" text="Since 0.12.0" /> {#connect-bank}

The `connectBank` method connects a bank account on Stripe's page, for a session of [Financial Connections](/guide/bank-connections):

```php
$bank = $stripe->connectBank($session->id, ['last4' => '1234']);
```

```php [Signature]
public function connectBank(string $session, array $details = []): ConnectedBankTimes
```

`$details` can have `category`, `display_name`, `institution_name`, `last4`, `subcategory` and `supported_payment_method_types`. The rest is Stripe's test bank.

Returns the connected account. Its property `$id` starts with `fca_`, and the methods below say what the bank does.

### connectedBank() <Badge type="info" text="Since 0.12.0" /> {#connected-bank}

The `connectedBank` method finds an account that was connected earlier:

```php
$bank = $stripe->connectedBank($accountId);
```

```php [Signature]
public function connectedBank(string $id): ConnectedBankTimes
```

### connectedBank()->refreshesBalance() <Badge type="info" text="Since 0.12.0" /> {#connected-bank-refreshes-balance}

The `refreshesBalance` method says how much money there is, after your code has asked for it:

```php
$bank->refreshesBalance(6000, available: 5000);
```

```php [Signature]
public function refreshesBalance(int $current, ?int $available = null, string $currency = 'usd'): WebhookEvent
```

`$available` is what the customer can spend, and the same as `$current` when you leave it out.

### connectedBank()->refreshesOwnership() <Badge type="info" text="Since 0.12.0" /> {#connected-bank-refreshes-ownership}

The `refreshesOwnership` method says whose account it is, after your code has asked for it:

```php
$bank->refreshesOwnership([['name' => 'Jenny Rosen', 'email' => 'jenny@example.com']]);
```

```php [Signature]
public function refreshesOwnership(array $owners = []): WebhookEvent
```

Each owner has a `name`, and can have an `email`, a `phone` and a `raw_address`. Without `$owners`, the account belongs to Jenny Rosen.

### connectedBank()->refreshesTransactions() <Badge type="info" text="Since 0.12.0" /> {#connected-bank-refreshes-transactions}

The `refreshesTransactions` method says what was paid, after your code has asked for it or subscribed to it:

```php
$bank->refreshesTransactions([['amount' => -1200, 'description' => 'Coffee']]);
```

```php [Signature]
public function refreshesTransactions(array $transactions): WebhookEvent
```

Each transaction can have an `amount`, a `currency`, a `description`, an `id`, a `transacted_at`, and the `status` `pending`, `posted` or `void`. An amount below zero left the account. Give the `id` of an earlier transaction to change it.

### connectedBank()->failsToRefresh() <Badge type="info" text="Since 0.12.0" /> {#connected-bank-fails-to-refresh}

The `failsToRefresh` method leaves your code's request without an answer from the bank:

```php
$bank->failsToRefresh('balance');
```

```php [Signature]
public function failsToRefresh(string $feature): WebhookEvent
```

`$feature` is `balance`, `ownership` or `transactions`.

### connectedBank()->isDeactivated() <Badge type="info" text="Since 0.12.0" /> {#connected-bank-is-deactivated}

The `isDeactivated` method takes away Stripe's access to the account, for example because the customer has a new password:

```php
$bank->isDeactivated();
```

```php [Signature]
public function isDeactivated(): WebhookEvent
```

### connectedBank()->isReactivated() <Badge type="info" text="Since 0.12.0" /> {#connected-bank-is-reactivated}

The `isReactivated` method connects the account again:

```php
$bank->isReactivated();
```

```php [Signature]
public function isReactivated(): WebhookEvent
```

### connectedBank()->willBeDeactivated() <Badge type="info" text="Since 0.14.0" /> {#connected-bank-will-be-deactivated}

The `willBeDeactivated` method says that the connection ends in some days, unless the customer connects the account again:

```php
$bank->willBeDeactivated(days: 60);
```

```php [Signature]
public function willBeDeactivated(?int $days = 30, string $cause = 'access_expired'): WebhookEvent
```

`$cause` is `access_expired`, `institution_requirement` or `unspecified`. With null for `$days`, the connection does not end after all.

Returns `financial_connections.account.expected_deactivation_date_updated`. Stripe sends `upcoming_deactivation` 30 days before the end, and the account becomes inactive when [time passes](/guide/time).

### connectedBank()->hasTokenizedNumber() <Badge type="info" text="Since 0.14.0" /> {#connected-bank-has-tokenized-number}

The `hasTokenizedNumber` method says that the bank gave a [tokenized account number](https://docs.stripe.com/financial-connections/tokenized-account-numbers), or changes its status:

```php
$bank->hasTokenizedNumber('deactivated');
```

```php [Signature]
public function hasTokenizedNumber(string $status = 'transactable'): WebhookEvent
```

`$status` is `pending`, `transactable`, `deactivated` or `expired`. With the last two, payment methods made from the account are blocked, and Stripe sends `payment_method.automatically_updated` about each.

Returns `financial_connections.account.account_numbers_updated`.

### connectedBank()->numberExpires() <Badge type="info" text="Since 0.14.0" /> {#connected-bank-number-expires}

The `numberExpires` method gives the tokenized account number an end:

```php
$bank->numberExpires(days: 60);
```

```php [Signature]
public function numberExpires(?int $days = 30): WebhookEvent
```

With null, it does not end after all. Stripe sends `upcoming_account_number_expiry` 30 days before, and the number expires when [time passes](/guide/time).

Returns `financial_connections.account.account_numbers_updated`.

### connectedBank()->givesToken() <Badge type="info" text="Since 0.14.0" /> {#connected-bank-gives-token}

The `givesToken` method returns a token for an external account of a connected account, as Stripe.js gives it in the browser:

```php
$token = $stripe->connectedBank($id)->givesToken(); // btok_...
```

```php [Signature]
public function givesToken(): string
```

The external account stops working when the [number of the bank account ends](/guide/bank-connections#account-numbers-that-end).

### connectedBank()->isDisconnected() <Badge type="info" text="Since 0.12.0" /> {#connected-bank-is-disconnected}

The `isDisconnected` method disconnects the account, as the customer can do on Stripe's page:

```php
$bank->isDisconnected();
```

```php [Signature]
public function isDisconnected(): WebhookEvent
```

## Reports and Sigma

### reportRun() <Badge type="info" text="Since 0.12.0" /> {#report-run}

The `reportRun` method finds a [financial report](/guide/reports) that your code asked for. Pass it the ID of the run, and call one of the two methods below on what it returns:

```php
$stripe->reportRun($run->id)->succeeds();
```

```php [Signature]
public function reportRun(string $id): ReportRunTimes
```

### reportRun()->succeeds() <Badge type="info" text="Since 0.12.0" /> {#report-run-succeeds}

The `succeeds` method makes the report ready:

```php
$stripe->reportRun($run->id)->succeeds();
```

```php [Signature]
public function succeeds(?string $csv = null): WebhookEvent
```

The file of the report tells what happened in the test, unless you give its content as `$csv`. Read it with [`fileContent()`](#file-content). Returns `reporting.report_run.succeeded`.

### reportRun()->fails() <Badge type="info" text="Since 0.12.0" /> {#report-run-fails}

The `fails` method makes the report fail:

```php
$stripe->reportRun($run->id)->fails('No data.');
```

```php [Signature]
public function fails(string $message = 'The report could not be made.'): WebhookEvent
```

Returns `reporting.report_run.failed`.

### reportType() <Badge type="info" text="Since 0.14.0" /> {#report-type}

The `reportType` method finds one type of report, by its ID:

```php
$stripe->reportType('balance.summary.1')->hasData(from: strtotime('2026-12-01'));
```

```php [Signature]
public function reportType(string $type): ReportTypeTimes
```

### reportType()->hasData() <Badge type="info" text="Since 0.14.0" /> {#report-type-has-data}

The `hasData` method says from when until when Stripe has data. A report about more than that is refused:

```php
$stripe->reportType('balance.summary.1')->hasData(from: strtotime('2026-12-01'));
```

```php [Signature]
public function hasData(int $from, ?int $until = null): WebhookEvent
```

Both are Unix timestamps. Without this method there is data from 2020 until the last whole hour.

Returns `reporting.report_type.updated`.

### runScheduledQuery() <Badge type="info" text="Since 0.12.0" /> {#run-scheduled-query}

The `runScheduledQuery` method runs a query of Sigma that was scheduled in the Dashboard:

```php
$stripe->runScheduledQuery('Payments', 'select id from charges');
```

```php [Signature]
public function runScheduledQuery(string $title, string $sql, ?string $csv = null, ?string $error = null): WebhookEvent
```

The fake [runs `$sql`](/guide/reports#what-the-query-reads) on what happened in the test, unless `$csv` says what the query found. `$error` says why it failed. Returns `sigma.scheduled_query_run.created`.

### hasSavedQuery() <Badge type="info" text="Since 0.14.0" /> {#has-saved-query}

The `hasSavedQuery` method saves a query of Sigma, which Stripe has only in the Dashboard:

```php
$id = $stripe->hasSavedQuery('Sales', 'select id from charges');
```

```php [Signature]
public function hasSavedQuery(string $name, string $sql): string
```

Returns the ID, which your application uses to [change the query](/guide/reports#saved-queries).

### fileContent() <Badge type="info" text="Since 0.14.0" /> {#file-content}

The `fileContent` method returns what is in a file, such as the CSV of a report or an upload of your application:

```php
$csv = $stripe->fileContent($run->result->id);
```

```php [Signature]
public function fileContent(string $id): string
```

The content of a file for an identity check is gone after the verification was redacted.

## Climate orders

### climateOrder() <Badge type="info" text="Since 0.12.0" /> {#climate-order}

The `climateOrder` method finds an order of [carbon removal](/guide/climate). Pass it the ID of the order, and call one of the methods below on what it returns:

```php
$stripe->climateOrder($order->id)->isDelivered();
```

```php [Signature]
public function climateOrder(string $id): ClimateOrderTimes
```

### climateOrder()->isDelivered() <Badge type="info" text="Since 0.12.0" /> {#climate-order-is-delivered}

The `isDelivered` method removes the carbon. The order gets a certificate and the details of its delivery:

```php
$stripe->climateOrder($order->id)->isDelivered();
```

```php [Signature]
public function isDelivered(): WebhookEvent
```

### climateOrder()->isDelayed() <Badge type="info" text="Since 0.12.0" /> {#climate-order-is-delayed}

The `isDelayed` method moves the expected delivery to a later year:

```php
$stripe->climateOrder($order->id)->isDelayed(years: 2);
```

```php [Signature]
public function isDelayed(int $years = 1): WebhookEvent
```

### climateOrder()->isSubstituted() <Badge type="info" text="Since 0.12.0" /> {#climate-order-is-substituted}

The `isSubstituted` method takes the carbon removal from another product, because the first one cannot deliver:

```php
$stripe->climateOrder($order->id)->isSubstituted('climsku_reverion_2027');
```

```php [Signature]
public function isSubstituted(string $product): WebhookEvent
```

### climateOrder()->isCanceled() <Badge type="info" text="Since 0.12.0" /> {#climate-order-is-canceled}

The `isCanceled` method lets Stripe cancel the order and give the money back, because no product can deliver:

```php
$stripe->climateOrder($order->id)->isCanceled();
```

```php [Signature]
public function isCanceled(): WebhookEvent
```

### climateProduct() <Badge type="info" text="Since 0.14.0" /> {#climate-product}

The `climateProduct` method finds a product of Climate, by its ID:

```php
$stripe->climateProduct('climsku_vaulted_2026')->isSoldOut();
```

```php [Signature]
public function climateProduct(string $id): ClimateProductTimes
```

### climateProduct()->isSoldOut() <Badge type="info" text="Since 0.14.0" /> {#climate-product-is-sold-out}

The `isSoldOut` method leaves nothing to order. Stripe sends no event:

```php
$stripe->climateProduct('climsku_vaulted_2026')->isSoldOut();
```

```php [Signature]
public function isSoldOut(): void
```

### climateProduct()->hasLeft() <Badge type="info" text="Since 0.14.0" /> {#climate-product-has-left}

The `hasLeft` method says how many metric tons are left. An order takes its tons away, and a cancelled one gives them back:

```php
$stripe->climateProduct('climsku_vaulted_2026')->hasLeft('2.5');
```

```php [Signature]
public function hasLeft(string $metricTons): void
```

### climateProduct()->costs() <Badge type="info" text="Since 0.14.0" /> {#climate-product-costs}

The `costs` method changes the price of a metric ton. Orders that exist keep theirs:

```php
$stripe->climateProduct('climsku_vaulted_2026')->costs(['usd' => 50000]);
```

```php [Signature]
public function costs(array $pricePerTon): WebhookEvent
```

The prices are in the smallest unit of each currency. The fake adds a fee of 3%, as Stripe does for its products.

Returns `climate.product.pricing_updated`.

### addClimateProduct() <Badge type="info" text="Since 0.14.0" /> {#add-climate-product}

The `addClimateProduct` method lets Stripe sell something new, with a `climate.product.created` event:

```php
$product = $stripe->addClimateProduct('Ocean 2030', 2030, ['usd' => 60000]);

$client->climate->orders->create(['product' => $product->id, 'metric_tons' => '1']);
```

```php [Signature]
public function addClimateProduct(string $name, int $year, array $pricePerTon, string $metricTons = '1000'): ClimateProductTimes
```

Returns the product, with its ID in the property `$id` and the methods above.
