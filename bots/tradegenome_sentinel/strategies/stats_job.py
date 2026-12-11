"""Strategy-stats job (doc 110 §4, speed rule): the Strategies numbers, computed only when something changed.

One process (systemd sentinel@strategy-stats, nice 10) owns the heavy tracker.detail() replay for every strategy ×
market. Each minute it takes a cheap fingerprint of what the answer depends on: the registry and baseline files, the
live settings, the strategy's own trades in the alert loop's state (key, status, entry, exit), the journal's trades
of the last days, the decisions / auto records, and the IST date (one fresh answer a day). Only a changed fingerprint
recomputes; the answer is written to storage/bot-sentinel/stats/<id>__<market>.pickle, which the viewers read
(tracker.SOURCE "job"). No viewer, page or home request replays history any more.
"""
from __future__ import annotations

import hashlib
import json
import os
import pickle
import sys
import time
from datetime import UTC, datetime, timedelta
from pathlib import Path

from bots.tradegenome_sentinel.alerts import ngfvg
from bots.tradegenome_sentinel.alerts import store as alerts_store
from bots.tradegenome_sentinel.strategies import tracker

EVERY_S = 60
JOURNAL_DAYS = 3
TRADE_FIELDS = ("key", "status", "entry", "stop", "target", "exit", "exit_ms", "exit_price", "result", "r", "closed_at")
ALERT_ENGINES = {"ema5", "emabuy", "trend200", "asiabo", "newsbr", "asiafvg"}  # engines whose trades sit in the alert state


def strategies_live() -> dict:
    """market key → (live recorder folder, the market's alert settings), for the strategy tracker."""
    out = {key: (m.live_dir, alerts_store.load(m)["settings"]) for key, m in alerts_store.MARKETS.items() if m.live_dir}
    for key, eng in ngfvg.MARKETS.items():
        out[key] = (eng.live_dir(), {**alerts_store.load(alerts_store.MARKETS[key])["settings"], "ngfvg": ngfvg.settings_of()})
    return out


def _h(v) -> str:
    return hashlib.sha1(json.dumps(v, sort_keys=True, default=str).encode()).hexdigest()


def _ist_day(now: datetime) -> str:
    return (now + timedelta(hours=5, minutes=30)).date().isoformat()


def _alert_trades(engine: str, market: str, now: datetime) -> str:
    m = alerts_store.MARKETS.get(market)
    if engine not in ALERT_ENGINES or m is None:
        return f"hour:{now:%Y%m%d%H}"  # trades not in the alert state (ngfvg, rsi5232): at most hourly
    st = alerts_store.load_state(m) or {}
    return _h([{k: t.get(k) for k in TRADE_FIELDS} for t in (st.get(engine) or {}).get("trades") or []])


def _journal_sig(journal, market: str, now: datetime) -> str:
    if journal is None:
        return "-"
    try:
        rows = journal(market, now - timedelta(days=JOURNAL_DAYS), now)
    except Exception as e:  # noqa: BLE001 - database off: the answer says "journal not reachable" anyway
        return f"off:{type(e).__name__}"
    return _h([{k: r.get(k) for k in ("id", "opened_at", "closed_at", "realized_pnl", "status")} for r in rows])


PARTS = ("files+settings", "alert trades", "journal", "records", "day")


def _records_sig(records, st: dict, market: str) -> str:
    """The decisions, auto log and offers of THIS strategy on THIS market only. The records are global: one auto log
    line for any strategy used to recompute all of them (10 Dec 2026, a line during a viewer roll → all 12)."""
    if isinstance(records, str):
        return records
    dec, log, offers = records
    offers = offers.values() if isinstance(offers, dict) else offers or []
    return _h([[r for r in dec or [] if r.get("market") == market and r.get("engine") == st["engine"]],
               [r for r in log or [] if r.get("market") == market and r.get("strategy") == st["id"]],
               [r for r in offers if isinstance(r, dict) and r.get("market") == market and r.get("strategy") == st["id"]]])


def parts(st: dict, market: str, live_dir, live_all, journal, now: datetime, records) -> list[str]:
    return [_h(tracker._key(st, market, live_dir, live_all, journal)), _alert_trades(st["engine"], market, now),
            _journal_sig(journal, market, now), _records_sig(records, st, market), _ist_day(now)]


def fingerprint(st: dict, market: str, live_dir, live_all, journal, now: datetime, records) -> str:
    return _h(parts(st, market, live_dir, live_all, journal, now, records))


def write(sid: str, market: str, saved: dict, root: Path | None = None) -> Path:
    p = tracker.stats_path(sid, market, root)
    p.parent.mkdir(parents=True, exist_ok=True)
    tmp = p.with_suffix(".tmp")
    tmp.write_bytes(pickle.dumps(saved, protocol=pickle.HIGHEST_PROTOCOL))
    os.replace(tmp, p)
    return p


def stored(sid: str, market: str, root: Path | None = None) -> dict:
    try:
        return pickle.loads(tracker.stats_path(sid, market, root).read_bytes())
    except (FileNotFoundError, EOFError, pickle.UnpicklingError, AttributeError):
        return {}


def run_once(markets_live: dict, journal, now: datetime | None = None, root: Path | None = None, log=print) -> list[str]:
    """Recompute every strategy × market whose fingerprint changed; returns the ids done."""
    now = now or datetime.now(UTC)
    records = tracker._records()
    done = []
    for st in tracker.registry()["strategies"]:
        for market, ms in st["markets"].items():
            if not ms.get("baseline"):
                continue
            live_dir, live_all = markets_live.get(market, (None, None))
            now_parts = parts(st, market, live_dir, live_all, journal, now, records)
            fp = _h(now_parts)
            old = stored(st["id"], market, root)
            if fp == old.get("fp"):
                continue
            was = old.get("parts") or [None] * len(PARTS)
            why = ", ".join(n for n, a, b in zip(PARTS, was, now_parts, strict=True) if a != b) or "first"
            t0 = time.monotonic()
            try:
                out = tracker.detail(st["id"], market, now, live_dir, live_all, journal)
            except Exception as e:  # noqa: BLE001 - one bad strategy never stops the others
                log(f"{st['id']} {market}: {type(e).__name__}: {e}"[:300])
                continue
            raw = out.pop("_raw", None)
            out["computed_ms"] = int(time.time() * 1000)
            write(st["id"], market, {"fp": fp, "parts": now_parts, "out": out, "raw": raw}, root)
            done.append(f"{st['id']}/{market}")
            log(f"{st['id']} {market}: {time.monotonic() - t0:.1f} s ({why} changed)")
    return done


def main() -> None:
    from bots.tradegenome_sentinel.viewer import journal as journal_mod
    tracker.SOURCE = "inline"
    try:
        os.nice(10)
    except OSError:
        pass
    while True:
        t0 = time.monotonic()
        try:
            run_once(strategies_live(), journal_mod.trades_between, log=lambda m: print(f"{datetime.now(UTC):%H:%M:%S} {m}", flush=True))
        except Exception as e:  # noqa: BLE001 - keep running; systemd restarts only on a crash of the loop itself
            print(f"run failed: {type(e).__name__}: {e}", file=sys.stderr, flush=True)
        time.sleep(max(5.0, EVERY_S - (time.monotonic() - t0)))


if __name__ == "__main__":
    main()
