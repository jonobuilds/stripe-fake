import { defineConfig } from 'vitepress'

const repository = 'https://github.com/jonobuilds/stripe-fake'

// The release that these pages describe. Change it with every release, before the site is published.
const version = '0.17.0'

// Set DOCS_BASE to '/stripe-fake/' when the site is served from a folder, as GitHub Pages does.
const base = process.env.DOCS_BASE ?? '/'

const examples = [
  { text: 'All examples', link: '/examples/' },
  { text: 'Take a card payment', link: '/examples/card-payment' },
  { text: 'Charge when the order ships', link: '/examples/charge-on-dispatch' },
  { text: 'Fulfil orders from a webhook', link: '/examples/webhooks' },
  { text: 'Refund an order', link: '/examples/refunds' },
  { text: 'Charge a member every month', link: '/examples/membership' },
  { text: 'Sell a subscription', link: '/examples/subscription' },
  { text: 'Upgrade a subscription', link: '/examples/plan-change' },
  { text: 'Sell with Stripe Checkout', link: '/examples/checkout' },
  { text: 'Let customers manage their cards', link: '/examples/saved-cards' },
  { text: 'Sell at the price in Stripe', link: '/examples/price-list' },
  { text: 'Retry without charging twice', link: '/examples/safe-retries' },
  { text: 'Take a booking for a host', link: '/examples/marketplace' },
  { text: 'Answer a chargeback', link: '/examples/disputes' },
  { text: 'A Laravel checkout and webhook', link: '/examples/laravel' },
  { text: 'A membership with Laravel Cashier', link: '/examples/cashier' },
  { text: 'Ideas for Laravel applications', link: '/examples/laravel-ideas' },
]

