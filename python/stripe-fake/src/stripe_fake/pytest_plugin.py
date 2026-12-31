"""The fixture that pytest finds by itself in every project that has this package."""

from __future__ import annotations

from typing import Iterator

import pytest

from . import StripeFake


@pytest.fixture
def stripe_fake() -> Iterator[StripeFake]:
    """A new and empty Stripe for this test, which is checked for problems at the end."""
    fake = StripeFake.start()
    yield fake
    fake.end()
