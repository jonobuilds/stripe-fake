---
description: The exceptions that the fake throws for a mistake in a test or a request that it cannot answer.
outline: deep
pageClass: api-reference
---

# Exceptions

These are about the test, and never something that Stripe would say. What Stripe would say comes as stripe-php's own exceptions, such as `CardException`.

They do not extend stripe-php's exceptions, so code that catches `ApiErrorException` does not hide them. A problem with a request also fails the test at its end, even if your code catches everything.

All of them are in the namespace `JonoBuilds\StripeFake\Exceptions`.

## StripeFakeException {#stripe-fake-exception}

Extends PHP's `LogicException`. `LiveKeyRefused` and `UnsupportedRequest` extend it.

Thrown when a test asks for something that cannot happen, such as a refund that fails when there is none, a decline code that Stripe does not have, or a second `install()` in one test.

## Interrupted <Badge type="info" text="Since 0.16.0" /> {#interrupted}

Extends PHP's `Error`, so that code which catches every `Exception` does not hide it.

Stops your application in the middle of a webhook, when the test asked for that with [`webhooksArrive('interrupted')`](./events#webhooks-arrive). `deliverWebhooks` catches it and sends the webhook again.

## LiveKeyRefused {#live-key-refused}

Thrown when your code uses a live API key. Nothing is sent to Stripe, and the message never shows the whole key. Use a test key in your test environment.

## UnsupportedRequest {#unsupported-request}

Thrown when your code makes a request that the fake cannot answer, because it never guesses:

- an endpoint that is not [supported](/reference/endpoints). [`respondTo()`](./setup#respond-to) registers an answer of your own
- a parameter or a case that is not supported on that endpoint
- a [Stripe API version](/reference/versions) that is not supported
- an idempotency key that is used again after its first request failed, where Stripe does not document what it would answer
