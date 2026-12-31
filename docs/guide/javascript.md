---
description: Test Stripe code in Node.js with the npm package, from a Vitest setup and an Express application to Next.js and Playwright.
---

# JavaScript and TypeScript

## Introduction

The npm package `stripe-fake` is a [local server](/guide/local-server) that behaves like Stripe. Your application keeps using [stripe-node](https://github.com/stripe/stripe-node), and only the address and the key change. You need no Stripe account, no real keys, no network and no PHP. Any key that begins with `sk_test_` works, so the examples make them up.

The package has a helper that gives each of your tests a Stripe of its own <Badge type="info" text="Since 0.16.0" />. It starts the server, makes up a key, and checks for problems at the end of the test:

```js
import Stripe from 'stripe';
import { StripeFake } from 'stripe-fake';

const fake = await StripeFake.start();
const stripe = new Stripe(fake.key, fake.options);

// Give stripe to your application, and let it take a payment...

console.log(await fake.captured('gbp'));
await fake.end();
```

The examples on this page use [Vitest](https://vitest.dev). The helper works the same with Jest, Mocha or `node:test`, and has types for TypeScript.

::: warning Experimental
Names can still change in any release.
:::

## Installation

```bash
npm install --save-dev stripe-fake
```

The helper needs version 0.7.0 or later. To look around by hand first, start the server and point any Stripe library at `http://127.0.0.1:12111`:

```bash
npx stripe-fake
```

## Setting up your tests

Start a fake before each test, and end it afterwards. Every fake starts empty, so tests can run side by side:

```js [tests/customers.test.js]
import Stripe from 'stripe';
import { StripeFake } from 'stripe-fake';
import { afterEach, beforeEach, expect, test } from 'vitest';

let fake, stripe;

beforeEach(async () => {
  fake = await StripeFake.start();
  stripe = new Stripe(fake.key, fake.options);
});

afterEach(() => fake.end());

test('a customer is saved', async () => {
  await stripe.customers.create({ email: 'ada@example.com' });

  expect((await stripe.customers.list()).data).toHaveLength(1);
});
```

`fake.end()` fails the test when your application called something that the fake does not support, or when an outcome that you planned never happened.

The first fake in a process starts the server, which takes a moment and ends with the process. There is nothing else to set up.

### One server for all test files {#one-server}

Vitest and Jest load the helper again for every test file, so each file gets a server. With hundreds of files, let them share one instead. Both take this setting:

::: code-group

```js [vitest.config.js]
import { defineConfig } from 'vitest/config';

export default defineConfig({
  test: { globalSetup: 'stripe-fake/global-setup' },
});
```

```js [jest.config.js]
export default {
  globalSetup: 'stripe-fake/global-setup',
};
```

:::

To use a server that runs already, such as one in [Docker](/guide/docker), set `STRIPE_FAKE_URL` to its address.

## Testing an application

This Express application takes a payment, and marks the order as paid when the webhook arrives. It gets its Stripe client from outside, so a test can pass in its own:

```js [src/app.js]
import express from 'express';

export function createApp({ stripe, webhookSecret, orders }) {
  const app = express();

  // The signature is about the exact bytes, so this route takes the body as it came.
  app.post('/stripe/webhook', express.raw({ type: 'application/json' }), (request, response) => {
    let event;
    try {
      event = stripe.webhooks.constructEvent(request.body, request.get('stripe-signature'), webhookSecret);
    } catch {
      return response.sendStatus(400);
    }

    if (event.type === 'payment_intent.succeeded') {
      const order = orders.get(event.data.object.metadata.order);
      if (order) order.status = 'paid';
    }
    response.sendStatus(200);
  });

  app.post('/orders/:id/pay', express.json(), async (request, response) => {
    const order = orders.get(request.params.id);
    try {
      const payment = await stripe.paymentIntents.create(
        {
          amount: order.total,
          currency: 'gbp',
          payment_method: request.body.paymentMethod,
          metadata: { order: request.params.id },
          confirm: true,
          return_url: `https://shop.example/orders/${request.params.id}`,
        },
        { idempotencyKey: `order-${request.params.id}` },
      );
      response.json({ status: payment.status });
    } catch (error) {
      if (error.type !== 'StripeCardError') throw error;
      response.status(402).json({ error: 'Your card was declined. Try another card.' });
    }
  });

  return app;
}
```

The tests start it on a free port. The server sends it real, signed webhooks:

```js [tests/orders.test.js]
import { once } from 'node:events';
import Stripe from 'stripe';
import { StripeFake } from 'stripe-fake';
import { afterEach, beforeEach, expect, test } from 'vitest';
import { createApp } from '../src/app.js';

