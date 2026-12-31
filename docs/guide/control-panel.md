---
description: See the customers, events and webhooks of the local server in your browser, let a month pass or decline a card with a button.
---

# Control panel

## Introduction <Badge type="info" text="Since 0.16.0" />

The [local server](/guide/local-server) has a page that shows what is in your Stripe while you click through your own application. Its buttons do what otherwise takes a test: let a month pass, decline a card, or send a webhook again.

![The control panel, with buttons to let time pass, a menu for the next payment and a list of customers](/control-panel.png)

## Opening the panel

Start the server, and open its address in your browser:

```bash
npx stripe-fake --forward-to=http://localhost:3000/stripe/webhook
```

The address is `http://127.0.0.1:12111`, unless you chose another port. The panel opens your Stripe with the first request of your application. You don't need a real key: anything that begins with `sk_test_` works.

Every key has a Stripe of its own. When your application uses several, the panel lists them first.

The page looks for news every two seconds, so you can leave it open next to your application. Looking changes nothing, and your test does not see it among the [requests](/reference/api/money).

## Letting time pass

Press **A month (32 days)**, and everything that is due by then happens: subscriptions renew, trials end and failed payments are tried again. The panel lists the events that this caused, and your application gets the webhooks. [Passing time](/guide/time#what-happens-by-itself) has all that can happen.

You can also type another length of time, such as 2 hours.

Time never goes back. To begin again, open **Start again** and press **Forget everything**, which empties the Stripe of this key.

## Declining a card

There are two ways, for two moments:

| To see | Do this |
| --- | --- |
| A payment that is declined while the customer is there | Choose how **the next payment** ends, and press **Set**. Then pay in your application. |
| A renewal that fails | Open the customer, and press **Decline their card from now on**. Then let a month pass. |

The next payment can also ask for authentication, take days to arrive, or work without your application getting the answer. The choice is for one payment that your application confirms. A [page of the server](/guide/local-server#pages-in-a-browser), such as that of Checkout, goes by the test card that you type there.

Press **Give them a card that works** when the customer has solved it, and **Try the payment again** at their subscription.

## Payments and subscriptions

Open one to see everything about it, with the buttons that fit its status:

| It is | You can |
| --- | --- |
| A payment that waits for authentication | approve or refuse it as the customer |
| A payment that is processing | let the money arrive or fail |
| A payment that succeeded | refund or dispute it, and open the receipt |
| An open Checkout page | open it, complete it at once, or let it expire |
| A subscription | renew it, decline its renewal, end its trial, or cancel it |

## Webhooks

**Events** lists what Stripe would send, with what your application answered. Open an event to read all of it.

**Webhooks** shows every delivery. Open one that failed to see the answer of your application, such as an error message. After you have changed your code, press **Send again**. That also works for a webhook that arrived, to find out whether your application handles it twice.

To send events to your application without `--forward-to`, type its address there. Only events from then on go to it. The server sends them [near you only](/guide/local-server#registering-an-endpoint-as-in-stripe).

## Who can open it

The panel needs no key, like the other pages of the server. The server only listens on your own computer, and refuses buttons that a page of another website tries to press. Long keys, such as those of a real test account, are shortened on the page.

It is a tool for you, and not a copy of Stripe's Dashboard. In an automated test, use the [steps of `/_fake`](/guide/local-server#choosing-what-happens), because the page can change in any release.
