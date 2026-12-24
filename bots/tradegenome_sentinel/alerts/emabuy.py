"""EMA buy 15M live signals (50_EMA_BUY_15M.md, strategy_library/entries/ema-buy-15m/research/ema_buy_reverse_2026-11-01/REPORT.md §15.3–18) — gold 15M,
buys only, read-only, no orders.

The rule (version 1.0), each 15M candle against its own EMA(34):
  1. gap: a candle whose high is more than min_gap below the EMA arms a buy (any number of gap candles);
  2. return: the first green candle with ≥ body_pct of its body above the EMA; while waiting, a close ≥ cancel below
     the last gap candle's low ends the setup;
  3. confirm: the next candle closes ≥ confirm above the return candle's close, else the setup ends;
  4. entry at the open of the candle after the confirm candle;
  5. stop = the lowest low from the first gap candle to the confirm candle − stop_buffer; not below the entry → void;
  6. skip when the stop is more than atr_skip × ATR below the entry (ATR = mean high − low of the 14 candles up to
     the confirm candle; atr_skip 0 = never skip);
  7. exit: at 1 × risk the stop moves to the entry and then, at every 15M close, up to the lowest low of the last
     three closed 15M candles (never down); exit when a minute's low reaches it. trail off = take the 1R target.
One trade at a time; a skipped or void setup does not block the next.

The setup scan is the EMA5 engine's own (alerts/ema5.py scan on 15M candles with EMA 34), so the buy is the exact
mirror of the EMA5 sell, as the research ran it. Pure functions; the alert loop (alerts/__main__.py) owns state and
messages.
"""
from __future__ import annotations

from decimal import Decimal

from bots.tradegenome_sentinel.alerts import ema5
from bots.tradegenome_sentinel.alerts.engine import side_head
from bots.tradegenome_sentinel.live.feed import MINUTE_MS

STEP = 900_000
LENGTH = 34
ALPHA = Decimal(2) / Decimal(LENGTH + 1)
ATR_N = 14
TRAIL_N = 3
FEE, LOTS = ema5.FEE, ema5.LOTS
VERSION = "1.0"
DEFAULTS = {"on": True, "heads_up": True, "min_gap": "1", "body_pct": "45", "cancel": "0.25", "confirm": "0.35",
            "stop_buffer": "1", "atr_skip": "4", "trail": True}
NUMBERS = {"min_gap": (0, False), "body_pct": (1, True), "cancel": (0, False), "confirm": (0, False),
           "stop_buffer": (0, False), "atr_skip": (0, False)}  # name: (lowest, must be above it)
RULE_10 = {k: v for k, v in DEFAULTS.items() if k not in ("on", "heads_up")}
NAME = "EMA buy 15M"


def settings_of(saved: dict | None) -> dict:
    return {**DEFAULTS, **{k: v for k, v in (saved or {}).items() if k in DEFAULTS}}


def clean(patch: dict, current: dict) -> dict:
    """Validate a page change of the EMA buy settings; returns the new settings or raises ValueError."""
    s = settings_of(current)
    for k in ("on", "heads_up", "trail"):
        if k in patch:
            s[k] = bool(patch[k])
    for k, (lo, strict) in NUMBERS.items():
        if k not in patch:
            continue
        try:
            v = Decimal(str(patch[k]).strip())
        except ArithmeticError:
            raise ValueError(f"EMA buy {k.replace('_', ' ')} must be a number") from None
        if not v.is_finite() or v < lo or (strict and v == lo) or (k == "body_pct" and v > 100):
            raise ValueError(f"EMA buy {k.replace('_', ' ')} is out of range")
        s[k] = format(v.normalize(), "f")
    return s


def is_rule(s: dict) -> bool:
    return all(str(s.get(k)) == str(v) for k, v in RULE_10.items())


# ---- candles and the scan -------------------------------------------------------------------------------------------

def candles(minutes: dict) -> list[tuple[int, tuple[Decimal, ...]]]:
    """15M candles of fifteen recorded minutes, spot session only."""
    return ema5.m3_candles(minutes, STEP)


def ema(bars) -> list[Decimal]:
    """EMA 34 of the 15M closes from the Mark Library (config/marks.json › ema; owner 24 Dec 2026 "EMA only": the
    trade-for-trade check, strategies/live_diff.py, found all 45 trades of 120 days the same). Until the library line
    is warm (5 × 34 candles, before any setup the loop still reports) the first-close line fills in, so the scan always
    has a value. The ATR stays the strategy's own (mean high − low): the owner kept it."""
    from bots.tradegenome_sentinel.marks import indicators
    head = ema5.first_close_ema(bars, ALPHA)
    lib = indicators.ema_warmed([float(b[1][3]) for b in bars], LENGTH)
    return [h if v is None else Decimal(str(round(v, 6))) for v, h in zip(lib, head)]