let fake, stripe, orders, server, url;

beforeEach(async () => {
  fake = await StripeFake.start();
  stripe = new Stripe(fake.key, fake.options);
  orders = new Map([['1001', { total: 4500, status: 'new' }]]);

  server = createApp({ stripe, webhookSecret: 'whsec_test', orders }).listen(0);
  await once(server, 'listening');
  url = `http://127.0.0.1:${server.address().port}`;
  await fake.sendWebhooksTo(`${url}/stripe/webhook`, 'whsec_test');
});

afterEach(async () => {
  server.close();
  await fake.end();
});

const pay = () =>
  fetch(`${url}/orders/1001/pay`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ paymentMethod: 'pm_card_visa' }),
  });

test('a customer pays for an order', async () => {
  const response = await pay();
  await fake.webhooks(); // Wait until the application has handled them.

  expect(response.status).toBe(200);
  expect(orders.get('1001').status).toBe('paid');
  expect(await fake.captured('gbp')).toBe(4500);
});

test('a declined card leaves the order as it was', async () => {
  await fake.nextConfirmation().declines('insufficient_funds');

  const response = await pay();

  expect(response.status).toBe(402);
  expect(orders.get('1001').status).toBe('new');
});

test('the order waits until the bank has asked the customer', async () => {
  await fake.nextConfirmation().requiresAction();

  expect(await (await pay()).json()).toEqual({ status: 'requires_action' });
  expect(orders.get('1001').status).toBe('new');

  const [payment] = (await stripe.paymentIntents.list()).data;
  await fake.browser(payment.id).completesAuthentication();
  await fake.webhooks();

  expect(orders.get('1001').status).toBe('paid');
});

test('a customer who clicks twice pays once', async () => {
  await Promise.all([pay(), pay()]);

  expect(await fake.timesCaptured()).toBe(1);
});
```

`fake.webhooks()` waits until your application has answered them all, and tells how each went. `fake.retryWebhooks()` sends those that failed again.

### Webhooks that repeat, or come in another order <Badge type="info" text="Since 0.16.0" /> {#webhook-arrivals}

Stripe can send a webhook twice, even at the same moment, and in any order. Run a test once for each way that [webhooks can arrive](/guide/webhooks#repeated-events-and-other-orders):

```js
test.each(['repeated', 'repeated_later', 'reversed', 'shuffled', 'interrupted', 'at_once'])(
  'the order is paid when webhooks arrive %s',
  async (how) => {
    await fake.call(['webhooksArrive', how]);

    await pay();
    const webhooks = await fake.webhooks();

    expect(webhooks.every((webhook) => webhook.delivered)).toBe(true);
    expect(orders.get('1001').status).toBe('paid');
  },
);
```

`at_once` finds a handler that looks whether an event is new, waits for something such as a database, and only then saves it.

## Subscriptions

These tests start their fake as in [Setting up your tests](#setting-up-your-tests), and share a price:

```js
const monthlyPrice = () =>
  stripe.prices.create({
    currency: 'gbp',
    unit_amount: 1500,
    recurring: { interval: 'month' },
    product_data: { name: 'Video plan' },
  });
