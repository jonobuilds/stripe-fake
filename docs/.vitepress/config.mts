import { defineConfig } from 'vitepress'

const repository = 'https://github.com/jonobuilds/stripe-fake'

// The release that these pages describe. Change it with every release, before the site is published.
const version = '0.9.0'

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
]

export default defineConfig({
  title: 'stripe-fake',
  description: 'Test your Stripe code in Pest or PHPUnit, with no network and no Stripe account.',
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

      // The README's scenarios are third-level headings. On a page of their own they are second-level.
      md.core.ruler.push('raise-headings', (state) => {
        if (!state.env.frontmatter?.raiseHeadings) return
        for (const token of state.tokens) {
          if (token.type.startsWith('heading_') && token.tag === 'h3') token.tag = 'h2'
        }
      })
    },
  },

  // The home page reads tests/Examples/outcomes.json, which is outside this folder.
  vite: { server: { fs: { allow: ['..'] } } },

  themeConfig: {
    nav: [
      { text: 'Guide', link: '/guide/getting-started', activeMatch: '/guide/' },
      { text: 'Examples', link: '/examples/', activeMatch: '/examples/' },
      { text: 'Reference', link: '/reference/outcomes', activeMatch: '^/reference/(?!api/)' },
      { text: 'API', link: '/reference/api/', activeMatch: '^/reference/api/' },
      { text: `v${version}`, link: `${repository}/releases/tag/v${version}` },
    ],
    sidebar: [
      {
        text: 'Guide',
        items: [
          { text: 'Getting started', link: '/guide/getting-started' },
          { text: 'How it works', link: '/guide/how-it-works' },
        ],
      },
      { text: 'Real-world examples', items: examples },
      {
        text: 'Reference',
        items: [
          { text: 'Outcomes you can choose', link: '/reference/outcomes' },
          { text: 'Expectations', link: '/reference/expectations' },
          { text: 'Webhooks', link: '/reference/webhooks' },
          { text: 'Supported endpoints', link: '/reference/endpoints' },
          { text: 'Where Stripe surprises you', link: '/reference/differences' },
          { text: 'What it does not cover', link: '/reference/limits' },
        ],
      },
      {
        text: 'API reference',
        items: [
          { text: 'All methods', link: '/reference/api/' },
          { text: 'Setup and settings', link: '/reference/api/setup' },
          { text: 'Planned outcomes', link: '/reference/api/planned-outcomes' },
          { text: 'What the customer does', link: '/reference/api/customers' },
          { text: 'What happens later', link: '/reference/api/later' },
          { text: 'Subscriptions', link: '/reference/api/subscriptions' },
          { text: 'Connected accounts', link: '/reference/api/connect' },
          { text: "Stripe's v2 API", link: '/reference/api/v2' },
          { text: 'Money and requests', link: '/reference/api/money' },
          { text: 'Webhook events', link: '/reference/api/events' },
          { text: 'Exceptions', link: '/reference/api/exceptions' },
        ],
      },
    ],
    outline: { level: 2, label: 'On this page' },
    search: { provider: 'local' },
    socialLinks: [{ icon: 'github', link: repository }],
    editLink: { pattern: `${repository}/edit/main/docs/:path`, text: 'Improve this page' },
    footer: { message: 'An unofficial package, not affiliated with or endorsed by Stripe or Pest. MIT licence.' },
  },
})
