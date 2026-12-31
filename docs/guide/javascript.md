---
description: Test Stripe code in Node.js with the npm package, from a Vitest setup and an Express application to Next.js and Playwright.
---

# JavaScript and TypeScript

## Introduction

The npm package `stripe-fake` is a [local server](/guide/local-server) that behaves like Stripe. Your application keeps using [stripe-node](https://github.com/stripe/stripe-node), and only the address and the key change. You need no Stripe account, no real keys, no network and no PHP. Any key that begins with `sk_test_` works, so the examples make them up.

This page sets it up with [Vitest](https://vitest.dev), and then tests an Express application. The same helper works with Jest, Mocha or `node:test`.

## Installation

```bash
npm install --save-dev stripe-fake
```

To look around by hand first, start it and point any Stripe library at `http://127.0.0.1:12111`:

```bash
npx stripe-fake
```

## Setting up your tests

Start the server once, before all tests:

```js [vitest.config.js]
import { defineConfig } from 'vitest/config';

export default defineConfig({
  test: { globalSetup: './tests/global-setup.js' },
});
```

```js [tests/global-setup.js]
import { spawn } from 'node:child_process';
import { once } from 'node:events';

export default async function () {
  const server = spawn(process.execPath, ['node_modules/stripe-fake/stripe-fake.js', '--port=12111']);
  await once(server.stdout, 'data'); // It prints its address when it is ready.

  return () => server.kill();
}
```

Then add a helper that gives each test a Stripe of its own. Every key starts empty, so tests can run side by side:

```js [tests/stripe-fake.js]
import { randomUUID } from 'node:crypto';
import Stripe from 'stripe';

const server = new URL('http://127.0.0.1:12111');

/** A Stripe of its own for one test. */
export function createStripeFake() {
  const key = `sk_test_${randomUUID()}`;

  const send = async (method, path, body) => {
    const response = await fetch(new URL(path, server), {
      method,
      headers: { Authorization: `Bearer ${key}` },
      body: body && JSON.stringify(body),
    });
    const answer = await response.json();
    if (answer.error) throw new Error(answer.error.message);
    return answer;
  };

  return {
    /** The client to give to your application. */
    stripe: new Stripe(key, { protocol: 'http', host: server.hostname, port: server.port }),

    /** Calls a method of the fake: call(['subscription', id], ['renews']) */
    call: async (...steps) => (await send('POST', '/_fake', steps)).result,

    /** Sends every event from now on to your application. */
    sendWebhooksTo: (url, secret) => send('POST', '/_fake/webhooks', { url, secret }),

    /** Waits until your application has answered every webhook. */
    webhooks: async () => (await send('GET', '/_fake/webhooks')).webhooks,

    /** Ends the test, and fails it when something went wrong unseen. */
    end: async () => {
      const { problems } = await send('DELETE', '/_fake');
      if (problems.length > 0) throw new Error(problems.join('\n'));
    },
  };
}
```

`call` takes the methods of the [API reference](/reference/api/), each as a list with its name and arguments. PHP's `$stripe->subscription($id)->renews()` becomes `fake.call(['subscription', id], ['renews'])`.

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
import { afterEach, beforeEach, expect, test } from 'vitest';
import { createApp } from '../src/app.js';
import { createStripeFake } from './stripe-fake.js';

let fake, orders, server, url;

beforeEach(async () => {
  fake = createStripeFake();
  orders = new Map([['1001', { total: 4500, status: 'new' }]]);

  server = createApp({ stripe: fake.stripe, webhookSecret: 'whsec_test', orders }).listen(0);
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
  expect(await fake.call(['captured', 'gbp'])).toBe(4500);
});

test('a declined card leaves the order as it was', async () => {
  await fake.call(['nextConfirmation'], ['declines', 'insufficient_funds']);

  const response = await pay();

  expect(response.status).toBe(402);
  expect(orders.get('1001').status).toBe('new');
});

test('the order waits until the bank has asked the customer', async () => {
  await fake.call(['nextConfirmation'], ['requiresAction']);

  expect(await (await pay()).json()).toEqual({ status: 'requires_action' });
  expect(orders.get('1001').status).toBe('new');

  const [payment] = (await fake.stripe.paymentIntents.list()).data;
  await fake.call(['browser', payment.id], ['completesAuthentication']);
  await fake.webhooks();

  expect(orders.get('1001').status).toBe('paid');
});

test('a customer who clicks twice pays once', async () => {
  await Promise.all([pay(), pay()]);

  expect(await fake.call(['timesCaptured'])).toBe(1);
});
```

`fake.end()` fails the test when your application called something that the fake does not support, or when an outcome that you planned never happened.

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

Renewals happen when you say so:

```js
test('a subscription is past due after a renewal fails', async () => {
  const { stripe } = fake;
  const customer = await stripe.customers.create({
    payment_method: 'pm_card_visa',
    invoice_settings: { default_payment_method: 'pm_card_visa' },
  });
  const subscription = await stripe.subscriptions.create({
    customer: customer.id,
    items: [{ price: (await monthlyPrice()).id }],
  });

  await fake.call(['subscription', subscription.id], ['renews']);
  expect(await fake.call(['captured', 'gbp'])).toBe(3000);

  await fake.call(['subscription', subscription.id], ['failsToRenew', 'insufficient_funds']);
  expect((await stripe.subscriptions.retrieve(subscription.id)).status).toBe('past_due');
});
```

Or let time pass, and everything that is due happens in order:

```js
test('a year goes by', async () => {
  const { stripe } = fake;
  const customer = await stripe.customers.create({
    payment_method: 'pm_card_visa',
    invoice_settings: { default_payment_method: 'pm_card_visa' },
  });
  await stripe.subscriptions.create({ customer: customer.id, items: [{ price: (await monthlyPrice()).id }] });

  await fake.call(['timePasses', '370 days']);

  expect(await fake.call(['timesCaptured'])).toBe(13); // the first payment, and twelve renewals
});
```

## Checkout

The `checkout` method acts for the customer on Stripe's page:

```js
test('a customer pays on a Checkout page', async () => {
  const { stripe } = fake;
  const session = await stripe.checkout.sessions.create({
    mode: 'subscription',
    line_items: [{ price: (await monthlyPrice()).id, quantity: 1 }],
    success_url: 'https://shop.example/thanks',
  });

  await fake.call(['checkout', session.id], ['completes']);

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
import { afterEach, beforeEach, expect, test, vi } from 'vitest';
import { createStripeFake } from './stripe-fake.js';

let fake;
beforeEach(() => { fake = createStripeFake(); });
afterEach(() => fake.end());

test('the route takes an event that Stripe signed', async () => {
  vi.stubEnv('STRIPE_SECRET_KEY', 'sk_test_example');
  vi.stubEnv('STRIPE_WEBHOOK_SECRET', 'whsec_test');
  const { POST } = await import('../app/api/stripe/webhook/route.js');

  await fake.stripe.customers.create({ email: 'ada@example.com' });
  const webhook = await fake.call(['lastEvent', 'customer.created'], ['signedWith', 'whsec_test']);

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

The server has a page behind the `url` of a Checkout session. Let Playwright start the server and your application:

```js [playwright.config.js]
import { defineConfig } from '@playwright/test';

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
import { createStripeFake } from '../tests/stripe-fake.js';

test('a customer pays on the Checkout page', async ({ page }) => {
  const fake = createStripeFake();
  const session = await fake.stripe.checkout.sessions.create({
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
  expect(await fake.call(['captured', 'gbp'])).toBe(1200);
  await fake.end();
});
```

To test your own card form with Stripe Elements, read [Card forms in a browser](/guide/card-forms).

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
