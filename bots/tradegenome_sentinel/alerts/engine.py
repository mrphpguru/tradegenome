"""Alert rules (34_ALERTS.md). Pure functions: the loop (alerts/__main__.py) feeds them candles and tracker records.

  price   fires when a candle reaches the level in the alert's direction (high >= level above / low <= level below)
  zone    fires when a candle trades inside [bottom, top] after price was outside it
  setup   fires for each new Stage A setup the forward tracker recorded on a switched-on timeframe, when it passes
          the page's chain rule (the exact setups the page shows: research/stagea_forward.mjs)
  trade   the trader's open journal trades: near / at the recorded stop and target, open P&L at a chosen loss / gain;
          each event once per trade and level (a changed stop or target is a new level)

Firing may use the forming 1M candle (price alerts are about price); re-arming a repeating alert uses completed
candles only, and each completed candle is processed once (a per-alert cursor), so nothing fires twice for one move.
Messages state facts ("reached", "setup passed"), never instructions; nothing here places an order.
"""
from __future__ import annotations

from dataclasses import dataclass
from datetime import UTC, datetime, timedelta
from decimal import ROUND_DOWN, Decimal

IST = timedelta(hours=5, minutes=30)
LATE_SETUP = timedelta(minutes=15)  # a setup first seen later than this after its close is recorded, not pushed


@dataclass(frozen=True)
class Candle:
    open_ms: int
    high: Decimal
    low: Decimal
    close: Decimal
    complete: bool


def ist(ms: int) -> str:
    return (datetime.fromtimestamp(ms / 1000, UTC) + IST).strftime("%H:%M")


def candles_from(payload: dict | None, now_ms: int) -> list[Candle]:
    out = []
    for r in (payload or {}).get("data") or []:
        try:
            t = int(r["time"])
            out.append(Candle(t, Decimal(str(r["high"])), Decimal(str(r["low"])), Decimal(str(r["close"])),
                              t + 60_000 <= now_ms))
        except (KeyError, TypeError, ValueError, ArithmeticError):
            continue
    return sorted({c.open_ms: c for c in out}.values(), key=lambda c: c.open_ms)


def _hit(a: dict, c: Candle) -> bool:
    if a["kind"] == "price":
        lv = Decimal(a["level"])
        return c.high >= lv if a["direction"] == "above" else c.low <= lv
    z = a["zone"]
    return c.low <= Decimal(z["top"]) and c.high >= Decimal(z["bottom"])


def _rearm(a: dict, c: Candle) -> bool:
    """A completed candle that leaves the condition: back below an 'above' level (close), fully outside a zone."""
    if a["kind"] == "price":
        lv = Decimal(a["level"])
        return c.close < lv if a["direction"] == "above" else c.close > lv
    z = a["zone"]
    return c.high < Decimal(z["bottom"]) or c.low > Decimal(z["top"])


def initial_armed(a: dict) -> bool:
    """Price alerts start armed (the direction comes from the price at creation). A zone alert created while price
    is inside the zone waits until price has left it."""
    if a["kind"] != "zone" or a.get("price_at_create") is None:
        return True
    p, z = Decimal(a["price_at_create"]), a["zone"]
    return not (Decimal(z["bottom"]) <= p <= Decimal(z["top"]))


def step(a: dict, st: dict | None, candles: list[Candle]) -> tuple[Candle | None, dict]:
    """One pass for one alert. `st` = {"armed": bool, "cursor_ms": last completed candle processed} (None: new).
    Returns (the candle it fired on or None, the new state). Only candles opening at or after the alert's creation
    minute count."""
    created = int(datetime.fromisoformat(a["created_utc"]).timestamp() * 1000) // 60_000 * 60_000
    st = dict(st or {"armed": initial_armed(a), "cursor_ms": created - 60_000})
    for c in candles:
        if c.open_ms < created or (c.complete and c.open_ms <= st["cursor_ms"]):
            continue
        if st["armed"] and _hit(a, c):
            st["armed"] = False
            if c.complete:
                st["cursor_ms"] = c.open_ms
            return c, st
        if c.complete:
            if not st["armed"] and _rearm(a, c):
                st["armed"] = True
            st["cursor_ms"] = c.open_ms
    return None, st


