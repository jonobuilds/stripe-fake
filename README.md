# stripe-fake

Test your Stripe code in Pest or PHPUnit through the real `stripe/stripe-php` library, with no network, no Stripe account and no extra server.

Your application keeps using `StripeClient`. The fake replaces only stripe-php's HTTP client, so stripe-php still builds its own objects and throws its own exceptions.

Read the [documentation](https://jonobuilds.github.io/stripe-fake/) for a guide, real-world examples and the [API reference](https://jonobuilds.github.io/stripe-fake/reference/api/).

> **This does not replace a check in Stripe test mode before you release.** The fake follows Stripe's documentation. It is not Stripe.
>
> Most of it was compared with Stripe test mode on 28 December 2026, and the fake was then corrected to match: payments, refunds, cards, products, subscriptions, invoices, discounts, tax rates, Checkout, payment links, the customer portal, quotes, schedules, credit notes, disputes, usage and the webhook events. Automatic tax, direct debits, payments that open another page such as iDEAL, accounts below `/v2`, application fees, transfers and their refunds were compared on 29 December 2026. Accounts made with `/v1/accounts`, the rest of Stripe Tax, card payments in the browser, card payments that stay `processing`, expired authorisations, failed connections and rate limits were not compared. See [what is not confirmed](#not-confirmed-against-stripe).
>
> **Status: early.** Names and behaviour may still change before version 1.0. A stripe-php version is listed as supported only once the full suite passes on it in GitHub Actions.

This is an unofficial package. It is not affiliated with or endorsed by Stripe or Pest.

## Installation

You need PHP 8.3 or later and one of the [stripe-php versions below](#versions).

```bash
composer require --dev jonobuilds/stripe-fake
```

Pest finds the plugin by itself, and Laravel needs no setup. PHPUnit needs one trait, which the next section describes.

## Quick start

```php
use JonoBuilds\StripeFake\StripeFake;

it('takes the money when the order ships', function () {
    $stripe = StripeFake::install();

    $payment = app(Checkout::class)->authorise(10000, 'gbp', 'pm_card_visa');
    app(Checkout::class)->ship($payment);

    expect($stripe)
        ->toHaveCaptured(10000, 'gbp')
        ->toHaveCapturedOnce();
});
```

Everything resets after each test. In PHPUnit, add the `JonoBuilds\StripeFake\PHPUnit\CleansUpStripeFake` trait to your test case and use `$stripe->captured('gbp')`, `$stripe->timesCaptured()`, `$stripe->refunded('gbp')` and `$stripe->timesRefunded()`. Pest tests kept outside the main tests directory need the trait too.

## Laravel Boost

The package includes a guideline and a skill for [Laravel Boost](https://laravel.com/docs/boost), so that AI assistants test with the fake and do not mock `StripeClient`. `php artisan boost:install` offers them, and so does `php artisan boost:update` if you already use Boost.

## Scenarios

Stripe reports problems in two ways, and your code has to handle both: an error response, which stripe-php throws, and a normal response whose `status` says the payment is not complete.

<!-- #region outcomes -->

### A declined card (402, throws `CardException`)

```php
$stripe->nextConfirmation()->declines('insufficient_funds');
```

Stripe's own test cards, such as `pm_card_visa_chargeDeclined`, work too.

### Authentication needed (200, status `requires_action`)

```php
$stripe->nextConfirmation()->requiresAction();
```

Nothing is thrown, so check the status. With `off_session` set, Stripe answers with a 402 and `authentication_required` instead, and so does the fake.

### The customer pays in the browser

With Stripe.js your application makes no request, and learns the result by looking the payment up.

```php
$stripe->browser($id)->pays();
$stripe->browser($id)->declines('insufficient_funds');
$stripe->browser($id)->leaves();                  // during authentication: requires_action
$stripe->browser($id)->completesAuthentication(); // after requires_action
$stripe->browser($id)->failsAuthentication();     // after requires_action
$stripe->browser($id)->staysProcessing();
```

A lookup never throws because a payment was declined. It returns `requires_payment_method`, with the reason in `last_payment_error`.

### A payment that takes days (200, status `processing`)

```php
$stripe->nextConfirmation()->staysProcessing();

// Later, once your code has seen that the payment is not complete:
$stripe->lastPayment()->settles();
$stripe->lastPayment()->failsToSettle();
```

The money counts as captured only once it settles. `lastPayment()` is the payment attempted last.

### Direct debits: Bacs, SEPA and US bank accounts

Pay with one of Stripe's [test accounts](https://docs.stripe.com/payments/bacs-debit/accept-a-payment#test-integration), such as `pm_bacsDebit_success`, `pm_sepaDebit_success_de` or `pm_usBankAccount_success`. The payment is `processing` at once, and the money comes days later:

```php
$payment = $client->paymentIntents->create([
    'amount' => 2000, 'currency' => 'gbp', 'confirm' => true,
    'payment_method' => 'pm_bacsDebit_success', 'payment_method_types' => ['bacs_debit'],
]);

$stripe->lastPayment()->settles();       // or failsToSettle(), with the reason of an account such as pm_bacsDebit_insufficientFunds
```

They pay invoices and subscriptions too. As at Stripe, a subscription is `active` while its first payment is on its way and its invoice is `open`. When the money does not come, it is `past_due`:

```php
$client->customers->update($customer->id, ['invoice_settings' => ['default_payment_method' => $account->id]]);
$subscription = $client->subscriptions->create(['customer' => $customer->id, 'items' => [['price' => $price->id]]]);

$stripe->lastPayment()->failsToSettle(); // past_due, and Stripe sends invoice.payment_failed
```

With several payments on their way, name the one you mean: `lastPayment($payment->id)`. In the browser, `browser($id)->staysProcessing('pm_bacsDebit_success')` pays from an account and `browserSetup($id)->savesBankAccount('pm_bacsDebit_success')` saves it. Bacs needs one of these or Checkout to save an account, because only a page of Stripe can ask for the mandate.

`pm_usBankAccount_failMicrodeposits` first asks the customer to confirm two small amounts:

```php
$client->paymentIntents->verifyMicrodeposits($id, ['amounts' => [32, 45]]); // or ['descriptor_code' => 'SM11AA']
$stripe->lastPayment()->settles();                                          // the money arrives some days later
```

### Klarna, iDEAL and others that open another page

`amazon_pay`, `bancontact`, `eps`, `ideal`, `klarna`, `p24`, `pay_by_bank`, `paypal`, `revolut_pay` and `twint` send the customer to a page of the provider. The payment waits with `requires_action`, and `next_action` has the address:

```php
$payment = $client->paymentIntents->create([
    'amount' => 2000, 'currency' => 'gbp', 'confirm' => true, 'return_url' => 'https://example.com/thanks',
    'payment_method_data' => ['type' => 'klarna'], 'payment_method_types' => ['klarna'],
]);

$stripe->browser($payment->id)->completesAuthentication(); // the customer approves the payment there
$stripe->browser($payment->id)->failsAuthentication();     // or not
```

When the page of your application confirms the payment, `browser($id)->pays('klarna')` does all of it. From API version 2026-09-30.endive on, `payment_method_types` is called `allowed_payment_method_types`.

### Bank transfers

A payment with `customer_balance` waits for a bank transfer. `testHelpers->customers->fundCashBalance()` is the transfer, and Stripe uses the money for the payment that waits. A customer whose `reconciliation_mode` is `manual` keeps it until you call `paymentIntents->applyCustomerBalance()`. When several payments wait for money that a cancelled payment gives back, the fake does not choose one, and the test stops.

Bank transfers do not pay invoices or subscriptions in the fake, and cannot be refunded. A US bank account that waits for microdeposits has to be verified before it can be attached to a customer or pay an invoice.

### A refused capture

```php
$stripe->nextCapture()->isRejected();
```

The authorisation has expired. No money is taken, the payment becomes `canceled`, and `charge.expired` and `payment_intent.canceled` are sent.

### Refunds

Refunds work without any planning. Stripe's rules apply: several partial refunds are allowed, but never more than was captured.

```php
$stripe->nextRefund()->isRejected('charge_already_refunded'); // 400, throws InvalidRequestException
$stripe->nextRefund()->staysPending();                        // 200, status pending
```

### A refund that fails later

Stripe can report a refund as `succeeded` and still mark it as `failed` days afterwards. Nothing is thrown, so your code learns of it from a webhook or by looking the refund up.

```php
$stripe->lastRefund()->fails('lost_or_stolen_card');
$stripe->lastRefund()->succeeds(); // only for a pending refund
```

A pending or failed refund does not count as refunded. `pm_card_pendingRefund` and `pm_card_refundFail` work too, but time does not pass in a test, so call `succeeds()` or `fails()` yourself.

### Saving a card and charging it later

Customers and cards are remembered, so your code can save a card in one step and charge it in another. This needs no planning.

```php
$customer = $client->customers->create(['email' => 'sam@example.com']);
$card = $client->paymentMethods->attach('pm_card_visa', ['customer' => $customer->id]);

$client->paymentIntents->create([
    'amount' => 2500, 'currency' => 'gbp', 'customer' => $customer->id,
    'payment_method' => $card->id, 'off_session' => true, 'confirm' => true,
]);
```

Here `$client` is your own `StripeClient`. A card can also be saved with a SetupIntent, or by a payment with `setup_future_usage`. Either way it is attached only once that succeeds.

A card that belongs to another customer, or that was detached, is never charged. stripe-php throws `InvalidRequestException`. A card used without a customer cannot be used a second time.

### Setting up a card with a SetupIntent

```php
$stripe->nextSetup()->declines('insufficient_funds'); // 402, throws CardException
$stripe->nextSetup()->requiresAction();               // 200, status requires_action
$stripe->nextSetup()->succeedsButLosesResponse();     // the card is saved, but your code never hears of it
```

When the customer saves the card in the browser, your code learns of it by looking the SetupIntent up:

```php
$stripe->browserSetup($id)->savesCard();
$stripe->browserSetup($id)->savesBankAccount('pm_bacsDebit_success');
$stripe->browserSetup($id)->declines('insufficient_funds');
$stripe->browserSetup($id)->leaves();                  // during authentication: requires_action
$stripe->browserSetup($id)->completesAuthentication(); // after requires_action
$stripe->browserSetup($id)->failsAuthentication();     // after requires_action
```

### Listing and changing saved cards

A customer's cards are listed as Stripe lists them, newest first and ten at a time, so a test shows whether your code reads every page.

```php
$client->customers->allPaymentMethods($customer->id);
$client->paymentMethods->update($card->id, ['card' => ['exp_month' => 5, 'exp_year' => 2031]]);
```

To create a card, use a test token such as `tok_visa`. Card numbers are refused, because Stripe refuses them too unless your account may handle them.

### Products and prices

```php
$price = $client->prices->create([
    'currency' => 'gbp', 'unit_amount' => 1200, 'lookup_key' => 'mug', 'product_data' => ['name' => 'Blue mug'],
]);

$client->prices->all(['lookup_keys' => ['mug'], 'expand' => ['data.product']]);
```

Stripe's rules apply. The amount of a price cannot change, a lookup key belongs to one price, and a product that has a price cannot be deleted.

### Subscriptions

A subscription takes its first payment, or starts a trial, as it does in Stripe. `nextConfirmation()` and the test cards decide how that payment goes.

```php
$subscription = $client->subscriptions->create([
    'customer' => $customer->id,
    'items' => [['price' => $price->id]],
    'payment_behavior' => 'default_incomplete',
    'expand' => ['latest_invoice.confirmation_secret'],
]);

$subscription->status; // incomplete, until the customer pays
```

| First payment | Status | Invoice |
| --- | --- | --- |
| succeeds | `active` | `paid` |
| is declined, or needs authentication | `incomplete` | `open` |
| is left to the customer with `default_incomplete` | `incomplete` | `open` |
| fails with `error_if_incomplete` | none, stripe-php throws `CardException` | none |
| is not due yet, because of a trial | `trialing` | `paid`, with a total of 0 |

When the customer pays with `$stripe->browser($id)->pays()`, the subscription becomes `active` and the invoice `paid`. The ID of the payment is the part of `client_secret` before `_secret_`.

Invoice items that wait for the customer go on this first invoice, also during a trial. A subscription that starts from Checkout or a quote leaves them for its next invoice, as at Stripe.

### Changing a plan

Changes of price, quantity, items, trial and billing date are prorated to the second, as Stripe does. `daysPass()` moves a subscription on within its period, so that there is something to prorate:

```php
$stripe->subscription($subscription->id)->daysPass(10);

$client->subscriptions->update($subscription->id, [
    'items' => [['id' => $subscription->items->data[0]->id, 'price' => $dearer->id]],
    'proration_behavior' => 'always_invoice',
    'payment_behavior' => 'pending_if_incomplete',
]);
```

`invoices->createPreview()`, or `invoices->upcoming()` before stripe-php 17, says beforehand what it will cost. With `pending_if_incomplete` a payment that fails leaves the old plan in place. The customer pays the invoice within 23 hours, or `expires()` gives the change up.

Subscriptions can also be paused and resumed, end on a date, take discounts and tax rates, send their invoices by email, and follow a schedule. Previews can show what the end of a subscription costs, with `cancel_at`, `cancel_at_period_end` or `cancel_now`.

### Billing modes

`billing_mode` is `classic` or `flexible`, for subscriptions, schedules, quotes, Checkout and previews. Without it, the default of your API version applies: `flexible` from 2025-09-30.clover, and `classic` before. The two modes prorate and bill in different ways, and so does the fake. `$client->subscriptions->migrate()` moves a subscription to `flexible`.

### Laravel Cashier

Cashier 15 and 16 work with the fake, and need nothing special. Their subscriptions, single charges, invoices, Checkout sessions, the billing portal and webhooks were tried with these versions:

| Cashier | with stripe-php |
| --- | --- |
| 16.12 | 21.3.3 |
| 15.8 | 16.6.1 |
| 15.5 | 16.2.0 |
| 15.4 | 13.18.1 |
| 15.0 | 13.0.0 |

Cashier 14 and older need a stripe-php release that the fake does not support, so Composer cannot install them together.

`reportMeterEvent()`, which came with a later release of Cashier 15, works too, and so does `reportUsage()` of Cashier 15. `anchorBillingCycleOn()` also works in Checkout.

### Renewals and failed payments

Time does not pass in a test. `subscription()` does what would take weeks, and sends the events that Stripe sends:

```php
$subscription = $stripe->subscription($subscriptionId);

$subscription->renews();                           // a new invoice, paid with the default card
$subscription->failsToRenew('insufficient_funds'); // past_due, and Stripe will try again
$subscription->retries();                          // active again, if the card works now
```

`renews()`, `retries()` and `trialEnds()` charge the card that the customer has, so a test card that declines makes them fail. To choose the outcome yourself, use the others.

| Call | What happens | Status after it |
| --- | --- | --- |
| `renews()` | the period is over, and Stripe charges the card | `active`, or `past_due` when that fails |
| `failsToRenew('lost_card')` | the period or trial is over, and the card is declined | `past_due` |
| `renewalRequiresAction()` | the period or trial is over, and the bank asks for authentication | `past_due`, until the customer completes it |
| `retries()` | Stripe tries the latest invoice again | `active`, or still `past_due` |
| `retryFails('lost_card')` | Stripe tries again, and the card is declined | `past_due` |
| `stopsRetrying('canceled')` | the last retry fails. The settings of your Stripe account decide what follows, so the test names it | `canceled`, `unpaid` or `past_due` |
| `trialEnds()` | Stripe charges the card, or does what `trial_settings` says without one | `active`, `past_due`, `paused` or `canceled` |
| `trialWillEnd()` | the trial ends in three days. Returns the event | `trialing` |
| `willRenew()` | Stripe announces the renewal, some days before it. Returns the event `invoice.upcoming` | the same |
| `daysPass(10)` | some days of the current period go by | the same |
| `expires()` | the first payment, or the one for a change of plan, was not made within 23 hours | `incomplete_expired`, or the same as before the change |
| `ends()` | the period is over after `cancel_at_period_end`, or the day of `cancel_at` has come. What was used, and prorations that waited, are billed on a last invoice. Returns the event | `canceled` |

The customer can also pay the open invoice, through your application or with `$stripe->browser($id)->pays()`. The subscription is `active` again once its latest invoice is paid.

`subscriptionSchedule($id)` has `starts()` and `phaseEnds()` for the phases of a schedule.

Stripe makes the invoice of a renewal as a draft, and charges the card an hour later. The fake does both at once, so your code never finds the draft, but `invoice.created` shows it. The times on the subscription and its invoices move on, while the clock of your test does not.

### Test clocks

If your tests already use Stripe's test clocks, they work too. Advancing one renews, retries, expires and ends everything that its customers have, in order of time:

```php
$clock = $client->testHelpers->testClocks->create(['frozen_time' => time()]);
$customer = $client->customers->create(['test_clock' => $clock->id]);
// ... subscribe the customer ...
$client->testHelpers->testClocks->advance($clock->id, ['frozen_time' => strtotime('+32 days')]);
```

Unlike with `renews()`, the invoice of a renewal stays a draft for an hour, as at Stripe. The clock is `ready` when you next look at it. `invoice.upcoming` is sent seven days before a renewal. How often a declined card is tried again is a setting of your account, so the test stops at the last retry and asks you to decide with `stopsRetrying()`.

### Paying by use

From stripe-php 13.16, create a meter, a metered price and meter events. Releases before 17 can also report usage records. The next invoice bills what was used:

```php
$client->billing->meterEvents->create([
    'event_name' => 'api_calls', 'payload' => ['stripe_customer_id' => $customer->id, 'value' => '25'],
]);
$stripe->subscription($subscription->id)->renews();
```

From stripe-php 16, `$client->v2->billing->meterEvents` and `meterEventStream` report usage for the same meters. A stream needs the token of a `meterEventSession` as its API key. Stripe accepts a stream before it looks up the meters and customers, and drops the events that are wrong. The fake fails the test for them.

Stripe takes some minutes to count meter events. The fake counts them at once.

Tiered prices (graduated and volume, with flat amounts) and `transform_quantity` are charged as Stripe does, with a line for each tier and for each flat amount. As in Stripe, `tiers` is only there when you expand it, and a metered price takes no quantity in Checkout.

### Checkout, payment links and the customer portal

Your code creates the session, and the test acts for the customer on Stripe's page:

```php
$stripe->checkout($session->id)->completes();                     // pays, subscribes or saves the card
$stripe->checkout($session->id)->completes('pm_card_mastercard');
$stripe->checkout($session->id)->completes('klarna');               // or another type that opens a page
$stripe->checkout($session->id)->completes('pm_bacsDebit_success'); // complete but unpaid, until lastPayment()->settles()
$stripe->checkout($session->id)->declines('insufficient_funds');  // the page stays open
$stripe->checkout($session->id)->expires();                       // nobody paid in time

$stripe->openPaymentLink($link->id)->completes();
```

Before that, the customer can fill in the page:

```php
$stripe->checkout($session->id)->entersPromotionCode('SPRING25'); // needs allow_promotion_codes
$stripe->checkout($session->id)->choosesShipping('Courier');      // the name or ID of a shipping option
$stripe->checkout($session->id)->choosesAmount(2500);             // for a price with custom_unit_amount
$stripe->checkout($session->id)->completes(details: [
    'shipping' => ['name' => 'Alex', 'address' => ['line1' => '1 High Street', 'country' => 'GB']],
]);
```

A code, an address or an amount that Stripe would refuse stops the test and says why.

A subscription can be billed on a day of your choice. The customer pays for the time until then, or nothing with `proration_behavior` set to `none`:

```php
$session = $client->checkout->sessions->create([
    'mode' => 'subscription',
    'line_items' => [['price' => $price->id, 'quantity' => 1]],
    'subscription_data' => ['billing_cycle_anchor' => strtotime('+10 days'), 'proration_behavior' => 'none'],
    'success_url' => 'https://example.com/thanks',
]);
$stripe->checkout($session->id)->completes(); // payment_status is no_payment_required, and the page still asks for a card
```

As at Stripe, a coupon with `amount_off` works with such a date only when nothing is paid until then. From stripe-php 20.3, `billing_cycle_anchor_config` names a day of the month instead. Completing a session after its date stops the test.

When the page asks for a shipping address (`shipping_address_collection`) and the test gives none, `completes()` goes on without it. To make it fail the test instead:

```php
$stripe->requiresShippingAddress();
```

### Amounts and currencies

Stripe refuses to charge less than a minimum, such as 30 pence, 50 US cents or 50 euro cents, and so does the fake: 400 `amount_too_small`. An invoice below it is not charged. Its amount goes onto the customer's balance, and the next invoice takes it.

When the amount does not matter to a test, turn the minimum off for the rest of it. Real Stripe still refuses these amounts:

```php
$stripe->acceptsSmallAmounts();
```

Prices, coupons and shipping rates can have `currency_options`. The `currency` of a Checkout session, a payment link, a subscription or a preview chooses among them. A subscription in Checkout is in the currency of its customer when they have one, and Stripe refuses prices without it. An invoice item takes its currency from the request, then from its invoice, then from its customer when the price has that currency.

Portal sessions and configurations are created, but there is no page behind them. Make the change that the customer would make through stripe-php.

### Invoices, credit notes and quotes

One-off invoices are drafted, finalised, sent, paid, voided and credited as at Stripe, with discounts, tax rates and the customer's balance. A quote becomes an invoice, a subscription or a schedule when it is accepted.

```php
$invoice = $client->invoices->create(['customer' => $customer->id, 'currency' => 'gbp']);
$client->invoiceItems->create(['customer' => $customer->id, 'invoice' => $invoice->id, 'amount' => 5000, 'currency' => 'gbp']);

$client->invoices->pay($invoice->id)->status; // paid
```

### Disputes, fraud warnings and reviews

```php
$dispute = $stripe->disputePayment($payment->id, 'product_not_received');

$dispute->isWon();  // the money comes back
$dispute->isLost(); // or it stays with the customer

$stripe->warnOfFraud($payment->id); // radar.early_fraud_warning.created
$stripe->openReview($payment->id);  // review.opened
```

The test cards for disputes work as well, such as `pm_card_createDispute`, and so does the evidence `winning_evidence` and `losing_evidence`. Fetch the dispute of such a payment with `disputes->all()`, and pass its ID to `$stripe->dispute()` to decide it yourself.

### Balance and payouts

Money that a payment takes is `pending` at first. The fake charges no Stripe fees, so the whole amount arrives.

```php
$stripe->fundsBecomeAvailable();
$stripe->payout($payout->id)->arrives(); // or fails('account_closed')
$stripe->topUp($topUp->id)->succeeds();  // or fails()
```

### Automatic tax

`automatic_tax` works on invoices, subscriptions, Checkout Sessions, payment links, quotes and invoice previews. The fake knows no tax rates, so say first what Stripe charges:

```php
$stripe->chargesTax(20);                  // everywhere
$stripe->chargesTax(20, country: 'GB');   // or only there, and nothing in countries that you do not name

$invoice = $client->invoices->create(['customer' => $customer->id, 'automatic_tax' => ['enabled' => true]]);
```

As at Stripe, the tax depends on where the customer is: their shipping address, else their billing address, else their card. In the United States an address needs a postal code. Without a place, an invoice stays a draft (`requires_location_inputs`), and a subscription is refused with `customer_tax_location_invalid`. A renewal without a place is billed without tax, and switches automatic tax off.

Prices need a `tax_behavior`, or the tax settings a default. A Checkout page asks for the address, so give it one:

```php
$stripe->checkout($session->id)->completes(details: ['address' => ['country' => 'GB', 'postal_code' => 'LS1 1AA']]);
```

`chargesTax()` also says what `tax->calculations` answers. Tax rates that you create yourself need no planning.

### Expanding objects

`expand` puts the whole object in the place of its ID, up to four levels deep, on every supported endpoint that returns an object or a list.

```php
$payment = $client->paymentIntents->retrieve($id, ['expand' => ['latest_charge', 'customer']]);

$payment->latest_charge->payment_method_details->card->last4; // 4242
```

A name that cannot be expanded gets Stripe's error, and then no money is taken. Asking for an object that the fake does not have, such as `mandate`, fails the test.

### Lists and search

Lists take the same filters as at Stripe, and return the newest first, ten at a time. `autoPagingIterator()` works. Search understands Stripe's query language for charges, customers, invoices, payments, prices, products and subscriptions:

```php
$client->paymentIntents->search(['query' => "status:'succeeded' AND metadata['order']:'1001'"]);
```

They only contain what the test or your code created before. Search finds a new object at once, while Stripe can take a minute.

### Test cards for saved cards

| Test card | What it does |
| --- | --- |
| `pm_card_chargeCustomerFail` | can be attached, but every charge is declined |
| `pm_card_authenticationRequired` | always asks for authentication, so off-session charges fail with `authentication_required` |
| `pm_card_authenticationRequiredOnSetup` | the same, until it has been set up for off-session use |
| `pm_card_authenticationRequiredSetupForOffSession` | off-session charges succeed, and on-session ones ask for authentication |

<!-- #endregion outcomes -->

### Webhooks

<!-- #region webhooks -->

The fake keeps the events that Stripe would have sent. It delivers nothing, so sign an event and send it to your own webhook route:

```php
$webhook = $stripe->lastEvent('payment_intent.succeeded')->signedWith('whsec_test');

$webhook->payload;   // the request body, to send unchanged
$webhook->signature; // the Stripe-Signature header
```

The secret must be the one that your application checks with. The result passes `Stripe\Webhook::constructEvent()`. In a Laravel test, for example:

```php
$this->call('POST', '/stripe/webhook', server: [
    'HTTP_STRIPE_SIGNATURE' => $webhook->signature,
    'CONTENT_TYPE' => 'application/json',
], content: $webhook->payload)->assertOk();
```

What happens later returns its event directly:

```php
$stripe->lastRefund()->fails('lost_or_stolen_card'); // refund.failed
$stripe->lastRefund()->succeeds();                   // refund.updated
$stripe->lastPayment()->settles();                   // payment_intent.succeeded
$stripe->lastPayment()->failsToSettle();             // payment_intent.payment_failed
```

Before API version 2024-10-28.acacia (stripe-php 16.2), both refund events are `charge.refund.updated`, because card refunds had no `refund.*` events then.

- **Order and repeats:** Stripe may send events twice or in another order. `$stripe->events()` lists them all, so a test can do the same.
- **Old signatures:** `signedWith('whsec_test', time() - 600)` is refused by stripe-php as too old.
- **Later changes:** an event keeps the object as it was at that moment.
- **Thin events:** put `v1.` before the type, as in `$stripe->lastEvent('v1.payment_intent.succeeded')`, for the event that a destination with thin events gets. `$client->v2->core->events->retrieve()` reads the whole event, with what changed.

These events are built:

| Object | Events |
| --- | --- |
| Payments | `payment_intent.*`: `created`, `succeeded`, `payment_failed`, `requires_action`, `processing`, `amount_capturable_updated`, `canceled` |
| Charges | `charge.*`: `succeeded`, `failed`, `captured`, `updated`, `refunded`, `expired` |
| Refunds | `refund.*`: `created`, `updated`, `failed`, and `charge.refund.updated` |
| Disputes and fraud | `charge.dispute.*`: `created`, `updated`, `closed`, `funds_withdrawn`, `funds_reinstated`. `radar.early_fraud_warning.*`, `review.opened`, `review.closed` |
| Setups and cards | `setup_intent.*`: `created`, `succeeded`, `setup_failed`, `requires_action`, `canceled`. `payment_method.*`: `attached`, `updated`, `detached` |
| Customers | `customer.*`: `created`, `updated`, `deleted`. `customer.tax_id.*`, `customer.discount.*`, `customer_cash_balance_transaction.created`, `cash_balance.funds_available` |
| Products | `product.*`, `price.*` and `plan.*`: `created`, `updated`, `deleted`. `coupon.*`, `promotion_code.*`, `tax_rate.*` |
| Subscriptions | `customer.subscription.*`: `created`, `updated`, `deleted`, `paused`, `resumed`, `trial_will_end`, `pending_update_applied`, `pending_update_expired`. `subscription_schedule.*` |
| Invoices | `invoice.*`: `upcoming`, `created`, `finalized`, `finalization_failed`, `updated`, `deleted`, `sent`, `paid`, `payment_succeeded`, `payment_failed`, `payment_action_required`, `voided`, `marked_uncollectible`. `invoiceitem.*`, `credit_note.*`, `quote.*` |
| Checkout | `checkout.session.*`: `completed`, `expired`, `async_payment_succeeded`, `async_payment_failed`. `payment_link.*`, `billing_portal.*` |
| Use and rights | `billing.meter.*`, `billing.credit_grant.*`, `billing.credit_balance_transaction.created`, `entitlements.active_entitlement_summary.updated` |
| Accounts and money | `account.*`, `capability.updated`, `person.*`, `application_fee.*`, `transfer.*`, `payment.created`, `payout.*`, `topup.*`, `balance.available` |
| Others | `test_helpers.test_clock.*`, `tax.settings.updated` |

Asking for any other type fails with an explanation. Describe the event yourself if you need one:

```php
$stripe->customEvent('issuing_card.created', ['id' => 'ic_123', 'object' => 'issuing.card', 'status' => 'active']);
```

<!-- #endregion webhooks -->

<!-- #region more-outcomes -->

### Connected accounts

Each account that you name with `stripe_account` has its own payments, refunds, customers, cards, subscriptions and idempotency keys. Expectations check your own account unless you name another, so money taken on the wrong account fails the test.

```php
expect($stripe)->toHaveCaptured(10000, 'gbp', account: 'acct_123');
```

Application fees, transfers, `transfer_data`, `on_behalf_of`, reversals and payouts move the money between the balances. An account ID that you only name is an account that is ready to use. Create one through stripe-php to test what comes before that:

```php
$account = $client->accounts->create(['type' => 'express', 'country' => 'GB']);

$account->charges_enabled;                                                // false
$stripe->connectedAccount($account->id)->finishesOnboarding();            // true from now on
$stripe->connectedAccount($account->id)->needsInformation('external_account');
$stripe->connectedAccount($account->id)->disconnects();

$stripe->connectAccount('acct_host', country: 'GB'); // ready at once, without a request
```

Stripe refuses payments, card setups and transfers for an account that it still needs information about, and so does the fake. A destination needs the `transfers` capability.

A payment with a destination ends in three objects: the payment, the transfer and, on the connected account, a payment of its own (`py_...`). Taking the transfer back gives that payment a refund (`pyr_...`), which `refunds->retrieve()` finds with `stripe_account`. Stripe sends `application_fee.created` after `payment_intent.succeeded`, and so does the fake. For an `automatic_async` payment, Stripe makes the transfer and the fee a moment after the payment. The fake then sends `transfer.created` after `payment_intent.succeeded` too, but shows `transfer` and `application_fee` on the charge at once, where Stripe leaves them empty at first. Let your application read them when the webhook arrives, or later.

From stripe-php 19.1, `/v2/core/accounts` makes one account that can be a customer, take payments (`merchant`) and get transfers (`recipient`):

```php
$account = $client->v2->core->accounts->create([
    'contact_email' => 'host@example.com',
    'dashboard' => 'none',
    'identity' => ['country' => 'gb'],
    'defaults' => ['responsibilities' => ['fees_collector' => 'application', 'losses_collector' => 'stripe']],
    'configuration' => [
        'merchant' => ['capabilities' => ['card_payments' => ['requested' => true]]],
        'recipient' => ['capabilities' => ['stripe_balance' => ['stripe_transfers' => ['requested' => true]]]],
    ],
    'include' => ['configuration.merchant', 'requirements'],
]);

$account->configuration->merchant->capabilities->card_payments->status; // restricted
$stripe->connectedAccount($account->id)->finishesOnboarding();          // active from now on
$stripe->lastEvent('v2.core.account[configuration.merchant].capability_status_updated');
```

As at Stripe, most fields are null unless `include` names them, and an empty object has to be `new stdClass`. The account works with `stripe_account`, `transfer_data` and `on_behalf_of` too. Change it below `/v2`: a change through `/v1/accounts` fails the test, except for its bank accounts.

### Payouts to other people

From stripe-php 22.1, you can test Global Payouts, which send money from a financial account to people who need no Stripe Dashboard. You open a financial account in the Stripe Dashboard, so a test does it with `hasFinancialAccount()`:

```php
$from = $stripe->hasFinancialAccount(['usd' => 50000]);

$recipient = $client->v2->core->accounts->create([
    'contact_email' => 'jenny@example.com',
    'identity' => [
        'country' => 'us',
        'entity_type' => 'individual',
        'individual' => [
            'given_name' => 'Jenny',
            'surname' => 'Rosen',
            'address' => ['country' => 'us', 'line1' => '27 Fredrick Ave', 'city' => 'Brothers', 'state' => 'OR', 'postal_code' => '97712'],
        ],
    ],
    'configuration' => ['recipient' => ['capabilities' => ['bank_accounts' => ['ach' => ['requested' => true]]]]],
]);
$stripe->connectedAccount($recipient->id)->finishesOnboarding(); // Stripe checks people in the US first

$setup = $client->v2->moneyManagement->outboundSetupIntents->create([
    'payout_method_data' => ['type' => 'bank_account', 'bank_account' => ['country' => 'US', 'currency' => 'usd', 'account_number' => '000123456789', 'routing_number' => '110000000']],
], ['stripe_context' => $recipient->id]);

$payout = $client->v2->moneyManagement->payoutIntents->create([
    'amount' => ['value' => 1000, 'currency' => 'usd'],
    'from' => ['financial_account' => $from, 'currency' => 'usd'],
    'to' => ['recipient' => $recipient->id, 'payout_method' => $setup->payout_method->id, 'currency' => 'usd'],
]);

$stripe->payoutIntent($payout->id)->starts();     // processing. The money leaves the available balance
$stripe->payoutIntent($payout->id)->posts();      // posted
$stripe->payoutIntent($payout->id)->isReturned(); // or fails(). It then requires action
$stripe->lastEvent('v2.money_management.payout_intent.requires_action');
```

For an outbound payment, use `$stripe->outboundPayment($id)` with `isReviewed()`, `posts()`, `fails()` or `isReturned()`. A payout in pounds from an account in Great Britain needs a check of the name first, and Stripe's test numbers for that check work. `$stripe->inboundTransfer($id)` has `succeeds()`, `fails()` and `isReturned()`.

### Catalogue imports, claimable sandboxes and account signals

```php
$stripe->catalogueImport($importId)->succeeds(records: 200); // or starts(), succeedsWithErrors() or fails()

$stripe->claimableSandbox($sandboxId)->isClaimed();          // or isClaimedIntoExistingAccount(), isAboutToExpire() or expires()
$stripe->claimableSandbox($sandboxId)->finishesOnboarding();
$stripe->claimableSandbox($sandboxId)->installsApp();        // live

$stripe->accountEvaluation($evaluationId)->finds('user_multi_accounting', 'highest', score: 85);
$stripe->hasAccountSignal($accountId, 'fraudulent_merchant', 'elevated'); // Stripe was not asked
```

### Stripe did the work, but the response was lost

```php
$stripe->nextConfirmation()->succeedsButLosesResponse();
$stripe->nextCapture()->succeedsButLosesResponse();
$stripe->nextRefund()->succeedsButLosesResponse();
```

stripe-php throws `ApiConnectionException`, although the money has moved. Repeating the call with the same idempotency key returns the saved answer. Repeating a payment without a key charges twice, and `toHaveCapturedOnce()` fails. A partial refund is repeated in the same way.

### Stripe never received the request, or refused it as one too many

```php
$stripe->nextRequest()->losesConnectionBeforeSending(); // throws ApiConnectionException
$stripe->nextRequest()->isRateLimited();                // 429, throws RateLimitException
```

This applies to the next request of any kind, including one that only reads. Nothing happens at Stripe, and nothing is saved for the idempotency key, so your code can send the same request again.

A connection that fails before sending and a lost response throw the same exception, because your code cannot know which of the two happened. Test both: the first must be tried again, and the second must not charge twice.

### An endpoint the fake does not support

The test fails, even if your code catches the exception. Register a response if you need one:

```php
$stripe->respondTo('POST', '/v1/issuing/cards', ['id' => 'ic_1', 'object' => 'issuing.card'], status: 200);
```

<!-- #endregion more-outcomes -->

## Expectations

<!-- #region expectations -->

| Expectation | Passes when |
| --- | --- |
| `toHaveCaptured(10000, 'gbp')` | exactly this total was captured in this currency |
| `toHaveCapturedOnce()` | money was captured one time, in any currency |
| `toHaveCapturedTimes(2)` | money was captured this many times, in any currency |
| `toHaveRefunded(2500, 'gbp')` | exactly this total was refunded in this currency |
| `toHaveRefundedTimes(1)` | this many refunds succeeded, in any currency |
| `toHaveSentNothing()` | your code made no request to Stripe |

Automatic captures count. Amounts are in the smallest currency unit. `$stripe->requests()` returns every request that your code made, including those that never reached Stripe, with the API key hidden, and `$stripe->captures()` and `$stripe->refunds()` return every capture and refund, on every account.

Planned outcomes are used in order. One that is never used fails the test.

<!-- #endregion expectations -->

## Supported endpoints

<!-- #region supported-endpoints -->

| Area | Paths below `/v1` | What works | Notes |
| --- | --- | --- | --- |
| Payments | `payment_intents` | create, retrieve, update, list, search, `apply_customer_balance`, `cancel`, `capture`, `confirm`, `increment_authorization`, `verify_microdeposits` | cards, direct debits (`bacs_debit`, `sepa_debit`, `us_bank_account`), bank transfers (`customer_balance`), and types that open another page, such as `klarna`. After an attempt, only `metadata` and `description` change |
| | `charges` | create, retrieve, update, list, search, `refunds`, `capture` | payments make them. `create` is always an error, because Stripe no longer takes cards for it |
| | `refunds` | create, retrieve, update, list, `cancel` | `cancel` is always an error, because Stripe cancels card refunds only in the Dashboard |
| | `disputes` | retrieve, update, list, `close` | |
| | `reviews` | retrieve, list, `approve` | |
| | `balance` | retrieve | fees are 0 |
| | `balance_transactions` | retrieve, list | |
| | `balance_settings` | retrieve, update | |
| | `payouts` | create, retrieve, update, list, `cancel`, `reverse` | |
| | `topups` | create, retrieve, update, list, `cancel` | |
| Cards | `payment_methods` | create, retrieve, update, list, `attach`, `detach` | cards from test tokens, Stripe's test accounts for direct debits, and types that open another page |
| | `setup_intents` | create, retrieve, update, list, `cancel`, `confirm`, `verify_microdeposits` | |
| | `setup_attempts` | list | |
| | `payment_method_configurations` | create, retrieve, update, list | |
| | `payment_method_domains` | create, retrieve, update, list, `validate` | always accepted |
| | `apple_pay/domains` | create, retrieve, delete, list | always accepted |
| | `tokens` | create, retrieve | not from card numbers |
| | `confirmation_tokens` | retrieve | |
| | `customer_sessions` | create | |
| | `ephemeral_keys` | create, delete | |
| Customers | `customers` | create, retrieve, update, delete, list, search, `discount`, `tax_ids`, `balance_transactions`, `cash_balance`, `cash_balance_transactions`, `payment_methods`, `funding_instructions` | |
| | `tax_ids` | create, retrieve, delete, list | |
| | `entitlements/features` | create, retrieve, update, list | |
| | `entitlements/active_entitlements` | retrieve, list | |
| Products | `products` | create, retrieve, update, delete, list, search, `features` | |
| | `prices` | create, retrieve, update, list, search | `currency_options` can be added, and their amounts cannot change |
| | `plans`, `coupons` | create, retrieve, update, delete, list | |
| | `promotion_codes`, `shipping_rates`, `tax_rates` | create, retrieve, update, list | |
| | `tax_codes` | retrieve, list | only the codes that are used most |
| Billing | `subscriptions` | create, retrieve, update, delete, list, search, `discount`, `migrate`, `resume` | `delete` cancels it |
| | `subscription_items` | create, retrieve, update, delete, list, `usage_record_summaries`, `usage_records` | usage is reported before stripe-php 17 |
| | `subscription_schedules` | create, retrieve, update, list, `cancel`, `release` | |
| | `invoices` | create, retrieve, update, delete, list, search, `upcoming`, `lines`, `create_preview`, `add_lines`, `attach_payment`, `finalize`, `mark_uncollectible`, `pay`, `remove_lines`, `send`, `update_lines`, `void` | |
| | `invoiceitems` | create, retrieve, update, delete, list | |
| | `invoice_payments` | retrieve, list | |
| | `invoice_rendering_templates` | retrieve, list, `archive`, `unarchive` | there are none, because only the Dashboard makes them |
| | `credit_notes` | create, retrieve, update, list, `preview`, `lines`, `void` | no PDF |
| | `quotes` | create, retrieve, update, list, `computed_upfront_line_items`, `line_items`, `accept`, `cancel`, `finalize` | no PDF |
| | `billing_portal/configurations` | create, retrieve, update, list | |
| | `billing_portal/sessions` | create | |
| Use | `billing/meters` | create, retrieve, update, list, `event_summaries`, `deactivate`, `reactivate` | from stripe-php 13.16 |
| | `billing/meter_events`, `billing/meter_event_adjustments` | create | |
| | `billing/credit_grants` | create, retrieve, update, list, `expire`, `void` | credits are not taken off invoices |
| | `billing/credit_balance_summary` | retrieve | |
| | `billing/credit_balance_transactions` | retrieve, list | |
| | `billing/alerts` | create, retrieve, list, `activate`, `archive`, `deactivate` | they send no event |
| | `/v2/billing/meter_events`, `meter_event_adjustments`, `meter_event_session`, `meter_event_stream` | create | from stripe-php 16.0 |
| Events below `/v2` | `/v2/core/events` | retrieve, list | from stripe-php 16.0 |
| | `/v2/core/event_destinations` | create, retrieve, update, delete, list, `disable`, `enable`, `ping` | from stripe-php 16.2. Only of the type `webhook_endpoint` |
| Accounts below `/v2` | `/v2/core/accounts` | create, retrieve, update, list, `close`, `reject`, `unreject` | from stripe-php 19.1, the last two from 24.0. No documents, test clocks, default payment methods, or accounts made with `/v1/accounts` |
| | `/v2/core/accounts/{id}/persons` | create, retrieve, update, delete, list | no documents |
| | `/v2/core/account_links`, `/v2/core/account_tokens`, `/v2/core/accounts/{id}/person_tokens` | create, and retrieve for tokens | |
| Payouts below `/v2` | `/v2/money_management/financial_accounts`, `transactions` | retrieve, update, list | from stripe-php 22.1, like all of `/v2/money_management`. A test opens a financial account with `hasFinancialAccount()` |
| | `/v2/money_management/financial_addresses` | create, retrieve, list, `credit` in test mode | |
| | `/v2/money_management/transaction_entries`, `received_credits`, `adjustments` | retrieve, list | there are never adjustments |
| | `/v2/money_management/outbound_payments` | create, retrieve, list, `cancel` | in the currency of the financial account. Bank accounts in the US and Great Britain, and Stripe's test cards |
| | `/v2/money_management/payout_intents` | create, retrieve, update, list, `cancel`, `confirm`, `refresh_recipient_verification`, `refresh_fx_quote` | the same, and only to somebody else |
| | `/v2/money_management/recipient_verifications` | create, retrieve, `acknowledge` | |
| | `/v2/money_management/outbound_setup_intents` | create, retrieve, update, list, `cancel` | |
| | `/v2/money_management/payout_methods` | retrieve, list, `archive`, `unarchive` | |
| | `/v2/money_management/inbound_transfers` | create, retrieve, list | from a bank account in the US |
| | `/v2/core/vault/us_bank_accounts`, `gb_bank_accounts` | create, retrieve, update (US), list, `archive`, `unarchive`, `send_microdeposits` and `confirm_microdeposits` (US) | from stripe-php 22.1. No `iban`, and only a `descriptor_code` for microdeposits |
| Others below `/v2` | `/v2/commerce/product_catalog/imports` | create, retrieve, list | from stripe-php 20.2. The fake does not read a file |
| | `/v2/core/claimable_sandboxes` | create, retrieve, `renew_onboarding_link` | from stripe-php 23.1 |
| | `/v2/signals/account_activities` | create, retrieve, delete | from stripe-php 24.0, like all of `/v2/signals` |
| | `/v2/signals/account_evaluations`, `account_signals` | create for evaluations, retrieve, list for signals | |
| Checkout | `checkout/sessions` | create, retrieve, update, list, `line_items`, `expire` | |
| | `payment_links` | create, retrieve, update, list, `line_items` | |
| Tax | `tax/calculations` | create, retrieve, `line_items` | needs `chargesTax()` |
| | `tax/transactions` | retrieve, `line_items`, `create_from_calculation`, `create_reversal` | |
| | `tax/registrations` | create, retrieve, update, list | |
| | `tax/settings` | retrieve, update | |
| | `tax/locations` | create, retrieve, list | |
| Connect | `accounts` | create, retrieve, update, delete, list, `external_accounts`, `persons`, `capabilities`, `login_links`, `reject`, `unreject` | follows the documentation |
| | `account` | retrieve | |
| | `account_links`, `account_sessions` | create | |
| | `transfers` | create, retrieve, update, list, `reversals` | |
| | `application_fees` | retrieve, list, `refunds`, `refund` | |
| Fraud | `radar/early_fraud_warnings` | retrieve, list | |
| | `radar/value_lists` | create, retrieve, update, delete, list | |
| | `radar/value_list_items` | create, retrieve, delete, list | |
| Others | `events` | retrieve, list | only what the fake sent in this test |
| | `files` | create, retrieve, list | |
| | `file_links` | create, retrieve, update, list | |
| | `webhook_endpoints` | create, retrieve, update, delete, list | nothing is delivered to them |
| | `apps/secrets` | create, list, `find`, `delete` | |
| | `test_helpers/test_clocks` | create, retrieve, delete, list, `advance` | |
| | `test_helpers/confirmation_tokens` | create | |
| | `test_helpers/customers` | `fund_cash_balance` | |

All of them take `expand` where Stripe does. An endpoint exists only in the versions of stripe-php that have it.

Not supported: Issuing, Treasury, Terminal, Identity, Financial Connections, Climate, Sigma, reporting, forwarding, payment records, sources, mandates, country specifications, exchange rates and every path below `/v2` that is not in the table.

A parameter that Stripe does not know gets Stripe's error. One that Stripe knows but the fake does not support fails the test.

<!-- #endregion supported-endpoints -->

## Versions

<!-- #region versions -->

Every stable release of stripe-php from 12.8.1 to 24.0.0 works, which is 99 releases and 32 API versions. The fake answers in the API version of the release that you have installed.

GitHub Actions runs the full suite on these, with the network blocked:

| stripe-php | Stripe API version | PHP and Pest |
| --- | --- | --- |
| 12.8.1 | 2023-08-16 | PHP 8.3 with Pest 3, PHP 8.4 with Pest 4, PHP 8.5 with Pest 5 |
| 13.18.1 | 2023-10-16 | PHP 8.4 with Pest 4 |
| 14.10.1 | 2024-04-10 | PHP 8.4 with Pest 4 |
| 15.10.1 | 2024-06-20 | PHP 8.4 with Pest 4 |
| 16.6.1 | 2025-02-24.acacia | PHP 8.4 with Pest 4 |
| 17.6.1 | 2025-08-27.basil | PHP 8.4 with Pest 4 |
| 18.2.1 | 2025-10-29.clover | PHP 8.4 with Pest 4 |
| 19.4.2 | 2026-02-25.clover | PHP 8.4 with Pest 4 |
| 20.3.2 | 2026-06-24.dahlia | PHP 8.4 with Pest 4 |
| 21.3.3 | 2026-08-26.dahlia | PHP 8.4 with Pest 4 |
| 22.1.0 | 2026-10-28.endive | PHP 8.4 with Pest 4 |
| 23.1.0 | 2026-11-18.endive | PHP 8.4 with Pest 4 |
| 24.0.0 | 2026-12-16.endive | PHP 8.3 with Pest 3, PHP 8.4 with Pest 4, PHP 8.5 with Pest 5 |

The other 86 releases passed the full suite once, on 2026-12-29 with PHP 8.3, and are not tested again after every change. `php tools/test-release.php 17.4.0` tests one of them.

What differs between API versions comes from Stripe's specification and changelog of each version. The answers of the versions in the table were also compared with Stripe test mode. Those of the 19 API versions in between were not.

<!-- #endregion versions -->

## Where Stripe differs from its documentation

<!-- #region differences -->

The fake follows what Stripe test mode did, not the documentation, in these cases:

| Situation | What Stripe does |
| --- | --- |
| `payment_method_types` from 2026-09-30.endive | 400 without the documented code |
| Declines for `expired_card`, `incorrect_cvc` and `processing_error` | a decline code as well as the error code |
| Changing `metadata` or `description` on a canceled payment | allowed |
| Changing the amount while authentication waits | allowed, and the payment goes back to `requires_confirmation` |
| A payment whose card was detached before it was confirmed | 400 `payment_method_unexpected_state`, and the payment loses its card |
| A card of another customer | 400 without a code. A payment without any customer gets `parameter_missing` for `source` |
| A card whose customer was deleted | still returned, with the customer's ID. It can be detached, but not attached or charged: 400 without a code |
| A payment whose customer was deleted before it was confirmed | 400 without a code, even with a new card, and the payment stays as it was |
| A SetupIntent whose customer was deleted | 400 without a code for a saved card, but a new card succeeds |
| A card that has paid or was declined, and is not attached to a customer | it cannot be used again, even for the same payment: 400 without a code |
| A card that was set up without a customer | it can only be attached to one: 400 without a code for anything else |
| Choosing a default card that is not attached | 400 without a code |
| Deleting a customer twice | 404, although updating a deleted customer is 400 |
| Setting up `pm_card_chargeCustomerFail` | succeeds, although every payment is then declined |
| Last four digits of `pm_card_amex`, `pm_card_discover` and `pm_card_jcb` | not those of the card numbers it lists |
| `payment_intent.created` | never shows the payment method, even when the payment was created with one or confirmed at once |
| `setup_intent.created` | shows the result of the attempt when the setup was confirmed at once |
| Creating a product with `default_price_data` | `price.created` comes before `product.created` |
| Creating a price with `product_data` | the price becomes the product's default price, and no event says so |
| Listing products by `ids` | in no particular order. The fake lists the newest first, as every other list does |
| `limit` below 1 or above 100 | the nearest of the two is used |
| Changing a SetupIntent that has succeeded or was canceled | allowed for `description` and `metadata` |
| The card of a cancelled SetupIntent without a customer | it cannot be used again: 400 without a code |
| Changing the expiry date to one in the past | 402, so stripe-php throws `CardException` |
| `amount_refunded` of a charge on 2023-08-16 | includes money that was authorised but never captured |
| `description` and `metadata` of a charge | copied from the payment when the charge is made. Later changes do not reach it |
| The payment of an invoice | the application cannot cancel it, or change its amount: 400 without a code |
| A renewal that needs authentication | the payment fails with `authentication_required`, and then waits at `requires_action`. Stripe does not try again until the customer has failed to authenticate, and `attempt_count` does not go up unless the bank itself refused |
| `last_payment_error` | gone once the payment waits for authentication or is cancelled |
| A trial that ends while its SetupIntent is still open | before 2025-09-30.clover Stripe cancels the SetupIntent once a payment is due, and later versions leave it open |
| Paying the older of two open invoices | the subscription stays `past_due`, but the customer is no longer `delinquent` |
| `save_default_payment_method` | a card that pays without being attached to the customer is not saved |
| Confirming off session a payment that also saves its card | 400 without a code. This includes the first payment of a subscription |
| Starting a subscription with `off_session` when the bank asks for authentication | the payment fails first and then waits with `requires_action`, instead of staying declined |
| Taking the card away from a subscription | the customer's default card is set up for it again, or a new SetupIntent waits for one |
| Changing the card while a SetupIntent waits | that SetupIntent is canceled, and `pending_setup_intent` goes on naming it |
| Saving the card of a trial after the subscription was cancelled | the subscription still takes the card |
| Canceling a subscription twice | 404 |
| Deleting a customer whose subscription was never paid | the subscription ends as `canceled`, although its event says `incomplete_expired` |
| Expanding a field of an invoice that newer versions no longer have, such as `payment_intent` | nothing is added, and there is no error |
| An upgrade that waits for its payment with `pending_if_incomplete` | any other change of the items gives it up, and voids its invoice |
| Paying for a change at once without a card | the change is refused, but the canceled payment stays |
| Deleting the discount of a subscription | the event `customer.subscription.updated` does not say what changed |
| Leaving a discount out of the list `discounts` | from 2025-09-30.clover no `customer.discount.deleted` is sent |
| A paused subscription whose invoice is paid | `customer.subscription.resumed` still says `trialing` |
| Creating a recurring price | also sends `plan.created` |
| Creating an invoice item for an amount | makes a price that is not active, and a product with the same description |
| Creating a charge without a payment | refused for every card, on every API version: 400 without a code for a token or a payment method, and 402 `missing` for a customer alone |
| The answer of `applyCustomerBalance()` | a shorter PaymentIntent, without fields such as `amount_received`, `customer` and `latest_charge`. Retrieve the payment to see them |
| Microdeposits that nobody confirms in time (`SM44DD`) | 200, and the payment is back at `requires_payment_method` |
| `pm_usBankAccount_success` with `verification_method=microdeposits` | needs no microdeposits. Only `pm_usBankAccount_failMicrodeposits` waits for them |
| Deleting a customer who still has cash | 400 without a code |
| A price billed by usage in a quote | shows a quantity of 1, but any quantity that is sent is refused: 400 without a code. Checkout wants none either |
| A price billed by usage in a payment link | refused: 400 without a code |
| Completing a Checkout Session that sells usage alone | from 2025-09-30.clover there is no invoice, and `payment_status` stays `unpaid` |
| Backdating a subscription billed by usage, before 2025-09-30.clover | a meter counts from the earlier day, and usage records from the creation |
| Changing the price or quantity of a proration | allowed with the billing mode `classic`, and refused with `flexible` because it is frozen |
| `discount` of an invoice or a subscription with several discounts | null, on the API versions that have the field |
| `latest_charge` of a payment by Bacs, in the answer that begins it | the charge. Stripe adds it a moment later, and answers null at first |
| Expanding `payments`, `confirmation_secret` or `amount_paid_off_stripe` of an invoice | works on every API version, also on those that came before the field |
| `quantity` on a subscription itself | not documented, but it works for a subscription with one item and the billing mode `classic`. Laravel Cashier sends it |
| `end_behavior` of a schedule | `none` and `renew` are in the specification, and Stripe refuses both: 400 without a code |
| Updating a currency that a price already has, without `tax_behavior` | its `tax_behavior` becomes `unspecified` again |
| Removing an item with usage records | refused without `clear_usage`, even when nothing was used |
| Setting `cancel_at` before the end of a trial, with the billing mode `classic` | shortens the trial. Taking `cancel_at` away again does not bring the old end back |
| The largest amount on one card | 999,999,999,999 for every card, although the documentation gives American Express less |
| Percentages, such as `percent_off` | always with a decimal point: `10.0`, not `10` |
| Releasing a schedule whose subscription has an end | `canceled_at` becomes the time of the release |
| A status that does not exist, as a filter of a list | ignored |
| `stored_credential_usage` of a charge, from 2026-10-28.endive on | the documentation does not explain it. An invoice that Stripe collects without the customer has `recurring` with a subscription and `unscheduled` without one. Every other payment lacks the field, also with `off_session` |
| Sending a meter event below `/v2` twice with the same idempotency key | both count. Only the same `identifier` is refused |
| Taking back a meter event below `/v2` with another `event_name`, or for the second time | 200 |
| A meter event below `/v2` with the value `-1`, `1.5` or `1e3` | accepted, although the message for `five` asks for a positive integer |
| A `timestamp` below `/v2` that does not exist, such as `T25:00:00Z` | rolls over to the next hour, day or month |
| Fields of a Customer | no `next_invoice_sequence` |
| Fields of a PaymentIntent, an Invoice and a Subscription | a few more than the OpenAPI specification lists. The fake leaves them out |

<!-- #endregion differences -->

## Not confirmed against Stripe

<!-- #region unconfirmed -->

| Situation | What the fake answers | Why it is uncertain |
| --- | --- | --- |
| Raising an authorisation | it follows the documentation. Only Visa, Mastercard and American Express | the account used for the comparison may not do it. What Stripe refuses before it asks the bank was checked |
| The API versions of the releases that GitHub Actions does not test | they follow Stripe's changelog and specifications | they were not compared with Stripe |
| Payments by Klarna, Pay by Bank and TWINT that the customer approved or turned down | they follow the documentation and the other types that open a page | their test pages could not be completed for the comparison, or the account does not have them. What happens until the customer goes there was compared for Klarna |
| A default bank account that cannot pay in the currency of an invoice | the test fails | not compared |
| Bank transfers in other currencies than GBP, and bank holidays | they follow the documentation | not compared |
| Capturing after the authorisation expired | 400 `charge_expired_for_capture`. The payment has the `cancellation_reason` `expired`, or `automatic` before 2025-03-31.basil | test mode cannot let an authorisation expire. `capture_charge_authorization_expired` is also documented. The error message says it is unconfirmed |
| Failed authentication, or a payment that fails to settle | `last_payment_error` has the documented code and the type `invalid_request_error` | the type is not documented |
| Changing other fields after a payment attempt, except the amount of an authorised or paid payment, which is an error | the test fails | the documentation does not say which fields can still change |
| Refunding money again after its refund failed | the test fails | the documentation does not say whether that is possible |
| Using a card again while another payment or setup with it is unfinished, or after its authentication failed | the test fails | not documented. A saved card can be used again |
| Confirming with a card that Stripe refuses | the error describes the payment | seen in test mode only for the card of another customer, one that has paid and one that was declined |
| Expanding the charge of a payment that is `processing`, or whose refund failed | the test fails | never seen in test mode |
| The balance transaction of a charge | set as soon as the money is captured, or with `automatic_async` once it is refunded | Stripe adds it some time after an `automatic_async` payment |
| Expanding an unknown name below an object that is null, such as `customer.nonsense` | 400 | Stripe reports it only when the object is there |
| The `type` of a rate limit error | `invalid_request_error` | the code and the header are documented, the type is not |
| Events of browser payments and setups | their `request` is empty | Stripe.js makes a request of its own, which the fake does not have |
| Subscribing in another currency right after a cancelled subscription was changed | allowed | newer API versions sometimes refuse it |
| `next_payment_attempt` after a failed renewal | two days later | Stripe chooses the time of every retry |
| `stopsRetrying('unpaid')` and `stopsRetrying('past_due')`, and changes, renewals, payments and the end of an unpaid subscription | they follow the documentation | the account used for the comparison cancels the subscription instead |
| Accounts made with `/v1/accounts` | they follow the documentation, and a new account needs what the example in the API reference needs | the account used for the comparison can only make accounts below `/v2` |
| Application fees and transfers of subscriptions, invoices, Checkout, payment links and quotes, and of several captures | they follow the documentation | only payments, transfers, reversals and refunds were compared |
| `transfer_data[amount]` of a Checkout Session that ends up costing less | the customer's total is passed on | Stripe refuses it when the session is made, and does not say what happens later |
| `transfer` and `application_fee` of an `automatic_async` charge | set as soon as the money is captured, without a `charge.updated` event | Stripe adds them a moment later, and then sends that event |
| The `description` of an application fee in the balance | null | Stripe names your application and the connected account there |
| What Stripe asks for on an account below `/v2` | the list of an account in Great Britain | the list depends on the country and the capabilities |
| The capabilities of an account below `/v2` that Stripe checks or has rejected, and what an account takes from an account token | they follow the documentation | not possible in the account used for the comparison |
| `subscription_data[invoice_settings][issuer]` with another account in Checkout | its invoices name that account | only compared with `type=self` and with an unknown account |
| An account that is only a recipient, and one whose losses are yours | the same as others | the account used for the comparison may not make them |
| Payouts below `/v2`: balances, transactions, payout intents, checks of names, transfers in and the wording of their errors | they follow the documentation | a payout needs a bank account number, which the comparison may not send. A payout from outside the US needs a financial address, as documented for outbound payments. A payout intent whose payout method was archived, or whose recipient was closed, fails with the reason that fits best. Errors for unknown IDs, setup intents without a payout method, and what a recipient has to give Stripe were compared |
| Payouts by card, RTP and Fedwire to the US | allowed | Stripe allows them for a sender in the US, and the account used for the comparison is in Great Britain |
| Catalogue imports, claimable sandboxes and account signals | they follow the documentation | only the errors for unknown IDs were compared |
| `account.updated` and `capability.updated` for an account below `/v2` | sent only for `finishesOnboarding()` and `needsInformation()`, next to the events of `/v2` | not compared |
| Cancelling, reversing or failing a payout, and top-ups | they follow the documentation | not possible in the account used for the comparison |
| The line that takes what rounding leaves with automatic tax, when several have the same tax | the first ones | Stripe test mode did not always choose the same one |
| `percentage` of the tax rate that Stripe makes for a country in which you collect no tax | 0 | Stripe knows the rate there, and the fake does not. The tax is 0 in both |
| Automatic tax outside Great Britain and Germany, on several levels such as a state and a city, and with other percentages than 20 | one tax for the country, with the same rounding | the account used for the comparison collects tax in Great Britain only |
| Automatic tax without a tax code on the product | it is taxed | Stripe refuses it when the tax settings have no default tax code either |
| The Stripe Tax API, reviews, webhook endpoints, domains, payment method configurations and balance settings | they follow the documentation | comparing them would have changed the settings of a real account |
| Opening a payment link | the documented result | only a browser can do it |
| What a customer types into a Checkout page | what Stripe answered to the page's own endpoint | Stripe does not document that endpoint |
| The smallest amount of a charge | the documented minimum of the charge's own currency, and none for a currency without a figure | Stripe converts the amount to the currency in which your account is paid out, and checks it there. So it can accept 9 Mexican pesos that the fake refuses, or refuse what the fake accepts. `acceptsSmallAmounts()` turns the minimum off |
| Capturing a payment several times (`request_multicapture`) | it follows the documentation, with one balance transaction for each capture | the account used for the comparison may not do it |
| Event destinations, and the thin events of objects that were not compared, such as payouts and connected accounts | they follow the documentation | an event destination changes the settings of the account |
| Thin events that only `/v2` has, such as `v1.price.deactivated` and `v1.customer.subscription.active` | they are not made. Every event of `/v1` has its thin event | when Stripe sends them is not documented |
| `/v2/billing` on the API versions before 2026-01-28.clover | the same as on that version | Stripe's specification leaves `/v2` out before it |
| `invoice.upcoming` with a test clock | seven days before the renewal, which is what the account used for the comparison does | the number of days is a setting of your account |
| The amount that Stripe suggests for a `custom_unit_amount` without a `preset` | 0, until your test calls `choosesAmount()` | Stripe shows an amount of its own |
| Usage in the same minute as a change of the price | counts for the old price | Stripe counts by whole minutes, so it counts for the new price too |
| A question of a bank that becomes a chargeback | a new status of the same dispute | not possible in test mode |
| A SetupIntent with a confirmation token | the same as a payment | only payments were compared |
| A card that is declined while a trial starts | the test fails | never seen in test mode |
| Paying on session with `pm_card_authenticationRequiredOnSetup` after setup | the test fails | Stripe's two tables of test cards disagree |

What Stripe says about a declined card is word for word, for the decline codes that have a test card. Most other error messages are the fake's own wording.

<!-- #endregion unconfirmed -->

## What it does not test

<!-- #region limits -->

- **Retries.** stripe-php's own HTTP client makes them, and the fake replaces it. The fake makes one attempt and adds no automatic idempotency key. Each recorded request shows how many retries were configured.
- `request_log_url` in the errors below `/v2`. Stripe sends it, and the fake has no log to link to.
- Payouts below `/v2` that change the currency, go to a bank account outside the US and Great Britain, or go to an account of your own. `estimated_fees`, `expected_arrival_date` and `receipt_url` are null. Stripe's test numbers for a payout that fails do nothing, and the ones that it blocks or refuses at once fail the test: say what happens with `outboundPayment()` or `payoutIntent()`.
- Overcapture. With multicapture: API versions before 2025-03-31.basil, a part below the smallest charge, fees or transfers with several captures, and a partial refund that also takes back the fee or the transfer.
- Card and account numbers, and payment methods other than cards, direct debits, bank transfers and the types [above](#klarna-ideal-and-others-that-open-another-page), such as `afterpay_clearpay`, `alipay`, `au_becs_debit`, `acss_debit`, `cashapp` and `link`. For the others, use `staysProcessing()`.
- Saving Klarna, PayPal and the other types that open a page for later payments, or billing a subscription with them. Disputes about direct debits, refunds of a payment that is still `processing`, and Stripe's test accounts that exceed a limit.
- Checkout choosing a currency by where the customer is. Name it with `currency`.
- A quantity beyond 1,000,000,000,000, a price that comes to more than 10,000,000,000,000, or a renewal that comes to more than 999,999,999,999. The test stops.
- Itemised proration discounts.
- `add_invoice_items` together with `billing_cycle_anchor` and `proration_behavior=none`. Stripe bills them with the next invoice, and the fake at once.
- The exact share of a first period with the billing mode `classic` when a subscription starts on the 29th or 30th with `billing_cycle_anchor_config[day_of_month]=31`. Stripe counts a longer month there.
- Time that passes by itself. Nothing is renewed, tried again or expired until your test says so, with `subscription()`, `subscriptionSchedule()`, `checkout()` or a test clock.
- Stripe's delays. Search, meters, entitlements, subscriptions and invoices are up to date at once.
- Stripe's fees, which are 0, and currency conversion. Where Stripe uses the currency of your account, the fake uses `usd`.
- Billing credits on an invoice. A test that would need them stops.
- Automatic tax in subscription schedules, for a connected account that owes it (`liability[type]=account`), with `customer_details[tax_ids]` in a preview, and by IP address. The tax is one percentage for each country, without states, cities or reduced rates for a tax code.
- Pages and files: hosted invoices, PDFs, the customer portal and the Checkout page have no address that opens.
- Changing the items of a `paused` subscription, and charging at once for a change of an `unpaid` one.
- In schedules: a trial right after another trial, a trial together with `add_invoice_items` in any phase but the first, and another trial for the phase that runs. Discounts on single lines of a quote.
- `invoice.upcoming` before a new phase of a schedule. Nothing says so when a test clock passes that day.
- A trial that ends without a card and with `missing_payment_method=cancel`, while invoice items wait. The test stops.
- Checking the balance of a connected account before a transfer to it is reversed.
- The `Stripe-Context` header, except below `/v2/money_management` and `/v2/core/vault`.
- Two Stripe accounts by their secret keys. All secret keys share the same fake data within a test. Name a connected account with `stripe_account` to keep its data apart.
- Delivering webhooks, or sending them again when your application does not answer.
- The `refund.updated` events that Stripe sends when it adds a reference number to a refund.
- The `context` of an event below `/v1`. The thin events below `/v2` have it. The `api_version` is that of stripe-php, while a real endpoint may be set to another.
- Some details inside objects, such as the reference number in a refund's `destination_details`.
- Streaming requests, which are refused.

If a test fails for its own reason and also had a hidden Stripe problem, the problem is printed below the failure. Parallel runs do not show that note, so run the test on its own to see it.

Live keys are refused, and no full key is ever printed.

<!-- #endregion limits -->

## Development

```bash
composer check
```

This runs the formatter check, static analysis and the tests. Responses are checked against trimmed copies of Stripe's OpenAPI specification in `tests/Fixtures/openapi`, which `php tools/build-openapi-fixtures.php` rebuilds.

The [API reference](https://jonobuilds.github.io/stripe-fake/reference/api/) is written by hand in `docs/reference/api`, and a test compares it with the code. Give a new method a "Since" badge with the release that will have it. With every release, set `version` in `docs/.vitepress/config.mts`, which the site shows in its menu.

### Contract tests

These run the same scenarios against Stripe test mode and the fake, and fail where the two differ. They are not part of the normal suite.

The normal suite repeats most of them without the network, and compares the fake with a fingerprint of the answers that matched. When you change what the fake answers, compare it with Stripe first, and then run `UPDATE_STORIES=1 vendor/bin/pest tests/Feature/StoryTest.php` on every API version.

They read a test key from the `STRIPE_CONTRACT_TEST_KEY` environment variable. Without it they are skipped, and anything but an `sk_test_` or `rk_test_` key is refused. They create small test payments, test customers, products, prices and other test objects in that account. What can be removed or deactivated is, and the rest stays, such as payments, disputes, files and two default configurations of the customer portal. Renewals run on Stripe's test clocks, which are deleted.

To enter the key without leaving it in your shell history (zsh):

```bash
read -rs "STRIPE_CONTRACT_TEST_KEY?Stripe test key: " && export STRIPE_CONTRACT_TEST_KEY
```

```bash
composer test:contract
```

Events are read from Stripe's Events API, so no public webhook address is needed. A key with restricted access also needs to be able to read events.

The stories about automatic tax are skipped unless the account has Stripe Tax with a registration in the United Kingdom only.

They do not check connected accounts, which were compared by hand below `/v2`, nor application fees and transfers, which were compared by hand too, the Stripe Tax API, webhook endpoints, a refund that fails later, card payments in the browser, card payments that stay `processing`, an expired authorisation, which takes days, a failed connection or a rate limit.

## Licence

MIT. See [LICENSE](LICENSE).
