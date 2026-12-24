"""EMA5 snap-back live signals (47_EMA5_SNAPBACK_SPEC.md §10.14 rule 0.5, §11 live) — gold 3M, read-only, no orders.

The rule, sell (buy mirrored: below ↔ above, red ↔ green, high ↔ low), each 3M candle against its own EMA(5):
  1. watch while candles touch the EMA (low ≤ EMA ≤ high);
  2. gap: a candle whose low is more than min_gap above the EMA arms a sell; any number of gap candles, the newest is
     the "last gap candle"; with no setup waiting, a gap below the EMA arms a buy (while a sell waits, a gap below
     is a waiting candle);
  3. return candle: the first red candle with ≥ body_pct of its body below the EMA (anything else waits);
     cancel while waiting: a candle closes ≥ cancel above the last gap candle's high → back to 1;
  4. confirm: the next candle closes ≥ confirm below the return candle's close, else the setup ends;
  5. entry at the open of the candle after the confirm candle. Stop: fixed points from the entry, or (rule 0.6,
     stop_mode "setup") the setup's extreme from the first gap candle to the confirm candle ± stop_buffer; a setup
     whose setup stop is not beyond the entry is void (not traded). Target: fixed points, or (target_mode "risk")
     target_r × the stop distance.

Same logic as the backtest (strategy_library/entries/ema5-snapback/research/gold_2026-10-30/scripts/ema5_snapback_05.py), on the live recorder's settled 1M
candles (live/feed.py) built into 3M candles of three recorded minutes, spot-session candles only (data/sessions.py,
as the backtest's session series). Pure functions; the alert loop (alerts/__main__.py) owns state and messages.
"""
from __future__ import annotations

import bisect
from datetime import UTC, datetime, timedelta
from decimal import Decimal
from pathlib import Path

from bots.tradegenome_sentinel.alerts.engine import NOT_A_SETUP, side_head
from bots.tradegenome_sentinel.data.sessions import closed
from bots.tradegenome_sentinel.live.feed import LIVE_DIR, MINUTE_MS, SETTLE_SECONDS, read_rows

STEP = 180_000
ALPHA = Decimal(2) / Decimal(6)
FEE = Decimal("0.0001")  # per fill (CoinDCX gold, as the backtest)
LOTS = Decimal("0.40")
DEFAULTS = {"on": True, "sells": True, "buys": True, "heads_up": True, "min_gap": "0", "body_pct": "45",
            "cancel": "0.25", "confirm": "0.35", "stop": "10", "target": "10",
            "stop_mode": "fixed", "stop_buffer": "1", "target_mode": "points", "target_r": "1",
            # near misses (messages only, never the rule): a gap above near_min but not above min_gap
            "near_miss": True, "near_gaps": True, "near_min": "0.5"}
NUMBERS = {"near_min": (0, False), "min_gap": (0, False), "body_pct": (1, True), "cancel": (0, False), "confirm": (0, False),
           "stop": (0, True), "target": (0, True), "stop_buffer": (0, False), "target_r": (0, True)}  # name: (lowest, must be above it)
MODES = {"stop_mode": ("fixed", "setup"), "target_mode": ("points", "risk")}
# rule 0.6 (47 §10.19): sells only · gap 1 · stop = setup high + 1 · target 1 × risk
RULE_06 = {"sells": True, "buys": False, "min_gap": "1", "body_pct": "45", "cancel": "0.25", "confirm": "0.35",
           "stop_mode": "setup", "stop_buffer": "1", "target_mode": "risk", "target_r": "1"}


# Per market (78_EMA5_SILVER.md, 85_EMA5_CRUDE.md): gold is the rule's own market. Another market takes gold's point values divided by its
# volatility ratio (median ATR(5M) gold / market, instrument/profile.py), on its tick, one tick minimum; its size is
# 0.40 x that ratio (the same money on a normal candle); its fee is CoinDCX's listed fee; net points keep `dp` decimals.
UNITS = {
    "xau": {"lots": Decimal("0.40"), "fee": FEE, "dp": 2, "values": {}},
    "xag": {"lots": Decimal("13"), "fee": Decimal("0.000118"), "dp": 4,  # gold / 32.4, 0.01 tick
            "values": {"min_gap": "0.03", "cancel": "0.01", "confirm": "0.01", "stop_buffer": "0.03", "near_min": "0.02",
                       "stop": "0.31", "target": "0.31"}},
    "cl": {"lots": Decimal("8"), "fee": Decimal("0.000118"), "dp": 4,  # gold / 20.2, 0.01 tick (85_EMA5_CRUDE.md)
           "values": {"min_gap": "0.05", "cancel": "0.01", "confirm": "0.02", "stop_buffer": "0.05", "near_min": "0.02",
                      "stop": "0.50", "target": "0.50"}},
}


def units(market: str | None) -> dict:
    return UNITS[market or "xau"]


def rule_06(market: str | None = None) -> dict:
    """Rule 0.6 in this market's values."""
    v = units(market)["values"]
    return {**RULE_06, **{k: v[k] for k in RULE_06 if k in v}}


class Market:
    """EMA5 on one market, in the shape the strategy tracker reads (strategies/tracker.py: LOTS, PTS_DP, FEE_RATE,
    settings_of, past)."""

    def __init__(self, key: str):
        u = units(key)
        self.key, self.LOTS, self.PTS_DP, self.FEE_RATE = key, u["lots"], u["dp"], u["fee"]
        self.UNITS = {"dp": u["dp"], "size": f"{u['lots']} {'lots' if key == 'xau' else 'quantity'}", "fee": f"{format((u['fee'] * 100).normalize(), 'f')} %"}

    def settings_of(self, saved: dict | None = None) -> dict:
        return settings_of(saved, self.key)

    def past(self, minutes: dict, s: dict, days: int) -> dict:
        return past(minutes, s, days, self.key)


def for_market(key: str) -> Market:
    if key not in UNITS:
        raise KeyError(f"EMA5 has no values for market {key!r}")
    return Market(key)


def defaults(market: str | None = None) -> dict:
    """Gold keeps its first (0.5) defaults; another market starts on rule 0.6 in its own values."""
    if (market or "xau") == "xau":
        return dict(DEFAULTS)
    return {**DEFAULTS, **units(market)["values"], **rule_06(market)}


def settings_of(saved: dict | None, market: str | None = None) -> dict:
    d = defaults(market)
    return {**d, **{k: v for k, v in (saved or {}).items() if k in d}}


def clean(patch: dict, current: dict, market: str | None = None) -> dict:
    """Validate a page change of the EMA5 settings; returns the new settings or raises ValueError."""
    s = settings_of(current, market)
    for k in ("on", "sells", "buys", "heads_up", "near_miss", "near_gaps"):
        if k in patch:
            s[k] = bool(patch[k])
    for k, allowed in MODES.items():
        if k in patch:
            if patch[k] not in allowed:
                raise ValueError(f"EMA5 {k.replace('_', ' ')} must be one of {', '.join(allowed)}")
            s[k] = patch[k]
    for k, (lo, strict) in NUMBERS.items():
        if k not in patch:
            continue
        try:
            v = Decimal(str(patch[k]).strip())
        except ArithmeticError:
            raise ValueError(f"EMA5 {k.replace('_', ' ')} must be a number") from None
        if not v.is_finite() or v < lo or (strict and v == lo) or (k == "body_pct" and v > 100):
            raise ValueError(f"EMA5 {k.replace('_', ' ')} is out of range")
        s[k] = format(v.normalize(), "f")
    return s


