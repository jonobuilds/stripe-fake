---
description: Run stripe-fake as a local server, for tests in Rust, Go, JavaScript or any other language.
---

# Local server

## Introduction

In PHP, the fake lives inside your test. For any other language it can run as a server on your computer, which your Stripe library talks to in place of `https://api.stripe.com`. It is the same fake, so it knows the same payments, subscriptions and errors.

JavaScript, Python, Ruby, Go and Rust have [a helper](/guide/other-languages) that starts the server and talks to it for you. This page explains the server itself.

::: warning Experimental
The command and the `/_fake` address can still change in any release.
:::

## Starting the server

Install the command with npm, on Linux, macOS or Windows. It has everything it needs inside, so you don't need PHP:

```bash
npm install --save-dev stripe-fake
npx stripe-fake
```

::: info Which computers
Windows needs an x64 processor and version 0.3.0 or later of the npm package. A Mac needs macOS 13 or later, and one with an Intel processor needs version 0.4.0 or later of the npm package.
:::

What says 0.18.1 in this documentation needs version 0.9.1 or later of the npm package, what says 0.18.0 needs 0.9.0, what says 0.17.0 needs 0.8.0, what says 0.16.0 needs 0.7.0, and what says 0.15.0 needs 0.6.0.

It also comes with the Composer package, which needs PHP 8.3 or later:

```bash
composer require --dev jonobuilds/stripe-fake
vendor/bin/stripe-fake
```

Or run it in [Docker](/guide/docker) <Badge type="info" text="Since 0.16.0" />, with nothing to install.

The server listens on `http://127.0.0.1:12111`, which only your own computer can reach. `--port=8080` chooses another port, and `--port=0` any that is free. The first line of the output has the address.

