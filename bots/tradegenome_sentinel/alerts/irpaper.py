"""Paper trading for block rules (control panel phase 2, SB-3 §4d; owner 14 Dec 2026: "means Sentinel will deploy as
others like gold EMA").

The owner puts an approved rule version on paper from its control panel (Laravel `strategy_stage_changes`). The alerts
job, the one shared strategy runner, asks Laravel at most once a minute (`php artisan strategy:stages`: every version x
market whose newest stage is "paper"; paused ones are left out, so a pause takes effect at the next refresh) and, on each
new settled minute of that market, runs the rule (strategies/ir_eval.py, live mode) over the recorder's last 3 days:
  * one Telegram card per setup (doc 86): order placed (ready, with entry / SL / TP) -> in the trade -> result; an order
    that expires unfilled ends the card silently;
  * the paper record for the panel: storage/bot-sentinel/strategy-paper/v<version_id>__<market>.json = {since,
    updated_at, summary {trades, win_pct, net_r, avg_r}, trades [...]}, every closed trade since the stage began, with
    the bench's fees (strategies/bench.py priced).
Closed trades are kept in the alerts state (the 3-day window moves on; the record does not).

Rules with option legs (position.instrument "options", owner 21 Dec 2026 "Ok to go save and backtest and paper test"):
the chart finds the moments as above, and the legs are priced on the live stored chain by the same evaluator as the
backtest (options/position.py: strikes and expiries from the library, fills at bid / ask, Step 4 exits, Zerodha charges).
Cards: ready (the signal) -> entered (the legs with their fills) -> result (net rupees after charges, or why it did not
open). The record is in rupees: {unit "inr", summary {trades, win_pct, net_inr, charges_inr, worst_drawdown_inr}, trades}.
A closed position is priced once and kept; only the open one is priced again on each new minute.
Beside it alerts/legwatch.py follows the same trade on live prices every second; its result joins the card when both ended
(owner 27 Dec 2026). The minute record stays the one that counts: it is what the backtest does.
"""
from __future__ import annotations

import json
import time
from datetime import datetime, timezone
from pathlib import Path

from bots.tradegenome_sentinel.alerts import legwatch
from bots.tradegenome_sentinel.strategies import ir_eval, tracker

PAPER = tracker.REPO / "storage" / "bot-sentinel" / "strategy-paper"
REFRESH_S = 60
WINDOW_DAYS = 3
_stages: dict = {"at": 0.0, "rows": []}
_minutes: dict[str, tuple[int, dict]] = {}
_exports: dict[str, tuple[int, dict]] = {}
_chains: dict[tuple, object] = {}
RUNS = ("paper",)  # a rule on One-click keeps its paper record: the live trade follows it (doc 115)


def has_legs(ir: dict) -> bool:
    return (ir.get("position") or {}).get("instrument") == "options"


def chain_of(ir: dict):
    """The live stored chain of the rule's underlying, one per (underlying, price mode) kept across minutes: past
    snapshots never change (kept, capped), the capture lists and listed expiries are read afresh each minute."""
    from bots.tradegenome_sentinel.options import catalog, position
    pos = ir.get("position") or {}
    und = catalog.underlying(pos.get("underlying") or "") or {}
    k = (und.get("chain"), pos.get("prices") or "intraday")
    ch = _chains.get(k)
    if ch is None:
        ch = _chains[k] = position.chain_for(ir)
    ch.refresh()
    return ch


def drop_chains() -> None:
    """After a database error: the next minute connects again."""
    _chains.clear()


def stages(now_s: float | None = None, runner=None) -> list[dict]:
    """The paper entries, refreshed at most once a minute (the last good answer kept when Laravel can't answer)."""
    now_s = now_s or time.time()
    if now_s - _stages["at"] < REFRESH_S:
        return _stages["rows"]
    _stages["at"] = now_s
    if runner is None:
        from bots.tradegenome_sentinel.publiclab import draft
        runner = draft.artisan
    out = runner("strategy:stages")
    rows = out[0] if out and isinstance(out[0], list) else None
    if rows is not None:
        _stages["rows"] = [r for r in rows if r.get("stage") in RUNS and r.get("ir_file")]
    return _stages["rows"]


