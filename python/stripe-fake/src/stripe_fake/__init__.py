"""A Stripe that remembers, for the tests of Python applications."""

from __future__ import annotations

import uuid
from dataclasses import dataclass
from types import TracebackType
from typing import Any, Dict, List, Optional, Type

from ._server import StripeFakeError, address, send

__all__ = ["Delivery", "SignedWebhook", "StripeFake", "StripeFakeError"]


class StripeFake:
    """A Stripe of its own for one test.

    Its methods wait for the server on this computer, which answers in about a millisecond, so they are not async.
    They raise StripeFakeError when the fake refuses what a test asks for.

    Use it in a ``with`` statement, take the pytest fixture ``stripe_fake``, or call ``end()`` when the test is over.
    """

    def __init__(self, url: str) -> None:
        self.url = url
        """Takes the place of ``https://api.stripe.com``."""

        self.key = f"sk_test_{uuid.uuid4().hex}"
        """The secret key for your application."""

    @classmethod
    def start(cls) -> StripeFake:
        """Makes a new and empty Stripe.

        The first one in a process also starts the server, unless STRIPE_FAKE_URL has the address of one that runs
        already.
        """
        return cls(address())

    @property
    def options(self) -> Dict[str, Any]:
        """The settings that send stripe-python to the fake: ``stripe.StripeClient(fake.key, **fake.options)``."""
        return {"base_addresses": dict.fromkeys(("api", "connect", "files", "meter_events"), self.url)}

    def call(self, *steps: List[Any]) -> Any:
        """Calls any method of the PHP class, for what has no method here.

        ``$stripe->subscription($id)->retries()`` is ``call(["subscription", id], ["retries"])``. All methods:
        https://jonobuilds.github.io/stripe-fake/reference/api/
        """
        return self._send("POST", "/_fake", steps)["result"]

    def next_confirmation(self) -> NextConfirmation:
        """Chooses how the next payment ends, whichever card is used."""
        return NextConfirmation(self, "nextConfirmation")

    def browser(self, payment_intent: str) -> Browser:
        """Does what a customer does when their bank asks them to approve a payment."""
        return Browser(self, "browser", payment_intent)

    def subscription(self, id: str) -> Subscription:
        """Lets time pass for a subscription."""
        return Subscription(self, "subscription", id)

    def checkout(self, session: str) -> Checkout:
        """Does what a customer does on the page of a Checkout session."""
        return Checkout(self, "checkout", session)

    def last_event(self, type: str) -> Event:
        """The last event of a type, such as ``invoice.payment_failed``, to send to your application."""
        return Event(self, "lastEvent", type)

    def time_passes(self, time: str) -> None:
        """Lets time go by, such as ``32 days``, with everything that is due in it."""
        self.call(["timePasses", time])

    def captured(self, currency: str) -> int:
        """Everything that was taken in one currency, in its smallest unit."""
        return int(self.call(["captured", currency]))

    def times_captured(self) -> int:
        """How many times money was taken."""
        return int(self.call(["timesCaptured"]))

    def refunded(self, currency: str) -> int:
        """Everything that was refunded in one currency, in its smallest unit."""
        return int(self.call(["refunded", currency]))

    def times_refunded(self) -> int:
        """How many refunds succeeded."""
        return int(self.call(["timesRefunded"]))

    def send_webhooks_to(self, url: str, secret: str = "whsec_test") -> None:
        """Sends every event from now on to an address of your application, signed with the secret that it checks with.

        Your application has to listen on a port for this. One that is only called within the test takes its events
        from ``last_event``.
        """
        self._send("POST", "/_fake/webhooks", {"url": url, "secret": secret})

    def webhooks(self) -> List[Delivery]:
        """Waits until your application has answered every webhook, and tells how each went.

        In an async test, call it as ``await asyncio.to_thread(fake.webhooks)``, so that your application can answer.
        """
        return self._deliveries("GET", "/_fake/webhooks")

    def retry_webhooks(self) -> List[Delivery]:
        """Sends every webhook that failed once more, as Stripe does some hours later, and waits as ``webhooks`` does."""
        return self._deliveries("POST", "/_fake/webhooks/retry")

    def end(self) -> None:
        """Forgets this Stripe, and fails the test on what went wrong unseen.

        That is when your application called something that the fake does not support, or when an outcome that you
        planned never happened.
        """
        problems = self._send("DELETE", "/_fake")["problems"]
        if problems:
            raise AssertionError("stripe-fake: " + "\n".join(problems))

    def __enter__(self) -> StripeFake:
        return self

    def __exit__(
        self,
        kind: Optional[Type[BaseException]],
        error: Optional[BaseException],
        trace: Optional[TracebackType],
    ) -> None:
        if error is None:
            self.end()
        else:  # The test has failed already, so what it planned may well not have happened.
            self._send("DELETE", "/_fake")

    def _deliveries(self, method: str, path: str) -> List[Delivery]:
        names = Delivery.__dataclass_fields__
        return [
            Delivery(**{name: value for name, value in each.items() if name in names})
            for each in self._send(method, path)["webhooks"]
        ]

    def _send(self, method: str, path: str, body: Any = None) -> Any:
        return send(self.url, self.key, method, path, body)