# ---- candles -------------------------------------------------------------------------------------------------------

def recent_minutes(now: datetime, days: int = 3, root: Path = LIVE_DIR) -> dict[int, tuple[Decimal, ...]]:
    """open ms → (open, high, low, close) of the recorder's settled minutes of the last `days` UTC days (the first
    observation fetched SETTLE_SECONDS after the minute closed, as LiveCache.load; else the latest)."""
    obs: dict[int, list[tuple[int, dict]]] = {}
    for d in range(days - 1, -1, -1):
        p = root / f"{(now - timedelta(days=d)).strftime('%Y-%m-%d')}.jsonl"
        try:
            rows, _ = read_rows(p)
        except OSError:
            continue
        for r in rows:
            obs.setdefault(int(r["t"]), []).append((int(r["fetched_at_ms"]), r))
    out = {}
    for t, rows in obs.items():
        settled = [r for f, r in rows if f - (t + MINUTE_MS) >= SETTLE_SECONDS * 1000]
        r = settled[0] if settled else rows[-1][1]
        out[t] = tuple(Decimal(r[x]) for x in ("o", "h", "l", "c"))
    return out


def m3_candles(minutes: dict[int, tuple[Decimal, ...]], step: int | None = None) -> list[tuple[int, tuple[Decimal, ...]]]:
    """3M candles (open ms, (o, h, l, c)) made of three recorded minutes, spot session only, in time order. `step`
    (ms) builds another timeframe the same way (alerts/emabuy.py: 15M of fifteen recorded minutes)."""
    step = step or STEP
    n = step // MINUTE_MS
    b: dict[int, list] = {}
    for t in sorted(minutes):
        o, h, lo, c = minutes[t]
        k = t - t % step
        if k in b:
            x = b[k]
            x[1], x[2], x[3], x[4] = max(x[1], h), min(x[2], lo), c, x[4] + 1
        else:
            b[k] = [o, h, lo, c, 1]
    return [(k, tuple(v[:4])) for k, v in sorted(b.items())
            if v[4] == n and not closed(datetime.fromtimestamp(k / 1000, UTC))]


def ema(m3, alpha: Decimal | None = None) -> list[Decimal]:
    """EMA 5 of the 3M closes from the Mark Library (config/marks.json › ema; owner's yes 24 Dec 2026 after
    strategies/live_diff.py ema5: every trade of 120 days the same on gold, silver and crude). The first-close line fills
    in only until the library line is warm (5 × 5 candles). Another alpha is the first-close line itself."""
    own = first_close_ema(m3, alpha)
    if alpha is not None and alpha != ALPHA:
        return own
    from bots.tradegenome_sentinel.marks import indicators
    lib = indicators.ema_warmed([float(b[1][3]) for b in m3], 5)
    return [o if v is None else Decimal(str(round(v, 6))) for v, o in zip(lib, own)]


def first_close_ema(m3, alpha: Decimal | None = None) -> list[Decimal]:
    a = alpha or ALPHA
    out, e = [], None
    for _, (_, _, _, c) in m3:
        e = c if e is None else e + a * (c - e)
        out.append(e)
    return out


# ---- the rule ------------------------------------------------------------------------------------------------------

def _share(o, c, e, short) -> Decimal:
    top, bot = max(o, c), min(o, c)
    body = top - bot
    if not body:
        return Decimal(0)
    return (min(top, e) - bot) / body if short else (top - max(bot, e)) / body


def scan(m3, em, s: dict, step: int | None = None, failed: list | None = None) -> tuple[list[dict], dict | None, dict]:
    """(ready setups, the return candle now waiting for its confirm candle or None, the watch status at the newest
    candle). A ready setup: side, ret_ms / conf_ms / entry_ms (candle opens), the return candle's facts. `step` = the
    candles' timeframe in ms (default 3M). `failed` collects the setups whose next candle did not confirm: the loop sends
    these a heads-up, and they never become ready."""
    step = step or STEP
    gap, body = Decimal(s["min_gap"]), Decimal(s["body_pct"]) / 100
    brk, conf = Decimal(s["cancel"]), Decimal(s["confirm"])
    ready, pending, st, n = [], None, None, len(m3)
    i = 0
    while i < n:
        t, (o, h, lo, c) = m3[i]
        e = em[i]
        if i and t - m3[i - 1][0] != step:
            st = None
        if st:
            short = st["side"] == "short"
            share = _share(o, c, e, short)
            if (c < o if short else c > o) and share >= body:
                need = c - conf if short else c + conf
                fact = {"side": st["side"], "ret_ms": t, "ret_close": c, "ret_ema": e, "share": share, "need": need,
                        "gap_ms": st["gaps"][0], "last_gap_ms": st["gaps"][-1], "gaps": len(st["gaps"]), "waits": st["waits"],
                        "gap_level": st["ext"]}
                if i + 1 == n:
                    pending = fact
                    st = {**st, "returned": t}
                    break
                ct, (_, _, _, cc) = m3[i + 1]
                if ct - t == step and ((cc <= need) if short else (cc >= need)):
                    span = [m3[k][1] for k in range(st["gi"], i + 2)]
                    extreme = max(b[1] for b in span) if short else min(b[2] for b in span)
                    ready.append({**fact, "conf_ms": ct, "conf_close": cc, "margin": abs(cc - c), "entry_ms": ct + step,
                                  "setup_extreme": extreme})
                elif ct - t == step and failed is not None:
                    failed.append({**fact, "conf_ms": ct, "conf_close": cc})
                st = None
                i += 1  # the confirm candle is read again as a fresh candle (it may arm a new setup)
                continue
            if (lo > e + gap) if short else (h < e - gap):
                st["ext"] = h if short else lo
                st["gaps"].append(t)
                i += 1
                continue
            if (c >= st["ext"] + brk) if short else (c <= st["ext"] - brk):
                st = None
            else:
                st["waits"] += 1
        if not st:
            if lo > e + gap:
                st = {"side": "short", "ext": h, "gaps": [t], "waits": 0, "gi": i}
            elif h < e - gap:
                st = {"side": "long", "ext": lo, "gaps": [t], "waits": 0, "gi": i}
        i += 1
    status = {"state": "watching"} if not st else {
        "state": "confirm" if st.get("returned") else "armed", "side": st["side"], "since_ms": st["gaps"][0],
        "last_gap_ms": st["gaps"][-1], "gap_level": str(st["ext"]), "gaps": len(st["gaps"]), "waits": st["waits"]}
    if m3:
        status |= {"newest_ms": m3[-1][0], "ema": str(round(em[-1], 2)), "close": str(m3[-1][1][3])}
    return ready, pending, status


def side_on(s: dict, side: str) -> bool:
    return bool(s["sells"] if side == "short" else s["buys"])


# ---- near misses: setups the gap filter refused. Never in the rule, the live test or the strategy tracking ----------

