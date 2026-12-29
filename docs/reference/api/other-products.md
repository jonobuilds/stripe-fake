---
description: Methods for Terminal, Identity, Issuing, Climate, Financial Connections, reports and Sigma.
outline: deep
pageClass: api-reference
---

# Other products

What customers, banks and Stripe do in the products around payments. Each section links to the page that explains the product. [Treasury](/guide/treasury) has no methods here, because Stripe's own test helpers do everything.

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
public function presentsCard(string $card = '4242424242424242', int $tip = 0): WebhookEvent
```

`$card` is the number of one of [Stripe's test cards](https://docs.stripe.com/terminal/references/testing#simulated-test-cards), and some of them decline. `$tip` is what the customer adds to the amount.

Returns `terminal.reader.action_succeeded` or `terminal.reader.action_failed`. After `collectPaymentMethod()` it is `terminal.reader.action_updated`, and the reader waits for your code to confirm the payment.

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

## Identity checks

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

`$outputs` can have `first_name`, `last_name`, `dob`, `address`, `id_number`, `id_number_type` and `sex`. Whatever you leave out comes from Jenny Rosen of Stripe's documentation.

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
- **For the person**: `consent_declined`, `country_not_supported`, `device_not_supported`, `under_supported_age`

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
public function answers(bool $approved, ?int $amount = null): WebhookEvent
```

`$amount` is a lower amount that it approved, for a request with `is_amount_controllable`.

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
$stripe->reportRun($run->id)->succeeds("category,net_amount\ncharge,10.00\n");
```

```php [Signature]
public function succeeds(string $csv = ''): WebhookEvent
```

The file of the report has the size of `$csv`, but the fake does not serve what is in it. Returns `reporting.report_run.succeeded`.

### reportRun()->fails() <Badge type="info" text="Since 0.12.0" /> {#report-run-fails}

The `fails` method makes the report fail:

```php
$stripe->reportRun($run->id)->fails('No data.');
```

```php [Signature]
public function fails(string $message = 'The report could not be made.'): WebhookEvent
```

Returns `reporting.report_run.failed`.

### runScheduledQuery() <Badge type="info" text="Since 0.12.0" /> {#run-scheduled-query}

The `runScheduledQuery` method runs a query of Sigma that was scheduled in the Dashboard:

```php
$stripe->runScheduledQuery('Payments', 'select id from charges', "id\nch_1\n");
```

```php [Signature]
public function runScheduledQuery(string $title, string $sql, string $csv = '', ?string $error = null): WebhookEvent
```

The fake does not run `$sql`. `$csv` is what the query found, and `$error` says why it failed. Returns `sigma.scheduled_query_run.created`.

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
