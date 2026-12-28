---
description: Prove that a queue job never charges a customer twice when the connection fails.
---

# Retry without charging twice

A queued job takes a payment, and the connection drops. Did Stripe take the money? Your code cannot know. It has to try again, and trying again must not charge twice.

## The code

<<< ../../tests/Examples/PayOrderJob.php#code

## Whatever goes wrong, the customer pays once

The first case is the dangerous one. Stripe took the money, and the answer never arrived.

<<< ../../tests/Examples/PayOrderJobTest.php#setup

<<< ../../tests/Examples/PayOrderJobTest.php#failures

## What a missing key looks like

Remove the `idempotency_key` and the first case fails:

```text
Expected exactly 4500 gbp to be captured in total.
Captured:
  pi_ae341c5b03afab0c25e4a01e: 4500 gbp
  pi_93c333255eb8a6b23cbcac74: 4500 gbp
Failed asserting that 9000 is identical to 4500.
```

The key must be the same for every attempt at one payment, so build it from the order and not at random.

stripe-php can also retry by itself, through `max_network_retries`. The fake replaces the part that does so, and makes one attempt. It cannot test that setting.