def near_view(m3, em, s: dict, status: dict, ready: list[dict], failed: list | None = None
              ) -> tuple[dict | None, dict | None, list[dict], dict]:
    """(a gap under the filter on the newest candle or None, a return candle under it waiting for its confirm or None, the setups
    that only a smaller filter would have made, the near scan's own watch status). The same scan with min_gap = near_min;
    empty when near_min is not below min_gap. `failed` collects the near return candles whose confirm did not come."""
    low, high = Decimal(s["near_min"]), Decimal(s["min_gap"])
    if not m3 or low >= high:
        return None, None, [], {}
    mirror, waiting, st = scan(m3, em, {**s, "min_gap": s["near_min"]}, failed=failed)
    real = {key(r) for r in ready}
    at = {t: i for i, (t, _) in enumerate(m3)}

    def size(side, t):
        i = at[t]
        _, (_, h, lo, _) = m3[i]
        return lo - em[i] if side == "short" else em[i] - h
    def story(r: dict) -> dict:
        """What the page draws on "show" (owner 18 Nov): each gap candle of the chain with its size and whether the real
        filter refused it, the return candle, the ready-if level and the cancel level (the last gap's high / low)."""
        gaps = [{"ms": t, "size": f"{size(r['side'], t):.2f}", "under": size(r["side"], t) <= high}
                for t, _ in m3 if r["gap_ms"] <= t <= r["last_gap_ms"] and size(r["side"], t) > low]
        out = {"side": r["side"], "gaps": gaps, "min_gap": f"{high:.2f}", "ret_ms": r["ret_ms"], "share": round(float(r["share"]) * 100),
               "need": f"{r['need']:.2f}", "cancel": f"{r['gap_level']:.2f}"}
        if "conf_ms" in r:
            out |= {"conf_ms": r["conf_ms"], "conf_close": f"{r['conf_close']:.2f}", "entry_ms": r["entry_ms"]}
        return out
    would = [{**r, "gap_size": size(r["side"], r["gap_ms"])} for r in mirror if key(r) not in real and side_on(s, r["side"])]
    would = [{**r, "story": story(r)} for r in would]
    gap = None
    if (st.get("state") == "armed" and st["since_ms"] == m3[-1][0] and side_on(s, st["side"])
            and not (status.get("state") in ("armed", "confirm") and status.get("side") == st["side"])):
        i = at[st["since_ms"]]
        _, (_, h, lo, _) = m3[i]
        gap = {"side": st["side"], "at_ms": st["since_ms"], "size": size(st["side"], st["since_ms"]), "ema": em[i], "level": lo if st["side"] == "short" else h}
        gap["story"] = {"side": gap["side"], "gaps": [{"ms": gap["at_ms"], "size": f"{gap['size']:.2f}", "under": True}],
                        "min_gap": f"{high:.2f}", "level": f"{gap['level']:.2f}"}
    forming = None
    if waiting and side_on(s, waiting["side"]) and not (status.get("state") in ("armed", "confirm") and status.get("side") == waiting["side"]):
        forming = {**waiting, "gap_size": size(waiting["side"], waiting["gap_ms"])}
        forming["story"] = story(forming)
    return gap, forming, would, st


WAIT = "\nNext: watching for the next setup"  # the last line of a step that ends its card (doc 86: every step says what comes next)


def near_gap_text(label: str, g: dict, s: dict) -> str:
    short = g["side"] == "short"
    return (f"{NOT_A_SETUP} {label}: EMA5 small gap\n{hm(g['at_ms'])} {'low' if short else 'high'} {g['size']:.2f} {'above' if short else 'below'} EMA "
            f"{g['ema']:.2f}\nSmall gap: {g['size']:.2f}, the rule needs more than {Decimal(s['min_gap']):.2f}\n"
            f"Next: if price returns to the EMA, this near miss is followed and recorded (not a trade)")


def why_near(p: dict, s: dict) -> str:
    """Why the real filter refused it: the gap candles under the filter. One gap: "The 14:57 gap was 0.70, under the
    1.00 filter". A chain whose first gap passed: the smaller ones broke it (their closes cancelled the real setup)."""
    f = f"{Decimal(s['min_gap']):.2f}"
    gaps = (p.get("story") or {}).get("gaps") or []
    under = [g for g in gaps if g["under"]]
    if len(gaps) <= 1 or not under:
        return f"Small gap: {p['gap_size']:.2f} at {hm(p['gap_ms'])}, the rule needs more than {f}"
    return (f"Small gaps {hm(gaps[0]['ms'])}–{hm(gaps[-1]['ms'])} ({len(gaps)}); the rule needs more than {f}: "
            + " · ".join(f"{hm(g['ms'])} {g['size']}" for g in under))


def near_forming_text(label: str, p: dict, s: dict) -> str:
    short = p["side"] == "short"
    return (f"{NOT_A_SETUP} {label}: EMA5 near miss forming\n{word(p['side'])} return candle {hm(p['ret_ms'])} closed {p['ret_close']:.2f} "
            f"({round(p['share'] * 100)} % {'below' if short else 'above'} EMA {p['ret_ema']:.2f})\n{why_near(p, s)}\n"
            f"Next: ready only if the {hm(p['ret_ms'] + STEP)} candle closes {'≤' if short else '≥'} {p['need']:.2f} (recorded only)")


def near_ready_text(label: str, r: dict, s: dict) -> str:
    p = r["conf_close"]
    lv = levels(open_trade(r, s, False), p)
    exits = f"SL ≈ {lv[0]:.2f}\nTarget ≈ {lv[1]:.2f}" if lv else "Setup SL not beyond this price"
    why = why_near(r, s)
    return (f"{NOT_A_SETUP} {label}: EMA5 near miss\n{word(r['side'])} would be ready, but {why[0].lower() + why[1:]}\nConfirm {hm(r['conf_ms'])} closed {p:.2f}\nEntry candle {hm(r['entry_ms'])} opens ≈ {p:.2f}\n"
            f"{exits}\nNext: followed to its SL or target, recorded only (not a trade)")


def near_result_text(label: str, tr: dict) -> str:
    """A near miss's result, followed as if taken (owner 19 Nov 2026: the result is part of its card)."""
    if tr["status"] == "void":
        return f"{NOT_A_SETUP} {label}: EMA5 near miss void\nEntry {hm(tr['entry_ms'])} opened {tr['entry']}: the setup SL is not beyond it{WAIT}"
    word_ = "Target" if tr["status"] == "win" else "SL"
    risk = abs(Decimal(tr["entry"]) - Decimal(tr["stop"]))
    r = Decimal(tr["net_pts"]) / risk if risk else Decimal(0)
    return (f"{NOT_A_SETUP} {label}: EMA5 near miss {word_} reached at {hm(tr['exit_ms'])}\nEntry {hm(tr['entry_ms'])} @ {tr['entry']} · "
            f"exit {tr['exit']}\n{'+' if r >= 0 else ''}{r:.2f}R, {tr['net_pts']} pts after fees · recorded only, not a trade{WAIT}")


def near_ended_text(label: str, why: str) -> str:
    return f"{NOT_A_SETUP} {label}: EMA5 near miss ended\n{why}{WAIT}"


def failed_text(label: str, f: dict) -> str:
    """A forming EMA5 setup whose confirm candle did not confirm: its card ends here."""
    short = f["side"] == "short"
    return (f"{_head(label, f['side'])}: EMA5 not confirmed\nThe {hm(f['conf_ms'])} candle closed {f['conf_close']:.2f}, "
            f"needed {'≤' if short else '≥'} {f['need']:.2f}: no setup{WAIT}")


def card_head(label: str, side: str, at_ms: int, near: bool = False) -> str:
    """The head of a setup's Telegram card (alerts/cards.py): the same setup keeps this name from its first step on."""
    if near:
        return f"{NOT_A_SETUP} · {label} · EMA5 near miss · {word(side)} from {hm(at_ms)}"
    return f"{'🔴' if side == 'short' else '🟢'} {label} · EMA5 {word(side)} · return candle {hm(at_ms)}"