```

Renewals happen when you say so:

```js
test('a subscription is past due after a renewal fails', async () => {
  const customer = await stripe.customers.create({
    payment_method: 'pm_card_visa',
    invoice_settings: { default_payment_method: 'pm_card_visa' },
  });
  const subscription = await stripe.subscriptions.create({
    customer: customer.id,
    items: [{ price: (await monthlyPrice()).id }],
  });

  await fake.subscription(subscription.id).renews();
  expect(await fake.captured('gbp')).toBe(3000);

  await fake.subscription(subscription.id).failsToRenew('insufficient_funds');
  expect((await stripe.subscriptions.retrieve(subscription.id)).status).toBe('past_due');
});
```

Or let time pass, and everything that is due happens in order:

```js
test('a year goes by', async () => {
  const customer = await stripe.customers.create({
    payment_method: 'pm_card_visa',
    invoice_settings: { default_payment_method: 'pm_card_visa' },
  });
  await stripe.subscriptions.create({ customer: customer.id, items: [{ price: (await monthlyPrice()).id }] });

  await fake.timePasses('370 days');

  expect(await fake.timesCaptured()).toBe(13); // the first payment, and twelve renewals
});
```

## Checkout

The `checkout` method acts for the customer on Stripe's page:

```js
test('a customer pays on a Checkout page', async () => {
  const session = await stripe.checkout.sessions.create({
    mode: 'subscription',
    line_items: [{ price: (await monthlyPrice()).id, quantity: 1 }],
    success_url: 'https://shop.example/thanks',
  });

  await fake.checkout(session.id).completes();

  expect((await stripe.checkout.sessions.retrieve(session.id)).payment_status).toBe('paid');
});
```

## Next.js

A route handler takes a standard `Request`, so a test can call it without starting Next.js:

```js [app/api/stripe/webhook/route.js]
import Stripe from 'stripe';

const stripe = new Stripe(process.env.STRIPE_SECRET_KEY);

export async function POST(request) {
  let event;
  try {
    event = stripe.webhooks.constructEvent(
      await request.text(),
      request.headers.get('stripe-signature'),
      process.env.STRIPE_WEBHOOK_SECRET,
    );
  } catch {
    return new Response('Bad signature', { status: 400 });
  }

  if (event.type === 'customer.subscription.deleted') {
    // Close the customer's access...
  }

  return new Response(null, { status: 204 });
}
```

Take an event from the fake, sign it, and hand it to the route:

```js [tests/webhook-route.test.js]
import Stripe from 'stripe';
import { StripeFake } from 'stripe-fake';
import { afterEach, beforeEach, expect, test, vi } from 'vitest';

let fake;
beforeEach(async () => { fake = await StripeFake.start(); });
afterEach(() => fake.end());

test('the route takes an event that Stripe signed', async () => {
  vi.stubEnv('STRIPE_SECRET_KEY', 'sk_test_example');
  vi.stubEnv('STRIPE_WEBHOOK_SECRET', 'whsec_test');
  const { POST } = await import('../app/api/stripe/webhook/route.js');

  await new Stripe(fake.key, fake.options).customers.create({ email: 'ada@example.com' });
  const webhook = await fake.lastEvent('customer.created').signedWith('whsec_test');

  const send = (signature) =>
    POST(new Request('http://localhost/api/stripe/webhook', {
      method: 'POST',
      headers: { 'stripe-signature': signature },
      body: webhook.payload,
    }));

  expect((await send(webhook.signature)).status).toBe(204);
  expect((await send('t=1,v1=wrong')).status).toBe(400);
});
```

For the client in your own code, take the address from the environment. The local server then also works with `next dev`:

```js [lib/stripe.js]
import Stripe from 'stripe';

const fake = process.env.STRIPE_FAKE_URL && new URL(process.env.STRIPE_FAKE_URL);

