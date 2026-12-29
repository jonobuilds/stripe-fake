---
description: Test payments with the shared payment tokens that AI agents give to a shop, which are a preview of Stripe.
---

# Payments from AI agents

## Introduction

An AI agent that buys something for its customer does not give your shop a card. It gives you a [shared payment token](https://docs.stripe.com/agentic-commerce/concepts/shared-payment-tokens), and you charge that with a normal PaymentIntent. The token has a currency, a maximum amount and a time at which it expires.

::: warning A preview of Stripe
Shared payment tokens are in Stripe's preview API, so Stripe can still change them. A later release of stripe-fake may then change too.
:::

stripe-php has no classes for the tokens in its stable releases. Make those requests with the `request` method of its client, which works with Stripe too:

```php
$token = $client->request('post', '/v1/test_helpers/shared_payment/granted_tokens', [
    'payment_method' => 'pm_card_visa',
    'usage_limits' => [
        'currency' => 'usd',
        'max_amount' => 5000,
        'expires_at' => time() + 3600,
    ],
], []);
```

This is Stripe's own test helper. In your test it takes the place of the agent.

## Charging a token

Give the token to your code, which confirms a payment with it:

```php
$payment = $client->paymentIntents->create([
    'amount' => 5000,
    'currency' => 'usd',
    'confirm' => true,
    'payment_method_data' => ['shared_payment_granted_token' => $token->id],
]);

$payment->status; // succeeded
```

One payment uses a token up, even when it was for less than the maximum. Stripe then sends `shared_payment.granted_token.deactivated`:

```php
$event = $stripe->lastEvent('shared_payment.granted_token.deactivated');
```

To see what is left of a token, look it up:

```php
$client->request('get', "/v1/shared_payment/granted_tokens/{$token->id}", [], [])->deactivated_reason; // consumed
```

With `capture_method` set to `manual`, the token is used up when you capture the payment. No other payment can use it while the money is on hold. When you cancel the payment, the token can be used again.

## Payments that Stripe refuses

Stripe answers with an `InvalidRequestException`, and takes no money, when a payment:

- is for more than the maximum, or in another currency
- uses a token that was used up, has expired or was revoked
- has a `return_url`, because the agent gives that
- has `setup_future_usage`
- has `off_session`, unless the token is [recurring](#recurring-tokens)

## Declined cards and authentication

Make the token from one of [Stripe's test cards](https://docs.stripe.com/testing), or plan the outcome as for [any other payment](/guide/payments#declined-cards):

```php
$stripe->nextConfirmation()->declines('insufficient_funds');
```

A declined payment does not use the token up. You can try the same payment again, but only with the same token.

When the bank asks for authentication, the payment waits at `requires_action`, and the agent takes its customer there. Your test does that:

```php
$stripe->browser($payment->id)->completesAuthentication();
```

## Tokens that end early

An agent can take a token back. Stripe has a test helper for that:

```php
$client->request('post', "/v1/test_helpers/shared_payment/granted_tokens/{$token->id}/revoke", [], []);
```

Say when a token expires, or [let the time pass](/guide/time):

```php
$stripe->sharedPaymentToken($token->id)->expires();
```

Both send `shared_payment.granted_token.deactivated`. A payment that was on hold already can still be captured.

## Recurring tokens

A recurring token can be charged many times, also with `off_session`. Making one needs a `.preview` version of Stripe's API:

```php
$token = $client->request('post', '/v1/test_helpers/shared_payment/granted_tokens', [
    'payment_method' => 'pm_card_visa',
    'usage_limits' => [
        'currency' => 'usd',
        'max_amount' => 5000,
        'expires_at' => time() + 86400,
        'recurring_interval' => 'month',
    ],
], ['stripe_version' => '2026-09-30.preview']);
```

::: warning The limit of a month is not added up
Stripe documents `max_amount` as the limit for the whole month. Its test mode does not add up the payments of a month, so the fake refuses only a single payment above the maximum.
:::

The fake takes a `.preview` version only for the requests on this page, and only when it has the same date as a [supported version](/reference/versions). It answers as that version does.

## What is not supported

- Resolving a token to pay through another payment processor.
- Link Agent Wallet, which is the side of the agent.
- Tokens for anything but cards, and tokens with multicapture or incremental authorisation.
