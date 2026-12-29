<script setup lang="ts">
import { computed, ref } from 'vue'
import { withBase } from 'vitepress'
import outcomes from '../../../tests/Examples/outcomes.json'

const chosen = ref(0)
const outcome = computed(() => outcomes[chosen.value])

const answer = computed(() => {
  const { throws, http } = outcome.value
  if (throws === null) return `HTTP ${http}, and nothing is thrown`
  return http === null ? `${throws}, with no HTTP status` : `${throws}, HTTP ${http}`
})
const pounds = (pence: number) => new Intl.NumberFormat('en-GB', { style: 'currency', currency: 'GBP' }).format(pence / 100)

const examples = [
  ['card-payment', 'Take a card payment', 'Declines, bank checks, and money that takes days.'],
  ['charge-on-dispatch', 'Charge when the order ships', 'Hold the money first, and cope when the hold expires.'],
  ['webhooks', 'Fulfil orders from a webhook', 'Signed events that repeat, arrive late or are forged.'],
  ['refunds', 'Refund an order', 'One item at a time, and refunds that fail days later.'],
  ['membership', 'Charge a member every month', 'A saved card, a monthly job and a bank that says no.'],
  ['subscription', 'Sell a subscription', 'A first payment, a renewal that fails and a customer who leaves.'],
  ['plan-change', 'Upgrade a subscription', 'Charge the difference at once, or keep the old plan.'],
  ['checkout', 'Sell with Stripe Checkout', 'Act for the customer on Stripe\'s own payment page.'],
  ['saved-cards', 'Let customers manage their cards', 'List, renew and remove, but never the card of a stranger.'],
  ['price-list', 'Sell at the price in Stripe', 'Prices that change, and the card named on the receipt.'],
  ['safe-retries', 'Retry without charging twice', 'A queue job that loses its connection at the worst moment.'],
  ['marketplace', 'Take a booking for a host', 'Money that must reach the right connected account.'],
  ['disputes', 'Answer a chargeback', 'Send the evidence, and decide for the bank.'],
  ['laravel', 'A Laravel checkout and webhook', 'Real routes, a controller and the database.'],
]

const languages = [
  ['go', 'Go'],
  ['rust', 'Rust'],
  ['javascript-and-typescript', 'JavaScript'],
  ['python', 'Python'],
  ['ruby', 'Ruby'],
  ['any-other-language', 'Any other'],
]
</script>

<template>
  <div class="home">
    <header>
      <h1>Make Stripe fail on purpose</h1>
      <p class="lead">
        stripe-fake answers the official stripe-php library inside your Pest and PHPUnit tests. Decline a card, lose a
        response or fail a refund days later, with no network and no Stripe account.
      </p>
      <p class="lead">
        Not using PHP? It also runs as a
        <a :href="withBase('/guide/other-languages')">local server for Go, Rust, JavaScript, Python, Ruby</a> and other
        languages.
      </p>
      <p class="actions">
        <a class="primary" :href="withBase('/guide/getting-started')">Get started</a>
        <a class="secondary" :href="withBase('/examples/')">See real examples</a>
      </p>
    </header>

    <section class="bench" aria-labelledby="bench-title">
      <h2 id="bench-title">What should happen to this £100 payment?</h2>
      <div class="bench-body">
        <fieldset>
          <legend class="visually-hidden">Outcome of the payment</legend>
          <label v-for="(item, index) in outcomes" :key="item.label">
            <input v-model="chosen" type="radio" name="outcome" :value="index" />
            <span>{{ item.label }}</span>
          </label>
        </fieldset>

        <div class="result" aria-live="polite">
          <pre tabindex="0" aria-label="The test"><code>$stripe = StripeFake::install();
<mark>{{ outcome.plan }}</mark>

$checkout->pay($order); <i>// your own code</i>

expect($stripe)->toHaveCaptured(<b>{{ outcome.captured }}</b>, 'gbp');</code></pre>
          <dl>
            <div>
              <dt>Your code gets</dt>
              <dd>{{ answer }}</dd>
            </div>
            <div>
              <dt>The payment at Stripe</dt>
              <dd>
                <code v-if="outcome.status">{{ outcome.status }}</code>
                <template v-else>does not exist</template>
              </dd>
            </div>
            <div>
              <dt>Money taken</dt>
              <dd>{{ pounds(outcome.captured) }}</dd>
            </div>
          </dl>
          <p>{{ outcome.advice }}</p>
        </div>
      </div>
    </section>

    <section class="examples" aria-labelledby="examples-title">
      <h2 id="examples-title">Start from something real</h2>
      <p>Each example is a small, complete feature with its tests. Copy the one closest to yours.</p>
      <ul>
        <li v-for="[page, title, text] in examples" :key="page">
          <a :href="withBase(`/examples/${page}`)">{{ title }}</a>
          <span>{{ text }}</span>
        </li>
      </ul>
    </section>

    <section class="languages" aria-labelledby="languages-title">
      <h2 id="languages-title">Use it in any language</h2>
      <p>
        Start the fake with one command, which needs no PHP, and point your Stripe library at it. The guide
        has an example for each language. This part is experimental.
      </p>
      <pre tabindex="0" aria-label="The command"><code>npx stripe-fake</code></pre>
      <p class="actions">
        <a v-for="[id, name] in languages" :key="id" class="secondary" :href="withBase(`/guide/other-languages#${id}`)">{{ name }}</a>
      </p>
    </section>

    <section class="honest" aria-labelledby="honest-title">
      <h2 id="honest-title">What it cannot tell you</h2>
      <p>
        The fake was compared with Stripe test mode and corrected to match, but it is not Stripe. Some behaviour could not
        be compared, and some of Stripe is not supported yet. Read
        <a :href="withBase('/reference/limits')">what it does not cover</a>, and still check in Stripe test mode before you
        release.
      </p>
    </section>
  </div>
