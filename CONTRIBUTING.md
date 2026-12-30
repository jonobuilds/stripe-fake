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

With every release, set `version` in `docs/.vitepress/config.mts`, which the site shows in its menu.

A page about a topic goes in `docs/guide`. Write it for somebody who reads that page only: begin with an introduction, then show a short example before the details.

## Local server

`bin/stripe-fake` runs the server from the source. To pack it into one program without PHP, for the computer that you are on:

```bash
tools/build-static-php.sh /tmp/php
php -d phar.readonly=0 tools/pack-server.php /tmp/php/sapi/micro/micro.sfx stripe-fake
```

The workflow `server.yml` does this for macOS and Linux, and makes the npm packages. The tests in `rust` look for `stripe-fake` in your `PATH`, or use the server at `STRIPE_FAKE_URL`.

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

Events are read from Stripe's Events API, so no public webhook address is needed. A key with restricted access also needs to be able to read events.

The stories about automatic tax are skipped unless the account has Stripe Tax with a registration in the United Kingdom only.

They do not check connected accounts, which were compared by hand below `/v2`, nor application fees and transfers, which were compared by hand too, the Stripe Tax API, webhook endpoints, a refund that fails later, card payments in the browser, card payments that stay `processing`, an expired authorisation, which takes days, a failed connection or a rate limit.