# ---- 15M EMA 200 side (a recorded fact, never a filter: research_ema5_sell_ema200_2026-11-09) -----------------------

M15 = 900_000
EMA200_DAYS = 21  # recorded days read for the tag: EMA 200 on 15M settles well inside this
EMA200_MIN_BARS = 216  # as the research's split: no tag before 216 closed 15M candles


def ema200_side(minutes: dict, ms: int) -> dict | None:
    """The side of the newest 15M candle closed by `ms` against its EMA 200, exactly as the research labelled every
    backtest trade (scripts/split.py context): 15M candles of fifteen recorded minutes, spot session only, EMA 200
    from the first close, ATR 14 = plain mean of the true range. None while too few candles are recorded."""
    bars = m3_candles(minutes, step=M15)
    ends = [t + M15 for t, _ in bars]
    j = next((i for i in range(len(ends) - 1, -1, -1) if ends[i] <= ms), -1)
    if j < EMA200_MIN_BARS:
        return None
    a = 2 / 201
    x = None
    for _, b in bars[:j + 1]:
        v = float(b[3])
        x = v if x is None else x + a * (v - x)
    tr = [float(max(bars[i][1][1], bars[i - 1][1][3]) - min(bars[i][1][2], bars[i - 1][1][3])) for i in range(j - 13, j + 1)]
    atr = sum(tr) / 14
    c = float(bars[j][1][3])
    return {"side": "above" if c > x else "below", "close": round(c, 2), "ema200": round(x, 2),
            "dist_atr": round((c - x) / atr, 2) if atr else None, "bar_ms": bars[j][0]}


def ema200_sides(minutes: dict, times: list[int]) -> dict[int, str | None]:
    """ema200_side's "above" / "below" for many entry times at once, exactly as the alerts loop tags a setup
    (alerts/__main__.py ema200_tag: the recorder's last EMA200_DAYS UTC days up to the setup, the 15M candle closed by
    the entry): the minutes of each window start are read once, so a tracker of hundreds of trades stays cheap.
    None where too few candles are recorded. Identical to ema200_side (tests/test_sentinel_lens_conditions.py)."""
    out: dict[int, str | None] = {}
    by_start: dict[int, list[int]] = {}
    for ms in times:
        day = datetime.fromtimestamp(ms / 1000, UTC).replace(hour=0, minute=0, second=0, microsecond=0)
        by_start.setdefault(int((day - timedelta(days=EMA200_DAYS - 1)).timestamp() * 1000), []).append(ms)
    keys = sorted(minutes)
    for start, group in by_start.items():
        end = max(group)
        window = {t: minutes[t] for t in keys[bisect.bisect_left(keys, start):bisect.bisect_right(keys, end)]}
        bars = m3_candles(window, step=M15)
        ends = [t + M15 for t, _ in bars]
        a, x, emas = 2 / 201, None, []
        for _, b in bars:
            v = float(b[3])
            x = v if x is None else x + a * (v - x)
            emas.append(x)
        for ms in group:
            j = next((i for i in range(len(ends) - 1, -1, -1) if ends[i] <= ms), -1)
            out[ms] = None if j < EMA200_MIN_BARS else ("above" if float(bars[j][1][3]) > emas[j] else "below")
    return out


def ema200_line(tag: dict | None) -> str:
    if not tag:
        return "15M EMA200: not enough candles recorded"
    return (f"15M EMA200: {tag['side'].upper()} (15M close {tag['close']:.2f}, EMA200 {tag['ema200']:.2f}"
            + (f", {abs(tag['dist_atr']):.2f} ATR {tag['side']})" if tag.get("dist_atr") is not None else ")"))


def ema200_split(trades: list[dict], market: str | None = None) -> dict:
    """Closed live trades (taken one at a time, as score) split by the EMA 200 tag recorded at the setup."""
    dp = units(market)["dp"]

    def tally(xs):
        pts = sum((Decimal(t["net_pts"]) for t in xs), Decimal(0))
        wins = sum(t["status"] == "win" for t in xs)
        return {"trades": len(xs), "wins": wins, "win_pct": round(wins * 100 / len(xs), 1) if xs else None,
                "net_pts": str(round(pts, dp))}
    done = [t for t in trades if t["status"] in ("win", "loss") and not t["overlap"]]
    side = lambda t: (t.get("ema200") or {}).get("side")  # noqa: E731
    return {"all": tally(done), "above": tally([t for t in done if side(t) == "above"]),
            "below": tally([t for t in done if side(t) == "below"]), "untagged": sum(side(t) is None for t in done)}


# ---- paper trades (the live test) ----------------------------------------------------------------------------------

def open_trade(r: dict, s: dict, overlap: bool, market: str | None = None) -> dict:
    """A tracked trade for a ready setup: entry at the entry candle's first minute open once recorded. A market other
    than gold is stored on the trade, so its fee, size and decimals follow it."""
    short = r["side"] == "short"
    level = None
    if s.get("stop_mode") == "setup" and r.get("setup_extreme") is not None:
        b = Decimal(s["stop_buffer"])
        level = str(r["setup_extreme"] + b if short else r["setup_extreme"] - b)
    return {"key": key(r), "side": r["side"], "ret_ms": r["ret_ms"], "conf_ms": r["conf_ms"], "entry_ms": r["entry_ms"],
            "stop_pts": s["stop"], "target_pts": s["target"], "stop_level": level,
            "target_r": s["target_r"] if s.get("target_mode") == "risk" else None,
            "overlap": overlap, "status": "waiting", "entry": None} | ({"market": market} if market and market != "xau" else {})


def levels(tr: dict, p: Decimal) -> tuple[Decimal, Decimal] | None:
    """(stop, target) for a fill at p, or None when a setup stop is not beyond the entry (void, not traded)."""
    short = tr["side"] == "short"
    if tr.get("stop_level") is not None:
        stop = Decimal(tr["stop_level"])
        risk = stop - p if short else p - stop
        if risk <= 0:
            return None
    else:
        risk = Decimal(tr["stop_pts"])
        stop = p + risk if short else p - risk
    reward = risk * Decimal(tr["target_r"]) if tr.get("target_r") is not None else Decimal(tr["target_pts"])
    return stop, (p - reward if short else p + reward)


def step_trade(tr: dict, minutes: dict) -> dict:
    """Advance a tracked trade on the recorded minutes: fill at the entry minute's open, then stop / target on each
    later minute (both in one minute = the stop). Returns the updated trade."""
    tr = dict(tr)
    short = tr["side"] == "short"
    if tr["entry"] is None:
        first = minutes.get(tr["entry_ms"])
        if first is None:
            return tr
        p = first[0]
        lv = levels(tr, p)
        if lv is None:
            return tr | {"entry": str(p), "status": "void", "exit_ms": tr["entry_ms"]}
        tr |= {"entry": str(p), "stop": str(lv[0]), "target": str(lv[1]), "status": "open",
               "cursor_ms": tr["entry_ms"] - MINUTE_MS}
    stop, target, p = Decimal(tr["stop"]), Decimal(tr["target"]), Decimal(tr["entry"])
    for t in sorted(x for x in minutes if x > tr["cursor_ms"]):
        _, h, lo, _ = minutes[t]
        hit_s = h >= stop if short else lo <= stop
        hit_t = lo <= target if short else h >= target
        tr["cursor_ms"] = t
        if hit_s or hit_t:
            x = stop if hit_s else target
            gross = (p - x) if short else (x - p)
            u = units(tr.get("market"))
            fee = u["fee"] if tr.get("market") else FEE  # gold reads the module fee (the research sets it)
            net = gross - (p + x) * fee
            tr |= {"status": "loss" if hit_s else "win", "exit": str(x), "exit_ms": t,
                   "net_pts": str(round(net, u["dp"])), "net_usd": str(round(net * u["lots"], 2))}
            break
    return tr


