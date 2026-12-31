"""Finds and starts the server, once for each process, and talks to it."""

from __future__ import annotations

import atexit
import json
import os
import subprocess
import threading
import urllib.error
import urllib.request
from pathlib import Path
from typing import Any, Iterator, Optional


class StripeFakeError(Exception):
    """The fake is not there, or refuses what a test asks for."""


_MISSING = (
    "stripe-fake is not installed. Run `npm install --save-dev stripe-fake` or "
    "`composer require --dev jonobuilds/stripe-fake`, or set STRIPE_FAKE_URL to a server that runs already."
)

# npm and Composer each write a script of their own for Windows, beside one that Windows cannot start.
_NAMES = ("stripe-fake.exe", "stripe-fake.cmd", "stripe-fake.bat") if os.name == "nt" else ("stripe-fake",)

_lock = threading.Lock()
_url: Optional[str] = None

# The server is on this computer or near it, so a proxy for the internet has no part in this.
_opener = urllib.request.build_opener(urllib.request.ProxyHandler({}))


def address() -> str:
    global _url
    given = os.environ.get("STRIPE_FAKE_URL")
    if given:
        return given.rstrip("/")
    with _lock:
        if _url is None:
            _url = _start()
        return _url


def send(url: str, key: str, method: str, path: str, body: Any = None) -> Any:
    request = urllib.request.Request(
        url + path,
        method=method,
        headers={"Authorization": f"Bearer {key}", "Content-Type": "application/json"},
        data=None if body is None else json.dumps(body).encode(),
    )
    try:
        with _opener.open(request) as response:
            return json.load(response)
    except urllib.error.HTTPError as refusal:
        with refusal:
            text = refusal.read().decode(errors="replace")
        try:
            message = json.loads(text)["error"]["message"]
        except (KeyError, TypeError, ValueError):
            message = f"{method} {path} was answered with {refusal.code}: {text}"
        raise StripeFakeError(f"stripe-fake: {message}") from None
    except OSError as error:
        raise StripeFakeError(f"stripe-fake did not answer {method} {path}: {error}") from error


def _start() -> str:
    program = next((each for each in _places() if each.is_file()), None)
    if program is None:
        raise StripeFakeError(_MISSING)
    # It stops when the other end of its input closes: when this process is over, however it ends.
    server = subprocess.Popen(
        [str(program), "--port=0", "--stop-with-stdin"], stdin=subprocess.PIPE, stdout=subprocess.PIPE
    )
    assert server.stdin is not None and server.stdout is not None
    atexit.register(_stop, server)
    line = server.stdout.readline().decode(errors="replace")
    for word in line.split():
        if word.startswith("http://"):
            return word
    raise StripeFakeError(f"{program} did not start. It said: {line}")


def _stop(server: subprocess.Popen[bytes]) -> None:
    for pipe in (server.stdin, server.stdout):
        if pipe is not None:
            pipe.close()
    try:
        server.wait(timeout=5)
    except subprocess.TimeoutExpired:
        server.kill()


def _places() -> Iterator[Path]:
    here = Path.cwd()
    for folder in (here, *here.parents):
        for place in ("node_modules/.bin", "vendor/bin"):
            for name in _NAMES:
                yield folder / place / name
    for each in filter(None, os.environ.get("PATH", "").split(os.pathsep)):
        for name in _NAMES:
            yield Path(each) / name
