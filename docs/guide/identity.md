---
description: Test Stripe Identity, from a document that is accepted to a selfie that does not match, without a real person.
---

# Identity checks

## Introduction <Badge type="info" text="Since 0.12.0" />

[Stripe Identity](https://docs.stripe.com/identity) checks that people are who they say they are. Your application makes a verification session, and the person sends a photo of their document on Stripe's page. In a test, the `verification` method does that and decides the result:

```php
$session = $client->identity->verificationSessions->create(['type' => 'document']);

$stripe->verification($session->id)->verifies();

$client->identity->verificationSessions->retrieve($session->id)->status; // verified
```

Your application makes no request for this, so it learns the result from a webhook.

## People who are verified

The person is Jenny Rosen, from Stripe's documentation, unless you say who it is:

```php
$event = $stripe->verification($session->id)->verifies([
    'first_name' => 'Ada',
    'last_name' => 'Lovelace',
    'dob' => ['day' => 10, 'month' => 12, 'year' => 1815],
]);

$event->type; // identity.verification_session.verified
```

You can also give `address`, `id_number`, `id_number_type` and `sex`, and `email` and `phone` when a flow checks them. To read them, expand `verified_outputs`:

```php
$client->identity->verificationSessions->retrieve($session->id, [
    'expand' => ['verified_outputs'],
])->verified_outputs->first_name; // Ada
```

::: warning Some results need a restricted key
Stripe shows a date of birth and an ID number only to a [restricted key](https://docs.stripe.com/identity/access-verification-results), and so does the fake. Expand `verified_outputs.dob` with a key such as `rk_test_example`.
:::

### Photos <Badge type="info" text="Since 0.14.0" />

The report names files for the document, and for the face with `require_matching_selfie`. You can look a file up and make a link to it. As at Stripe, the link has to expire within 30 seconds:

```php
$report = $client->identity->verificationReports->retrieve($session->last_verification_report);

$client->fileLinks->create(['file' => $report->document->files[0], 'expires_at' => time() + 20]);
```

The picture is a small grey square, because there is no person. A request for it through stripe-php gets it, and so does [`fileContent()`](/reference/api/other-products#file-content).

## Verification flows <Badge type="info" text="Since 0.14.0" />

A [verification flow](https://docs.stripe.com/identity/verification-flows) is made in the Dashboard and says what a session checks. In a test, the `verificationFlow` method makes one. Only a flow can check an email address and a phone number:

```php
$flow = $stripe->verificationFlow([
    'document' => ['require_matching_selfie' => true],
    'email' => ['require_verification' => true],
]);

$session = $client->identity->verificationSessions->create([
    'verification_flow' => $flow,
    'provided_details' => ['email' => 'ada@example.com'],
]);
```

## Checks that fail

The `fails` method puts the session back at `requires_input`, so the person can try again:

```php
$stripe->verification($session->id)->fails('document_expired');

$client->identity->verificationSessions->retrieve($session->id)->last_error->code; // document_expired
```

Use a code that fits the checks of your session. A code about the selfie, for example, needs `require_matching_selfie`. The [API reference](/reference/api/other-products#verification-fails) lists them all. For a person who leaves the page before the end, call `isAbandoned`.

## Checks that take a while

After the person has sent everything, Stripe can need some time. The `submits` method leaves the session at `processing`. Then call `verifies` or `fails`:

```php
$stripe->verification($session->id)->submits(); // identity.verification_session.processing
```

## Cancelling and deleting

`cancel()` and `redact()` work through stripe-php. A session that was redacted no longer has anything about the person. At Stripe that takes up to seven days, and its status is `processing` until then. The `isRedacted` method finishes it:

```php
$stripe->verification($session->id)->isRedacted();
```

## What is not supported

- `options` together with `verification_flow`, which Stripe does not document.