def export(path: str) -> dict | None:
    p = Path(path)
    try:
        mt = p.stat().st_mtime_ns
    except OSError:
        return None
    hit = _exports.get(path)
    if hit and hit[0] == mt:
        return hit[1]
    e = json.loads(p.read_text(encoding="utf-8"))
    _exports[path] = (mt, e)
    return e


def market_minutes(key: str, now: datetime) -> dict:
    """The recorder's settled minutes of the last WINDOW_DAYS (as the other engines read them), once per minute."""
    from bots.tradegenome_sentinel.alerts import ema5, store
    minute = int(now.timestamp()) // 60
    hit = _minutes.get(key)
    if hit and hit[0] == minute:
        return hit[1]
    root = store._live_dir(key)
    now_ms = int(now.timestamp() * 1000)
    mins = {t: v for t, v in ema5.recent_minutes(now, days=WINDOW_DAYS, root=root).items() if t < now_ms} if root else {}
    if not mins:  # no live recorder (NIFTY, MCX, a paused CoinDCX viewer like BTC / ETH): the stored 1-minute bars, as the backtest reads them
        from bots.tradegenome_sentinel.strategies import bench
        mins = {t: v for t, v in bench.load_minutes(key, now_ms - WINDOW_DAYS * 86_400_000, now_ms).items() if t + 60_000 <= now_ms}
    _minutes[key] = (minute, mins)
    return mins


_history: dict = {}  # (market key, days) -> (UTC date, stored minutes older than WINDOW_DAYS), loaded once a day


def warm_minutes(key: str, ir: dict, now: datetime, minutes: dict) -> dict:
    """The recorder's minutes plus, when the rule's EMAs need more than WINDOW_DAYS of warm-up (Mark Library ema), the
    stored 1-minute bars before them, read once a day (paper uses the same warm line as the backtest)."""
    days = ir_eval.warm_days(ir)
    if days <= WINDOW_DAYS or not minutes or now is None:
        return minutes
    hit = _history.get((key, days))
    if not hit or hit[0] != now.date():
        from bots.tradegenome_sentinel.strategies import bench
        hi = int(now.timestamp() * 1000) - WINDOW_DAYS * 86_400_000
        try:
            hit = (now.date(), bench.load_minutes(key, hi - (days - WINDOW_DAYS + 1) * 86_400_000, hi))
        except Exception as e:  # the store is unreachable: run on the recorder's days; the EMA waits for its warm-up
            print(f"irpaper: no stored minutes for {key} warm-up: {e}", flush=True)
            return minutes
        _history[(key, days)] = hit
    lo = min(minutes)
    return {**{t: v for t, v in hit[1].items() if t < lo}, **minutes}


def since_ms(row: dict) -> int:
    try:
        return int(datetime.fromisoformat(str(row["since"]).replace("Z", "+00:00")).timestamp() * 1000)
    except (KeyError, ValueError):
        return 0


def record(vid: int, market: str, since: int, closed: list[dict], folder: Path | None = None) -> Path:
    """The paper record for the panel (SB-3 §4d), with the bench's fees."""
    from bots.tradegenome_sentinel.strategies import bench
    ts = bench.priced(closed, market)
    n = len(ts)
    net = round(sum(t["r"] for t in ts), 2) if n else 0.0
    body = {"since": datetime.fromtimestamp(since / 1000, timezone.utc).isoformat(timespec="seconds") if since else None,
            "updated_at": datetime.now(timezone.utc).isoformat(timespec="seconds"),
            "summary": {"trades": n, "win_pct": round(100 * sum(t["status"] == "win" for t in ts) / n, 1) if n else None,
                        "net_r": net, "avg_r": round(net / n, 3) if n else None},
            "trades": ts}
    return _write(vid, market, body, folder)