def page_pass(rec: dict) -> bool:
    """The tracker records setups that pass either chain rule; the alert is for the page's rule (its chain version).
    Records from before both rules were recorded were written only when they passed."""
    passes = rec.get("passes")
    return True if not passes else bool(passes.get((rec.get("versions") or {}).get("chain")))


def is_late(rec: dict) -> bool:
    try:
        seen = datetime.fromisoformat(rec["first_seen_utc"].replace("Z", "+00:00"))
        close = datetime.fromisoformat(rec["close_utc"].replace("Z", "+00:00"))
    except (KeyError, ValueError):
        return False
    return seen - close > LATE_SETUP


# ---- messages -----------------------------------------------------------------------------------------------------

def _p(v, dp: int) -> str:
    return f"{Decimal(str(v)):.{dp}f}"


def zone_name(z: dict, dp: int) -> str:
    return f"{z.get('tf', '')} {str(z.get('kind', 'zone')).upper()} {_p(z['bottom'], dp)}–{_p(z['top'], dp)}".strip()


def price_text(label: str, a: dict, c: Candle, dp: int) -> str:
    up = a["direction"] == "above"
    seen = c.high if up else c.low
    return f"{label} reached {_p(a['level'], dp)} {'↑' if up else '↓'} ({'high' if up else 'low'} {_p(seen, dp)}) · {ist(c.open_ms)} IST"


def zone_text(label: str, a: dict, c: Candle, dp: int) -> str:
    return f"{label} entered {zone_name(a['zone'], dp)} (price {_p(c.close, dp)}) · {ist(c.open_ms)} IST"


def side_head(label: str, buy: bool, words: tuple[str, str] = ("BUY", "SELL")) -> str:
    """Every trade message opens with the direction, the first thing a trader needs (owner 2026-11-05)."""
    return f"{'\U0001F7E2' if buy else '\U0001F534'} {words[0] if buy else words[1]} {label}"


NOT_A_SETUP = "\u26AA NOT A SETUP"


def setup_text(label: str, rec: dict, dp: int) -> str:
    z = rec.get("zone") or {}
    close_ms = int(datetime.fromisoformat(rec["close_utc"].replace("Z", "+00:00")).timestamp() * 1000)
    # SBR (formerly Stage A) is an untested strategy until its verdict (doc 74 phase 0): the alert says so first
    return (f"🧪 SBR (experiment, untested)\n{side_head(label, rec.get('side') == 'long')}: {rec.get('tf')} setup\n"
            f"Entry {_p(rec['entry'], dp)}\nSL {_p(rec['stop'], dp)}\nTarget not set by this rule\n"
            f"Valid rejection at {str(z.get('kind', '')).upper()} {_p(z['bottom'], dp)}–{_p(z['top'], dp)}\n"
            f"{ist(close_ms)} IST")


# ---- the trader's open journal trades -----------------------------------------------------------------------------

ENTRY_KINDS = ("entry", "scale_in")
TRADE_EVENTS = ("near_stop", "stop", "near_target", "target", "pnl_loss", "pnl_gain")


@dataclass(frozen=True)
class Position:
    id: int
    long: bool
    qty: Decimal  # still open
    entry: Decimal  # quantity-weighted average of the entry / scale-in fills
    stop: Decimal | None
    target: Decimal | None
    opened_ms: int
    currency: str

    def pnl(self, price: Decimal) -> Decimal:
        """Open P&L at a price, before fees: quantity × the move (CoinDCX USDT futures; matches the journal)."""
        return (price - self.entry) * self.qty if self.long else (self.entry - price) * self.qty


