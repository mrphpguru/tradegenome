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
A trade can stay open for minutes, days, weeks or months, on every market (owner 28 Dec 2026): setups() saves the open one and
follows it until its own exit, never past what the 3-day window shows.
Beside it alerts/legwatch.py follows the same trade on live prices every second; its result joins the card when both ended
(owner 27 Dec 2026). The minute record stays the one that counts: it is what the backtest does.
"""
from __future__ import annotations

import json
import time
from datetime import date, datetime, timedelta, timezone
from pathlib import Path
from zoneinfo import ZoneInfo

from bots.tradegenome_sentinel.alerts import legwatch
from bots.tradegenome_sentinel.strategies import costs, ir_eval, tracker

PAPER = tracker.REPO / "storage" / "bot-sentinel" / "strategy-paper"
REFRESH_S = 60
WINDOW_DAYS = 3
MIN, DAY_MS = 60_000, 86_400_000
WAIT_MS = 600_000  # a trade whose option prices are not stored yet is looked at again for this long before "No trade" is said
_stages: dict = {"at": 0.0, "rows": [], "all": None}
_minutes: dict[str, tuple[int, dict]] = {}
_exports: dict[str, tuple[int, dict]] = {}
_chains: dict[tuple, object] = {}
_ending: dict[str, list[dict]] = {}  # market -> rules taken off paper whose open trade is still followed
ENDING, AFTER_MS = "ending", 3_600_000  # that long after its close: the every-second check's word and the leg trader's last look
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
    ours = runner is None
    if ours:
        from bots.tradegenome_sentinel.publiclab import draft
        runner = draft.artisan
    out = runner("strategy:stages")
    rows = out[0] if out and isinstance(out[0], list) else None
    if rows is not None:
        if ours:
            keep_stages(rows + [r for rs in _ending.values() for r in rs])
        _stages["all"] = rows
        _stages["rows"] = [r for r in rows if r.get("stage") in RUNS and r.get("ir_file")]
    return _stages["rows"]


def known_stages() -> list[dict] | None:
    """Every version that is not paused, as Laravel last said; None before its first answer."""
    return _stages["all"]


def keep_stages(rows: list[dict], folder: Path | None = None) -> None:
    """Laravel's list of what is on paper or live, kept beside the records for the Strategies page (never asked from a page)."""
    p = (folder or PAPER) / "stages.json"
    body = json.dumps(rows, indent=1)
    try:
        if p.read_text(encoding="utf-8") == body:
            return
    except OSError:
        p.parent.mkdir(parents=True, exist_ok=True)
    tmp = p.with_suffix(".tmp")
    tmp.write_text(body, encoding="utf-8")
    tmp.replace(p)


def ending(state: dict, on: list[dict], now_ms: int) -> list[dict]:
    """Rules of this market that are no longer on paper but have an open trade: followed to its own end, no new start (owner
    28 Dec 2026). An archived rule's file has moved beside the others; a deleted one has none, and is not followed."""
    here, out = {str(r["version_id"]) for r in on}, []
    for k, st in state.items():
        if not (isinstance(st, dict) and k[:1] == "v" and k[1:] not in here and st.get("row")):
            continue
        if not st.get("open") and max((_end(x) or 0 for x in st["closed"].values()), default=0) < now_ms - AFTER_MS:
            continue
        f = Path(st["row"]["ir_file"])
        f = next((p for p in (f, f.parent / "archived" / f.name) if p.exists()), None)
        if f:
            out.append({**st["row"], "ir_file": str(f), "stage": ENDING})
    return out


def ending_now(market: str) -> list[dict]:
    return _ending.get(market, [])


def keep_ending(market: str, rows: list[dict]) -> None:
    """The pages read stages.json: a rule that only finishes its trade stays in it, marked, until the trade is over."""
    if _stages["all"] is not None and _ending.get(market, []) != rows:
        _ending[market] = rows
        keep_stages(_stages["all"] + [r for rs in _ending.values() for r in rs])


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
        hi = int(now.timestamp() * 1000) - (WINDOW_DAYS - 1) * 86_400_000  # a day more than needed now: the window moves on until tomorrow's read
        try:
            hit = (now.date(), bench.load_minutes(key, hi - (days - WINDOW_DAYS + 2) * 86_400_000, hi))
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


