/**
 * A Stripe of its own for one test.
 *
 * Every method that returns a promise sends its request at once, so wait for it before your test goes on.
 */
export class StripeFake {
  /**
   * Makes a new and empty Stripe. The first one in a process also starts the server, unless `STRIPE_FAKE_URL` has the
   * address of one that runs already.
   */
  static start(): Promise<StripeFake>;

  private constructor(url: string);

  /** Takes the place of `https://api.stripe.com`. */
  readonly url: string;

  /** The secret key for your application. */
  readonly key: string;

  /** The settings that send stripe-node to the fake: `new Stripe(fake.key, fake.options)`. */
  readonly options: { protocol: 'http'; host: string; port: number };

  /**
   * Calls any method of the [PHP class](https://jonobuilds.github.io/stripe-fake/reference/api/), for what has no method here.
   *
   * `$stripe->subscription($id)->retries()` is `call(['subscription', id], ['retries'])`.
   */
  call<Result = any>(...steps: [method: string, ...values: unknown[]][]): Promise<Result>;

  /** Chooses how the next payment ends, whichever card is used. */
  nextConfirmation(): NextConfirmation;

  /** Does what a customer does when their bank asks them to approve a payment. */
  browser(paymentIntent: string): Browser;

  /** Lets time pass for a subscription. */
  subscription(id: string): Subscription;

  /** Does what a customer does on the page of a Checkout session. */
  checkout(session: string): Checkout;

  /** The last event of a type, such as `invoice.payment_failed`, to send to your application. */
  lastEvent(type: string): Event;

  /** Lets time go by, such as `32 days`, with everything that is due in it. */
  timePasses(time: string): Promise<void>;

  /** Everything that was taken in one currency, in its smallest unit. */
  captured(currency: string): Promise<number>;

  /** How many times money was taken. */
  timesCaptured(): Promise<number>;

  /** Everything that was refunded in one currency, in its smallest unit. */
  refunded(currency: string): Promise<number>;

  /** How many refunds succeeded. */
  timesRefunded(): Promise<number>;

  /**
   * Sends every event from now on to an address of your application, signed with the secret that it checks with.
   * The secret is `whsec_test` when you leave it out.
   */
  sendWebhooksTo(url: string, secret?: string): Promise<void>;

  /** Waits until your application has answered every webhook, and tells how each went. */
  webhooks(): Promise<Delivery[]>;

  /** Sends every webhook that failed once more, as Stripe does some hours later, and waits as `webhooks` does. */
  retryWebhooks(): Promise<Delivery[]>;

  /**
   * Forgets this Stripe. It throws when your application called something that the fake does not support, or when an
   * outcome that you planned never happened.
   */
  end(): Promise<void>;
}

export interface NextConfirmation {
  /** The bank refuses the card, with one of [Stripe's decline codes](https://docs.stripe.com/declines/codes). */
  declines(declineCode?: string): Promise<void>;
  /** The customer has to authenticate first. */
  requiresAction(): Promise<void>;
  /**
   * Stripe takes the money, but the answer never reaches your application. `times` is how many answers get lost,
   * and 1 when you leave it out. stripe-node tries again as often as its `maxNetworkRetries` says, and then gets the saved
   * answer. With its 2 retries, 3 loses them all.
   */
  succeedsButLosesResponse(times?: number): Promise<void>;
}

export interface Browser {
  /** The customer approves the payment. */
  completesAuthentication(): Promise<void>;
  /** The customer does not get past their bank. */
  failsAuthentication(): Promise<void>;
}

export interface Subscription {
  /** The next period begins, and is paid. */
  renews(): Promise<void>;
  /** The next period begins, and the bank refuses the card. */
  failsToRenew(declineCode?: string): Promise<void>;
  /** The free trial is over, and the first period is paid. */
  trialEnds(): Promise<void>;
  /** Days go by within the period. */
  daysPass(days: number): Promise<void>;
  /** The period of a cancelled subscription is over. */
  ends(): Promise<void>;
}

export interface Checkout {
  /** The customer pays with a Visa card, or with another test card such as `pm_card_mastercard`. */
  completes(card?: string): Promise<void>;
  /** The bank refuses the customer's card. */
  declines(declineCode?: string): Promise<void>;
  /** The customer never pays, and the session expires. */
  expires(): Promise<void>;
}

export interface Event {
  /** Signs it as Stripe does, with the signing secret that your application checks with. */
  signedWith(secret: string): Promise<SignedWebhook>;
}

/** A webhook request, ready to send to your application. */
export interface SignedWebhook {
  /** The body. Any change to it breaks the signature. */
  payload: string;
  /** The `Stripe-Signature` header. */
  signature: string;
}

/** How a webhook reached your application. */
export interface Delivery {
  /** The id of its event. */
  event: string;
  /** The type of its event, such as `invoice.paid`. */
  type: string;
  /** The id of the endpoint that your application registered, or null for an address from `sendWebhooksTo`. */
  endpoint: string | null;
  /** Where it went. */
  url: string;
  /** Whether your application answered with a 2xx status. */
  delivered: boolean;
  /** The status that your application answered with. */
  status: number | null;
  /** Why there was no answer. */
  error: string | null;
  /** How many times it was sent. */
  attempts: number;
}
