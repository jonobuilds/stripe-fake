---
description: See every webhook that your application got and how it answered, send it again, and make renewals and declined cards happen in your browser.
---

# Control panel

## Introduction <Badge type="info" text="Since 0.16.0" />

Your application hears from Stripe through webhooks, and most of them come when you are not there: a renewal in a month, a declined card, a dispute. The control panel of the [local server](/guide/local-server) lets you test them by hand. You see each webhook and what your application answered, repair your code, and send it again. And you make things happen for which you would otherwise wait.

![The control panel with the timeline of a customer. A renewal was declined, and the application failed on its webhook. What comes next is at the top, and what you can make happen is on the right](/control-panel.png)

## Opening the panel

Start the server, and open its address in your browser. This needs version 0.7.0 or later of the npm package:

```bash
npx stripe-fake --forward-to=http://localhost:3000/stripe/webhook
```

The address is `http://127.0.0.1:12111`, unless you chose another port. Without `--forward-to`, type the address of your webhooks on the first page. The panel opens by itself with the first request of your application. You don't need a real key: anything that begins with `sk_test_` works.

No application at hand? Press **Try an example**. It has two made-up customers, and a made-up application with an error. One of its webhooks failed. Everything in the example is marked as example data.

Every key has a Stripe of its own. When your application uses several, the panel lists them first.

The page looks for news every two seconds, so you can leave it open next to your application. Looking changes nothing, and your test does not see it among the [requests](/reference/api/money).

## How it is laid out

The top shows what goes back and forth, and leads to each part:

| Part | What it shows |
| --- | --- |
| **Requests** | what your application asked Stripe for, and what it got back |
| **Customers** | what happened to one customer, step by step |
| **Webhooks** | what your application was told, and how it answered |

On the right you [make something happen](#making-something-happen), or read what you opened on the left.

## Sending a webhook again

A webhook that your application did not take says **Failed**, with the status that it answered. Open it to read the answer, such as an error message, and what was sent. After you have changed your code, press **Send again**. **Send all failed again** does it for all of them.

It also works for a webhook that arrived. Stripe sometimes sends one twice, so your application should do its work only once. **Send twice at once** sends two at the same moment, which finds code that looks whether it has seen an event, and does not look carefully enough.

The list begins with the **main** webhooks. The others often say the same in another way: one renewal makes about ten. **All** has every one, and you can look for a type, such as `invoice.paid`.

Every answer stays with its webhook, the newest at the top. **Tried again, as Stripe does** is one that the server sent by itself, because [time passed](/guide/local-server#receiving-webhooks) after a failure.

## Following a customer

Under **Customers**, choose one to see their timeline. Each step says what happened, with its webhooks and the answers of your application. A red dot is a step with a webhook that failed.

What comes next is at the top. For a renewal, press **It is paid** or **It is declined**, and time skips to that day. A declined renewal is tried again some days later, which then comes next. A payment that the customer must approve, or an open Checkout page, waits there too.

Payments that have no customer are at the end of the menu, as **Payments without a customer**.

Customers on a [test clock](/guide/subscriptions#test-clocks) keep the time of that clock, so your application lets it pass.

## Making something happen

Choose a customer, and then what happens to them. Your application gets the webhooks at once.

| You can | What happens |
| --- | --- |
| Let a renewal be paid or declined | Time skips to it. |
| Let them pay with another card | Stripe takes a payment that failed, now. |
| End their subscription | It is cancelled now. |
| Refund or dispute their last payment | It happens now. |
| Let their card stop working | Every later payment is declined, until you let it work again. |

Below that are three things for everybody:

- **Skip time** lets any length of time pass. [Passing time](/guide/time#what-happens-by-itself) has all that can happen by then. A monthly subscription renews within 32 days.
- **The webhooks arrive** changes how the webhooks of these buttons come: each twice, in the opposite order, or in any order. Stripe promises neither the order nor that each comes once. For a test that does this by itself, see [Repeated events and other orders](/guide/webhooks#repeated-events-and-other-orders).
- **The next payment in your app** plans how a payment ends that your application confirms: declined, waiting for approval, some days on its way, or paid while your application gets no answer. A [page of the server](/guide/local-server#pages-in-a-browser), such as that of Checkout, goes by the test card that you type there.

Time passes for all customers alike, and never goes back. To begin again, press **Empty everything and start again**.

## Seeing the requests

**Requests** has the last 200 requests of your application, with their parameters and the whole answer. A refused one says why. When your application does not get what you expect, look here first.

## Who can open it

The panel needs no key, like the other pages of the server. The server only listens on your own computer, unless you start it with [`--host`](/guide/local-server#starting-the-server) or publish its port from [Docker](/guide/docker) to your network. Then others there can open the panel too, and see and change everything in it. It refuses buttons that a page of another website tries to press. Long keys, such as those of a real test account, are shortened on the page.

It is a tool for you, and not a copy of Stripe's Dashboard. In an automated test, use the [steps of `/_fake`](/guide/local-server#choosing-what-happens), because the page can change in any release.