def record(vid: int, market: str, since: int, closed: list[dict], folder: Path | None = None, now_open: list[dict] | None = None,
           ir: dict | None = None) -> Path:
    """The paper record for the panel (SB-3 §4d), with the bench's costs (cost-1: each trade's stamped fill_ranges)."""
    from bots.tradegenome_sentinel.strategies import bench
    ts = bench.priced(closed, market, ir=ir)
    n = len(ts)
    net = round(sum(t["r"] for t in ts), 2) if n else 0.0
    body = {"since": datetime.fromtimestamp(since / 1000, timezone.utc).isoformat(timespec="seconds") if since else None,
            "updated_at": datetime.now(timezone.utc).isoformat(timespec="seconds"),
            "summary": {"trades": n, "win_pct": round(100 * sum(t["status"] == "win" for t in ts) / n, 1) if n else None,
                        "net_r": net, "avg_r": round(net / n, 3) if n else None},
            "trades": ts, "open": now_open or []}
    return _write(vid, market, body, folder)


def window_from(minutes: dict, since: int, tz: str) -> int:
    """From when the runner looks for a start: the moment it went on paper, or the first whole day of its minutes. The day the window
    begins inside is left out: half a day can show a start that the whole day does not have. An open trade is followed from its
    own saved state, so none is lost with that day."""
    lo, hi = min(minutes), max(minutes)
    if since >= lo or hi - lo < (WINDOW_DAYS - 1) * DAY_MS:
        return max(since, lo)
    d = datetime.fromtimestamp(lo / 1000, ZoneInfo(tz))
    return int((d.replace(hour=0, minute=0, second=0, microsecond=0) + timedelta(days=1)).timestamp() * 1000)


def reach_back(key: str, minutes: dict, kept: dict) -> dict:
    """The minutes since the open trade was last kept: after days with the job off, or a long holiday, the stored bars fill in."""
    at, lo = int(kept.get("at") or kept["entry_ms"]), min(minutes)
    if at >= lo:
        return minutes
    from bots.tradegenome_sentinel.strategies import bench
    return {**{t: v for t, v in bench.load_minutes(key, at, lo).items() if t < lo}, **minutes}


def on_the_clock(ir: dict, minutes: dict, now: datetime | None, st: dict, chain) -> dict:
    """The minutes plus today's that have option prices but no candle yet (owner's dry run, 28 Dec 2026: a 09:40 start was seen
    at 09:42:20, because MCX and NSE candles are stored every two minutes). Only for a rule that needs no candle
    (ir_eval.clock_only): each is flat at the last close and gives way to the real one. A minute counts once every expiry the
    rule holds or would open has its prices, so its fills are those of the backtest."""
    if now is None or not minutes or not ir_eval.clock_only(ir):
        return minutes
    from bots.tradegenome_sentinel import session_catalog
    from bots.tradegenome_sentinel.marks import clock
    from bots.tradegenome_sentinel.options import expiries, history
    now_ms, last = int(now.timestamp() * 1000), max(minutes)
    day = history.ist_day(now_ms)
    hours = session_catalog.resolve(clock.day_window(ir_eval.market_of(ir)), day, ir["tz"])
    if not hours or last + MIN > now_ms:
        return minutes
    listed = chain.expiries(day)
    exps = {expiries.resolve(lg.get("expiry") or {}, listed, day) for lg in ir["position"]["legs"]}
    exps |= {date.fromisoformat(lg["expiry"]) for o in (st.get("open") or {}).values() for lg in (o.get("pos") or {}).get("legs") or []}
    if None in exps:
        return minutes
    priced = set.intersection(*(set(chain.times(e, max(last + MIN, hours[0]), min(now_ms, hours[1] - MIN))) for e in exps))
    flat = (minutes[last][3],) * 4
    return {**minutes, **{t - t % MIN: flat for t in priced}} if priced else minutes