def score(trades: list[dict], market: str | None = None) -> dict:
    """The live test's score: closed trades taken one at a time (as the backtest)."""
    u = units(market)
    done = [t for t in trades if t["status"] in ("win", "loss") and not t["overlap"]]
    pts = sum((Decimal(t["net_pts"]) for t in done), Decimal(0))
    return {"trades": len(done), "wins": sum(t["status"] == "win" for t in done), "net_pts": str(round(pts, u["dp"])),
            "net_usd": str(round(pts * u["lots"], 2)),
            "open": sum(t["status"] in ("waiting", "open") for t in trades)}


# ---- past setups (the page's "past setups on the chart") -----------------------------------------------------------

IST = timedelta(hours=5, minutes=30)


def since_days(m3, days: int) -> int:
    """Open ms of the IST midnight that starts the newest `days` IST dates holding a candle (weekends hold none, so
    "2 days" on a Monday morning reaches back to Friday)."""
    dates = sorted({(datetime.fromtimestamp(t / 1000, UTC) + IST).date() for t, _ in m3})[-days:]
    if not dates:
        return 0
    return int((datetime(dates[0].year, dates[0].month, dates[0].day, tzinfo=UTC) - IST).timestamp() * 1000)


def watch_rows(failed: list[dict], pending: dict | None, at: dict, since: int, keep) -> list[dict]:
    """The setups at the heads-up stage that are not ready: "forming" (the confirm candle is still to close) and "failed"
    (it closed without confirming), newest last, with the candle facts the chart marks them with."""
    def candle(ms):
        bar, e = at[ms]
        return {"ms": ms, "o": str(bar[0]), "h": str(bar[1]), "l": str(bar[2]), "c": str(bar[3]), "ema": str(round(e, 2))}
    rows = []
    for state, r in [("failed", x) for x in failed] + ([("forming", pending)] if pending else []):
        if r["ret_ms"] < since or not keep(r["side"]):
            continue
        row = {"state": state, "side": r["side"], "gaps": r["gaps"], "waits": r["waits"], "gap_level": str(r["gap_level"]),
               "share": str(round(r["share"] * 100)), "need": str(round(r["need"], 2)), "ret_ms": r["ret_ms"],
               "gap": candle(r["gap_ms"]), "ret": candle(r["ret_ms"])}
        rows.append(row | {"conf": candle(r["conf_ms"])} if state == "failed" else row)
    return rows


def past(minutes: dict, s: dict, days: int, market: str | None = None) -> dict:
    """Every ready setup of the last `days` IST dates with the given settings, each followed to its stop / target on
    the recorded minutes, one trade at a time as the live test (a setup whose entry comes before the open trade's exit
    is marked skipped and still followed, for reference). Candle facts per setup for the chart; a summary of the taken
    trades. Same scan as the live loop, so a past setup is what the loop would have messaged."""
    m3 = m3_candles(minutes)
    em = ema(m3)
    failed: list[dict] = []
    ready, pending, _ = scan(m3, em, s, failed=failed)
    since = since_days(m3, days)
    at = {t: (bar, em[i]) for i, (t, bar) in enumerate(m3)}
    rows, busy = [], -1
    for r in ready:
        if r["ret_ms"] < since or not side_on(s, r["side"]):
            continue
        skipped = r["entry_ms"] <= busy
        tr = step_trade(open_trade(r, s, skipped, market), minutes)
        if not skipped and tr["status"] != "void":
            busy = tr.get("exit_ms", float("inf")) if tr["status"] in ("win", "loss") else float("inf")

        def candle(ms):
            bar, e = at[ms]
            return {"ms": ms, "o": str(bar[0]), "h": str(bar[1]), "l": str(bar[2]), "c": str(bar[3]),
                    "ema": str(round(e, 2))}
        rows.append({**{k: tr.get(k) for k in ("side", "entry_ms", "entry", "stop", "target", "status", "exit",
                                                "exit_ms", "net_pts", "net_usd")},
                     "skipped": skipped, "gap_ms": r["gap_ms"], "last_gap_ms": r["last_gap_ms"], "gaps": r["gaps"],
                     "waits": r["waits"], "gap_level": str(r["gap_level"]), "share": str(round(r["share"] * 100)),
                     "need": str(round(r["need"], 2)), "margin": str(round(r["margin"], 2)),
                     "setup_extreme": str(r["setup_extreme"]), "ret_ms": r["ret_ms"], "conf_ms": r["conf_ms"],
                     "gap": candle(r["gap_ms"]), "ret": candle(r["ret_ms"]), "conf": candle(r["conf_ms"])})
    taken = [x for x in rows if not x["skipped"] and x["status"] in ("win", "loss")]

    u = units(market)

    def tally(xs):
        pts = sum((Decimal(x["net_pts"]) for x in xs), Decimal(0))
        wins = sum(x["status"] == "win" for x in xs)
        return {"trades": len(xs), "wins": wins, "losses": len(xs) - wins,
                "win_pct": str(round(Decimal(wins * 100) / len(xs), 1)) if xs else None,
                "net_pts": str(round(pts, u["dp"])), "net_usd": str(round(pts * u["lots"], 2))}
    return {"since_ms": since, "days": days, "newest_ms": m3[-1][0] if m3 else None, "setups": rows,
            "watch": watch_rows(failed, pending, at, since, lambda side: side_on(s, side)),
            "summary": {**tally(taken), "sells": tally([x for x in taken if x["side"] == "short"]),
                        "buys": tally([x for x in taken if x["side"] == "long"]),
                        "skipped": sum(x["skipped"] for x in rows),
                        "void": sum(not x["skipped"] and x["status"] == "void" for x in rows),
                        "open": sum(not x["skipped"] and x["status"] in ("waiting", "open") for x in rows),
                        "best": max((x["net_pts"] for x in taken), key=Decimal, default=None),
                        "worst": min((x["net_pts"] for x in taken), key=Decimal, default=None)}}


# ---- messages (facts, never instructions) --------------------------------------------------------------------------

def key(r: dict) -> str:
    return f"{r['side']}|{r['ret_ms']}"


def hm(ms: int) -> str:
    return (datetime.fromtimestamp(ms / 1000, UTC) + timedelta(hours=5, minutes=30)).strftime("%H:%M")


def word(side: str) -> str:
    return "SELL" if side == "short" else "BUY"


def _head(label: str, side: str) -> str:
    return side_head(label, side != "short")


def heads_text(label: str, p: dict) -> str:
    rel = "below" if p["side"] == "short" else "above"
    return (f"{_head(label, p['side'])}: EMA5 forming, not ready yet\nReturn candle {hm(p['ret_ms'])} closed {p['ret_close']:.2f} "
            f"({round(p['share'] * 100)} % {rel} EMA {p['ret_ema']:.2f})\nNext: ready if the {hm(p['ret_ms'] + STEP)} candle "
            f"closes {'≤' if p['side'] == 'short' else '≥'} {p['need']:.2f}")