def trail_lows(bars) -> dict[int, Decimal]:
    """candle open ms → the lowest low of that candle and the TRAIL_N − 1 before it (the trail level at its close)."""
    return {bars[i][0]: min(bars[j][1][2] for j in range(i - TRAIL_N + 1, i + 1)) for i in range(TRAIL_N - 1, len(bars))}


def scan(bars, em, s: dict, failed: list | None = None) -> tuple[list[dict], dict | None, dict]:
    """The EMA5 scan on 15M / EMA 34, buys kept: (ready buy setups with their ATR, the buy return candle waiting for
    its confirm or None, the watch status). Sell-side gaps still arm in the scan (as the research ran it) but are
    never reported."""
    ready, pending, status = ema5.scan(bars, em, s, STEP, failed)
    idx = {t: i for i, (t, _) in enumerate(bars)}
    out = []
    for r in ready:
        if r["side"] != "long":
            continue
        ci = idx[r["conf_ms"]]
        rng = [bars[j][1][1] - bars[j][1][2] for j in range(max(0, ci - ATR_N + 1), ci + 1)]
        out.append(r | {"atr": sum(rng) / len(rng)})
    if pending and pending["side"] != "long":
        pending = None
    if status.get("side") == "short":
        status = {k: v for k, v in status.items() if k in ("newest_ms", "ema", "close")} | {"state": "watching"}
    return out, pending, status


# ---- trades ---------------------------------------------------------------------------------------------------------

def key(r: dict) -> str:
    return f"long|{r['ret_ms']}"


def open_trade(r: dict, s: dict, overlap: bool) -> dict:
    """A tracked buy for a ready setup: filled at the entry candle's first minute open once recorded."""
    return {"key": key(r), "side": "long", "ret_ms": r["ret_ms"], "conf_ms": r["conf_ms"], "entry_ms": r["entry_ms"],
            "stop_level": str(r["setup_extreme"] - Decimal(s["stop_buffer"])), "atr": str(round(r["atr"], 4)),
            "atr_skip": s["atr_skip"], "trail": bool(s["trail"]), "overlap": overlap, "status": "waiting", "entry": None}


def step_trade(tr: dict, minutes: dict, lows: dict | None = None) -> dict:
    """Advance a tracked buy on the recorded minutes. At the entry minute: void (stop not below the entry), skip (stop
    more than atr_skip × ATR) or open. Then each later minute: the stop first, then the 1R level (trail: the stop moves
    to the entry; no trail: exit there), and at each 15M close the trail raise. Returns the updated trade."""
    tr = dict(tr)
    if tr["entry"] is None:
        first = minutes.get(tr["entry_ms"])
        if first is None:
            return tr
        p = first[0]
        stop = Decimal(tr["stop_level"])
        risk = p - stop
        base = {"entry": str(p), "risk": str(round(risk, 2))}
        if risk <= 0:
            return tr | base | {"status": "void", "exit_ms": tr["entry_ms"]}
        cap = Decimal(tr["atr_skip"])
        ratio = risk / Decimal(tr["atr"])
        base["ratio"] = str(round(ratio, 2))
        if cap > 0 and ratio > cap:
            return tr | base | {"status": "skip", "stop": str(stop), "exit_ms": tr["entry_ms"]}
        tr |= base | {"status": "open", "stop": str(stop), "target": str(p + risk), "trail_stop": str(stop),
                      "armed_ms": None, "steps": [], "cursor_ms": tr["entry_ms"] - MINUTE_MS}
    if tr["status"] != "open":
        return tr
    if lows is None:
        lows = trail_lows(candles(minutes))
    p, target, cur = Decimal(tr["entry"]), Decimal(tr["target"]), Decimal(tr["trail_stop"])
    for t in sorted(x for x in minutes if x > tr["cursor_ms"]):
        _, h, lo, _ = minutes[t]
        tr["cursor_ms"] = t
        x, kind = None, None
        if lo <= cur:
            x, kind = cur, ("stop" if tr["armed_ms"] is None else "trail" if cur > p else "entry")
        elif tr["armed_ms"] is None and h >= target:
            if not tr["trail"]:
                x, kind = target, "target"
            else:
                tr["armed_ms"] = t
                cur = max(cur, p)
                tr["steps"] = [*tr["steps"], [t + MINUTE_MS, str(cur)]]
        if x is not None:
            net = x - p - (p + x) * FEE
            tr |= {"status": "win" if net > 0 else "loss", "exit": str(x), "exit_ms": t, "exit_kind": kind,
                   "net_pts": str(round(net, 2)), "net_usd": str(round(net * LOTS, 2)), "trail_stop": str(cur)}
            return tr
        if tr["armed_ms"] is not None and (t + MINUTE_MS) % STEP == 0:
            low = lows.get(t + MINUTE_MS - STEP)
            if low is not None and low > cur:
                cur = low
                tr["steps"] = [*tr["steps"], [t + MINUTE_MS, str(cur)]]
        tr["trail_stop"] = str(cur)
    return tr