def step(state: dict, row: dict, minutes: dict, now: datetime, send, folder: Path | None = None, chain=None) -> list[str]:
    """One paper entry on the newest minutes: the cards to send (each once) and the record. `send(step, x)`.
    chain: the option chain source for a rule with legs (tests pass a fake; live = chain_of)."""
    e = export(row["ir_file"])
    if not e:
        return []
    vid = int(row["version_id"])
    st = state.setdefault(f"v{vid}", {"sent": [], "closed": {}})
    since = since_ms(row)
    newest = max(minutes) if minutes else None
    if newest is None or st.get("newest") == newest:
        return []
    st["newest"] = newest
    legs = has_legs(e["ir"])
    if legs:
        try:
            ch = chain or chain_of(e["ir"])
            rows = priced(e["ir"], minutes, max(since, min(minutes)), ch, st["closed"])
            from bots.tradegenome_sentinel.auto import legs_feed  # what it holds now, for the dry run and One-click (doc 115)
            legs_feed.write(row, e["ir"], rows, since, int(time.time() * 1000), folder / "legs-feed" if folder else legs_feed.FEED)
        except Exception:
            drop_chains()
            raise
    else:
        lo = max(since, min(minutes))
        full = warm_minutes(ir_eval.MARKET.get(row["market"], row["market"]), e["ir"], now, minutes)
        rows = ir_eval.past_ir(e["ir"], full, since_ms=lo, live=True)["setups"]
    sent, done = set(st["sent"]), []
    fast = legwatch.record(vid, row["market"], folder / "seconds" if folder else None)["trades"] if legs else {}
    for x in rows:
        if x.get("conf_ms") is None or x["conf_ms"] < since:
            continue
        k = f"{vid}|{x['conf_ms']}"
        status = x["position"].get("status") if legs and x.get("position") else x["status"]
        opened = not legs or bool((x.get("position") or {}).get("opened"))
        f = fast.get(f"v{k}") or {}
        ended = status in ("win", "loss") or (legs and x.get("position") is not None and not opened)
        for name, due in (("ready", True), ("entered", opened and status in ("open", "win", "loss")), ("result", ended),
                          ("live_off", bool(opened and f.get("off_ms"))), ("seconds", bool(ended and f.get("state") == "final" and f.get("seconds")))):
            if due and f"{k}|{name}" not in sent:
                sent.add(f"{k}|{name}")
                send(name, {**x, "seconds": f} if f else x, e)
                done.append(f"{k}|{name}")
        if status in ("win", "loss"):
            st["closed"][str(x["entry_ms"])] = x
    st["sent"] = sorted(sent)[-500:]
    if done or not (folder or PAPER).joinpath(f"v{vid}__{row['market']}.json").exists():
        closed = sorted(st["closed"].values(), key=lambda t: t["entry_ms"])
        (record_inr if legs else record)(vid, row["market"], since, closed, folder)
    return done


def priced(ir: dict, minutes: dict, lo: int, chain, closed: dict) -> list[dict]:
    """The chart's setups with their option position: a trade already closed on paper keeps its priced result; the
    others are priced on the chain as it is now (an open one at its newest capture)."""
    from bots.tradegenome_sentinel.options import position
    rows = ir_eval.past_ir(ir, minutes, since_ms=lo, live=True, positions=True, expiries=getattr(chain, "expiries", None))["setups"]
    out = []
    for x in rows:
        if x.get("status") == "pending" or not x.get("entry_ms"):
            out.append(x)
            continue
        got = closed.get(str(x["entry_ms"]))
        chart = {"chart_exit": {"ms": x["exit_ms"], "kind": x.get("exit_kind")} if x.get("exit_ms") else None}  # the rule's own exit, for the every-second check
        out.append({**(got if got else {**x, "position": position.run(ir.get("position") or {}, x, chain)}), **chart})
    return out


def record_inr(vid: int, market: str, since: int, closed: list[dict], folder: Path | None = None) -> Path:
    """The paper record of a rule with option legs: money in rupees after charges (options/position.py summary)."""
    from bots.tradegenome_sentinel.options import position
    s = position.summary(closed)
    n = s["trades"]
    trades = [{**{k: x.get(k) for k in position.TRADE_KEYS}, "status": x["position"]["status"], "net_inr": x["position"]["net_inr"],
               "charges_inr": x["position"]["charges_inr"], "position_exit": x["position"]["exit_kind"],
               "exit_ms": x["position"]["exit_ms"], "legs": x["position"]["legs"]} for x in closed]
    body = {"unit": "inr", "since": datetime.fromtimestamp(since / 1000, timezone.utc).isoformat(timespec="seconds") if since else None,
            "updated_at": datetime.now(timezone.utc).isoformat(timespec="seconds"),
            "summary": {"trades": n, "win_pct": round(100 * s["wins"] / n, 1) if n else None, "net_inr": s["net_inr"],
                        "charges_inr": s["charges_inr"], "worst_drawdown_inr": s["worst_drawdown_inr"]},
            "trades": trades}
    return _write(vid, market, body, folder)


