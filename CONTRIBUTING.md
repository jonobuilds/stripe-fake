# Contributing

## Running the tests

```bash
composer check
```

This runs the formatter check, static analysis and the tests. Responses are checked against trimmed copies of Stripe's OpenAPI specification in `tests/Fixtures/openapi`, which `php tools/build-openapi-fixtures.php` rebuilds.

## Documentation

The documentation is in `docs`, and is built with VitePress. To see it while you write:

```bash
cd docs
npm install
npm run dev
```

The [API reference](https://jonobuilds.github.io/stripe-fake/reference/api/) is written by hand in `docs/reference/api`, and a test compares it with the code. Give a new method a "Since" badge with the release that will have it.

With every release, set `version` in `docs/.vitepress/config.mts`, which the site shows in its menu, and add the release notes to the top of `docs/reference/changelog.md`. The version in the menu links to them there. When tests can need a change, write what to do in `docs/guide/upgrade.md`, with the likely changes first.

Also check what is easy to forget: the event types in `docs/reference/webhooks.md`, the notes in `docs/reference/endpoints.md`, and the skill for AI assistants in `resources/boost`.

The Docs workflow publishes the site, and runs by hand from `main`. When `main` already describes work that is not released, give it the commit or branch whose pages to build.

A page about a topic goes in `docs/guide`. Write it for somebody who reads that page only: begin with an introduction, then show a short example before the details. Run every example before you add it. No test covers the pages about Laravel, Cashier, JavaScript, Python, Ruby, Go, Rust and other languages, so run their examples in a small application when you change them.

## Local server

`bin/stripe-fake` runs the server from the source. To pack it into one program without PHP, for the computer that you are on:

```bash
tools/build-static-php.sh /tmp/php
php -d phar.readonly=0 tools/pack-server.php /tmp/php/sapi/micro/micro.sfx stripe-fake
```

The workflow `server.yml` does this, and makes the npm packages. A pull request makes only the programs that it can break:

- Any change in `src`: Linux on x64.
- The server, its pages or the Rust crate: Windows as well.
- The build itself, or the version of the npm package: all of them, also for macOS and Linux on ARM.

The Docker image has the same program, and is tried on Linux with an application in another container. To do that yourself, after packing the program on Linux:

```bash
processor=$(dpkg --print-architecture)
node tools/build-npm.mjs "linux-${processor/amd64/x64}" stripe-fake /tmp/php/NOTICES "/tmp/image/$processor"
docker build --tag stripe-fake:test --file docker/Dockerfile /tmp/image
tests/Docker/test.sh stripe-fake:test
```

A release always makes and tests all of them. The tests in `rust` look for `stripe-fake` in your `PATH`, or use the server at `STRIPE_FAKE_URL`.

## Helpers for other languages

Each language has a helper with the same methods: `npm/stripe-fake/index.js`, `python/stripe-fake`, `ruby/stripe-fake`, `go/stripefake` and `rust/stripe-fake`. Give a new method to all of them. Their tests find the server as those in `rust` do:

```bash
cd python/stripe-fake && pip install -e . pytest stripe && pytest
cd ruby/stripe-fake && bundle install && bundle exec ruby -Ilib test/stripe_fake_test.rb
cd go/stripefake/internal/tests && go test ./...
```

The one for JavaScript is part of the npm package. Its test, `npm/stripe-fake/tests/fake.test.mjs`, runs in a project that has installed that package.

## Publishing the packages

The workflow `publish.yml` publishes the npm packages, the Docker image, the Rust crate, and the helpers for Python and Ruby, without a token of your own. The image goes to GitHub's registry, `ghcr.io/jonobuilds/stripe-fake`, with the version of the npm package. Nothing is published until a maintainer approves it.

1. Raise the version of what changed, and merge that into `main`:
   - npm and Docker: `npm/stripe-fake/package.json`, also of every package that it lists
   - Rust: `rust/stripe-fake/Cargo.toml`
   - Python: `python/stripe-fake/pyproject.toml`
   - Ruby: `ruby/stripe-fake/stripe-fake.gemspec`
2. Run **Publish** from the Actions tab, on `main`. It shows which versions are new, and builds them. The npm programs are tested as well.
3. Choose **Review deployments**, select `release` and approve it.

If a step fails, choose **Re-run failed jobs**. Versions that are published already are left alone.

Go has no registry. A tag with the folder in its name makes a version: `git tag go/stripefake/v0.1.0`, then push that tag.

It needs this once:

- An environment with the name `release` in the settings of the repository, with required reviewers, and with `main` as the only branch that can use it.
- A trusted publisher on crates.io, PyPI and RubyGems, and for every npm package, with the workflow `publish.yml` and the environment `release`. For npm, `npx npm@latest trust github <package> --file publish.yml --repo jonobuilds/stripe-fake --env release --allow-publish` adds it. It expires when nothing is published with it within two days, so add it just before a release.
- After the first image is published, make it public: open the package on GitHub, then **Package settings** and **Change visibility**. GitHub keeps a new one private.

On npm and crates.io, a trusted publisher can only be added to a package that exists. So the first version of a new npm package is published by hand, from the files that `server.yml` keeps with a run that made it. PyPI and RubyGems take a pending publisher for a package that does not exist yet. The one on RubyGems expires after 12 hours, and the first version needs the ID of the account that will own the gem, as `owner` in `publish.yml`.

## Browser tests

The local server has a stand-in for Stripe.js, in `src/Pages/stripe.js`. `tests/Browser` clicks through card forms and embedded Checkout with Playwright, in a page with a script tag and in a React application:

```bash
cd tests/Browser
npm install
npx playwright install chromium
npm test
```

## Contract tests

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

Some stories open Stripe's own pages in a browser, to authenticate a card, to approve Klarna or to use Checkout and the customer portal. They need Node.js, and `npm ci` and `npx playwright install chromium` in `tests/Browser`.

Events are read from Stripe's Events API, so no public webhook address is needed. A key with restricted access also needs to be able to read events.

The stories about automatic tax are skipped unless the account has Stripe Tax with a registration in the United Kingdom only.

Some stories change settings, or need an account in the United States. They read the key of a [sandbox](https://docs.stripe.com/sandboxes) of its own from `STRIPE_SANDBOX_TEST_KEY`, and are skipped without it. Don't use an account whose settings matter: they change its webhook endpoints, payment method settings, balance settings, tax settings and tax registrations. The sandbox needs Stripe Tax with a head office in the United States, and registrations in California and New York. The head office has to be in South San Francisco, because it decides the names of some taxes. It also needs Connect, Issuing, and the setting that marks a subscription as unpaid when all retries for a payment fail. Run these stories one at a time.

Payment methods of other countries are compared in sandboxes in Japan, Singapore, Australia and France, with the keys `STRIPE_SANDBOX_JP_TEST_KEY`, `STRIPE_SANDBOX_SG_TEST_KEY`, `STRIPE_SANDBOX_AU_TEST_KEY` and `STRIPE_SANDBOX_FR_TEST_KEY`. The stories of a country are skipped without its key. Switch on every payment method in the settings of these sandboxes first. The stories change no settings, so several can run at once.

They do not check accounts below `/v2`, which were compared by hand, card payments that stay `processing`, an expired authorisation, which takes days, a failed connection or a rate limit.
