"""The live strategies' current setups for the decision coach (82_DECISION_COACH_C1_PLAN.md §3). Read-only and pure:
the caller passes each engine's alert-loop state and candles; nothing here changes a strategy.

One shape for every strategy (Setup): its stage, side, levels, the strategy's own steps, and, while forming, the exact
condition that would make it ready. The sources are the ones its Telegram messages come from:
  ready / open   the alert loop's tracked trades (alerts/__main__.py pass_*: what Telegram announced, with its levels)
  forming        the engine's own scan() on the same candles (EMA5, EMA buy: "ready if the next close ≤ X"), and FVG
                 after CHoCH's own "waiting" row (a CHoCH with no FVG yet)
So the coach can never show a different setup or level than the strategy's alerts did.
"""
from __future__ import annotations

from dataclasses import asdict, dataclass, field
from decimal import Decimal

from bots.tradegenome_sentinel.alerts import ema5, emabuy

M3, M15, MIN = 180_000, 900_000, 60_000
ENGINE_NAME = {"ema5": "EMA5", "emabuy": "EMA buy 15M", "trend200": "EMA200 trendline F1", "ngfvg": "FVG after CHoCH"}
STALE_READY_MS = 10 * MIN  # a "waiting" trade older than this past its entry time is not shown (the loop moved on)


@dataclass
class Setup:
    engine: str
    market: str
    key: str
    side: str  # long | short
    stage: str  # forming | ready | open
    at_ms: int  # when this stage began (the candle that made it)
    entry: str | None = None
    entry_kind: str = "next open"  # next open | limit | filled
    stop: str | None = None
    target: str | None = None  # None: no fixed target (trail)
    plan: dict = field(default_factory=lambda: {"kind": "full", "style": None})  # the tested exit plan
    steps: list[dict] = field(default_factory=list)  # [{name, done, text}]
    ready_if: str | None = None
    note: str | None = None
    overlap: bool = False  # another trade of this strategy is open (not in its live score)
    extra: dict = field(default_factory=dict)

    def to_json(self) -> dict:
        return asdict(self) | {"name": ENGINE_NAME.get(self.engine, self.engine)} | chip(self)


# ---- doc 102 (owner 1 Dec 2026): the Trading view's chip — the setup's phase, one plain NOW sentence, its story -----
STORY_ENGINES = ("ngfvg", "ema5", "emabuy", "trend200")  # engines whose story follows doc 102 (stages 1 and 3)
PHASE = {"forming": "forming", "ready": "pending", "open": "entered"}


def chip(x: "Setup") -> dict:
    side = "BUY" if x.side == "long" else "SELL"
    phase = PHASE.get(x.stage, x.stage)
    if x.engine == "ngfvg" and x.stage == "forming":
        phase = "setup"  # the CHoCH is in; the gap (FVG) is still to come
        now = f"Setup: the direction turned {'up' if x.side == 'long' else 'down'}. Waiting for a gap to place the order."
    elif phase == "pending" and x.entry_kind == "limit":
        now = f"ACTION: place a {side} LIMIT at {x.entry} · SL {x.stop} · target {x.target}. Not in the trade until it fills."
    elif phase == "pending":
        now = f"Ready: {side} at the {x.entry_kind}{f' ({x.entry})' if x.entry else ''} · SL {x.stop}" + (f" · target {x.target}" if x.target else "")
    elif phase == "entered":
        now = f"In the trade at {x.entry}. SL {x.stop}" + (f", target {x.target}." if x.target else ".")
    else:
        now = f"Watching: {x.ready_if}." if x.ready_if else "Watching."
    return {"phase": phase, "now": now, "story": f"{x.engine}|{x.key}" if x.engine in STORY_ENGINES else None}


def _s(v) -> str | None:
    return None if v is None else str(v)


