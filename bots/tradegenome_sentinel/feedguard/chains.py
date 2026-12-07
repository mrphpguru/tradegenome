"""Option-chain completeness: what was expected, what arrived, what is missing (docs/api-work/17 Z0 / Z1).

The plan (which underlyings, which run and broker, how many expiries a minute, each run's hours) comes from Laravel —
`php artisan market:feed-plan`, the same catalog and sessions the capture itself uses; nothing here restates them.
What arrived is read from `option_chain_captures` (derive-on-read: the data is the ledger, never "the job said OK").

A minute of an underlying is
  complete  every expected expiry captured with status ok
  partial   something captured, not all of it
  missing   nothing captured (bhavcopy end-of-day rows never count: they are not live minutes)
Times in the database are UTC; a run's hours are in its own time zone (IST for every Indian venue).
"""
from __future__ import annotations

import json
import subprocess
from dataclasses import dataclass
from datetime import date, datetime, timedelta, timezone
from zoneinfo import ZoneInfo

from bots.tradegenome_sentinel.store import db

UTC = timezone.utc
COMPLETE, PARTIAL, MISSING = "complete", "partial", "missing"


@dataclass(frozen=True)
class Item:
    name: str
    run: str
    segment: str
    expiry_count: int


@dataclass(frozen=True)
class Run:
    key: str
    provider: str
    open: str   # "09:15", local time of the run
    close: str  # inclusive: the capture runs at the closing minute too
    tz: str
    closed: bool = False        # an exchange holiday: no session today (config/market_holidays.php, via Laravel)
    holiday: str | None = None  # its name, also on an evening-only day (MCX: open moves to 17:00)


@dataclass(frozen=True)
class Plan:
    items: tuple[Item, ...]
    runs: dict[str, Run]
    enabled: bool
    doc: dict | None = None  # the whole plan as Laravel gave it (usage limits, doc 17 Z2)

    @staticmethod
    def parse(doc: dict) -> "Plan":
        runs = {k: Run(k, v["provider"], v["open"], v["close"], v.get("timezone") or "Asia/Kolkata",
                       bool(v.get("closed")), v.get("holiday"))
                for k, v in (doc.get("runs") or {}).items()}
        items = tuple(Item(i["name"], i["run"], i.get("segment", ""), int(i.get("expiry_count") or 1))
                      for i in doc.get("items") or [] if i.get("run") in runs)
        return Plan(items, runs, bool(doc.get("enabled", True)), doc)

    def other_provider(self, run: str) -> str | None:
        """The failover broker for a run: another broker that runs captures here (kotak <-> smartapi)."""
        mine = self.runs[run].provider
        others = sorted({r.provider for r in self.runs.values()} - {mine})
        return others[0] if others else None


def load_plan(timeout: int = 90) -> Plan:
    p = subprocess.run(["php", "artisan", "market:feed-plan"], cwd=db.REPO, capture_output=True, text=True, timeout=timeout)
    if p.returncode != 0:
        raise RuntimeError(f"market:feed-plan failed: {(p.stderr or p.stdout).strip()[:300]}")
    line = next(x for x in reversed(p.stdout.splitlines()) if x.startswith("{"))
    return Plan.parse(json.loads(line))


def session_minutes(run: Run, day: date) -> list[datetime]:
    """Every capture minute of a run on a day (UTC minute starts), open to close inclusive; none on a weekend.
    Holidays are not known ahead (the trading calendar stops at 27 Jul 2026, TODO): a whole run silent from the open
    is reported once as 'holiday or feed fault', never minute by minute."""
    if day.weekday() >= 5 or run.closed:
        return []
    tz = ZoneInfo(run.tz)
    oh, om = map(int, run.open.split(":"))
    ch, cm = map(int, run.close.split(":"))
    start = datetime(day.year, day.month, day.day, oh, om, tzinfo=tz).astimezone(UTC)
    end = datetime(day.year, day.month, day.day, ch, cm, tzinfo=tz).astimezone(UTC)
    n = int((end - start).total_seconds() // 60)
    return [start + timedelta(minutes=i) for i in range(n + 1)]


def judge(expected: int, rows: list[tuple[str, str]]) -> str:
    """rows = (expiry, status) captured for one underlying in one minute."""
    if not rows:
        return MISSING
    ok = {e for e, s in rows if s == "ok"}
    return COMPLETE if len(ok) >= expected else PARTIAL


def stale_contracts(conn, source: str, exchange: str, name: str, expiry: str) -> dict:
    """Why a chain expiry comes in partial (owner 7 Dec 2026: "the Feed Guard must fix it — that's why the bot"): the
    instrument list's rows for it, how many are an OLD row of a contract that has a newer one (a re-issued contract
    whose old token the broker no longer quotes), and how many are still marked active."""
    with conn.cursor() as c:
        c.execute("SELECT strike_price, option_type, updated_at, is_active FROM instrument_master WHERE source=%s AND exchange=%s "
                  "AND name=%s AND expiry_date=%s AND option_type IN ('CE','PE')", (source, exchange, name, expiry))
        rows = c.fetchall()
    return stale_count(rows)


def stale_count(rows) -> dict:
    """rows: (strike, CE/PE, updated_at, is_active). A row is stale when the same strike × type has a newer row."""
    newest: dict[tuple, object] = {}
    for k, t, at, _ in rows:
        key = (float(k), t)
        if key not in newest or at > newest[key]:
            newest[key] = at
    stale = [r for r in rows if r[2] < newest[(float(r[0]), r[1])]]
    return {"rows": len(rows), "contracts": len(newest), "stale": len(stale), "stale_active": sum(1 for r in stale if r[3])}


def captured(conn, start: datetime, end: datetime) -> dict[tuple[str, datetime], list[tuple[str, str, str]]]:
    """(underlying, minute) -> [(expiry, status, source)] of the live captures in [start, end)."""
    out: dict[tuple[str, datetime], list[tuple[str, str, str]]] = {}
    with conn.cursor() as c:
        c.execute("SELECT underlying, captured_at, expiry_date, status, source FROM option_chain_captures "
                  "WHERE captured_at >= %s AND captured_at < %s AND source <> 'bhavcopy'",
                  (start.strftime("%Y-%m-%d %H:%M:%S"), end.strftime("%Y-%m-%d %H:%M:%S")))
        for u, at, exp, st, src in c.fetchall():
            m = at.replace(second=0, microsecond=0, tzinfo=UTC)
            out.setdefault((u, m), []).append((str(exp), st, src))
    return out


def day_report(conn, plan: Plan, day: date) -> dict:
    """One day of the baseline (Z0): per underlying — expected, complete, partial, missing minutes."""
    per = {}
    spans = [session_minutes(plan.runs[i.run], day) for i in plan.items]
    if not any(spans):
        return {"day": day.isoformat(), "items": {}, "no_session": True}
    lo = min(s[0] for s in spans if s)
    hi = max(s[-1] for s in spans if s) + timedelta(minutes=1)
    got = captured(conn, lo, hi)
    for item, minutes in zip(plan.items, spans):
        n = {COMPLETE: 0, PARTIAL: 0, MISSING: 0}
        missing_at = []
        for m in minutes:
            v = judge(item.expiry_count, [(e, s) for e, s, _ in got.get((item.name, m), [])])
            n[v] += 1
            if v == MISSING:
                missing_at.append(m)
        per[item.name] = {"expected": len(minutes), **n, "missing_at": [m.isoformat() for m in missing_at]}
    silent = all(v[COMPLETE] + v[PARTIAL] == 0 for v in per.values())
    return {"day": day.isoformat(), "items": per, "no_data_at_all": silent}