class _Part:
    """Something of the fake that the first step of a call gives."""

    def __init__(self, fake: StripeFake, *first: str) -> None:
        self._fake = fake
        self._first = list(first)

    def _call(self, *step: Any) -> Any:
        return self._fake.call(self._first, list(step))


class NextConfirmation(_Part):
    """How the next payment ends."""

    def declines(self, decline_code: str = "generic_decline") -> None:
        """The bank refuses the card, with one of Stripe's decline codes: https://docs.stripe.com/declines/codes"""
        self._call("declines", decline_code)

    def requires_action(self) -> None:
        """The customer has to authenticate first."""
        self._call("requiresAction")

    def succeeds_but_loses_response(self, times: int = 1) -> None:
        """Stripe takes the money, but the answer never reaches your application.

        ``times`` is how many answers get lost. stripe-python tries again as often as its ``max_network_retries`` says,
        and then gets the saved answer. With its 2 retries, 3 loses them all.
        """
        self._call("succeedsButLosesResponse", *([] if times == 1 else [times]))


class Browser(_Part):
    """The customer, whose bank asks them to approve a payment."""

    def completes_authentication(self) -> None:
        """The customer approves the payment."""
        self._call("completesAuthentication")

    def fails_authentication(self) -> None:
        """The customer does not get past their bank."""
        self._call("failsAuthentication")


class Subscription(_Part):
    """The time of a subscription."""

    def renews(self) -> None:
        """The next period begins, and is paid."""
        self._call("renews")

    def fails_to_renew(self, decline_code: str = "generic_decline") -> None:
        """The next period begins, and the bank refuses the card."""
        self._call("failsToRenew", decline_code)

    def trial_ends(self) -> None:
        """The free trial is over, and the first period is paid."""
        self._call("trialEnds")

    def days_pass(self, days: int) -> None:
        """Days go by within the period."""
        self._call("daysPass", days)

    def ends(self) -> None:
        """The period of a cancelled subscription is over."""
        self._call("ends")


class Checkout(_Part):
    """The page of a Checkout session."""

    def completes(self, card: str = "pm_card_visa") -> None:
        """The customer pays with a Visa card, or with another test card such as ``pm_card_mastercard``."""
        self._call("completes", card)

    def declines(self, decline_code: str = "generic_decline") -> None:
        """The bank refuses the customer's card."""
        self._call("declines", decline_code)

    def expires(self) -> None:
        """The customer never pays, and the session expires."""
        self._call("expires")


class Event(_Part):
    """An event for your application."""

    def signed_with(self, secret: str) -> SignedWebhook:
        """Signs it as Stripe does, with the signing secret that your application checks with."""
        webhook = self._call("signedWith", secret)
        return SignedWebhook(webhook["payload"], webhook["signature"])


@dataclass(frozen=True)
class SignedWebhook:
    """A webhook request, ready to send to your application."""

    payload: str
    """The body. Any change to it breaks the signature."""

    signature: str
    """The ``Stripe-Signature`` header."""


@dataclass(frozen=True)
class Delivery:
    """How a webhook reached your application."""

    event: str
    """The id of its event."""

    type: str
    """The type of its event, such as ``invoice.paid``."""

    url: str
    """Where it went."""

    delivered: bool
    """Whether your application answered with a 2xx status."""

    attempts: int
    """How many times it was sent."""

    endpoint: Optional[str] = None
    """The id of the endpoint that your application registered, or None for an address from ``send_webhooks_to``."""

    status: Optional[int] = None
    """The status that your application answered with."""

    error: Optional[str] = None
    """Why there was no answer."""
