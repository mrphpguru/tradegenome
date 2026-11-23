"""The Feed Guard watches what the market-data pages watch (owner, 23 Nov: "keep an eye on the feed and all these pages;
if any attention is required, fix it"; docs/api-work/17 §3.8).

Every 2 minutes, from Laravel's own services (`market:health-json`: Candle Capture Monitor, Scheduler Health, Feed
Status — no second set of rules here) and `schedule:release-stale-locks`:
  LOCKS    a scheduler lock held while its job is not running (a killed run's leftover; 23 Nov it stopped the CoinDCX
           copy for 45 min) and still so on the next check → released, one message. A running job's lock is never touched.
  CANDLES  a market whose bars stop while its session is open → one message; "arriving again" when they do.
  JOBS     a scheduled job the Scheduler Health page calls stalled → one message; one when it fires again.
  FEEDS    a broker session down → `feed:ensure` once (re-login), then one message saying whether that worked.
"""
from __future__ import annotations

import json
import subprocess
from datetime import datetime, timedelta

from bots.tradegenome_sentinel.store import db

EVERY = timedelta(minutes=2)


def artisan_json(args: list[str], timeout: int = 180) -> dict:
    p = subprocess.run(["php", "artisan", *args], cwd=db.REPO, capture_output=True, text=True, timeout=timeout)
    if p.returncode != 0:
        raise RuntimeError(f"{args[0]} failed: {(p.stderr or p.stdout).strip()[:200]}")
    return json.loads(next(x for x in reversed(p.stdout.splitlines()) if x.startswith("{")))


def artisan_text(args: list[str], timeout: int = 300) -> tuple[bool, str]:
    p = subprocess.run(["php", "artisan", *args], cwd=db.REPO, capture_output=True, text=True, timeout=timeout)
    return p.returncode == 0, " ".join((p.stdout or p.stderr).split())[-200:]


MONTHS = ["Jan", "Feb", "Mar", "Apr", "May", "Jun", "Jul", "Aug", "Sep", "Oct", "Nov", "Dec"]


def market_label(row: dict) -> str:
    """'MCX:GOLD:FUT:20261204' → 'MCX GOLD futures (4 Dec 2026 contract)'; 'COINDCX:XAUUSDT:PERP' → 'CoinDCX XAUUSDT
    (USDT perpetual)'; 'NSE:NIFTY:INDEX' → 'NSE NIFTY index'. Falls back to the name when the key is unknown."""
    key, name = row.get("key") or "", row.get("name") or "?"
    parts = key.split(":")
    if len(parts) < 3:
        return name
    venue, sym, kind = parts[0], parts[1], parts[2]
    if kind == "FUT" and len(parts) > 3 and len(parts[3]) == 8 and parts[3].isdigit():
        d = parts[3]
        return f"{venue} {sym} futures ({int(d[6:])} {MONTHS[int(d[4:6]) - 1]} {d[:4]} contract)"
    if kind == "PERP":
        return f"{'CoinDCX' if venue == 'COINDCX' else venue} {sym} (USDT perpetual)"
    if kind == "INDEX":
        return f"{venue} {sym} index"
    return f"{venue} {sym} {kind.lower()}"


class PagesWatch:
    def __init__(self, alert, run_json=artisan_json, run_text=artisan_text) -> None:
        self.alert, self.run_json, self.run_text = alert, run_json, run_text
        self.last: datetime | None = None
        self.stale_locks: set[str] = set()
        self.open: dict[tuple[str, str], str] = {}  # (kind, name) -> since text

    def tick(self, now: datetime) -> None:
        if self.last is not None and now - self.last < EVERY:
            return
        self.last = now
        self._locks()
        self._health()

    def _locks(self) -> None:
        stale = set(self.run_json(["schedule:release-stale-locks", "--dry"]).get("stale", []))
        both = sorted(stale & self.stale_locks)  # stale on two checks in a row: never a job that is just starting
        if both:
            released = self.run_json(["schedule:release-stale-locks", "--release=" + ",".join(both)]).get("released", [])
            if released:
                self.alert("Released leftover scheduler lock(s) — the job had stopped because a killed run kept its lock; "
                           "it runs again next minute: " + ", ".join(released))
        self.stale_locks = stale - set(both)

    def _health(self) -> None:
        """One line per problem, naming the exact market (owner 23 Nov: "GOLD" alone did not say which gold)."""
        h = self.run_json(["market:health-json"])
        seen: dict[tuple[str, str], str] = {}
        for r in (h.get("candles") or {}).get("rows", []):
            if r.get("status") == "stale" and r.get("open"):
                seen[("candles", market_label(r))] = f"newest bar {r.get('age')} min old, {r.get('today')} of {r.get('expected')} minutes today"
        for j in (h.get("scheduler") or {}).get("rows", []):
            seen[("job", j["command"])] = "stalled (no fresh output while the market is open)"
        for f in (h.get("feeds") or {}).get("rows", []):
            if f.get("status") == "down":
                seen[("feed", f.get("label") or f["key"])] = "session down"
        for section, v in h.items():
            if isinstance(v, dict) and not v.get("ok", True):
                seen[("page", section)] = f"health check failed: {v.get('error')}"
        new = [k for k in seen if k not in self.open]
        gone = [k for k in self.open if k not in seen]
        if any(k[0] == "feed" for k in new):
            ok, out = self.run_text(["feed:ensure"])
            for k in new:
                if k[0] == "feed":
                    seen[k] += f" — re-login {'done' if ok else 'FAILED'}: {out}"
        if new:
            self.alert("Market data needs attention — " + " · ".join(
                f"{ {'candles': 'bars', 'job': 'job', 'feed': 'feed', 'page': 'page'}[k[0]] } {k[1]}: {seen[k]}" for k in new))
        if gone:
            self.alert("Market data OK again — " + ", ".join(
                f"{ {'candles': 'bars', 'job': 'job', 'feed': 'feed', 'page': 'page'}[k[0]] } {k[1]}" for k in gone))
        self.open = {k: seen[k] for k in seen}