def ready_text(label: str, r: dict, s: dict, overlap: bool, tag: dict | None | bool = False) -> str:
    short = r["side"] == "short"
    p = r["conf_close"]
    lv = levels(open_trade(r, s, overlap), p)
    exits = (f"SL ≈ {lv[0]:.2f}\nTarget ≈ {lv[1]:.2f}" if lv else
             f"Setup SL {open_trade(r, s, overlap)['stop_level']} is not {'above' if short else 'below'} this price "
             f"(void unless the entry opens {'below' if short else 'above'} it)")
    return (f"{_head(label, r['side'])}: EMA5 setup ready\nEntry ≈ {p:.2f} at the {hm(r['entry_ms'])} candle open\n{exits}\n"
            f"Confirm {hm(r['conf_ms'])} closed {p:.2f} ({r['margin']:.2f} {'below' if short else 'above'} the return candle)"
            + (f"\n{ema200_line(tag)}" if tag is not False else "")
            + ("\nAn EMA5 trade is still open (not counted in the live score)" if overlap else "")
            + f"\nNext: entry at the {hm(r['entry_ms'])} open, then this card reports the SL or the target")


def void_text(label: str, tr: dict) -> str:
    return (f"{_head(label, tr['side'])}: EMA5 void, no trade\nEntry {hm(tr['entry_ms'])} opened {Decimal(tr['entry']):.2f}\n"
            f"Setup SL {tr['stop_level']} is not beyond it{WAIT}")


def result_text(label: str, tr: dict, sc: dict, sp: dict | None = None) -> str:
    what = "Target" if tr["status"] == "win" else "SL"
    text = (f"{_head(label, tr['side'])}: EMA5 {what} reached at {hm(tr['exit_ms'])}\nEntry {hm(tr['entry_ms'])} @ {Decimal(tr['entry']):.2f}\n{what} "
            f"{Decimal(tr['exit']):.2f}\n{tr['net_pts']} pts after fees (${tr['net_usd']})\nLive score {sc['wins']}/{sc['trades']} wins, {sc['net_pts']} pts")
    if "ema200" in tr:
        side = (tr["ema200"] or {}).get("side")
        text += f"\n15M EMA200 at setup: {side.upper() if side else 'not tagged'}"
        if sp:
            text += "".join(f"\n{k.capitalize()} EMA200: {v['wins']}/{v['trades']} wins, {v['net_pts']} pts"
                            for k, v in ((k, sp[k]) for k in ("above", "below")) if v["trades"])
    return text + f"{WAIT}"


# ---- the trade's story (89_TRADE_STORY.md): what the Story view draws, from the rule's own scan ----------------------

def story_of(minutes: dict, s: dict, sid: str, market: str | None = None) -> dict | None:
    """The story of one EMA5 setup or near miss by its card id: ema5|<side>|<return ms> or ema5_near|<side>|<first gap
    ms>. A near miss is found by the same scan the loop's near_view runs (min_gap = near_min). None when not in the
    minutes."""
    kind, side, ms = (sid.split("|") + ["", "", ""])[:3]
    if not ms.isdigit():
        return None
    near, ms = kind == "ema5_near", int(ms)
    m3 = m3_candles(minutes)
    em = ema(m3)
    scan_s = {**s, "min_gap": s["near_min"]} if near else s
    failed: list[dict] = []
    ready, pending, _ = scan(m3, em, scan_s, failed=failed)
    match = (lambda r: r["side"] == side and r["gap_ms"] == ms) if near else (lambda r: r["side"] == side and r["ret_ms"] == ms)
    r = next((x for x in ready if match(x)), None)
    stage = "ready"
    if r is None:
        r, stage = next(((x, "failed") for x in failed if match(x)), None) or ((pending, "forming") if pending and match(pending) else (None, None))
    if r is None:  # owner 1 Dec: a gap that ended before any return candle still has its (short) story
        from bots.tradegenome_sentinel.alerts import story_phases
        return story_phases.apply(_gap_story(m3, em, s, side, ms, near)) if side in ("short", "long") else None
    return story(m3, em, minutes, s, r, stage, market, near)


def _gap_story(m3, em, s: dict, side: str, ms: int, near: bool) -> dict | None:
    """A gap chain that ended without a return candle (the card's "Ended · no return candle"): the gap candle, then the
    candle that touched EMA5 again. None when the gap candle is not in the minutes."""
    i = next((k for k, (t, _) in enumerate(m3) if t == ms), None)
    if i is None:
        return None
    short = side == "short"
    bar = m3[i][1]
    edge = Decimal(bar[2] if short else bar[1])  # the gap is the candle's low above EMA5 (sell) / high below it (buy)
    size = (edge - em[i]) if short else (em[i] - edge)
    j = next((k for k in range(i + 1, len(m3)) if (Decimal(m3[k][1][2]) <= em[k] if short else Decimal(m3[k][1][1]) >= em[k])), None)
    need = Decimal(s["min_gap"])
    tag = "g" if near else "G"
    out = {"strategy": "ema5_near" if near else "ema5", "name": "EMA5 near miss" if near else "EMA5", "side": side, "tf": "3M", "tf_ms": STEP,
           "head": f"{word_side(side)} · {'near miss from' if near else 'gap at'} the {hm(ms)} gap",
           "frame": {"from_ms": m3[max(i - 8, 0)][0], "to_ms": m3[j][0] + STEP if j is not None else m3[-1][0] + STEP},
           "lines": [], "candles": [], "boxes": [], "levels": [], "path": [], "facts": [], "now": None, "not_a_setup": near, "focus_ms": ms,
           "touches": [{"ms": ms, "price": float(edge), "label": f"{tag} {size:.2f}", "pos": "above" if short else "below",
                        "tip": f"{hm(ms)} IST: the candle's {'low' if short else 'high'} {edge:.2f} closed {size:.2f} {'above' if short else 'below'} EMA5 "
                               f"{em[i]:.2f}" + (f" — a small gap: the rule needs more than {need:.2f}" if near else "")}],
           "series": _ema_series(m3, em, max(i - 20, 0), (j if j is not None else len(m3) - 1) + 5),
           "checks": [{"ok": not near, "text": f"gap {size:.2f} {'≤' if near else '>'} the rule's {need:.2f}"}],
           "steps": []}
    if j is not None:
        out["steps"].append({"ms": m3[j][0] + STEP, "at": m3[j][0], "tf": "3M", "step": "Ended · no return candle", "price": float(em[j]),
                             "text": f"the {hm(m3[j][0])} candle touched EMA5 {em[j]:.2f} again before a return candle: the gap chain ended"})
    return out


def story(*a, **k) -> dict:
    """Doc 102: the story below, in five phases with numbered steps (alerts/story_phases.py)."""
    from bots.tradegenome_sentinel.alerts import story_phases
    return story_phases.apply(_story(*a, **k))