With `--host=0.0.0.0`, other computers in your network can reach it too <Badge type="info" text="Since 0.16.0" />. Add `--url` with the address that a browser finds it at, such as `--url=http://192.168.1.20:12111`, and the [pages](#pages-in-a-browser) open there. They can then also open the [control panel](/guide/control-panel), which needs no key.

Now give your Stripe library that address and a key. It doesn't have to be a real one: anything that begins with `sk_test_` works.

```bash
curl http://127.0.0.1:12111/v1/customers -u sk_test_anything: -d email=ada@example.com
```

Live keys are refused.

::: info Names that the server answers to
You can also reach it by an IP address, `localhost`, a name without a dot, or a name that ends in `.localhost`, `.test` or `.internal`, such as `host.docker.internal`. The server refuses any other name, because a website could use its own name to reach your server from your browser.
:::

## Seeing what happens <Badge type="info" text="Since 0.16.0" /> {#seeing-what-happens}

Open `http://127.0.0.1:12111` in a browser for the [control panel](/guide/control-panel). It shows your webhooks with what your application answered, and has buttons to send them again, let a subscription renew or decline a card.

## One key for each test

Every key has a Stripe of its own, which starts empty. When each test makes up a key, such as `sk_test_` and a random word, your tests can run side by side without seeing each other's customers.

## Choosing what happens

Send the methods of the [`StripeFake` class](/reference/api/) to `/_fake`, as a list of steps. Each step is a method and its arguments. This is `nextConfirmation()->declines('insufficient_funds')`:

```bash
curl http://127.0.0.1:12111/_fake -u sk_test_anything: \
    -d '[["nextConfirmation"], ["declines", "insufficient_funds"]]'
```

To do the same by hand, use the [control panel](/guide/control-panel). The answer has what the last method returned, as `result`:

| Steps | What it does |
| --- | --- |
| `[["subscription", "sub_123"], ["renews"]]` | Begins the next period, and charges for it. |
| `[["timePasses", "32 days"]]` | Lets a month go by, with everything that is due in it. |
| `[["checkout", "cs_123"], ["completes"]]` | Pays on the page of a Checkout session. |
| `[["accessStory", "sub_123", "refund"], ["goesOn"]]` | Takes a customer a step further, to test [who still has access](/guide/access#other-languages). |
| `[["captured", "gbp"]]` | Answers with the money taken so far. |
| `[["lastEvent", "invoice.paid"], ["signedWith", "whsec_test"]]` | Answers with the `payload` and `signature` of a webhook. |

## Your own products and prices <Badge type="info" text="Since 0.16.0" /> {#your-own-products-and-prices}

Copy your products and prices from a Stripe sandbox, and the price IDs in your application's settings work with the server. This needs version 0.7.0 or later of the npm package. Only the first command needs the secret key of your sandbox:

```bash
read -rs STRIPE_SECRET_KEY && export STRIPE_SECRET_KEY
npx stripe-fake copy-catalogue stripe-catalogue.json

npx stripe-fake --catalogue=stripe-catalogue.json
```

Every key now begins with them, instead of an empty Stripe. To give them to one test only, send `[["hasCatalogue", "stripe-catalogue.json"]]` to `/_fake` with its key. The server reads JSON files in the folder that it was started in, and you can also send what is in the file instead of its name.

[Products, lists and search](/guide/products#your-own-products-and-prices) says what the file has, and how to write one yourself.

## Receiving webhooks <Badge type="info" text="Since 0.11.0" /> {#receiving-webhooks}

The server sends webhooks to your application by itself, signed as Stripe signs them. This needs version 0.2.0 or later of the npm package and the Rust crate. Start it with the address of your application:

```bash
npx stripe-fake --forward-to=http://localhost:3000/stripe/webhook
```

Every event now goes there, for every key, and the server prints how your application answered. They are signed with `whsec_test`, unless you choose another secret with `--webhook-secret`.

When the server cannot find the name in that address, it says so and starts anyway. It looks again for every webhook. <Badge type="info" text="Since 0.16.0" />

### In a test

When each test runs its own application, give the address with the key of the test:

```bash
curl http://127.0.0.1:12111/_fake/webhooks -u sk_test_anything: \
    -d '{"url": "http://localhost:3000/stripe/webhook", "secret": "whsec_test"}'
```

Webhooks arrive a moment after the request that caused them. Before you check what your application did with them, ask how they went:

```bash
curl http://127.0.0.1:12111/_fake/webhooks -u sk_test_anything:
```

The server answers once your application has answered every webhook, including those that it caused while it handled another. An application that takes longer than 10 seconds has failed.

```json
{
  "webhooks": [
    {
      "event": "evt_123",
      "type": "customer.created",
      "endpoint": null,
      "url": "http://localhost:3000/stripe/webhook",
      "delivered": true,
      "status": 200,
      "error": null,
      "attempts": 1
    }
  ]
}
```

### Sending failed webhooks again

Stripe sends a webhook again when your application does not answer with a 2xx status. Here that happens while [time passes](/guide/time), up to three times, or when your test says so. The answer is the same list as before:

```bash
curl -X POST http://127.0.0.1:12111/_fake/webhooks/retry -u sk_test_anything:
```

### What your webhooks lose in a newer version

A newer API version can move or remove fields that your webhook handler reads. Name that version before your application does anything:

```bash
curl http://127.0.0.1:12111/_fake -u sk_test_anything: -d '[["webhookUpgrade", "2025-03-31.basil"]]'
```

Let your application do its work, and ask for the report. This prints it with [jq](https://jqlang.org):

```bash
curl -s http://127.0.0.1:12111/_fake -u sk_test_anything: \
    -d '[["webhookUpgrade", "2025-03-31.basil"], ["report"]]' | jq -r .result
```

It compares with the version that your application sends in `Stripe-Version`, or with that of [`webhooksHaveVersion`](/reference/api/events#webhooks-have-version). Without `["report"]`, the answer has the same as JSON, in `lostFields`, `changedFields` and `lostEvents`. [Upgrading the version of your endpoint](/guide/webhooks#upgrading-the-version-of-your-endpoint) shows what the report looks like.

### Registering an endpoint as in Stripe

An application can also register itself through `/v1/webhook_endpoints` or `/v2/core/event_destinations`. It then gets only the events that it asked for, signed with the secret in the answer:

```bash
curl http://127.0.0.1:12111/v1/webhook_endpoints -u sk_test_anything: \
    -d url=http://localhost:3000/stripe/webhook -d "enabled_events[]=invoice.paid"
```

With an `api_version`, the events have that version. With `connect=true` it gets the events of connected accounts instead of your own. An event destination can ask for thin events.

::: info Only near you
The server sends webhooks to addresses on your computer and in its private network, such as another Docker container. An endpoint anywhere else can be registered, but nothing is sent to it, and `error` says why.
:::

### Applications with `https://` <Badge type="info" text="Since 0.12.0" /> {#https}

An address can also begin with `https://`, such as `https://shop.test/stripe/webhook`. This needs version 0.3.0 or later of the npm package. With the Composer package, PHP needs its `openssl` extension.

The server accepts any certificate, so one that you signed yourself works. Stripe is stricter: in production, your certificate has to be valid.

### The order of webhooks

Each address gets its webhooks one at a time and in order, so that a test runs the same way every time. Stripe does not promise that. To see whether your application can handle it, choose [another way for them to arrive](/guide/webhooks#repeated-events-and-other-orders) with `webhooksArrive`: <Badge type="info" text="Since 0.16.0" />

```bash
curl http://127.0.0.1:12111/_fake -u sk_test_anything: -d '[["webhooksArrive", "reversed"]]'
```

It takes `in_order`, `repeated`, `repeated_later`, `reversed`, `shuffled`, `interrupted` and `at_once`, for this key only. Run the same test with each of them.

::: warning Ask for the webhooks
With `repeated_later`, `reversed`, `shuffled` and `interrupted`, the server keeps the events until you ask [how they went](#in-a-test) with `GET /_fake/webhooks`. Only then does it know them all.
:::

A webhook that your application refuses comes again after the others, as long as that helps. So a test should check that all of them were `delivered` in the end.

With `interrupted`, the server cannot stop your application. Instead it breaks the connection of a request that your application makes to Stripe while it handles the webhook, and of all requests after that. Don't send requests of your own with the same key in the meantime. What your application does in its own database is not interrupted, which only a [PHP test](/guide/webhooks#interrupted) can do.

## Uploading files <Badge type="info" text="Since 0.12.0" /> {#uploading-files}

Your application can upload files, such as the evidence for a dispute. This needs version 0.3.0 or later of the npm package:

```bash
curl http://127.0.0.1:12111/v1/files -u sk_test_anything: \
    -F purpose=dispute_evidence -F file=@receipt.pdf
```

Stripe has a separate address for uploads, `https://files.stripe.com`, so most libraries have a separate setting for it. Give it the address of the server too:

| Library | Setting |
| --- | --- |
| Go, JavaScript | None. The address that you have set counts for uploads as well. |
| Python | `base_addresses={"api": SERVER, "files": SERVER}` |
| Ruby | `uploads_base` |
| Java | `setFilesBase` |
| .NET | `FilesBase` |

The `url` of a file opens with your secret key, and the `url` of a file link without one. <Badge type="info" text="Since 0.14.0" /> The server keeps files in memory until the test ends.

## Pages in a browser <Badge type="info" text="Since 0.12.0" /> {#pages-in-a-browser}

The server has the pages that Stripe shows to customers. The addresses in its answers lead there, so your application can send a customer to them as usual:

| Address | Page |
| --- | --- |
| `url` of a Checkout session or payment link | Pays, subscribes or saves a card, then goes to your `success_url`. |
| `url` of a customer portal session | Changes the plan, cards and details, pauses, or cancels, as far as its configuration allows. |
| `hosted_invoice_url` and `invoice_pdf` of an invoice | Shows and pays the invoice, or downloads it. |
| `receipt_url` of a charge, and `pdf` of a credit note | Shows the receipt or the credit note. |
| `url` of an account link <Badge type="info" text="Since 0.13.0" /> | Takes a seller through [Connect onboarding](#connect-onboarding), then goes to your `return_url`. |
| The link from `oauth->authorizeUrl()` <Badge type="info" text="Since 0.15.0" /> | Lets the owner of an account [connect it](/guide/connect#oauth). Set `connect_base` of the `StripeClient` to the address of the server. |
| `url` of a login link, or of a dashboard link below `/v2` <Badge type="info" text="Since 0.14.0" /> | Shows a connected account its balance, payments and payouts. |
| `next_action.redirect_to_url.url` of a payment or setup, and the other addresses in `next_action`, such as those of Alipay, Cash App and vouchers | Approves or refuses it, then goes to your `return_url` if there is one. |
| `hosted_verification_url`, `hosted_instructions_url` of a bank transfer, and `url` of a mandate <Badge type="info" text="Since 0.14.0" /> | Verifies a bank account with [microdeposits](/guide/payment-methods#microdeposits), sends the money of a bank transfer, or shows the mandate. |

Create a session, and open the `url` in the answer:

```bash
curl http://127.0.0.1:12111/v1/checkout/sessions -u sk_test_anything: \
    -d mode=payment -d success_url=http://localhost:3000/thanks \
    -d "line_items[0][quantity]=1" \
    -d "line_items[0][price_data][currency]=gbp" \
    -d "line_items[0][price_data][unit_amount]=1200" \
    -d "line_items[0][price_data][product_data][name]=Tea"
```

The pages take Stripe's [test cards](/guide/test-cards) with any future date and security code, and refuse every other number. `4242 4242 4242 4242` pays, `4000 0000 0000 9995` has insufficient funds, and `4000 0025 0000 3155` asks the customer to approve the payment. Under "Fill in a test card" you can choose one.

### What customers can do there <Badge type="info" text="Since 0.14.0" /> {#what-customers-can-do-there}

On the Checkout page, the customer can:

- change quantities, add optional items and choose a currency
- give a tax ID, and see the tax for their address
- pay with a saved card, or save a new one
- pay by direct debit, from a test account that pays at once or one that they verify with microdeposits
- save BLIK, Boleto, crypto, Pix, PayTo and UPI

In the customer portal, as far as its configuration allows, they can:

- change their tax IDs, and use a promotion code
- change their plan, at once or at the end of the period with `schedule_at_period_end`
- pause a subscription at the end of its period with `subscription_pause`, take that back, and resume it early

As at Stripe, a portal session closes after 5 minutes if nobody opens it, and an hour after it was last used. Make a new session each time a customer asks for the portal, and don't keep its `url`.

### Languages <Badge type="info" text="Since 0.14.0" /> {#languages}

The pages for customers are in the 38 languages of Stripe's Checkout, and those for sellers in the languages of Connect, with dates and amounts as each language writes them. Arabic and Hebrew run from right to left.

| Page | Its language |
| --- | --- |
| Checkout and payment links | The `locale` of the session. |
| Customer portal | The `locale` of the session. As at Stripe, there is no Arabic or Hebrew. |
| Invoices and receipts | The first of the customer's `preferred_locales`. |
| PDFs of invoices, credit notes and quotes | The first of the customer's `preferred_locales`, or English. |
| Microdeposits, bank transfers and mandates | The browser's. |
| Connect onboarding and the dashboard | The browser's. As at Stripe, there is no Arabic, Hebrew or Russian. |
| [Embedded components of Connect](/guide/card-forms#connect-components) | The `locale` that your page gives, or the browser's. |

Without one of these, or with `auto`, a page follows the browser. Names that you give, such as those of products and custom fields, stay as they are. The words are stripe-fake's own, so don't look for Stripe's exact texts in a test.

What stripe-fake says about itself, such as the line at the top and the list of test cards, is in the language of the page too <Badge type="info" text="Since 0.15.0" />.

#### Alphabets on PDFs {#alphabets}

A PDF can have names and descriptions in Latin, Greek, Cyrillic, Armenian, Georgian, Arabic, Hebrew, Thai and the alphabet of Hindi. It can also have them in Bengali, Gurmukhi, Gujarati, Odia, Tamil, Telugu, Kannada, Malayalam, Sinhala, Khmer, Lao, Burmese, Ethiopic, Tibetan and Thaana. <Badge type="info" text="Since 0.15.0" />

The fonts for these are in the file. Chinese, Japanese and Korean use the fonts of whoever reads it.

### In a browser test {#in-a-browser-test}

They work in a browser test too, for example with Playwright, and cause the same events as at Stripe. They are plain pages of stripe-fake, with other fields and texts than Stripe's, so a test that clicks through them does not work on Stripe's own pages.

For a card form in your own application, or Checkout embedded in it, see [Card forms in a browser](/guide/card-forms).

A page opens without a key. It is gone once the test ends or the server stops. [What the fake does not support](/reference/limits#checkout-and-pages) lists what the pages leave out.

### Connect onboarding <Badge type="info" text="Since 0.13.0" /> {#connect-onboarding}

Send a seller to the `url` of an account link, and they can sign up as they would at Stripe:

```bash
curl http://127.0.0.1:12111/v1/accounts -u sk_test_anything: \
    -d type=express -d country=GB -d "capabilities[card_payments][requested]=true" -d "capabilities[transfers][requested]=true"

curl http://127.0.0.1:12111/v1/account_links -u sk_test_anything: \
    -d account=acct_123 -d type=account_onboarding \
    -d refresh_url=http://localhost:3000/onboarding/refresh \
    -d return_url=http://localhost:3000/onboarding/done
```

The page asks for what is in the `requirements` of the account, and shows what you filled in before. "Fill in test data" completes it with one click. It works for accounts made with `/v1/accounts` and with `/v2/core/accounts`.

The page also asks for these: <Badge type="info" text="Since 0.14.0" />

- the country, when you made the account without one
- a bank account, in place of the test account that it adds by itself
- the other owners, directors and executives of a company
- a document, which it uploads, or a test document that it makes

At the end you choose what Stripe finds:

| Choice | What happens |
| --- | --- |
| Everything is fine | The capabilities that you asked for become active. |
| It asks for an identity document | The document is in `currently_due`, and the account stays without payments. The next account link asks for it. |
| It is still checking | `disabled_reason` is `requirements.pending_verification`. End that with `[["connectedAccount", "acct_123"], ["finishesOnboarding"]]`. |

"Save for later" also goes to your `return_url`, so look at the account there before you treat the seller as ready. As at Stripe, a link opens once and within five minutes. After that, or when the seller reloads the page, it goes to your `refresh_url`, which should make a new link and redirect to it.

::: tip Send no-store from your refresh address
Answer there with `Cache-Control: no-store`. Otherwise the back button can make a browser repeat the old redirect until it gives up.
:::

## Letting time run <Badge type="info" text="Since 0.12.0" /> {#letting-time-run}

Subscriptions renew only when you say so, unless time runs. With `--speed` it does, for every key. The number is how many seconds pass in one:

```bash
npx stripe-fake --speed=86400 --forward-to=http://localhost:3000/stripe/webhook
```

At `86400` a day passes every second, so a monthly subscription renews after half a minute and your application gets the webhooks. `--speed=1` is as fast as at Stripe. [Passing time](/guide/time#what-happens-by-itself) lists everything that happens.

Everything else is faster too. At a day every second, a Checkout page expires after one second, and an account link before anybody can open it. When you click through your application by hand, leave `--speed` out and let time jump whenever you want it to:

```bash
curl http://127.0.0.1:12111/_fake -u sk_test_anything: -d '[["timePasses", "32 days"]]'
```

A test can change the speed of its own key with `[["timeRuns", 3600]]`, and stop it with `[["timeStops"]]`. In Rust, use `stripe.call(json!([["timePasses", "32 days"]]))`.

## Ending a test

Send a `DELETE` to `/_fake` with the key of the test. The server forgets that Stripe, stops its webhooks, and answers with its `problems`: requests that the fake does not support, and outcomes that you planned but that never happened. A test should fail when there are any. A webhook that failed is not among them.

## Helpers for your language

You don't have to send these requests yourself in [JavaScript](/guide/javascript), [Python](/guide/python), [Ruby](/guide/ruby), [Go](/guide/go) and [Rust](/guide/rust). Each has a helper that starts the server for your tests, gives each a key, and checks for problems at the end.

## GitHub Actions

The helpers start the server by themselves, so only the command has to be installed. This is a project in Rust:

```yaml
- run: npm ci
- run: cargo test
```

For another language, start the server in the background before your tests:

```yaml
- run: npm ci
- run: npx stripe-fake &
- run: mvn test
```

## What is missing

- Webhooks for events from `customEvent`. Sign those with `signedWith` and post them yourself.
- A program for Windows on ARM.
