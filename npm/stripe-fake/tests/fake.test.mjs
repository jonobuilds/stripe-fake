// Run this in a project that has installed stripe-fake and stripe: node --test fake.test.mjs
import assert from 'node:assert/strict';
import { execFileSync, spawnSync } from 'node:child_process';
import { once } from 'node:events';
import { createServer } from 'node:http';
import { afterEach, beforeEach, test } from 'node:test';
import Stripe from 'stripe';
import { StripeFake } from 'stripe-fake';

const clientOf = (fake) => new Stripe(fake.key, { ...fake.options, maxNetworkRetries: 0 });
let fake, stripe;

beforeEach(async () => {
  fake = await StripeFake.start();
  stripe = clientOf(fake);
});
afterEach(() => fake.end());

const pay = (client = stripe) =>
  client.paymentIntents.create({
    amount: 1000,
    currency: 'gbp',
    payment_method: 'pm_card_visa',
    confirm: true,
    return_url: 'https://example.com/return',
  });

const monthly = async () =>
  (await stripe.prices.create({ currency: 'gbp', unit_amount: 1500, recurring: { interval: 'month' }, product_data: { name: 'Tea' } })).id;

const subscribe = async (more) => {
  const customer = await stripe.customers.create({
    payment_method: 'pm_card_visa',
    invoice_settings: { default_payment_method: 'pm_card_visa' },
  });
  return (await stripe.subscriptions.create({ customer: customer.id, items: [{ price: await monthly() }], ...more })).id;
};

test('it takes and refunds a payment, and signs its event', async () => {
  await stripe.refunds.create({ payment_intent: (await pay()).id, amount: 400 });

  assert.deepEqual([await fake.captured('gbp'), await fake.timesCaptured()], [1000, 1]);
  assert.deepEqual([await fake.refunded('gbp'), await fake.timesRefunded()], [400, 1]);

  const { payload, signature } = await fake.lastEvent('payment_intent.succeeded').signedWith('whsec_other');
  assert.equal(stripe.webhooks.constructEvent(payload, signature, 'whsec_other').type, 'payment_intent.succeeded');
});

test('every test has a Stripe of its own', async () => {
  await stripe.customers.create({ email: 'ada@example.com' });
  const other = await StripeFake.start();

  assert.equal((await stripe.customers.list()).data.length, 1);
  assert.equal((await clientOf(other).customers.list()).data.length, 0);
  await other.end();
});

test('it plans how a payment ends', async () => {
  await fake.nextConfirmation().declines('insufficient_funds');
  await assert.rejects(pay(), { decline_code: 'insufficient_funds' });

  for (const [does, status] of [['completesAuthentication', 'succeeded'], ['failsAuthentication', 'requires_payment_method']]) {
    await fake.nextConfirmation().requiresAction();
    const payment = await pay();
    assert.equal(payment.status, 'requires_action');
    await fake.browser(payment.id)[does]();
    assert.equal((await stripe.paymentIntents.retrieve(payment.id)).status, status);
  }

  await fake.nextConfirmation().succeedsButLosesResponse();
  await assert.rejects(pay(), { type: 'StripeConnectionError' });
  assert.equal(await fake.timesCaptured(), 2);

  // With its usual retries, stripe-node gets the saved answer, unless that one gets lost too.
  const retrying = new Stripe(fake.key, { ...fake.options, maxNetworkRetries: 2 });
  await fake.nextConfirmation().succeedsButLosesResponse();
  assert.equal((await pay(retrying)).status, 'succeeded');
  await fake.nextConfirmation().succeedsButLosesResponse(3);
  await assert.rejects(pay(retrying), { type: 'StripeConnectionError' });
  assert.equal(await fake.timesCaptured(), 4);
});

test('time passes for a subscription', async () => {
  const id = await subscribe({ trial_period_days: 14 });
  const subscription = fake.subscription(id);
  await subscription.daysPass(3);
  await subscription.trialEnds();
  await subscription.renews();
  assert.equal(await fake.captured('gbp'), 3000);
  await fake.timePasses('32 days');
  assert.equal(await fake.captured('gbp'), 4500);

  await subscription.failsToRenew('insufficient_funds');
  assert.equal((await stripe.subscriptions.retrieve(id)).status, 'past_due');

  const cancelled = await subscribe({ cancel_at_period_end: true });
  await fake.subscription(cancelled).ends();
  assert.equal((await stripe.subscriptions.retrieve(cancelled)).status, 'canceled');
});

test('a customer uses Checkout', async () => {
  const open = async () =>
    (await stripe.checkout.sessions.create({
      mode: 'subscription',
      line_items: [{ price: await monthly(), quantity: 1 }],
      success_url: 'https://example.com/thanks',
    })).id;
  const [paid, left] = [await open(), await open()];
  await fake.checkout(paid).declines('insufficient_funds');
  await fake.checkout(paid).completes();
  await fake.checkout(left).expires();

  assert.equal((await stripe.checkout.sessions.retrieve(paid)).payment_status, 'paid');
  assert.equal((await stripe.checkout.sessions.retrieve(left)).status, 'expired');
});

test('webhooks reach an application, and are sent again when it fails', async () => {
  const received = [];
  const application = createServer(async (request, response) => {
    let body = '';
    for await (const part of request) body += part;
    received.push(stripe.webhooks.constructEvent(body, request.headers['stripe-signature'], 'whsec_test').type);
    response.writeHead(received.length === 1 ? 500 : 200).end();
  }).listen(0, '127.0.0.1');
  await once(application, 'listening');

  await fake.sendWebhooksTo(`http://127.0.0.1:${application.address().port}/webhooks`);
  await stripe.customers.create({ email: 'ada@example.com' });

  const [failed] = await fake.webhooks();
  assert.deepEqual([failed.type, failed.status, failed.delivered], ['customer.created', 500, false]);
  const [again] = await fake.retryWebhooks();
  assert.deepEqual([again.status, again.delivered, again.attempts], [200, true, 2]);
  assert.deepEqual(received, ['customer.created', 'customer.created']);
  application.close();
});

test('it says what the fake refuses, and what was planned in vain', async () => {
  await assert.rejects(fake.call(['noSuchMethod']), /no public method/);

  const other = await StripeFake.start();
  await other.nextConfirmation().requiresAction();
  await assert.rejects(other.end(), /requiresAction\(\) was never used/);
});

test('a process ends by itself, with CommonJS too', () => {
  const script = "require('stripe-fake').StripeFake.start().then((fake) => console.log(fake.url))";
  assert.match(execFileSync(process.execPath, ['-e', script], { encoding: 'utf8', timeout: 10_000 }), /^http:/);
});

test('one server can serve every test file', () => {
  const script = `
    require('stripe-fake/global-setup')().then(async () => {
      const again = "require('stripe-fake').StripeFake.start().then((fake) => process.stdout.write(fake.url))";
      const { stdout } = await require('node:util').promisify(require('node:child_process').execFile)(process.execPath, ['-e', again]);
      console.log(stdout === process.env.STRIPE_FAKE_URL);
    })`;
  const { stdout } = spawnSync(process.execPath, ['-e', script], { encoding: 'utf8', timeout: 10_000 });
  assert.equal(stdout, 'true\n');
});