def position(t: dict) -> Position | None:
    """An open journal trade (viewer/journal.py) as a position, or None when nothing is left open."""
    try:
        ins = [(Decimal(x["quantity"]), Decimal(x["price"])) for x in t["legs"] if x["kind"] in ENTRY_KINDS]
        out = sum((Decimal(x["quantity"]) for x in t["legs"] if x["kind"] not in ENTRY_KINDS), Decimal(0))
        q_in = sum((q for q, _ in ins), Decimal(0))
        if q_in <= 0 or q_in - out <= 0 or not t.get("opened_ms"):
            return None
        return Position(int(t["id"]), t["direction"] == "long", q_in - out, sum((q * p for q, p in ins), Decimal(0)) / q_in,
                        Decimal(t["stop"]) if t.get("stop") else None, Decimal(t["target"]) if t.get("target") else None,
                        int(t["opened_ms"]), t.get("currency") or "USDT")
    except (KeyError, TypeError, ValueError, ArithmeticError):
        return None


def _key(pos: Position, event: str, level) -> str:
    return f"{pos.id}|{event}|{level}"


def trade_events(pos: Position, candles: list[Candle], s: dict, sent: set[str]) -> list[dict]:
    """The new events for one open trade, in time order: [{"key", "event", "candle", "level", "price"}]. Only candles
    after the opening minute count (the opening minute holds prices from before the fill). Each key fires once: an
    event at a level reached on the same candle as its "near" one sends only the reached one. `sent` is updated."""
    near = Decimal(s.get("near") or "0")
    loss = Decimal(s["pnl_loss"]) if s.get("pnl_loss") else None
    gain = Decimal(s["pnl_gain"]) if s.get("pnl_gain") else None
    start = (pos.opened_ms // 60_000 + 1) * 60_000
    out = []

    def emit(event, level, c, price, also=None):
        k = _key(pos, event, level)
        if k in sent:
            return
        sent.add(k)
        if also:
            sent.add(_key(pos, also, level))
        out.append({"key": k, "event": event, "candle": c, "level": level, "price": price})

    for c in candles:
        if c.open_ms < start:
            continue
        worst, best = (c.low, c.high) if pos.long else (c.high, c.low)
        if pos.stop is not None:
            sign = 1 if pos.long else -1  # long: the stop is below; short: above
            if sign * (worst - pos.stop) <= 0:
                emit("stop", pos.stop, c, worst, also="near_stop")
            elif near > 0 and sign * (worst - pos.stop) <= near:
                emit("near_stop", pos.stop, c, worst)
        if pos.target is not None:
            sign = 1 if pos.long else -1  # long: the target is above; short: below
            if sign * (best - pos.target) >= 0:
                emit("target", pos.target, c, best, also="near_target")
            elif near > 0 and sign * (pos.target - best) <= near:
                emit("near_target", pos.target, c, best)
        if loss is not None and pos.pnl(worst) <= -loss:
            emit("pnl_loss", loss, c, worst)
        if gain is not None and pos.pnl(best) >= gain:
            emit("pnl_gain", gain, c, best)
    return out


def money(v: Decimal) -> str:
    """Signed, 2 decimals, truncated (never rounded), e.g. +1.45 / −0.30."""
    q = abs(v).quantize(Decimal("0.01"), rounding=ROUND_DOWN)
    return f"{'−' if v < 0 and q > 0 else '+'}{q}"


def trade_text(label: str, pos: Position, ev: dict, dp: int) -> str:
    # LONG and SHORT here, not BUY and SELL: this reports a trade already open and must not read as an instruction
    head = f"{side_head(label, pos.long, ('LONG', 'SHORT'))} #{pos.id}"
    c, price, lv, e = ev["candle"], ev["price"], ev["level"], ev["event"]
    pnl = f"Open P&L {money(pos.pnl(price))} {pos.currency}"
    hl = "high" if price == c.high else "low"
    if e in ("near_stop", "near_target"):
        what = "SL" if e == "near_stop" else "target"
        body = f"near your {what}\nPrice {_p(price, dp)} is {_p(abs(price - lv), dp)} from {what} {_p(lv, dp)}\n{pnl}"
    elif e in ("stop", "target"):
        what = "SL" if e == "stop" else "Target"
        body = f"{what} reached\n{what} {_p(lv, dp)} (candle {hl} {_p(price, dp)})\n{pnl}"
    else:
        sign = "−" if e == "pnl_loss" else "+"
        body = f"{'loss' if e == 'pnl_loss' else 'gain'} alert reached\n{pnl}, your alert {sign}{lv}\nPrice {_p(price, dp)}"
    return f"{head}: {body}\n{ist(c.open_ms)} IST"


def watch_row(pos: Position, last: Decimal | None, dp: int) -> dict:
    """What the page lists for a watched trade."""
    return {"id": pos.id, "side": "long" if pos.long else "short", "qty": format(pos.qty.normalize(), "f"),
            "entry": _p(pos.entry, dp), "stop": None if pos.stop is None else _p(pos.stop, dp),
            "target": None if pos.target is None else _p(pos.target, dp), "currency": pos.currency,
            "last": None if last is None else _p(last, dp), "open_pnl": None if last is None else money(pos.pnl(last))}


# ---- key levels: price nearing an untouched level, before anything happens there --------------------------------
# Owner 2026-10-24: "just want to get alert ... before event occure ... keep simple". One alert per level, nothing for
# taken / swept / run: the previous day's high / low, equal highs / lows (EQ pools) and 4H levels (1H levels left out:
# too many). The levels are the live chart's own facts (facts/liquidity.py), untouched = no event yet.

def key_levels(facts: list[dict], asof_ms: int) -> list[dict]:
    """The key liquidity levels still untouched at `asof_ms`, from the viewer's fact rows (confirmed_at_ms, events[at_ms])."""
    out = []
    for f in facts:
        k, tf = f.get("kind"), f.get("tf")
        if not (k in ("liq.pdh", "liq.pdl", "liq.pool") or (k == "liq.level" and tf == "4H")):
            continue
        if f.get("confirmed_at_ms", asof_ms + 1) > asof_ms or any(e["at_ms"] <= asof_ms for e in f.get("events") or []):
            continue
        out.append({"id": f["id"], "kind": k, "tf": tf, "side": f["side"], "price": str(f["price"]),
                    "confirmed_at_ms": f["confirmed_at_ms"]})
    return out


def level_name(lv: dict) -> str:
    k = lv["kind"]
    if k in ("liq.pdh", "liq.pdl"):
        return "1D " + k[-3:].upper()
    if k == "liq.pool":
        return f"{lv['tf']} EQ {'highs' if lv['side'] == 'buy_side' else 'lows'}"
    return f"{lv['tf']} level"


def level_near(lv: dict, c: Candle, near: Decimal) -> Decimal | None:
    """The candle's price within `near` of the level without trading beyond it (beyond = taken: no longer "before"),
    or None. Buy-side levels sit above price (the high comes up to them), sell-side below (the low comes down)."""
    p = Decimal(lv["price"])
    if lv["side"] == "buy_side":
        return c.high if p - near <= c.high < p else None
    return c.low if p < c.low <= p + near else None


def level_text(label: str, same: list[dict], price: Decimal, c: Candle, dp: int) -> str:
    """`same`: the untouched levels at one price and side (one alert names them all)."""
    lv = same[0]
    p = Decimal(lv["price"])
    where = "below" if lv["side"] == "buy_side" else "above"
    names = " + ".join(dict.fromkeys(level_name(x) for x in same))
    return (f"{label} {_p(price, dp)} is {_p(abs(p - price), dp)} {where} {names} {_p(p, dp)} · untouched · "
            f"{ist(c.open_ms)} IST")
