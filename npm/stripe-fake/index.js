'use strict';

const { randomUUID } = require('node:crypto');
const { address, send } = require('./server.js');

/** A Stripe of its own for one test. The types and what each method does are in index.d.ts. */
class StripeFake {
  static async start() {
    return new StripeFake(await address());
  }

  constructor(url) {
    this.url = url;
    this.key = `sk_test_${randomUUID().replaceAll('-', '')}`;
  }

  get options() {
    const { hostname, port } = new URL(this.url);
    return { protocol: 'http', host: hostname, port: Number(port || 80) };
  }

  async call(...steps) {
    return (await this.#send('POST', '/_fake', steps)).result;
  }

  nextConfirmation() {
    return this.#on(['nextConfirmation'], ['declines', 'requiresAction', 'succeedsButLosesResponse']);
  }

  browser(paymentIntent) {
    return this.#on(['browser', paymentIntent], ['completesAuthentication', 'failsAuthentication']);
  }

  subscription(id) {
    return this.#on(['subscription', id], ['renews', 'failsToRenew', 'trialEnds', 'daysPass', 'ends']);
  }

  checkout(session) {
    return this.#on(['checkout', session], ['completes', 'declines', 'expires']);
  }

  lastEvent(type) {
    return { signedWith: (secret) => this.call(['lastEvent', type], ['signedWith', secret]) };
  }

  async timePasses(time) {
    await this.call(['timePasses', time]);
  }

  captured(currency) {
    return this.call(['captured', currency]);
  }

  timesCaptured() {
    return this.call(['timesCaptured']);
  }

  refunded(currency) {
    return this.call(['refunded', currency]);
  }

  timesRefunded() {
    return this.call(['timesRefunded']);
  }

  async sendWebhooksTo(url, secret = 'whsec_test') {
    await this.#send('POST', '/_fake/webhooks', { url, secret });
  }

  async webhooks() {
    return (await this.#send('GET', '/_fake/webhooks')).webhooks;
  }

  async retryWebhooks() {
    return (await this.#send('POST', '/_fake/webhooks/retry')).webhooks;
  }

  async end() {
    const { problems } = await this.#send('DELETE', '/_fake');
    if (problems.length > 0) throw new Error(`stripe-fake: ${problems.join('\n')}`);
  }

  /** The methods of an object that the first step gives. */
  #on(first, names) {
    return Object.fromEntries(
      names.map((name) => [
        name,
        async (...values) => {
          await this.call(first, [name, ...values]);
        },
      ]),
    );
  }

  #send(method, path, body) {
    return send(this.url, this.key, method, path, body);
  }
}

exports.StripeFake = StripeFake;