def _story(m3, em, minutes: dict, s: dict, r: dict, stage: str, market: str | None, near: bool, step: int = STEP, ema_name: str = "EMA5",
           tf: str = "3M", name: str | None = None, follow=None, kind: str | None = None) -> dict:
    """One EMA5 setup in the shared story shape (alerts/trend200.py story() lists the shapes). EMA buy 15M is the same
    scan on 15M / EMA 34 (alerts/emabuy.py): `step`, `ema_name`, `tf` and `follow` (its own trade with the trail) set it."""
    short, u = r["side"] == "short", units(market)
    dp = u["dp"]
    at = {t: i for i, (t, _) in enumerate(m3)}
    gap_f, near_f = Decimal(s["min_gap"]), Decimal(s.get("near_min", s["min_gap"]))  # EMA buy has no near-miss level
    p = lambda v: f"{Decimal(v):.2f}" if dp <= 2 else f"{Decimal(v):.{dp}f}"  # noqa: E731
    rel, word = ("above", "low") if short else ("below", "high")
    touches, candles, lines, checks, steps = [], [], [], [], []
    # every gap candle of the chain: G = beyond the rule's filter, g = only beyond the near-miss level
    for t, (o, h, lo, c) in m3:
        if not (r["gap_ms"] <= t <= r["last_gap_ms"]):
            continue
        e = em[at[t]]
        size = lo - e if short else e - h
        if size <= (near_f if near else gap_f):
            continue
        ok = size > gap_f
        touches.append({"ms": t, "price": float(lo if short else h), "label": f"{'G' if ok else 'g'} {size:.2f}", "pos": "below" if short else "above",
                        "tip": f"gap candle {hm(t)} IST: its {word} {p(lo if short else h)} is {size:.2f} {rel} {ema_name} {p(e)} (it does not touch the EMA) · "
                               + (f"beyond the {gap_f} filter" if ok else f"under the {gap_f} filter: only the near-miss level ({near_f}) counts it")})
    ret = m3[at[r["ret_ms"]]][1]
    candles.append({"ms": r["ret_ms"], "tf_ms": step, "kind": "return", "high": float(ret[1]), "low": float(ret[2]),
                    "label": f"Return · {round(r['share'] * 100)}% {('below' if short else 'above')} EMA",
                    "tip": f"return candle {hm(r['ret_ms'])} IST: {'red' if short else 'green'}, {round(r['share'] * 100)}% of its body "
                           f"{'below' if short else 'above'} {ema_name} {p(r['ret_ema'])} (needs {s['body_pct']}%), closed {p(r['ret_close'])}"})
    lines.append({"kind": "level", "dash": True, "points": [[r["ret_ms"], float(r["need"])], [r["ret_ms"] + 2 * step, float(r["need"])]],
                  "label": f"Ready if {'≤' if short else '≥'} {p(r['need'])}",
                  "tip": f"the next candle must CLOSE {'at or below' if short else 'at or above'} {p(r['need'])} "
                         f"(the return close {'−' if short else '+'} {s['confirm']}) for the setup to be ready"})
    cancel = r["gap_level"] + Decimal(s["cancel"]) * (1 if short else -1)
    lines.append({"kind": "level", "dash": True, "points": [[r["last_gap_ms"], float(cancel)], [r["ret_ms"] + step, float(cancel)]],
                  "label": f"Cancel {'≥' if short else '≤'} {p(cancel)}",
                  "tip": f"while waiting, a close {'at or above' if short else 'at or below'} {p(cancel)} (the last gap candle's "
                         f"{'high' if short else 'low'} {p(r['gap_level'])} {'+' if short else '−'} {s['cancel']}) would have ended the setup"})
    first = next((x for x in touches), None)
    gsize = Decimal(first["label"].split()[1]) if first else Decimal(0)
    checks.append({"ok": gsize > gap_f, "text": f"Gap: {gsize:.2f} {rel} {ema_name} at {hm(r['gap_ms'])} (the rule needs more than {gap_f})"
                   + ("" if gsize > gap_f else f" · a near miss: only the {near_f} near-miss level counts it")})
    checks.append({"ok": True, "text": f"Return: {round(r['share'] * 100)}% of the body {'below' if short else 'above'} {ema_name} (needs {s['body_pct']}%)"})
    steps.append({"ms": r["ret_ms"] + step, "at": r["ret_ms"], "tf": tf, "step": "Return candle",
                  "text": f"closed {p(r['ret_close'])}, {round(r['share'] * 100)}% {'below' if short else 'above'} {ema_name} · ready if the next close is {'≤' if short else '≥'} {p(r['need'])}"})
    title = name or (f"{ema_name} near miss" if near else ema_name)
    head = f"{word_side(r['side'])} · " + (f"near miss from the {hm(r['gap_ms'])} gap" if near else f"return candle {hm(r['ret_ms'])}")
    out = {"strategy": kind or ("ema5_near" if near else "ema5"), "name": title, "side": r["side"], "tf": tf, "tf_ms": step, "head": head,
           "not_a_setup": near, "frame": {"from_ms": r["gap_ms"] - 12 * step, "to_ms": r["ret_ms"] + 3 * step},
           "lines": lines, "touches": touches, "candles": candles, "series": [], "levels": [], "path": [], "checks": checks,
           "facts": [], "now": None, "steps": steps}
    lo_i = max(0, at[r["gap_ms"]] - 12)
    if stage != "ready":
        f = r if stage == "failed" else None
        if f:
            conf = m3[at[f["conf_ms"]]][1]
            candles.append({"ms": f["conf_ms"], "tf_ms": step, "kind": "confirm", "high": float(conf[1]), "low": float(conf[2]),
                            "label": f"No confirm · closed {p(f['conf_close'])}", "tip": f"the {hm(f['conf_ms'])} candle closed {p(f['conf_close'])}, "
                            f"not {'≤' if short else '≥'} {p(f['need'])}: no setup"})
            checks.append({"ok": False, "text": f"Confirm: the {hm(f['conf_ms'])} close {p(f['conf_close'])} is not {'≤' if short else '≥'} {p(f['need'])}"})
            steps.append({"ms": f["conf_ms"] + step, "at": f["conf_ms"], "tf": tf, "step": "Not confirmed", "text": "the setup ended here"})
        out["series"] = _ema_series(m3, em, lo_i, at[r["ret_ms"]] + 4, step, ema_name)
        return out
    conf = m3[at[r["conf_ms"]]][1]
    candles.append({"ms": r["conf_ms"], "tf_ms": step, "kind": "confirm", "high": float(conf[1]), "low": float(conf[2]),
                    "label": f"Confirm · closed {p(r['conf_close'])}", "tip": f"confirm candle {hm(r['conf_ms'])} IST closed {p(r['conf_close'])}, "
                    f"{r['margin']:.2f} {'below' if short else 'above'} the return close: {'the setup would be ready (near miss)' if near else 'setup ready'}"})
    checks.append({"ok": True, "text": f"Confirm: closed {p(r['conf_close'])} {'≤' if short else '≥'} {p(r['need'])}"})
    steps.append({"ms": r["conf_ms"] + step, "at": r["conf_ms"], "tf": tf, "step": "Would be ready (near miss)" if near else "Setup ready",
                  "text": f"confirm closed {p(r['conf_close'])} · entry at the {hm(r['entry_ms'])} open"})
    tr = follow(r) if follow else step_trade(open_trade(r, s, False, market), minutes)
    end = tr.get("exit_ms") or max(minutes)
    out["frame"]["to_ms"] = end
    out["series"] = _ema_series(m3, em, lo_i, len(m3), step, ema_name)
    out["series"][0]["points"] = [x for x in out["series"][0]["points"] if x[0] <= end + step]
    if tr.get("entry") is None:
        steps.append({"ms": r["entry_ms"], "tf": tf, "step": "Entry", "text": "the entry candle is not recorded yet"})
        return out
    entry = Decimal(tr["entry"])
    if tr["status"] == "void":
        checks.append({"ok": False, "text": f"SL: the setup {'high' if short else 'low'} {p(r['setup_extreme'])} {'+' if short else '−'} {s['stop_buffer']} is not beyond the entry {p(entry)}"})
        steps.append({"ms": r["entry_ms"], "tf": "1M", "step": "Void · no trade", "text": f"the entry opened {p(entry)}: the setup SL is not beyond it"})
        return out
    if tr["status"] == "skip":  # EMA buy 15M: the SL farther than atr_skip x ATR below the entry
        checks.append({"ok": False, "text": f"SL size: {tr['risk']} pts = {tr['ratio']} x ATR {Decimal(tr['atr']):.1f}, over {tr['atr_skip']} ATR: skipped"})
        steps.append({"ms": r["entry_ms"], "tf": "1M", "step": "Skipped · no trade", "text": f"the entry opened {p(entry)}; the SL {tr['stop']} is {tr['ratio']} ATR away"})
        return out
    stop, target = Decimal(tr["stop"]), Decimal(tr["target"])
    risk = abs(entry - stop)
    trail = "steps" in tr and tr.get("trail")  # EMA buy 15M: no fixed target; at 1R the SL goes to the entry, then trails
    span = [m3[k][1] for k in range(at[r["gap_ms"]], at[r["conf_ms"]] + 1)]
    ext_i = max(range(len(span)), key=lambda k: span[k][1]) if short else min(range(len(span)), key=lambda k: span[k][2])
    origin = {"ms": m3[at[r["gap_ms"]] + ext_i][0], "price": float(span[ext_i][1] if short else span[ext_i][2])}
    checks.append({"ok": True, "text": f"SL: the setup {'high' if short else 'low'} {p(r['setup_extreme'])} {'+' if short else '−'} {s['stop_buffer']} = {p(stop)}, "
                                       f"{risk:.2f} beyond the entry"})
    out["levels"] = [
        {"kind": "entry", "price": float(entry), "from_ms": r["entry_ms"], "to_ms": end, "label": f"Entry {p(entry)}",
         "tip": f"entry {p(entry)}: the {hm(r['entry_ms'])} candle's open, the one after the confirm"},
        {"kind": "sl", "price": float(stop), "from_ms": origin["ms"], "to_ms": end, "origin": origin, "label": f"SL {p(stop)} · setup {'high' if short else 'low'}",
         "tip": f"SL {p(stop)}: the {'highest high' if short else 'lowest low'} {p(r['setup_extreme'])} ({hm(origin['ms'])} IST) from the first gap "
                f"candle to the confirm, {'+' if short else '−'} {s['stop_buffer']}. A structure SL: beyond the setup's own extreme. It never moves"},
        {"kind": "target", "price": float(target), "from_ms": r["entry_ms"], "to_ms": end, "label": f"Target {p(target)} · 1R",
         "tip": f"target {p(target)}: the same distance as the SL ({risk:.2f}), 1 × risk. Stop and target in the same minute counts as the stop"}]
    if trail:
        out["levels"][1]["tip"] = out["levels"][1]["tip"].replace("It never moves", "It moves to the entry at 1R, then trails")
        out["levels"][2] = {"kind": "r1", "price": float(target), "from_ms": r["entry_ms"], "to_ms": end, "label": f"1R {p(target)}",
                            "tip": f"1R {p(target)}: no target here; when price reaches it the SL moves to the entry, then at every 15M close up to "
                                   f"the lowest low of the last 3 closed 15M candles (never down)"}
        cur, cur_from = stop, r["entry_ms"]
        for k, (ms, level) in enumerate(tr.get("steps") or []):
            level = Decimal(level)
            out["path"].append({"from_ms": cur_from, "to_ms": ms, "price": float(cur), "label": f"SL {p(cur)}", "tip": f"SL {p(cur)} from {hm(cur_from)} to {hm(ms)} IST"})
            steps.append({"ms": ms - 60_000, "tf": "1M", "step": "+1R reached" if k == 0 else "Trail · SL raised",
                          "text": f"SL to the entry {p(level)} (no loss now)" if k == 0 else f"the lowest low of the last 3 closed 15M candles: SL now {p(level)}",
                          "sl": float(level)})
            cur, cur_from = level, ms
        out["path"].append({"from_ms": cur_from, "to_ms": end, "price": float(cur), "label": f"SL now {p(cur)}" if tr["status"] == "open" else f"SL {p(cur)}",
                            "tip": f"SL {p(cur)} from {hm(cur_from)} IST" + (" to now" if tr["status"] == "open" else "")})
        stop = cur
    steps.append({"ms": r["entry_ms"], "tf": "1M", "step": "In the trade" if not near else "Would be in the trade",
                  "text": f"{'sell' if short else 'buy'} at the open {p(entry)} · SL {p(Decimal(tr['stop']))} · "
                          + (f"no target: 1R {p(target)} moves the SL to the entry, then it trails" if trail else f"target {p(target)}")})
    steps.sort(key=lambda x: x.get("at") or x["ms"])
    keys = sorted(t for t in minutes if t >= r["entry_ms"] and t <= end)
    fav = [((Decimal(minutes[t][1]) - entry) if not short else (entry - Decimal(minutes[t][2]))) for t in keys]
    adv = [((Decimal(minutes[t][2]) - entry) if not short else (entry - Decimal(minutes[t][1]))) for t in keys]
    best, worst = (max(fav) / risk if fav else 0), (min(adv) / risk if adv else 0)
    held = (end - r["entry_ms"]) // 60_000
    out["facts"] = [{"name": "Best" if tr["status"] != "open" else "Best so far", "value": f"{best:+.2f}R"}, {"name": "Worst", "value": f"{worst:+.2f}R"},
                    {"name": "Time in the trade", "value": f"{held // 60} h {held % 60:02d} min"},
                    {"name": "Risk", "value": f"{risk:.2f} pts"}]
    if tr["status"] in ("win", "loss"):
        net = Decimal(tr["net_pts"])
        how = tr.get("exit_kind") or ("target" if tr["status"] == "win" else "stop")  # EMA5 trades carry no exit_kind
        steps.append({"ms": tr["exit_ms"], "tf": "1M", "step": {"target": "Target reached", "trail": "Trailing SL reached", "entry": "SL at entry reached"}.get(how, "SL reached"),
                      "text": f"{p(tr['exit'])} · {net / risk:+.2f}R, {tr['net_pts']} pts after fees" + (" · recorded only, not a trade" if near else "")})
        out["levels"].append({"kind": "exit", "price": float(tr["exit"]), "from_ms": tr["exit_ms"], "to_ms": tr["exit_ms"] + 10 * 60_000,
                              "label": f"Exit {p(tr['exit'])}", "tip": f"exit {p(tr['exit'])} at {hm(tr['exit_ms'])} IST: {net / risk:+.2f}R"})
    else:
        last = Decimal(minutes[max(minutes)][3])
        rr = ((last - entry) if not short else (entry - last)) / risk
        out["now"] = {"ms": max(minutes), "price": float(last), "r": round(float(rr), 2), "best_r": round(float(best), 2), "sl": float(stop)}
        steps.append({"ms": max(minutes), "tf": "1M", "step": "Now", "text": f"{p(last)} · {rr:+.2f}R open · SL {p(stop)}" + ("" if trail else f" · target {p(target)}")})
    return out


def _ema_series(m3, em, a: int, b: int, step: int = STEP, name: str = "EMA5") -> list[dict]:
    tf = "3M" if step == STEP else f"{step // 60_000}M"
    return [{"name": name, "points": [[m3[k][0] + step, round(float(em[k]), 4)] for k in range(a, min(b, len(m3)))],
             "tip": f"{tf} {name}: gaps are counted from it, and the return candle closes back through it"}]


def word_side(side: str) -> str:
    return "SELL" if side == "short" else "BUY"