def setups(ir: dict, key: str, minutes: dict, since: int, st: dict, chain=None, new: bool = True) -> list[dict]:
    """What the rule did up to the newest minute, oldest first: every setup of the window, an open trade followed from its saved
    state however long ago it opened, and the trades closed in the last day (their later cards). new False: no start is looked for. A rule whose trade can stay
    open for days or months (ir_eval.long_trade) has one at a time: the next start counts once the last one closed.

    st["open"] = {conf_ms: {"chart": where the chart trade stood a day ago, "pos": the same for its legs}}: plain numbers in the
    alerts state, so a restart, a pause or a new "since" goes on with the same trade, strikes and fills."""
    legs, long, lo = has_legs(ir), ir_eval.long_trade(ir), window_from(minutes, since, ir["tz"])
    held, newest = st.setdefault("open", {}), max(minutes)
    exp = getattr(chain, "expiries", None)
    over = {str(x["conf_ms"]): x for x in st["closed"].values()}

    def priced(x: dict) -> dict:
        """x with its option position, and what has to be kept of it."""
        k = str(x["conf_ms"])
        chart = x.pop("kept", None)
        if legs and x["status"] != "pending" and x.get("entry_ms"):
            from bots.tradegenome_sentinel.options import position
            x["chart_exit"] = {"ms": x["exit_ms"], "kind": x.get("exit_kind")} if x.get("exit_ms") else None  # the rule's own exit, for the every-second check
            was = (held.get(k) or {}).get("pos")
            p = position.run(ir.get("position") or {}, x, chain, kept=was, now=newest + MIN)
            pos = p.pop("kept", None)
            if not p["opened"] and newest + MIN < x["entry_ms"] + WAIT_MS:
                return x  # its prices may still be on their way: no verdict yet
            x["position"] = p
            if p.get("status") in ("open", "no_price") and (chart or k in held):  # no_price: a minute without prices changes nothing
                held[k] = {"chart": chart or held[k]["chart"], "pos": pos or was}
            else:
                held.pop(k, None)
        elif x["status"] == "open" and chart:
            held[k] = {"chart": chart}
        else:
            held.pop(k, None)
        return x

    def goes_on(k: str) -> dict:
        kept = held[k]["chart"]
        return priced(ir_eval.resume(ir, kept, reach_back(key, minutes, kept), exp))

    if not long and new:
        rows = [over.get(str(x["conf_ms"])) or priced(x) for x in ir_eval.past_ir(ir, minutes, since_ms=lo, live=True, positions=legs, expiries=exp)["setups"]
                if x.get("conf_ms") is None or x["conf_ms"] >= since]
        seen = {str(x.get("conf_ms")) for x in rows}
        return sorted([goes_on(k) for k in list(held) if k not in seen] + rows, key=lambda x: x.get("conf_ms") or 0)

    rows = [goes_on(k) for k in sorted(held)]
    late = [x for k, x in over.items() if (_end(x) or 0) > newest - DAY_MS and k not in {str(r["conf_ms"]) for r in rows}]
    if not held and new:
        after = max([_end(x) or 0 for x in [*over.values(), *rows]], default=0)
        found = ir_eval.past_ir(ir, minutes, since_ms=lo, live=True, positions=legs, expiries=exp, after=max(after, since - 1))["setups"]
        for x in found:
            if x["conf_ms"] < lo or (x.get("entry_ms") or x["conf_ms"]) <= after or f"{st['vid']}|{x['conf_ms']}|result" in st["sent"]:
                continue  # held back by the last trade, or already told that it could not open
            rows.append(x := priced(x))
            if x["status"] == "pending":
                continue
            if legs and x.get("position") is None or str(x["conf_ms"]) in held:
                break
            after = max(after, _end(x) or 0)
    return sorted(late + rows, key=lambda x: x["conf_ms"])


def _end(x: dict) -> int | None:
    """When the trade really closed: an option position can end before the chart's own exit."""
    p = x.get("position")
    return (p.get("exit_ms") if p.get("opened") else None) if p else x.get("exit_ms")


