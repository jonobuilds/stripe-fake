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

You can also give `address`, `id_number`, `id_number_type` and `sex`. To read them, expand `verified_outputs`:

```php
$client->identity->verificationSessions->retrieve($session->id, [
    'expand' => ['verified_outputs'],
])->verified_outputs->first_name; // Ada
```

::: warning Some results need a restricted key
Stripe shows a date of birth and an ID number only to a [restricted key](https://docs.stripe.com/identity/access-verification-results), and so does the fake. Expand `verified_outputs.dob` with a key such as `rk_test_example`.
:::

## Checks that fail

The `fails` method puts the session back at `requires_input`, so the person can try again:

```php
$stripe->verification($session->id)->fails('document_expired');

$client->identity->verificationSessions->retrieve($session->id)->last_error->code; // document_expired
```

Use a code that fits the checks of your session. A code about the selfie, for example, needs `require_matching_selfie`. The [API reference](/reference/api/other-products#verification-fails) lists them all.

## Checks that take a while

After the person has sent everything, Stripe can need some time. The `submits` method leaves the session at `processing`. Then call `verifies` or `fails`:

```php
$stripe->verification($session->id)->submits(); // identity.verification_session.processing
```

## Cancelling and deleting

`cancel()` and `redact()` work through stripe-php. A session that was redacted no longer has anything about the person. At Stripe that takes up to four days, and in the fake its status stays `processing`.

## What is not supported

- Verification flows, which are made in the Dashboard, and `related_person`.
- The photos of a document or a face. Their fields hold no file that you can fetch.
- Checks of an email address or a phone number, and sessions that a person abandons.
