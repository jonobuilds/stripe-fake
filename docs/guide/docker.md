---
description: Run stripe-fake in Docker, with Docker Compose or as a service in GitHub Actions.
---

# Docker <Badge type="info" text="Since 0.16.0" />

## Introduction

The [local server](/guide/local-server) also comes as a Docker image, for Linux on x64 and ARM. That also runs in Docker Desktop on a Mac or on Windows. Use it when your application runs in containers already, or when your tests run somewhere without Node.js and PHP.

```bash
docker run --rm -p 127.0.0.1:12111:12111 ghcr.io/jonobuilds/stripe-fake
```

The server is now at `http://localhost:12111`. You need no Stripe account and no real key, because any key that begins with `sk_test_` works:

```bash
curl http://localhost:12111/v1/customers -u sk_test_anything: -d email=ada@example.com
```

The image has the same program as the npm package, and the same version. In a project, name that version, such as `ghcr.io/jonobuilds/stripe-fake:0.7.0`, so that your tests don't change by themselves.

::: warning Experimental
Like the server itself, the image can still change in any release.
:::

## Docker Compose

Here is an application with stripe-fake next to it, in `compose.yaml`:

```yaml
services:
  app:
    build: .
    ports:
      - 3000:3000
    environment:
      STRIPE_ADDRESS: http://stripe-fake:12111
      STRIPE_SECRET_KEY: sk_test_shop
      STRIPE_WEBHOOK_SECRET: whsec_test
    depends_on:
      stripe-fake:
        condition: service_healthy

  stripe-fake:
    image: ghcr.io/jonobuilds/stripe-fake:0.7.0
    command: --forward-to=http://app:3000/stripe/webhook
    ports:
      - 127.0.0.1:12111:12111
```

- **Your application finds the server by its name**, `http://stripe-fake:12111`. `STRIPE_ADDRESS` is a setting of your own. [Other languages](/guide/other-languages) shows where to give it to your Stripe library.
- **Webhooks go to your application by its name**, `http://app:3000`. They are signed with `whsec_test`.
- **The image checks by itself** whether the server is ready, which `service_healthy` waits for.

Your application can start after the server. It looks for the name `app` again with every webhook.

## Options

What you write after the name of the image, or as `command` in Compose, are the options of the [local server](/guide/local-server). For example, this lets a day pass every second:

```bash
docker run --rm -p 127.0.0.1:12111:12111 ghcr.io/jonobuilds/stripe-fake --speed=86400
```

To begin with [your own products and prices](/guide/products), give the container the file with them:

```bash
docker run --rm -p 127.0.0.1:12111:12111 -v ./stripe-catalogue.json:/stripe-catalogue.json:ro \
    ghcr.io/jonobuilds/stripe-fake --catalogue=/stripe-catalogue.json
```

Making that file with `copy-catalogue` needs the npm or Composer package.

## Pages in a browser {#pages}

The [pages of Checkout, the customer portal and others](/guide/local-server#pages-in-a-browser) open at `http://localhost:12111`, because your browser does not know the names of containers. When you publish another port, say so with `--url`:

```bash
docker run --rm -p 127.0.0.1:8080:12111 ghcr.io/jonobuilds/stripe-fake --url=http://localhost:8080
```

A browser that runs in a container itself, such as for Playwright, needs `--url=http://stripe-fake:12111`.

The address of a [file](/guide/local-server#uploading-files) has the name that your application used for the server, so it can download the file from there.

## An application outside Docker

When only stripe-fake runs in Docker, `localhost` is the container itself. Your computer is `host.docker.internal`:

```bash
docker run --rm -p 127.0.0.1:12111:12111 --add-host=host.docker.internal:host-gateway \
    ghcr.io/jonobuilds/stripe-fake --forward-to=http://host.docker.internal:3000/stripe/webhook
```

Docker Desktop knows that name without `--add-host`. On Linux, your application also has to listen on `0.0.0.0` and not only on `127.0.0.1`.

## GitHub Actions

Run it as a service. The job begins once the server is ready:

```yaml
jobs:
  test:
    runs-on: ubuntu-latest
    services:
      stripe-fake:
        image: ghcr.io/jonobuilds/stripe-fake:0.7.0
        ports:
          - 12111:12111
    steps:
      - uses: actions/checkout@v7
      - run: go test ./...
        env:
          STRIPE_ADDRESS: http://localhost:12111
```

For webhooks to an application that a step starts, add two lines to the service:

```yaml
        options: --add-host=host.docker.internal:host-gateway
        command: --forward-to=http://host.docker.internal:3000/stripe/webhook
```

## Good to know

- **Names:** the server answers to names without a dot, and to those that end in `.localhost`, `.test` or `.internal`. Give a container a name like that if yours has another. [The reason](/guide/local-server#starting-the-server).
- **Ports:** `-p 12111:12111` without `127.0.0.1` also lets others in your network reach the server and its [control panel](/guide/control-panel).
- **Memory:** everything is gone when the container stops. Nothing is written to a disk, so `--read-only` works.
- **What is inside:** the program and [tini](https://github.com/krallin/tini), which passes on `docker stop`. There is no shell. The licences are in `/licenses`.
