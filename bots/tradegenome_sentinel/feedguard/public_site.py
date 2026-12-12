"""The public site's uptime, watched from the T40 by the Feed Guard (doc 111 §10.8, owner 12 Dec 2026: the Lab is public).

Every EVERY the T40 opens the public Lab page (config/public_lab.json `public_site_url`, never hard-coded). FAILS looks
in a row that do not answer 200 with the Lab page → one ops message (an incident on the board); the first good look
after that → "back up" and the incident is fixed. Read-only: it never restarts anything on the server.
"""
from __future__ import annotations

import json
import urllib.error
import urllib.request
from datetime import datetime, timedelta
from pathlib import Path

from bots.tradegenome_sentinel.feedguard.incident import Board, Incident

EVERY = timedelta(minutes=5)
FAILS = 2
TIMEOUT_S = 20
KEY = "public-site"
CONFIG = Path(__file__).resolve().parents[3] / "config" / "public_lab.json"


def site_url(path: Path = CONFIG) -> str | None:
    try:
        return json.loads(path.read_text(encoding="utf-8")).get("public_site_url") or None
    except (OSError, ValueError):
        return None


def fetch(url: str, timeout: float = TIMEOUT_S) -> tuple[int | None, str]:
    """(HTTP status, why) — status None when nothing answered."""
    try:
        with urllib.request.urlopen(urllib.request.Request(url, headers={"User-Agent": "tradegenome-uptime"}), timeout=timeout) as r:
            body = r.read(200_000).decode("utf-8", "replace")
            return r.status, "ok" if "Lab" in body else "answered without the Lab page"
    except urllib.error.HTTPError as e:
        return e.code, f"HTTP {e.code}"
    except Exception as e:  # noqa: BLE001 - timeouts, refused, DNS: all mean "down" here
        return None, f"{type(e).__name__}: {str(e)[:120]}"


class PublicSiteWatch:
    def __init__(self, board: Board, url: str | None = None, get=fetch, note=lambda text: None) -> None:
        self.board, self.url, self.get, self.note = board, url if url is not None else site_url(), get, note
        self.last: datetime | None = None
        self.fails = 0
        self.first_fail: datetime | None = None

    def tick(self, now: datetime) -> str | None:
        if not self.url or (self.last and now - self.last < EVERY):
            return None
        self.last = now
        status, why = self.get(self.url)
        good = status == 200 and why == "ok"
        inc = self.board.get(KEY)
        if good:
            self.fails, self.first_fail = 0, None
            if inc is not None and inc.state == "open":
                inc.act(now, "✔ the Lab answers again → back up")
                self.board.fix(KEY, now)
                self.note("public site back up")
            return "up"
        self.fails += 1
        self.first_fail = self.first_fail or now
        if self.fails >= FAILS:
            if inc is None or inc.state != "open":
                inc = Incident(KEY, "Public Lab site is DOWN", f"{self.url} — {why}", self.first_fail, cause="site",
                               kind="page", link=self.url)
                inc.act(now, f"{self.fails} checks in a row failed ({why}); nothing on the T40 is affected")
                self.board.start(inc, now)
                self.note(f"public site down: {why}")
            else:
                inc.detail = f"{self.url} — {why}"
                self.board.show(inc, now)
        return "down"