export default defineConfig({
  title: 'stripe-fake',
  description: 'Test your Stripe code in Pest or PHPUnit, or in any other language through a local server, with no network and no Stripe account.',
  lang: 'en-GB',
  base,
  cleanUrls: true,
  head: [['link', { rel: 'icon', type: 'image/svg+xml', href: `${base}favicon.svg` }]],

  markdown: {
    theme: { light: 'github-light-high-contrast', dark: 'github-dark' },
    config(md) {
      // VitePress only shows the [name] of a code block inside a group. This shows it above a block of its own.
      // The parts of tests/Examples (which have src) stay without, because the same name would repeat down the page.
      const fence = md.renderer.rules.fence!
      md.renderer.rules.fence = (tokens, index, ...rest) => {
        const name = 'src' in tokens[index] ? undefined : tokens[index].info.match(/\[(.+)\]/)?.[1] // Rendering removes it.
        const block = fence(tokens, index, ...rest)
        return name ? `<figure class="named-code"><figcaption>${md.utils.escapeHtml(name)}</figcaption>${block}</figure>` : block
      }

      // Long names break after _, / or a dot.
      const code = md.renderer.rules.code_inline!
      md.renderer.rules.code_inline = (...given) => code(...given).replace(/(?<=>[^<]*[\w}][_/.])(?=\w)/g, '<wbr>')
    },
  },

  // The home page reads tests/Examples/outcomes.json, which is outside this folder.
  vite: { server: { fs: { allow: ['..'] } } },

  themeConfig: {
    logo: { light: '/symbol.svg', dark: '/symbol-dark.svg', alt: '' },
    nav: [
      { text: 'Documentation', link: '/guide/getting-started', activeMatch: '/guide/' },
      { text: 'Examples', link: '/examples/', activeMatch: '/examples/' },
      { text: 'Cheat sheet', link: '/reference/outcomes' },
      { text: 'API', link: '/reference/api/', activeMatch: '^/reference/api/' },
      { text: `v${version}`, link: `/reference/changelog#v${version.replaceAll('.', '-')}` },
    ],
    sidebar: [
      {
        text: 'Prologue',
        items: [
          { text: 'Changelog', link: '/reference/changelog' },
          { text: 'Upgrade guide', link: '/guide/upgrade' },
          { text: 'Contribution guide', link: `${repository}/blob/main/CONTRIBUTING.md` },
        ],
      },
      {
        text: 'First steps',
        items: [
          { text: 'Getting started', link: '/guide/getting-started' },
          { text: 'How it works', link: '/guide/how-it-works' },
          { text: 'Expectations', link: '/reference/expectations' },
        ],
      },
      {
        text: 'Taking payments',
        items: [
          { text: 'Payments', link: '/guide/payments' },
          { text: 'Test cards', link: '/guide/test-cards' },
          { text: 'Refunds', link: '/guide/refunds' },
          { text: 'Saved cards', link: '/guide/saved-cards' },
          { text: 'Other payment methods', link: '/guide/payment-methods' },
          { text: 'Payments from AI agents', link: '/guide/shared-payments' },
          { text: 'Checkout', link: '/guide/checkout' },
          { text: 'Payments in person', link: '/guide/terminal' },
          { text: 'Disputes and fraud', link: '/guide/disputes' },
        ],
      },
      {
        text: 'Billing',
        items: [
          { text: 'Subscriptions', link: '/guide/subscriptions' },
          { text: 'Usage-based billing', link: '/guide/usage-billing' },
          { text: 'Invoices and tax', link: '/guide/invoices' },
          { text: 'Payments made elsewhere', link: '/guide/payment-records' },
          { text: 'Products, lists and search', link: '/guide/products' },
        ],
      },
      {
        text: 'Other products',
        items: [
          { text: 'Identity checks', link: '/guide/identity' },
          { text: 'Bank connections', link: '/guide/bank-connections' },
          { text: 'Issued cards', link: '/guide/issuing' },
          { text: 'Financial accounts', link: '/guide/treasury' },
          { text: 'Reports and Sigma', link: '/guide/reports' },
          { text: 'Climate orders', link: '/guide/climate' },
        ],
      },
      {
        text: 'Your application',
        items: [
          { text: 'Webhooks', link: '/guide/webhooks' },
          { text: 'Passing time', link: '/guide/time' },
          { text: 'Who still has access', link: '/guide/access' },
          { text: 'Connection problems', link: '/guide/connection-problems' },
        ],
      },
      {
        text: 'Laravel',
        items: [
          { text: 'Laravel', link: '/guide/laravel' },
          { text: 'Laravel Cashier', link: '/guide/cashier' },
          { text: 'A membership with Cashier', link: '/examples/cashier' },
          { text: 'Ideas for Laravel', link: '/examples/laravel-ideas' },
        ],
      },
      {
        text: 'Other languages',
        items: [
          { text: 'Every language', link: '/guide/other-languages' },
          { text: 'JavaScript and TypeScript', link: '/guide/javascript' },
          { text: 'Python', link: '/guide/python' },
          { text: 'Ruby', link: '/guide/ruby' },
          { text: 'Go', link: '/guide/go' },
          { text: 'Rust', link: '/guide/rust' },
          { text: 'Local server', link: '/guide/local-server' },
          { text: 'Control panel', link: '/guide/control-panel' },
          { text: 'Docker', link: '/guide/docker' },
          { text: 'Card forms in a browser', link: '/guide/card-forms' },
        ],
      },
      {
        text: 'Moving money',
        items: [
          { text: 'Balance and payouts', link: '/guide/balance' },
          { text: 'Connect', link: '/guide/connect' },
          { text: 'Global Payouts', link: '/guide/global-payouts' },
        ],
      },
      { text: 'Real-world examples', collapsed: true, items: examples },
      {
        text: 'API reference',
        collapsed: true,
        items: [
          { text: 'All methods', link: '/reference/api/' },
          { text: 'Setup and settings', link: '/reference/api/setup' },
          { text: 'Planned outcomes', link: '/reference/api/planned-outcomes' },
          { text: 'What the customer does', link: '/reference/api/customers' },
          { text: 'What happens later', link: '/reference/api/later' },
          { text: 'Subscriptions', link: '/reference/api/subscriptions' },
          { text: 'Connected accounts', link: '/reference/api/connect' },
          { text: "Stripe's v2 API", link: '/reference/api/v2' },
          { text: 'Other products', link: '/reference/api/other-products' },
          { text: 'Money and requests', link: '/reference/api/money' },
          { text: 'Webhook events', link: '/reference/api/events' },
          { text: 'Exceptions', link: '/reference/api/exceptions' },
        ],
      },
      {
        text: 'Reference',
        items: [
          { text: 'Cheat sheet', link: '/reference/outcomes' },
          { text: 'Supported endpoints', link: '/reference/endpoints' },
          { text: 'Supported versions', link: '/reference/versions' },
          { text: 'Webhook event types', link: '/reference/webhooks' },
          { text: 'Where Stripe surprises you', link: '/reference/differences' },
          { text: 'What it does not cover', link: '/reference/limits' },
          { text: 'Not confirmed against Stripe', link: '/reference/unconfirmed' },
        ],
      },
    ],
    outline: { level: [2, 3], label: 'On this page' },
    search: { provider: 'local' },
    socialLinks: [{ icon: 'github', link: repository }],
    editLink: { pattern: `${repository}/edit/main/docs/:path`, text: 'Improve this page' },
    footer: { message: 'An unofficial package, not affiliated with or endorsed by Stripe or Pest. MIT licence.' },
  },
})
