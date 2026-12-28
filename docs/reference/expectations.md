---
description: The Pest expectations for money captured and refunded, and their PHPUnit equivalents.
---

# Expectations

Check what happened to the money, not which methods were called.

<!--@include: ../../README.md#expectations-->

## In PHPUnit

The same numbers are methods of the fake, for use with PHPUnit's own assertions.

| Method | Returns |
| --- | --- |
| `$stripe->captured('gbp')` | the total captured in this currency |
| `$stripe->timesCaptured()` | how many times money was captured |
| `$stripe->refunded('gbp')` | the total refunded in this currency |
| `$stripe->timesRefunded()` | how many refunds succeeded |