</template>

<style scoped>
.home {
  max-width: 1120px;
  margin: 0 auto;
  padding: 56px 32px 88px;
}

h1 {
  max-width: 16ch;
  font-size: 3.25rem;
  font-weight: 750;
  line-height: 1.05;
  letter-spacing: -0.03em;
  text-wrap: balance;
}

h2 {
  font-size: 1.5rem;
  font-weight: 700;
  line-height: 1.25;
  letter-spacing: -0.015em;
  text-wrap: balance;
}

.lead {
  max-width: 62ch;
  margin-top: 20px;
  font-size: 1.1875rem;
  line-height: 1.55;
  color: var(--vp-c-text-2);
}

.actions {
  display: flex;
  flex-wrap: wrap;
  gap: 12px;
  margin-top: 28px;
}

.actions a {
  padding: 11px 20px;
  border: 1px solid transparent;
  border-radius: 8px;
  font-weight: 600;
  transition: background-color 0.15s, border-color 0.15s;
}

.primary {
  color: #fff;
  background: var(--vp-c-brand-3);
}

.primary:hover {
  background: #084d46;
}

.actions .secondary {
  border-color: var(--vp-c-border);
}

.actions .secondary:hover {
  border-color: var(--vp-c-brand-1);
  color: var(--vp-c-brand-1);
}

.bench {
  margin-top: 56px;
}

.bench-body {
  display: grid;
  grid-template-columns: minmax(230px, 300px) minmax(0, 1fr);
  margin-top: 18px;
  overflow: hidden;
  border: 1px solid var(--vp-c-divider);
  border-radius: 12px;
}

fieldset {
  min-width: 0;
  padding: 12px;
  border: 0;
  background: var(--vp-c-bg-alt);
}

label {
  display: flex;
  gap: 10px;
  align-items: center;
  min-height: 44px;
  padding: 8px 12px;
  border-radius: 8px;
  color: var(--vp-c-text-2);
  cursor: pointer;
}

label:hover {
  color: var(--vp-c-text-1);
}

label:has(input:checked) {
  font-weight: 600;
  color: var(--vp-c-text-1);
  background: var(--vp-c-brand-soft);
}

label:has(input:focus-visible) {
  outline: 2px solid var(--vp-c-brand-1);
}

input {
  flex: none;
  width: 16px;
  height: 16px;
  accent-color: var(--vp-c-brand-1);
}

input:focus-visible {
  outline: 0;
}

.result {
  min-width: 0;
  padding: 24px;
}

pre {
  margin: 0;
  overflow-x: auto;
  font-family: var(--vp-font-family-mono);
  font-size: 0.875rem;
  line-height: 1.75;
}

pre mark {
  padding: 3px 6px;
  margin-left: -6px;
  border-radius: 4px;
  color: inherit;
  background: var(--vp-c-brand-soft);
}

pre i {
  font-style: normal;
  color: var(--vp-c-text-3);
}

dl {
  display: grid;
  grid-template-columns: minmax(0, 1fr) 205px 90px;
  gap: 16px 24px;
  margin-top: 20px;
  padding-top: 20px;
  border-top: 1px solid var(--vp-c-divider);
}

dt {
  font-size: 0.875rem;
  color: var(--vp-c-text-2);
}

dd {
  margin: 2px 0 0;
  font-weight: 600;
  font-variant-numeric: tabular-nums;
  overflow-wrap: anywhere;
}

dd code {
  font-family: var(--vp-font-family-mono);
  font-size: 0.875rem;
}

/* Room for the longest advice, so that choosing an outcome does not move the page. */
.result > p {
  min-height: 3.2em;
  margin-top: 18px;
  max-width: 62ch;
  line-height: 1.6;
}

.examples,
.languages,
.honest {
  margin-top: 72px;
}

.languages pre {
  margin-top: 18px;
  padding: 14px 18px;
  border: 1px solid var(--vp-c-divider);
  border-radius: 8px;
  background: var(--vp-c-bg-alt);
}

.languages .actions {
  margin-top: 18px;
}

.examples > p,
.languages > p:not(.actions),
.honest p {
  max-width: 66ch;
  margin-top: 10px;
  line-height: 1.65;
  color: var(--vp-c-text-2);
}

ul {
  display: grid;
  grid-template-columns: 1fr 1fr;
  column-gap: 48px;
  margin-top: 20px;
}

li {
  padding: 16px 0;
  border-top: 1px solid var(--vp-c-divider);
}

.lead a,
li a,
.honest a {
  font-weight: 600;
  color: var(--vp-c-brand-1);
}

.lead a,
li a:hover,
.honest a {
  text-decoration: underline;
  text-underline-offset: 3px;
}

li span {
  display: block;
  margin-top: 2px;
  color: var(--vp-c-text-2);
}

.visually-hidden {
  position: absolute;
  width: 1px;
  height: 1px;
  overflow: hidden;
  clip-path: inset(50%);
}

@media (max-width: 767px) {
  .home {
    padding: 36px 20px 64px;
  }

  h1 {
    font-size: 2.375rem;
  }

  .lead {
    font-size: 1.0625rem;
  }

  .bench-body,
  dl,
  ul {
    grid-template-columns: minmax(0, 1fr);
  }

  .result {
    padding: 20px;
  }

  pre {
    font-size: 0.8125rem;
  }
}
</style>