def score(trades: list[dict]) -> dict:
    return ema5.score(trades)


# ---- past setups (the page's chart overlay, the tracker's backtest and paper) ---------------------------------------

def past(minutes: dict, s: dict, days: int) -> dict:
    """Every ready buy setup of the last `days` IST dates, followed on the recorded minutes one trade at a time as the
    live loop (a setup entering before the open trade's exit is marked skipped and still followed, for reference;
    ATR-skipped and void setups never block). Candle facts per setup for the chart; a summary of the taken trades."""
    bars = candles(minutes)
    em = ema(bars)
    failed: list[dict] = []
    ready, pending, _ = scan(bars, em, s, failed)
    lows = trail_lows(bars)
    since = ema5.since_days(bars, days)
    at = {t: (bar, em[i]) for i, (t, bar) in enumerate(bars)}
    rows, busy = [], -1
    for r in ready:
        if r["ret_ms"] < since:
            continue
        skipped = r["entry_ms"] <= busy
        tr = step_trade(open_trade(r, s, skipped), minutes, lows)
        if not skipped and tr["status"] in ("win", "loss"):
            busy = tr["exit_ms"]
        elif not skipped and tr["status"] in ("waiting", "open"):
            busy = float("inf")

        def candle(ms):
            bar, e = at[ms]
            return {"ms": ms, "o": str(bar[0]), "h": str(bar[1]), "l": str(bar[2]), "c": str(bar[3]), "ema": str(round(e, 2))}
        rows.append({**{k: tr.get(k) for k in ("side", "entry_ms", "entry", "stop", "target", "status", "exit", "exit_ms",
                                                "exit_kind", "net_pts", "net_usd", "risk", "ratio", "armed_ms", "steps",
                                                "trail_stop", "atr")},
                     "skipped": skipped, "gap_ms": r["gap_ms"], "last_gap_ms": r["last_gap_ms"], "gaps": r["gaps"],
                     "waits": r["waits"], "gap_level": str(r["gap_level"]), "share": str(round(r["share"] * 100)),
                     "need": str(round(r["need"], 2)), "margin": str(round(r["margin"], 2)),
                     "setup_extreme": str(r["setup_extreme"]), "ret_ms": r["ret_ms"], "conf_ms": r["conf_ms"],
                     "gap": candle(r["gap_ms"]), "ret": candle(r["ret_ms"]), "conf": candle(r["conf_ms"])})
    taken = [x for x in rows if not x["skipped"] and x["status"] in ("win", "loss")]
    pts = sum((Decimal(x["net_pts"]) for x in taken), Decimal(0))
    wins = sum(x["status"] == "win" for x in taken)
    return {"since_ms": since, "days": days, "newest_ms": bars[-1][0] if bars else None, "setups": rows,
            "watch": ema5.watch_rows(failed, pending, at, since, lambda side: side == "long"),
            "summary": {"trades": len(taken), "wins": wins, "losses": len(taken) - wins,
                        "win_pct": str(round(Decimal(wins * 100) / len(taken), 1)) if taken else None,
                        "net_pts": str(round(pts, 2)), "net_usd": str(round(pts * LOTS, 2)),
                        "atr_skipped": sum(not x["skipped"] and x["status"] == "skip" for x in rows),
                        "skipped": sum(x["skipped"] for x in rows),
                        "void": sum(not x["skipped"] and x["status"] == "void" for x in rows),
                        "open": sum(not x["skipped"] and x["status"] in ("waiting", "open") for x in rows),
                        "best": max((x["net_pts"] for x in taken), key=Decimal, default=None),
                        "worst": min((x["net_pts"] for x in taken), key=Decimal, default=None)}}


# ---- messages (facts, never instructions) ---------------------------------------------------------------------------

hm = ema5.hm


def heads_text(label: str, p: dict) -> str:
    return (f"{side_head(label, True)}: {NAME} forming, not ready yet\nReturn candle {hm(p['ret_ms'])} closed {p['ret_close']:.2f} "
            f"({round(p['share'] * 100)} % above EMA34 {p['ret_ema']:.2f})\nNext: ready if the {hm(p['ret_ms'] + STEP)} "
            f"candle closes ≥ {p['need']:.2f}")