def _write(vid: int, market: str, body: dict, folder: Path | None) -> Path:
    folder = folder or PAPER
    folder.mkdir(parents=True, exist_ok=True)
    p = folder / f"v{vid}__{market}.json"
    tmp = p.with_suffix(".tmp")
    tmp.write_text(json.dumps(body, indent=1), encoding="utf-8")
    tmp.replace(p)
    return p


def _inr(v: float, sign: bool = True) -> str:
    """Rupees in Indian grouping (1,23,456), signed."""
    digits = f"{abs(v):.0f}"
    last, rest, parts = digits[-3:], digits[:-3], []
    while len(rest) > 2:
        parts.insert(0, rest[-2:])
        rest = rest[:-2]
    body = ",".join(([rest] if rest else []) + parts + [last])
    return (("−" if v < 0 else "+") if sign else "") + "₹" + body


def leg_words(lg: dict, exit_: bool = False) -> str:
    side = "SELL" if lg.get("side") == "sell" else "BUY"
    what = "future" if lg.get("kind") == "FUT" else f"{lg.get('strike'):g} {lg.get('kind')}"  # priced legs carry the kind they traded
    px = lg.get("exit") if exit_ else lg.get("entry")
    return f"{side} {lg.get('lots', 1)} lot {lg.get('expiry', '')} {what} at {px}" + (" (entered again)" if lg.get("again") else "")


def text_legs(step_name: str, x: dict, e: dict, label: str) -> str:
    ir = e["ir"]
    when = lambda ms: datetime.fromtimestamp(ms / 1000, timezone.utc).astimezone(tz=None).strftime("%H:%M")
    p = x.get("position") or {}
    head = f"{label} · {ir['name']} (paper)"
    if step_name == "ready":
        return f"{head}\nStart: candle closed {when(x['conf_ms'])}. The legs open on the live chain. Paper only: no real order."
    if step_name == "entered":
        return f"{head}\nIn the trade:\n" + "\n".join(leg_words(lg) for lg in p.get("legs") or [])
    f = x.get("seconds") or {}
    if step_name == "live_off":
        return f"{head}\nLive prices stopped at {when(f['off_ms'])}. The check goes on with the stored prices, about once a minute."
    if step_name == "seconds":
        return (f"{head}\nChecked every second: {_inr(f['net_inr'])} (closed {when(f['exit_ms'])}, {f.get('exit_kind')})"
                f"\nChecked every minute: {_inr(p['net_inr'])} (closed {when(p['exit_ms'])}, {p.get('exit_kind')})")
    if not p.get("opened"):
        return f"{head}\nNo trade: {p.get('why') or 'the legs could not open'}."
    return (f"{head}\nResult: {p['status']} {_inr(p['net_inr'])} after {_inr(p['charges_inr'], False)} charges ({p.get('exit_kind')})\n"
            + "\n".join("Closed " + leg_words(lg, True) for lg in p.get("legs") or []))


def text(step_name: str, x: dict, e: dict, label: str) -> str:
    ir = e["ir"]
    if has_legs(ir):
        return text_legs(step_name, x, e, label)
    side = "BUY" if x["side"] == "long" else "SELL"
    when = lambda ms: datetime.fromtimestamp(ms / 1000, timezone.utc).astimezone(tz=None).strftime("%H:%M")
    if step_name == "ready":
        return (f"{label} · {ir['name']} (paper)\n{side} {x.get('order', 'order')} at {x['entry']}"
                + (f" · SL {x['stop']}" if x.get("stop") else "") + (f" · TP {x['target']}" if x.get("target") else "")
                + f"\nSignal candle closed {when(x['conf_ms'])}. Paper only: no real order.")
    if step_name == "entered":
        return f"{label} · {ir['name']} (paper)\nIn the trade: {side} at {x['entry']} · SL {x['stop']}" + (f" · TP {x['target']}" if x.get("target") else "")
    r = float(x["net_pts"]) / abs(float(x["entry"]) - float(x["stop"])) if x.get("net_pts") and float(x["entry"]) != float(x["stop"]) else None
    return (f"{label} · {ir['name']} (paper)\nResult: {x['status']} at {x['exit']} ({x['exit_kind']})"
            + (f", {r:+.2f}R before fees" if r is not None else ""))
