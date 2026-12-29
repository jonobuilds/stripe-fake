# Prototype: stripe-fake as a local server

An experiment, not a feature: stripe-fake over HTTP, so that a program in any language can use it in its tests. It is not part of the Composer package.

```shell
composer install
php prototypes/local-server/server.php          # http://127.0.0.1:12111
cd prototypes/local-server/laravel-rust-app && cargo test
```

- `server.php` answers Stripe's API. Every test key has a Stripe of its own, so tests can run side by side.
- `POST /_fake` calls any public method of the `StripeFake` class. `[["subscription", "sub_123"], ["renews"]]` is `$stripe->subscription('sub_123')->renews()`. `DELETE /_fake` forgets what the key has made.
- `laravel-rust-app` is a Laravel Rust application that sells subscriptions through the community package [laravel-cashier](https://crates.io/crates/laravel-cashier), with its tests.

## One program without PHP

```shell
prototypes/local-server/build-php.sh /tmp/php
php -d phar.readonly=0 prototypes/local-server/pack.php /tmp/php/sapi/micro/micro.sfx stripe-fake
./stripe-fake
```

It is a static program of about 20 MB for Linux on x86-64.

## What is missing

- Webhooks are not sent. A test asks for a signed one and posts it to its application, as in PHP.
- File uploads.
- Every key shares `acceptsSmallAmounts()`.
- The server uses reflection to have more than one `StripeFake`, because the library keeps one for each process.
- Builds for macOS, Windows and Linux on ARM.