def step(state: dict, row: dict, minutes: dict, now: datetime, send, folder: Path | None = None, chain=None) -> list[str]:
    """One paper entry on the newest minutes: the cards to send (each once) and the record. `send(step, x)`.
    chain: the option chain source for a rule with legs (tests pass a fake; live = chain_of)."""
    e = export(row["ir_file"])
    if not e:
        return []
    ir, vid = e["ir"], int(row["version_id"])
    st = state.setdefault(f"v{vid}", {"sent": [], "closed": {}})
    st["vid"], last = vid, row.get("stage") == ENDING
    if not last:
        st["row"] = row
    since = since_ms(row)
    legs, key, had = has_legs(ir), ir_eval.MARKET.get(row["market"], row["market"]), bool(st.get("open"))
    if legs and now is not None and int(now.timestamp()) * 1000 >= (st.get("newest") or 0) + MIN and ir_eval.clock_only(ir):
        try:
            minutes = on_the_clock(ir, minutes, now, st, chain or chain_of(ir))
        except Exception:
            drop_chains()
            raise
        if minutes and max(minutes) < (st.get("newest") or 0):
            return []  # the prices already seen can't be read now: never go back in time
    newest = max(minutes) if minutes else None
    if newest is None or newest <= (st.get("newest") or 0) and (newest == st.get("newest") or ir_eval.clock_only(ir)):
        return []
    full = warm_minutes(key, ir, now, minutes)
    if full is not minutes:  # the warm-up is for the averages only: a start is looked for in the newest days
        since = max(since, window_from(minutes, since, ir["tz"]))
    try:
        rows = setups(ir, key, full, since, st, (chain or chain_of(ir)) if legs else None, new=not last)
        if legs:
            from bots.tradegenome_sentinel.auto import legs_feed  # what it holds now, for the dry run and One-click (doc 115)
            legs_feed.write(row, ir, rows, int(time.time() * 1000), folder / "legs-feed" if folder else legs_feed.FEED)
    except Exception:
        if legs:
            drop_chains()
        raise
    st["newest"] = newest
    sent, done = set(st["sent"]), []
    fast = legwatch.record(vid, row["market"], folder / "seconds" if folder else None)["trades"] if legs else {}
    for x in rows:
        if x.get("conf_ms") is None:
            continue
        k = f"{vid}|{x['conf_ms']}"
        status = x["position"].get("status") if legs and x.get("position") else x["status"]
        opened = not legs or bool((x.get("position") or {}).get("opened"))
        f = fast.get(f"v{k}") or {}
        ended = (status in ("win", "loss") and not (legs and x.get("position") is None)) or (legs and x.get("position") is not None and not opened)
        for name, due in (("ready", True), ("entered", opened and status in ("open", "win", "loss")), ("result", ended),
                          ("live_off", bool(opened and f.get("off_ms"))), ("seconds", bool(ended and f.get("state") == "final" and f.get("seconds")))):
            if due and f"{k}|{name}" not in sent:
                sent.add(f"{k}|{name}")
                send(name, {**x, "seconds": f} if f else x, e)
                done.append(f"{k}|{name}")
        for lk, what, at, lg in leg_news(x) if legs and opened else ():  # owner 28 Dec 2026: Telegram also says when only one leg closes or is entered again
            if f"{k}|{lk}" not in sent:
                sent.add(f"{k}|{lk}")
                if status == "open":  # once the trade is over its result lists every leg
                    send("leg", {**x, "news": {"what": what, "at": at, "leg": lg}}, e)
                    done.append(f"{k}|{lk}")
        if ended and opened:
            st["closed"][str(x["entry_ms"])] = {**x, "fill_ranges": costs.fill_ranges(full, int(x["entry_ms"]), int(x["exit_ms"]))} if x.get("exit_ms") else x
    st["sent"] = sorted(sent, key=lambda v: int(v.split("|")[1]))[-500:]
    if done or had or st.get("open") or not (folder or PAPER).joinpath(f"v{vid}__{row['market']}.json").exists():
        closed = sorted(st["closed"].values(), key=lambda t: t["entry_ms"])
        now_open = [open_row(x, legs, newest) for x in rows if str(x["conf_ms"]) in st["open"]]
        record_inr(vid, row["market"], since_ms(row), closed, folder, now_open) if legs else record(vid, row["market"], since_ms(row), closed, folder, now_open, ir)
    return done


