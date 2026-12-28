---
description: What stripe-fake replaces, what it remembers during a test, and the problems it reports for you.
---

# How it works

stripe-php sends its requests through a small HTTP client that can be replaced. The fake replaces that client and nothing else. stripe-php still checks your parameters, builds its objects and throws its own exceptions, so your code runs as it does in production.

```text
your code  →  StripeClient  →  stripe-php  →  the fake, in place of the network
```

A mocked `StripeClient` returns whatever the test told it to, even when Stripe never would. The fake keeps track of the payment. It refuses to capture more than was authorised, to refund more than was paid, and to charge a card that belongs to someone else.

## It remembers, then forgets

Payments, customers, subscriptions, invoices and everything else exist until the test ends, so one part of your code can create a payment and another can capture it. Afterwards everything is cleared and stripe-php gets its normal client back.

## Stripe reports problems in two ways

Your code has to handle both, and it is easy to forget the second.

| | What happens | Example |
| --- | --- | --- |
| **An error response** | stripe-php throws an exception | a declined card throws `CardException` |
| **A normal response** | nothing is thrown, and `status` says that the payment is not complete | the bank wants the customer to authenticate, so the status is `requires_action` |

Code that only catches exceptions treats the second kind as paid. [Taking a card payment](/examples/card-payment) shows how to test for that.

## When the fake fails your test

- **An unsupported request.** The fake never guesses. It names the endpoint or parameter, and shows how to [register your own answer](/reference/outcomes#an-endpoint-the-fake-does-not-support).
- **A plan that was never used.** Your code did not do what the test expected.
- **A live key.** It is refused, and never printed in full.

These are reported at the end of the test even if your code catches the exception, so a broad `catch` cannot hide them.

## It follows Stripe, not only the documentation

The same scenarios were run against the fake and against Stripe test mode, and the fake was corrected wherever the two differed. Some of what Stripe does is not documented, so those cases are listed in [Where Stripe surprises you](/reference/differences).

Some things could not be compared. They are listed too, in [What it does not cover](/reference/limits).

::: warning Still check in Stripe test mode before you release
The fake is not Stripe. It makes your tests fast and lets you cause failures on purpose, but it cannot replace a last check against the real service.
:::
