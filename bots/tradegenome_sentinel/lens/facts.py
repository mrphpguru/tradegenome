"""Where Lens reads every number (doc 97 §7). One owner per fact; Lens reads, never recomputes what an owner already
keeps, never stores anything.

    journal / account   Laravel internal/sentinel routes (shared key): account/summary, trades/recent, analytics/setups
    the rule's record   the gold viewer's /api/strategies (strategies/tracker.py: backtest, paper, real, health)
    setups asked        decisions.core.trades() (doc 60: left / took / no decision and the rule's result on each)
    the market          each viewer's /api/live/bias (doc 72), through status.bias.fetch_all

`Sources` is the one place that talks to them; tests pass a fake with the same methods.
"""
from __future__ import annotations

import json
import urllib.parse
import urllib.request
from datetime import date, datetime, timedelta

IST = timedelta(hours=5, minutes=30)
TIMEOUT = 20


def today_ist(now: datetime) -> date:
    return (now + IST).date()


def period_dates(period: str | None, today: date, default: str = "week") -> tuple[str, str, str]:
    """A period word → (from, to, label), dates in IST, both inclusive. Weeks start on Monday."""
    p = period or default
    if p == "today":
        return today.isoformat(), today.isoformat(), "today"
    if p == "yesterday":
        y = today - timedelta(days=1)
        return y.isoformat(), y.isoformat(), "yesterday"
    if p == "week":
        return (today - timedelta(days=today.weekday())).isoformat(), today.isoformat(), "this week"
    if p == "last_week":
        start = today - timedelta(days=today.weekday() + 7)
        return start.isoformat(), (start + timedelta(days=6)).isoformat(), "last week"
    if p == "month":
        return today.replace(day=1).isoformat(), today.isoformat(), "this month"
    if p == "last_month":
        end = today.replace(day=1) - timedelta(days=1)
        return end.replace(day=1).isoformat(), end.isoformat(), "last month"
    if p == "quarter":
        first = date(today.year, 3 * ((today.month - 1) // 3) + 1, 1)
        return first.isoformat(), today.isoformat(), "this quarter"
    if p == "year":
        return date(today.year, 1, 1).isoformat(), today.isoformat(), "this year"
    return "2020-01-01", today.isoformat(), "since you started"


class Sources:
    """The live owners. Each method returns (data, None) or (None, why)."""

    def journal(self, path: str) -> tuple[dict | None, str | None]:
        from bots.tradegenome_sentinel.viewer.journal import ticket  # noqa: PLC0415
        code, out = ticket("GET", path)
        if code != 200:
            return None, str(out.get("message") or f"HTTP {code}")[:150]
        return out, None

    def account(self):
        return self.journal("account/summary")

    def recent(self, limit: int = 20):
        return self.journal(f"trades/recent?limit={limit}")

    def setups(self, start: str, end: str, by: str = "setup"):
        return self.journal(f"analytics/setups?from={start}&to={end}&by={by}")

    def strategies(self):
        try:
            from bots.tradegenome_sentinel import appmap  # noqa: PLC0415
            port = next(s["port"] for s in appmap.services() if s["id"] == "xau")
            with urllib.request.urlopen(appmap.local_url(port, "api/strategies"), timeout=TIMEOUT) as r:
                return json.loads(r.read().decode("utf-8")), None
        except Exception as e:  # noqa: BLE001 - reported to the trader as "not answering", never a crash
            return None, type(e).__name__

    def strategy_detail(self, sid: str, market: str):
        """The tracker's full answer for one strategy on one market (by condition, sessions, health)."""
        try:
            from bots.tradegenome_sentinel import appmap  # noqa: PLC0415
            port = next(s["port"] for s in appmap.services() if s["id"] == "xau")
            q = urllib.parse.urlencode({"id": sid, "market": market})
            with urllib.request.urlopen(appmap.local_url(port, f"api/strategies/detail?{q}"), timeout=TIMEOUT * 3) as r:
                return json.loads(r.read().decode("utf-8")), None
        except Exception as e:  # noqa: BLE001
            return None, type(e).__name__

    def stories(self) -> tuple[list[dict] | None, str | None]:
        """Doc 102: every live market's strategy stories (its chart's /api/stories), each with its phone link."""
        try:
            from bots.tradegenome_sentinel import appmap  # noqa: PLC0415
            from bots.tradegenome_sentinel.alerts import cards, notify, store  # noqa: PLC0415
            out = []
            for m in store.MARKETS.values():
                try:
                    with urllib.request.urlopen(appmap.local_url(m.port, "api/stories"), timeout=TIMEOUT * 3) as r:
                        d = json.loads(r.read().decode("utf-8"))
                except Exception:  # noqa: BLE001 - one chart down never hides the others
                    continue
                for sec in d.get("sections") or []:
                    for x in sec.get("stories") or []:
                        local = cards.story_url(x["id"], appmap.local_url(m.port, "/"))
                        out.append(x | {"market": m.label, "strategy": sec.get("name"), "link": notify.phone_url(local) or local})
            return out, None
        except Exception as e:  # noqa: BLE001
            return None, type(e).__name__

    def decisions(self):
        from bots.tradegenome_sentinel.decisions import core  # noqa: PLC0415
        try:
            return core.trades(), None
        except Exception as e:  # noqa: BLE001
            return None, type(e).__name__

    def bias(self, markets: list[str]):
        from bots.tradegenome_sentinel.status import bias  # noqa: PLC0415
        return bias.fetch_all(markets), None


def in_range(iso: str | None, start: str, end: str) -> bool:
    """An ISO time (UTC) falls on an IST date within [start, end]."""
    if not iso:
        return False
    d = (datetime.fromisoformat(iso.replace("Z", "+00:00")) + IST).date().isoformat()
    return start <= d <= end
