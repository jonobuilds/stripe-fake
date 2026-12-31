---
description: See the customers, events and webhooks of the local server in your browser, let a month pass or decline a card with a button.
---

# Control panel

## Introduction <Badge type="info" text="Since 0.16.0" />

The [local server](/guide/local-server) has a page that shows what is in your Stripe while you click through your own application. Its buttons do what otherwise takes a test: let a month pass, decline a card, or send a webhook again.

![The control panel. Time and the next payment are at the top, a customer with a failed renewal is in the middle, and what happened is on the right](/control-panel.png)

## Opening the panel

Start the server, and open its address in your browser:

```bash
npx stripe-fake --forward-to=http://localhost:3000/stripe/webhook
```

The address is `http://127.0.0.1:12111`, unless you chose another port. The panel opens your Stripe with the first request of your application. You don't need a real key: anything that begins with `sk_test_` works.

No application at hand? Press **Try an example** to look around with two made-up customers.

Every key has a Stripe of its own. When your application uses several, the panel lists them first.

The page looks for news every two seconds, so you can leave it open next to your application. Looking changes nothing, and your test does not see it among the [requests](/reference/api/money).

## Seeing what happened

**What happened** tells in plain words what your application and your buttons caused, with the newest at the top. Everything that one request or one button led to is together. Open **events** below it for the events themselves, and follow **webhook failed** when your application did not take one.

## Skipping time

Press **1 month** at the top, and everything that is due by then happens: subscriptions renew, trials end and failed payments are tried again. Your application gets the webhooks. [Passing time](/guide/time#what-happens-by-itself) has all that can happen. A month is 32 days here, so that a monthly subscription always renews.

**Other** takes any other length of time, such as 2 hours. At a subscription, **Skip to the renewal** goes exactly as far as needed. Time passes for all customers alike.

Time never goes back. To begin again, open **Start again** and press **Forget everything here**, which empties the Stripe of this key.

## Declining a card

There are two ways, for two moments:

| To see | Do this |
| --- | --- |
| A payment that is declined while the customer is there | Choose how the **Next payment in your app** ends, at the top. Then pay in your application. |
| A renewal that fails | Open the customer, and set their card to **Is declined**. Then skip a month. |

The next payment can also need the approval of the customer, take days to arrive, or work without your application getting the answer. The choice is for one payment that your application confirms. A [page of the server](/guide/local-server#pages-in-a-browser), such as that of Checkout, goes by the test card that you type there.

Set the card back to **Works** when the customer has solved it, and press **Try the payment again** at their subscription.

## Customers and payments

Open a customer to see their card, subscriptions and payments. The buttons fit the status:

| It is | You can |
| --- | --- |
| A subscription | skip to its renewal or its end, or cancel it |
| A payment that waits for the customer | approve or refuse it as the customer |
| A payment that is on its way from the bank | let the money arrive or fail |
| A payment that was paid | refund or dispute it, and open the receipt |
| An open Checkout page | open it, complete it at once, or let it expire |

The panel says "Payment failed" where the API says `past_due`. Hold the pointer over a status to see the word of the API, or open **As JSON** to see everything.

## Webhooks

**Webhooks** lists every event with what your application answered. **Failed** leaves only those that went wrong. Open one to read the event, and the answer of your application, such as an error message.

After you have changed your code, press **Send again**. That also works for a webhook that arrived, to find out whether your application handles it twice.

To send events to your application without `--forward-to`, type its address there. Only events from then on go to it. The server sends them [near you only](/guide/local-server#registering-an-endpoint-as-in-stripe).

## Who can open it

The panel needs no key, like the other pages of the server. The server only listens on your own computer, and refuses buttons that a page of another website tries to press. Long keys, such as those of a real test account, are shortened on the page.

It is a tool for you, and not a copy of Stripe's Dashboard. In an automated test, use the [steps of `/_fake`](/guide/local-server#choosing-what-happens), because the page can change in any release.