def leg_news(x: dict) -> list[tuple]:
    """What happened to single legs of a trade, oldest first: (key, "out" | "half" | "in", when, the leg). "exit" is only the
    valuation of a leg that is still open."""
    out = []
    for lg in x["position"].get("legs") or []:
        slot = f"{lg['n']}.{lg.get('again', 0)}"
        if lg.get("again"):
            out.append((f"leg{slot}in", "in", lg["entry_ms"], lg))
        for p in lg.get("parts") or []:
            if p["why"] != "exit":
                out.append((f"leg{slot}{p['why']}", "half" if p["why"] == "half" else "out", p["ms"], {**lg, "part": p}))
    return sorted(out, key=lambda v: v[2])


def open_row(x: dict, legs: bool, newest: int) -> dict:
    """The trade that is open now, for the version's page."""
    p = x.get("position") or {}
    return {"conf_ms": x["conf_ms"], "entry_ms": x["entry_ms"], "side": x["side"], "at_ms": newest + MIN,
            **({"net_inr": p.get("net_inr"), "legs": [{k: lg.get(k) for k in ("n", "again", "side", "kind", "strike", "expiry", "lots", "qty", "entry", "exit", "exit_ms", "stopped", "atm_ref", "atm_now")} for lg in p.get("legs") or []]}
               if legs else {k: x.get(k) for k in ("entry", "stop", "stop_now", "target")})}


def record_inr(vid: int, market: str, since: int, closed: list[dict], folder: Path | None = None, now_open: list[dict] | None = None) -> Path:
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
            "trades": trades, "open": now_open or []}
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


def _spell(x: dict) -> str:
    """How long a trade of more than a day was open."""
    n = ((_end(x) or 0) - x["entry_ms"]) / DAY_MS
    return f", open {n:.0f} day{'s' if round(n) != 1 else ''}" if n >= 1 else ""


def _when(ms: int, x: dict) -> str:
    """The clock time, with its day when the trade did not start and end on one day."""
    at = datetime.fromtimestamp(ms / 1000, timezone.utc).astimezone(tz=None)
    first = datetime.fromtimestamp(x["conf_ms"] / 1000, timezone.utc).astimezone(tz=None)
    last = datetime.fromtimestamp((_end(x) or x.get("exit_ms") or x["conf_ms"]) / 1000, timezone.utc).astimezone(tz=None)
    return at.strftime("%H:%M") if first.date() == at.date() == last.date() else f"{at.day} {at:%b %H:%M}"


def leg_words(lg: dict, exit_: bool = False) -> str:
    """Owner 28 Dec 2026: "Call sold 380 at … if any closed entry exit total lose, how far from strike started, now how far"."""
    from bots.tradegenome_sentinel.strategies import legs_play
    name = "Future" if lg.get("kind") == "FUT" else legs_play._name(lg)
    n = lg.get("lots", 1)
    head = f"{'Sold' if lg.get('side') == 'sell' else 'Bought'} {name[0].lower() + name[1:]}, {n} lot{'s' if n != 1 else ''}, {lg.get('expiry', '')}" + (" (entered again)" if lg.get("again") else "")
    away = lambda k: legs_play.away(lg, lg[k]) if lg.get(k) else None  # noqa: E731
    if not exit_:
        return f"{head}: at {lg.get('entry')}" + (f". Price {lg['atm_ref']:g}, strike {away('atm_ref')}" if away("atm_ref") else "")
    money = (lg["entry"] - lg["exit"]) * lg["qty"] * (1 if lg["side"] == "sell" else -1)
    return (f"{head}: {lg['entry']} to {lg['exit']}, {_inr(money)}"
            + (f". Strike {away('atm_ref')} at the start, {away('atm_now')} at the end" if away("atm_ref") and away("atm_now") else ""))


CLOSED_BY = {"leg_stop": "by its stop", "leg_trail": "by its trailing stop", "at_cost": "back at its entry price", "leg_target": "at its target",
             "leg_time": "at its closing time", "leg_close": "because another leg was stopped", "half": "half of it, at the profit you set"}


ENDED_BY = {"leg_stops": "its legs were stopped", "legs_done": "its legs had finished", "leg_close": "a stopped leg closed the others", "loss": "loss limit",
            "profit": "profit limit", "lock": "kept part of the profit", "before_expiry_days": "the days before the expiry", "expiry": "expiry", "time": "closing time", "open_min": "open long enough"}