def hm(ms: int) -> str:
    m = (ms // MIN + 330) % 1440
    return f"{m // 60:02d}:{m % 60:02d}"


# ---- EMA5 (3M; sells only on rule 0.6, buys mirrored) ---------------------------------------------------------------

def ema5_setups(state: dict, m3, s: dict, market: str, now_ms: int) -> list[Setup]:
    """state: the alert loop's state["ema5"]; m3: ema5.m3_candles(minutes); s: the market's EMA5 settings."""
    out: list[Setup] = []
    em = ema5.ema(m3)
    ready, pending, _ = ema5.scan(m3, em, s)
    conf = {ema5.key(r): r for r in ready}
    plan = {"kind": "full", "style": None}  # EMA5 exits at its target (1R on rule 0.6), no trail
    for tr in state.get("trades") or []:
        st = tr.get("status")
        short = tr["side"] == "short"
        if st == "waiting":
            if now_ms - tr["entry_ms"] > STALE_READY_MS:
                continue
            r = conf.get(tr["key"])
            p = r["conf_close"] if r else None
            lv = ema5.levels(tr, p) if p is not None else None
            out.append(Setup("ema5", market, tr["key"], tr["side"], "ready", tr["conf_ms"] + M3, _s(p), "next open",
                             _s(lv[0]) if lv else _s(tr.get("stop_level")), _s(lv[1]) if lv else None, plan,
                             _steps_ema5(tr, r, True), note=None if lv else "the setup stop is not beyond the entry: void unless the entry opens past it",
                             overlap=bool(tr.get("overlap")), extra={"entry_ms": tr["entry_ms"]}))
        elif st == "open":
            out.append(Setup("ema5", market, tr["key"], tr["side"], "open", tr["entry_ms"], tr.get("entry"), "filled",
                             tr.get("stop"), tr.get("target"), plan, _steps_ema5(tr, conf.get(tr["key"]), True),
                             overlap=bool(tr.get("overlap")), extra={"entry_ms": tr["entry_ms"]}))
    if pending and ema5.side_on(s, pending["side"]) and m3 and pending["ret_ms"] == m3[-1][0] and now_ms < pending["ret_ms"] + 2 * M3:
        short = pending["side"] == "short"
        at = {t: i for i, (t, _) in enumerate(m3)}
        span = [m3[i][1] for i in range(at.get(pending["gap_ms"], 0), len(m3))]
        ext = max(b[1] for b in span) if short else min(b[2] for b in span)
        buf = Decimal(s.get("stop_buffer", "0")) if s.get("stop_mode") == "setup" else None
        stop_est = (ext + buf if short else ext - buf) if buf is not None else None
        out.append(Setup("ema5", market, ema5.key(pending), pending["side"], "forming", pending["ret_ms"] + M3, None, "next open",
                         _s(stop_est), None, plan, [
                             {"name": "gap", "done": True, "text": f"gap {hm(pending['gap_ms'])}" + (f"–{hm(pending['last_gap_ms'])}" if pending['gaps'] > 1 else "")},
                             {"name": "return", "done": True, "text": f"return {hm(pending['ret_ms'])} closed {pending['ret_close']} ({round(pending['share'] * 100)} % past EMA)"},
                             {"name": "confirm", "done": False, "text": f"the {hm(pending['ret_ms'] + M3)} candle must close {'≤' if short else '≥'} {round(pending['need'], 2)}"}],
                         ready_if=f"the {hm(pending['ret_ms'] + M3)} candle closes {'≤' if short else '≥'} {round(pending['need'], 2)}",
                         note="stop so far: the setup's extreme + buffer; final at the confirm close"))
    return out


def _steps_ema5(tr: dict, r: dict | None, confirmed: bool) -> list[dict]:
    steps = [{"name": "gap", "done": True, "text": f"gap {hm(r['gap_ms'])}" if r else "gap"},
             {"name": "return", "done": True, "text": f"return {hm(tr['ret_ms'])}"},
             {"name": "confirm", "done": confirmed, "text": f"confirm {hm(tr['conf_ms'])}" + (f" closed {r['conf_close']}" if r else "")}]
    return steps


# ---- EMA buy 15M (buys only; trail after 1R) -----------------------------------------------------------------------

def emabuy_setups(state: dict, bars, s: dict, market: str, now_ms: int) -> list[Setup]:
    """state: state["emabuy"]; bars: emabuy.candles(minutes); s: the market's EMA buy settings."""
    out: list[Setup] = []
    em = emabuy.ema(bars)
    ready, pending, _ = emabuy.scan(bars, em, s)
    conf = {emabuy.key(r): r for r in ready}
    plan = {"kind": "trail", "style": "rule"}
    for tr in state.get("trades") or []:
        st = tr.get("status")
        r = conf.get(tr["key"])
        steps = [{"name": "gap", "done": True, "text": f"gap below EMA34 {hm(r['gap_ms'])}" if r else "gap below EMA34"},
                 {"name": "return", "done": True, "text": f"return {hm(tr['ret_ms'])}"},
                 {"name": "confirm", "done": True, "text": f"confirm {hm(tr['conf_ms'])}"}]
        if st == "waiting":
            if now_ms - tr["entry_ms"] > STALE_READY_MS:
                continue
            p = r["conf_close"] if r else None
            out.append(Setup("emabuy", market, tr["key"], "long", "ready", tr["conf_ms"] + M15, _s(p), "next open",
                             tr.get("stop_level"), None, plan, steps, note=f"skipped if the stop is more than {tr.get('atr_skip')} × ATR below the entry",
                             overlap=bool(tr.get("overlap")), extra={"entry_ms": tr["entry_ms"], "atr": tr.get("atr")}))
        elif st == "open":
            out.append(Setup("emabuy", market, tr["key"], "long", "open", tr["entry_ms"], tr.get("entry"), "filled",
                             tr.get("trail_stop") or tr.get("stop"), None, plan, steps,
                             note="1R reached: stop at entry, trailing" if tr.get("armed_ms") else "trail starts at 1R",
                             overlap=bool(tr.get("overlap")), extra={"entry_ms": tr["entry_ms"], "first_stop": tr.get("stop"), "one_r": tr.get("target")}))
    if pending and bars and pending["ret_ms"] == bars[-1][0] and now_ms < pending["ret_ms"] + 2 * M15:
        out.append(Setup("emabuy", market, emabuy.key(pending), "long", "forming", pending["ret_ms"] + M15, None, "next open",
                         None, None, plan, [
                             {"name": "gap", "done": True, "text": f"gap below EMA34 {hm(pending['gap_ms'])}"},
                             {"name": "return", "done": True, "text": f"return {hm(pending['ret_ms'])} closed {pending['ret_close']}"},
                             {"name": "confirm", "done": False, "text": f"the {hm(pending['ret_ms'] + M15)} candle must close ≥ {round(pending['need'], 2)}"}],
                         ready_if=f"the {hm(pending['ret_ms'] + M15)} candle closes ≥ {round(pending['need'], 2)}"))
    return out


# ---- EMA200 trendline F1 (gold; step management, no target) ---------------------------------------------------------

def trend200_setups(state: dict, market: str, now_ms: int) -> list[Setup]:
    """state: state["trend200"]. Its ready moment is one minute (the next 1M open after the break), so the coach shows
    its open trades; the ready message itself stays Telegram's."""
    out = []
    for tr in state.get("trades") or []:
        if tr.get("status") != "open":
            continue
        out.append(Setup("trend200", market, tr["key"], tr["side"], "open", tr["entry_ms"], _s(tr.get("entry")), "filled",
                         _s(tr.get("trail_stop") or tr.get("stop")), None, {"kind": "trail", "style": "rule"},
                         [{"name": "line", "done": True, "text": f"flat line {tr.get('level')}"},
                          {"name": "break", "done": True, "text": f"15M close beyond it {hm(tr['conf_ms'])}"},
                          {"name": "strength", "done": True, "text": f"{tr.get('strength')} ATR from EMA20"}],
                         note=f"best so far {tr.get('best_r')}R; steps lock profit" if tr.get("best_r") is not None else None,
                         extra={"entry_ms": tr["entry_ms"], "first_stop": _s(tr.get("stop"))}))
    return out


# ---- FVG after CHoCH (natural gas, crude; a limit at the FVG middle, 1R) --------------------------------------------

def ngfvg_setups(state: dict, market: str, now_ms: int) -> list[Setup]:
    """state: state["ngfvg"]; its rows ("last") carry the stage the engine computed (waiting / setup / open / ...)."""
    out = []
    for x in state.get("last") or []:
        side = "long" if x.get("s") == 1 else "short"
        stage = x.get("stage")
        close_ms = x.get("close_ms") or 0
        steps = [{"name": "choch", "done": True, "text": f"15M CHoCH {hm(x['at'])} broke {x.get('broke')}"}]
        if stage == "waiting" and now_ms < close_ms:
            out.append(Setup("ngfvg", market, x["key"], side, "forming", x["at"], None, "limit", None, None,
                             {"kind": "full", "style": None}, steps + [{"name": "fvg", "done": False, "text": "the first clean 3M FVG in its direction"}],
                             ready_if="the first clean 3M FVG in the CHoCH's direction forms"))
        elif stage == "setup" and now_ms < close_ms:
            window = "" if x.get("all_day") else f" · fills count from {hm(x['open_ms'])} to {hm(close_ms)} IST"
            out.append(Setup("ngfvg", market, x["key"], side, "ready", x.get("ready") or x["at"], _s(x.get("entry")), "limit",
                             _s(x.get("stop")), _s(x.get("target")), {"kind": "full", "style": None},
                             steps + [{"name": "fvg", "done": True, "text": f"3M FVG {x.get('low')}–{x.get('high')} ({x.get('gap')} ticks)"},
                                      {"name": "touch", "done": False, "text": "limit at the FVG middle, filled when price trades through it"}],
                             note=f"cancel at {hm(close_ms)} IST if not filled{window}", extra={"open_ms": x.get("open_ms"), "close_ms": close_ms}))
        elif stage == "open":
            out.append(Setup("ngfvg", market, x["key"], side, "open", x.get("fill_ms") or x.get("ready") or x["at"], _s(x.get("entry")), "filled",
                             _s(x.get("stop")), _s(x.get("target")), {"kind": "full", "style": None},
                             steps + [{"name": "fvg", "done": True, "text": f"3M FVG {x.get('low')}–{x.get('high')}"},
                                      {"name": "touch", "done": True, "text": "filled"}]))
    return out


ORDER = {"open": 0, "ready": 1, "forming": 2}


def current(states: dict, market: str, now_ms: int, *, m3=None, bars15=None, settings: dict | None = None) -> list[Setup]:
    """Every strategy's current setups on one market, open first, then ready, then forming, newest first within each.
    states: the market's alert-loop state; m3 / bars15: EMA5's 3M and EMA buy's 15M candles; settings: the market's
    alert settings (each engine under its own key). An engine without state on this market adds nothing."""
    settings = settings or {}
    out: list[Setup] = []
    if "ema5" in states and m3 is not None and "ema5" in settings:
        out += ema5_setups(states["ema5"], m3, settings["ema5"], market, now_ms)
    if "emabuy" in states and bars15 is not None and "emabuy" in settings:
        out += emabuy_setups(states["emabuy"], bars15, settings["emabuy"], market, now_ms)
    if "trend200" in states:
        out += trend200_setups(states["trend200"], market, now_ms)
    if "ngfvg" in states:
        out += ngfvg_setups(states["ngfvg"], market, now_ms)
    return sorted(out, key=lambda x: (ORDER[x.stage], -x.at_ms))