def ready_text(label: str, r: dict, s: dict, overlap: bool) -> str:
    p = r["conf_close"]
    stop = r["setup_extreme"] - Decimal(s["stop_buffer"])
    risk = p - stop
    cap = Decimal(s["atr_skip"])
    if risk <= 0:
        exits = f"Setup SL {stop:.2f} is not below this price (void unless the entry opens above it)"
    else:
        ratio = risk / r["atr"]
        exits = (f"SL ≈ {stop:.2f} ({risk:.1f} pts = {ratio:.1f} × ATR {r['atr']:.1f})\n"
                 + (f"Target none fixed: at 1R ≈ {p + risk:.2f} the SL moves to the entry, then trails" if s["trail"] else f"Target ≈ {p + risk:.2f} (1R)"))
        if cap > 0 and ratio > cap:
            exits += f"\nOver {cap} × ATR: skipped unless the entry opens {risk - cap * r['atr']:.1f} pts higher"
    return (f"{side_head(label, True)}: {NAME} setup ready\nEntry ≈ {p:.2f} at the {hm(r['entry_ms'])} candle open\n{exits}\n"
            f"Confirm {hm(r['conf_ms'])} closed {p:.2f} ({r['margin']:.2f} above the return candle)"
            + ("\nAn EMA buy trade is still open (not counted in the live score)" if overlap else "")
            + f"\nNext: entry at the {hm(r['entry_ms'])} open" + (", then at 1R the SL moves to the entry and trails" if s["trail"] else ", then the SL or the 1R target"))


def void_text(label: str, tr: dict) -> str:
    return (f"{side_head(label, True)}: {NAME} void, no trade\nEntry {hm(tr['entry_ms'])} opened {Decimal(tr['entry']):.2f}\n"
            f"Setup SL {tr['stop_level']} is not below it\nNext: watching for the next setup")


def skip_text(label: str, tr: dict) -> str:
    return (f"{side_head(label, True)}: {NAME} skipped, no trade\nEntry {hm(tr['entry_ms'])} opened {Decimal(tr['entry']):.2f}\nSL "
            f"{Decimal(tr['stop']):.2f} is {tr['risk']} pts = {tr['ratio']} × ATR {Decimal(tr['atr']):.1f} (over {tr['atr_skip']})\n"
            f"Next: watching for the next setup")


def armed_text(label: str, tr: dict) -> str:
    return (f"{side_head(label, True)}: {NAME} reached 1R at {hm(tr['armed_ms'])}\nEntry {hm(tr['entry_ms'])} @ {Decimal(tr['entry']):.2f}\n1R {Decimal(tr['target']):.2f}\n"
            f"SL moved to the entry, now trailing under the last 3 candles' low\nNext: the trailing SL closes the trade (no loss now)")


def result_text(label: str, tr: dict, sc: dict) -> str:
    what = {"stop": "SL", "entry": "SL at entry", "trail": "Trailing SL", "target": "1R target"}.get(tr.get("exit_kind"), "exit")
    return (f"{side_head(label, True)}: {NAME} {what} reached at {hm(tr['exit_ms'])}\nEntry {hm(tr['entry_ms'])} @ {Decimal(tr['entry']):.2f}\nExit {Decimal(tr['exit']):.2f}\n"
            f"{tr['net_pts']} pts after fees (${tr['net_usd']})\nLive score {sc['wins']}/{sc['trades']} wins, {sc['net_pts']} pts\n"
            f"Next: watching for the next setup")


# ---- the trade's story (89_TRADE_STORY.md) -------------------------------------------------------------------------

def story_of(minutes: dict, s: dict, sid: str) -> dict | None:
    """The story of one EMA buy 15M setup by its card id emabuy|long|<return ms>: EMA5's story on 15M / EMA 34, with this
    rule's own trade (ATR skip, 1R → SL to entry, the 3-candle trail)."""
    parts = sid.split("|")
    if len(parts) != 3 or not parts[2].isdigit():
        return None
    ms = int(parts[2])
    bars = candles(minutes)
    em = ema(bars)
    failed: list[dict] = []
    ready, pending, _ = scan(bars, em, s, failed=failed)
    r = next((x for x in ready if x["ret_ms"] == ms), None)
    stage = "ready"
    if r is None:
        r, stage = next(((x, "failed") for x in failed if x["ret_ms"] == ms and x["side"] == "long"), None) or (
            (pending, "forming") if pending and pending["ret_ms"] == ms else (None, None))
    if r is None:
        return None
    lows = trail_lows(bars)
    out = ema5.story(bars, em, minutes, s, r, stage, None, False, step=STEP, ema_name="EMA34", tf="15M", name=NAME, kind="emabuy",
                     follow=lambda x: step_trade(open_trade(x, s, False), minutes, lows))
    out["head"] = f"BUY · return candle {ema5.hm(r['ret_ms'])}"
    return out
