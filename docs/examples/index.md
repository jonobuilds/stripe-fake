---
description: Whole features with their tests, from a warehouse that charges on dispatch to a marketplace that pays its hosts.
---

# Real-world examples

Each page has a small but complete piece of an application, the ways it can go wrong, and the tests that prove it copes. The code on the thirteen plain PHP pages is part of the package's own test suite, so it runs on every supported version of stripe-php. The Laravel pages were run in a new Laravel 13 application, two of them with Cashier 16.

| If you | Read |
| --- | --- |
| take a card payment and need to handle declines and bank checks | [Take a card payment](/examples/card-payment) |
| charge only when the order leaves the warehouse | [Charge when the order ships](/examples/charge-on-dispatch) |
| learn about payments from Stripe's webhooks | [Fulfil orders from a webhook](/examples/webhooks) |
| refund orders, in full or by item | [Refund an order](/examples/refunds) |
| charge a saved card every month | [Charge a member every month](/examples/membership) |
| sell a subscription, and handle a renewal that fails | [Sell a subscription](/examples/subscription) |
| let customers change to a dearer plan | [Upgrade a subscription](/examples/plan-change) |
| send customers to Stripe's payment page | [Sell with Stripe Checkout](/examples/checkout) |
| show customers their saved cards | [Let customers manage their cards](/examples/saved-cards) |
| keep your prices in Stripe | [Sell at the price in Stripe](/examples/price-list) |
| take payments in a queue that retries | [Retry without charging twice](/examples/safe-retries) |
| take payments for other businesses | [Take a booking for a host](/examples/marketplace) |
| lose money to chargebacks | [Answer a chargeback](/examples/disputes) |
| use Laravel | [A Laravel checkout and webhook](/examples/laravel) |
| sell a membership with Laravel Cashier | [A membership with Laravel Cashier](/examples/cashier) |
| need queued charges, Checkout, refunds or trial reminders in Laravel | [Ideas for Laravel applications](/examples/laravel-ideas) |
| write JavaScript | [An Express application, Next.js and Playwright](/guide/javascript) |
| write Rust | [An axum application with webhooks](/guide/rust) |

`Order` stands in for the model in your own application:

<<< ../../tests/Examples/Order.php#code