def ended_by(kind: str | None) -> str:
    return ENDED_BY.get(kind or "") or ENDED_BY.get((kind or "").split("_")[0]) or str(kind)


def leg_news_words(x: dict) -> str:
    from bots.tradegenome_sentinel.strategies import legs_play
    news, legs = x["news"], x["position"]["legs"]
    lg, name = news["leg"], lambda g: "future" if g["kind"] == "FUT" else legs_play._name(g)
    done = "Sold" if lg["side"] == "sell" else "Bought"
    if news["what"] == "in":
        first = f"{done} the {name(lg)} again at {lg['entry']}."
    else:
        p = lg["part"]
        money = (lg["entry"] - p["px"]) * p["qty"] * (1 if lg["side"] == "sell" else -1)
        first = f"{name(lg)[0].upper() + name(lg)[1:]} closed {CLOSED_BY.get(p['why'], '')}: {lg['entry']} to {p['px']}, {_inr(money)}."
    live = [g for g in legs if "parts" not in g or any(p["why"] == "exit" for p in g["parts"])]
    rest = ", ".join(f"{'sold' if g['side'] == 'sell' else 'bought'} {name(g)}, now {g['exit']}" for g in live)
    return f"{first}\n{'Still open: ' + rest if rest else 'No leg is open now. The trade waits to enter again'}.\nWhole trade now: {_inr(x['position']['net_inr'])} after charges."


def text_legs(step_name: str, x: dict, e: dict, label: str) -> str:
    ir = e["ir"]
    when = lambda ms: _when(ms, x)
    p = x.get("position") or {}
    head = f"{label} · {ir['name']} (paper)"
    if step_name == "ready":
        return f"{head}\nStart: candle closed {when(x['conf_ms'])}. The legs open on the live chain. Paper only: no real order."
    if step_name == "entered":
        return f"{head}\nIn the trade:\n" + "\n".join(leg_words(lg) for lg in p.get("legs") or [])
    if step_name == "leg":
        return f"{head}\n{when(x['news']['at'])}: {leg_news_words(x)}"
    f = x.get("seconds") or {}
    if step_name == "live_off":
        return f"{head}\nLive prices stopped at {when(f['off_ms'])}. The check goes on with the stored prices, about once a minute."
    if step_name == "seconds":
        return (f"{head}\nChecked every second: {_inr(f['net_inr'])} (closed {when(f['exit_ms'])}, {ended_by(f.get('exit_kind'))})"
                f"\nChecked every minute: {_inr(p['net_inr'])} (closed {when(p['exit_ms'])}, {ended_by(p.get('exit_kind'))})")
    if not p.get("opened"):
        return f"{head}\nNo trade: {p.get('why') or 'the legs could not open'}."
    return (f"{head}\nResult: {p['status']} {_inr(p['net_inr'])} after {_inr(p['charges_inr'], False)} charges ({ended_by(p.get('exit_kind'))}{_spell(x)})\n"
            + "\n".join(leg_words(lg, True) for lg in p.get("legs") or []))


def text(step_name: str, x: dict, e: dict, label: str) -> str:
    ir = e["ir"]
    if has_legs(ir):
        return text_legs(step_name, x, e, label)
    side = "BUY" if x["side"] == "long" else "SELL"
    when = lambda ms: _when(ms, x)
    if step_name == "ready":
        return (f"{label} · {ir['name']} (paper)\n{side} {x.get('order', 'order')} at {x['entry']}"
                + (f" · SL {x['stop']}" if x.get("stop") else "") + (f" · TP {x['target']}" if x.get("target") else "")
                + f"\nSignal candle closed {when(x['conf_ms'])}. Paper only: no real order.")
    if step_name == "entered":
        return f"{label} · {ir['name']} (paper)\nIn the trade: {side} at {x['entry']} · SL {x['stop']}" + (f" · TP {x['target']}" if x.get("target") else "")
    r = float(x["net_pts"]) / abs(float(x["entry"]) - float(x["stop"])) if x.get("net_pts") and float(x["entry"]) != float(x["stop"]) else None
    return (f"{label} · {ir['name']} (paper)\nResult: {x['status']} at {x['exit']} ({x['exit_kind']}{_spell(x)})"
            + (f", {r:+.2f}R before fees" if r is not None else ""))