export const stripe = new Stripe(
  process.env.STRIPE_SECRET_KEY,
  fake ? { protocol: 'http', host: fake.hostname, port: fake.port } : {},
);
```

## In a browser, with Playwright

The server has a page behind the `url` of a Checkout session. Let Playwright start the server and your application. With `STRIPE_FAKE_URL`, the helper uses that server, and so does an application with the client above:

```js [playwright.config.js]
import { defineConfig } from '@playwright/test';

process.env.STRIPE_FAKE_URL = 'http://127.0.0.1:12111';

export default defineConfig({
  testDir: './browser',
  webServer: [
    { command: 'npx stripe-fake', url: 'http://127.0.0.1:12111' },
    { command: 'npm start', url: 'http://localhost:3000' }, // your application
  ],
});
```

```js [browser/checkout.spec.js]
import { expect, test } from '@playwright/test';
import Stripe from 'stripe';
import { StripeFake } from 'stripe-fake';

test('a customer pays on the Checkout page', async ({ page }) => {
  const fake = await StripeFake.start();
  const stripe = new Stripe(fake.key, fake.options);
  const session = await stripe.checkout.sessions.create({
    mode: 'payment',
    line_items: [{
      price_data: { currency: 'gbp', unit_amount: 1200, product_data: { name: 'Tea' } },
      quantity: 1,
    }],
    success_url: 'http://localhost:3000/thanks',
  });

  await page.goto(session.url);
  await page.getByLabel('Email').fill('ada@example.com');
  await page.getByLabel('Card number').fill('4242 4242 4242 4242');
  await page.getByLabel('Expiry date').fill('12/34');
  await page.getByLabel('Security code').fill('123');
  await page.getByLabel('Name on the card').fill('Ada Lovelace');
  await page.getByRole('button', { name: 'Pay' }).click();

  await expect(page.getByText('Thank you')).toBeVisible();
  expect(await fake.captured('gbp')).toBe(1200);
  await fake.end();
});
```

To test your own card form with Stripe Elements, read [Card forms in a browser](/guide/card-forms).

## Everything else {#everything-else}

The helper has methods of its own for what most tests need. For all others, `call` takes the methods of the [API reference](/reference/api/), each as a list with its name and arguments. PHP's `$stripe->nextRefund()->staysPending()` becomes:

```js
await fake.call(['nextRefund'], ['staysPending']);
```

| Method | What it does |
| --- | --- |
| `nextConfirmation()` | `declines(code)`, `requiresAction()` or `succeedsButLosesResponse(times)` |
| `browser(paymentIntent)` | `completesAuthentication()` or `failsAuthentication()` |
| `subscription(id)` | `renews()`, `failsToRenew(code)`, `trialEnds()`, `daysPass(days)` or `ends()` |
| `checkout(session)` | `completes(card)`, `declines(code)` or `expires()` |
| `timePasses('32 days')` | Lets time go by, with everything that is due in it. |
| `captured(currency)`, `timesCaptured()` | The money taken so far, and how many times. |
| `refunded(currency)`, `timesRefunded()` | The same for refunds. |
| `lastEvent(type).signedWith(secret)` | The `payload` and `signature` of a webhook. |
| `sendWebhooksTo(url, secret)`, `webhooks()`, `retryWebhooks()` | Webhooks that the server sends. |

Every request to the fake is a promise, so wait for it with `await`.

## While you develop

Start the server together with your application, and let it send every webhook there:

```json [package.json]
{
  "scripts": {
    "dev": "next dev",
    "dev:stripe": "stripe-fake --forward-to=http://localhost:3000/api/stripe/webhook"
  }
}
```

The webhooks are signed with `whsec_test`. `--webhook-secret` chooses another secret.

## GitHub Actions

The tests start the server themselves, so there is nothing to add:

```yaml
- uses: actions/setup-node@v4
- run: npm ci
- run: npm test
```

Don't leave out optional dependencies with `--omit=optional`. The program for your computer is one of them.
