"""zsu-0.2 — zone rejection setup assessment (doc 30 Stage 4, stabilisation). EXPERIMENTAL: not an approved strategy.
zsu-0.1 is superseded: it let a FULLY_MITIGATED zone produce new ACTIONABLE setups (doc 30 §8, stabilisation).
Read-only, Read-only, display and research only; never an order.

The integration contract. Each layer keeps its own version and is named in every assessment; nothing is merged:

  zone        zone-0.1 (facts/zones01.py) — the zone, its lifecycle and known_at (5M / 15M / 30M / 1H)
  trigger     rej-0.1 (facts/zones01_reject.py) — the P28 confirming 3M candle closing at C
  bias        regime-0.3 4H / 1H / 15M labels (observer_mtf) — the viewer's alignment rule (viewer/static/mtf.js)
  ATR         regime-0.3 rows' `atr` (state/indicators.atr_through, Wilder 14): ATR(5M) / ATR(15M) through the last
              completed bar with closes_at <= C (O-11)
  target      lq-0.5 liquidity facts (facts/liquidity.py) — P23 nearest active trade-side 1H/4H level or pool, or
              PDH / PDL, beyond the entry reference
  risk        RiskPolicy xau-lq01-1, fee coindcx-fee-1 (confirmed), spread unknown, slippage row 0.25 per fill
              (engine/risk.risk_view) — price points and R only, never currency

One assessment per rejection, at C (rule numbers are the source rules; "new" marks the one mapping this layer adds):

  side        bull zone → long, bear zone → short
  entry_ref   the confirming 3M close (P24)
  stop        long: zone bottom − buffer, short: zone top + buffer; buffer = max(0.10 × ATR(5M), 0.20) (P30, with the
              protected extreme PX taken as the zone's far edge — new)
  target      P23 (above)
  checks      min room 10.00, gross RR >= 1.5, stop >= 0.25 × ATR(15M) (RiskPolicy xau-lq01-1)
  bias        aligned against the trade (aligned_bearish / context_down_intraday_pausing for a long, mirrored for a
              short) → HTF.AGAINST; insufficient regime data → HTF.UNKNOWN (both reported, both block ACTIONABLE)
  zone        a zone FULLY_MITIGATED at C (its events with at <= C) → ZONE.FULLY_MITIGATED (zsu-0.2): it stays
              visible with its rejections for context, but never gives a new ACTIONABLE setup
  status      ACTIONABLE when every check passes, the bias is not against or unknown and the zone is not fully
              mitigated; else BLOCKED with the codes (the zone code first)

Costs: `rr_net` and `cost_total` include only the known costs (both fees and two slippage fills); the spread is
unknown and NOT included, so rr_net overstates the net by the unknown spread. Units are price points and R; the contract
multiplier is unverified, so no currency figure exists anywhere in this layer.

`known_at` = the rejection's known_at: every input is a closed bar or a fact at or before C. An assessment is made
only when C is at or before the inputs' end (the live facts / regime build), else it is withheld until they cover C.
"""
from __future__ import annotations

import bisect
from dataclasses import dataclass
from datetime import datetime, timedelta, timezone
from decimal import Decimal

from bots.tradegenome_sentinel.engine.contracts import Levels, Target
from bots.tradegenome_sentinel.engine.risk import risk_view
from bots.tradegenome_sentinel.facts import zones01 as z
from bots.tradegenome_sentinel.facts.zones01_reject import Rejection
from bots.tradegenome_sentinel.instrument.coindcx_xau import FEES, RISK_POLICY

VERSION = "zsu-0.2"
ZONE_FULL = "ZONE.FULLY_MITIGATED"
UTC = timezone.utc
SLIPPAGE = Decimal("0.25")  # per fill: the lq-0.1 §5 promotion row
BUFFER_ATR, BUFFER_MIN = Decimal("0.10"), Decimal("0.20")  # P30
HTF = ("1H", "4H")
ALIGN_TFS = ("4H", "1H", "15M")
AGAINST = {"long": ("aligned_bearish", "context_down_intraday_pausing"),
           "short": ("aligned_bullish", "context_up_intraday_pausing")}
LAYERS = {"zone": z.VERSION, "trigger": "rej-0.1", "bias": "regime-0.3", "target": "lq-0.5",
          "risk": RISK_POLICY.version, "fee": FEES.version}
DIRECTION = {"trending_up": "up", "trending_down": "down", "transition_up": "turning_up",
             "transition_down": "turning_down", "ranging": "neutral"}
FACT_STATE = {"pooled": "pooled", "taken": "taken", "sweep": "swept", "run": "run", "expired": "expired", "gap": "unknown",
              "sweep_failed": "sweep_failed", "sweep_unresolved": "swept", "touch": "touched",
              "invalid": "invalidated", "mitigated": "mitigated"}


def ms(t: datetime) -> int:
    return int(t.timestamp() * 1000)


def fact_state(f: dict, t_ms: int) -> str:
    """facts/model.py Fact.state_at over a fact dict (db_source / live fact_dict shape)."""
    if f["confirmed_at_ms"] > t_ms:
        return "pending"
    state = "active"
    for e in f["events"]:
        if e["at_ms"] > t_ms:
            break
        if state == "pooled":
            continue
        state = FACT_STATE.get(e["kind"], state)
    return state


def is_target_kind(f: dict) -> bool:
    """lq-0.1 P3: 1H/4H levels and pools, PDH and PDL."""
    return f["kind"] in ("liq.pdh", "liq.pdl") or (f["kind"] in ("liq.level", "liq.pool") and f["tf"] in HTF)


TRADE_SIDE = {"long": "buy_side", "short": "sell_side"}  # P23: a long targets buy-side liquidity, a short sell-side


def is_candidate(f: dict, side: str) -> bool:
    """P23's static part: a trade-side target kind (the fact's state and position are checked per lookup)."""
    return f["side"] == TRADE_SIDE[side] and is_target_kind(f)


def beyond(price: Decimal, ref: Decimal, side: str) -> bool:
    return price > ref if side == "long" else price < ref


def target_key(f: dict, ref: Decimal) -> tuple:
    """P23's choice among the candidates: the nearest to `ref`, ties by fact id."""
    return abs(Decimal(f["price"]) - ref), f["id"]


def nearest_target(facts: list[dict], side: str, ref: Decimal, t_ms: int) -> dict | None:
    """P23 — THE rule (the reference): the nearest active trade-side candidate beyond `ref`; ties by fact id. Targets is
    the fast path for many lookups; it shares is_candidate / beyond / fact_state, and the live viewer compares the two
    on its first and every 15th build (doc 96 B1d), so a rule change made only here is caught, never served wrong."""
    hits = [f for f in facts if is_candidate(f, side) and fact_state(f, t_ms) == "active"
            and beyond(Decimal(f["price"]), ref, side)]
    return min(hits, key=lambda f: target_key(f, ref), default=None)


class Targets:
    """nearest_target over one fact list, prepared once for many lookups (doc 96 B1d, 3 Dec 2026: 90 % of a live
    setups build was nearest_target scanning every fact for every rejection). The P23 candidates are sorted per side by
    (price, id); a lookup walks outward from `ref` and returns the first active one, which is the nearest, ties by id
    (equal distance beyond `ref` means equal price). Exact: tests/test_sentinel_zone_setup.py compares it with
    nearest_target."""

    def __init__(self, facts: list[dict]) -> None:
        self.by_side = {}
        for side in TRADE_SIDE:
            rows = sorted(((Decimal(f["price"]), f["id"], f) for f in facts if is_candidate(f, side)),
                          key=lambda r: (r[0], r[1]))
            self.by_side[side] = (rows, [r[0] for r in rows])

    def nearest(self, side: str, ref: Decimal, t_ms: int) -> dict | None:
        rows, prices = self.by_side[side]
        if side == "long":  # above ref, ascending price; within a price, ascending id
            for price, _, f in rows[bisect.bisect_right(prices, ref):]:
                if beyond(price, ref, side) and fact_state(f, t_ms) == "active":
                    return f
            return None
        j = bisect.bisect_left(prices, ref) - 1  # below ref, descending price; within a price, ascending id
        while j >= 0:
            lo = bisect.bisect_left(prices, prices[j], 0, j + 1)
            for price, _, f in rows[lo:j + 1]:
                if beyond(price, ref, side) and fact_state(f, t_ms) == "active":
                    return f
            j = lo - 1
        return None


def last_row(rows: list[dict], t_ms: int) -> dict | None:
    """The newest regime row closed at or before t (rows oldest first)."""
    lo, hi = 0, len(rows)
    while lo < hi:
        mid = (lo + hi) // 2
        if rows[mid]["at_ms"] <= t_ms:
            lo = mid + 1
        else:
            hi = mid
    return rows[lo - 1] if lo else None


def alignment(regime: dict, t_ms: int) -> tuple[str, dict]:
    """The viewer's alignment rule (mtf.js MTF.alignment) from the newest closed 4H / 1H / 15M rows at t."""
    rows = {tf: last_row(regime.get(tf) or [], t_ms) for tf in ALIGN_TFS}
    dirs = {tf: None if r is None else DIRECTION.get(r["label"]) for tf, r in rows.items()}
    labels = {tf: None if r is None else r["label"] for tf, r in rows.items()}
    if any(d is None for d in dirs.values()):
        return "insufficient", labels
    h4, h1, m15 = (dirs[tf] for tf in ALIGN_TFS)
    if h4 == "neutral":
        return "context_ranging", labels
    if h4 == h1 == m15 == "up":
        return "aligned_bullish", labels
    if h4 == h1 == m15 == "down":
        return "aligned_bearish", labels
    pausing = m15 == "neutral" or m15.startswith("turning")
    if h4 == h1 == "up" and pausing:
        return "context_up_intraday_pausing", labels
    if h4 == h1 == "down" and pausing:
        return "context_down_intraday_pausing", labels
    return "mixed", labels


def atr_at(regime: dict, tf: str, t_ms: int) -> Decimal | None:
    r = last_row(regime.get(tf) or [], t_ms)
    return None if r is None or r["atr"] is None else Decimal(r["atr"])


@dataclass(frozen=True)
class Assessment:
    zone_key: str
    rejection_n: int
    at: datetime  # C
    known_at: datetime
    side: str
    status: str  # ACTIONABLE | BLOCKED
    codes: tuple[str, ...]
    zone_state: str  # the zone's state at C from its events with at <= C
    entry_ref: Decimal
    stop: Decimal | None
    target: dict | None  # {id, kind, tf, price}
    risk: dict | None
    bias: str
    bias_labels: dict
    atr5: Decimal | None
    atr15: Decimal | None

    def to_json(self) -> dict:
        return {"zone": self.zone_key, "n": self.rejection_n, "at_ms": ms(self.at), "known_ms": ms(self.known_at),
                "side": self.side, "status": self.status, "codes": list(self.codes), "zone_state": self.zone_state,
                "entry_ref": str(self.entry_ref),
                "stop": None if self.stop is None else str(self.stop), "target": self.target, "risk": self.risk,
                "bias": self.bias, "bias_labels": self.bias_labels,
                "atr5": None if self.atr5 is None else str(self.atr5),
                "atr15": None if self.atr15 is None else str(self.atr15)}


def assess(q: z.Zone, x: Rejection, facts: list[dict], regime: dict, events: tuple = (),
           targets: Targets | None = None) -> Assessment:
    """`events`: the zone's lifecycle events (zones01.ZoneEvent); only those with at <= C are read. `targets`: the
    same facts prepared once for many assessments (assess_all); the answer is identical."""
    t = ms(x.at)
    side = "long" if q.side == "bull" else "short"
    entry = Decimal(x.close)
    atr5, atr15 = atr_at(regime, "5M", t), atr_at(regime, "15M", t)
    bias, labels = alignment(regime, t)
    zone_state = z.state_at(q, tuple(e for e in events if e.at <= x.at), x.at)
    codes: list[str] = [ZONE_FULL] if zone_state == z.FULLY_MITIGATED else []
    stop = target = risk = None
    if atr5 is None:
        codes.append("ATR.UNKNOWN")
    else:
        buffer = max(BUFFER_ATR * atr5, BUFFER_MIN)
        stop = q.bottom - buffer if side == "long" else q.top + buffer
    tf = nearest_target(facts, side, entry, t) if targets is None else targets.nearest(side, entry, t)
    if tf is None:
        codes.append("NO_TARGET")
    else:
        target = {"id": tf["id"], "kind": tf["kind"], "tf": tf["tf"], "price": tf["price"]}
    if stop is not None and tf is not None:
        lv = Levels(entry, stop, "zone far edge ± max(0.10 × ATR(5M), 0.20)",
                    (Target(Decimal(tf["price"]), tf["id"]),), x.at + timedelta(minutes=3))
        rv = risk_view(lv, "buy" if side == "long" else "sell", FEES, RISK_POLICY, atr15, SLIPPAGE)
        codes += list(rv.failing_codes())
        risk = {"stop_distance": str(rv.stop_distance), "room": str(rv.room), "rr_gross": rv.rr_gross_display,
                "rr_net": rv.rr_net_display, "cost_total": str(rv.cost_total),
                "costs": [[name, None if v is None else str(v)] for name, v in rv.costs],
                "slippage_per_fill": str(rv.slippage_per_fill), "spread_included": False,
                "checks": [[c.name, c.code, c.passed, c.detail] for c in rv.checks]}
    if bias == "insufficient":
        codes.append("HTF.UNKNOWN")
    elif bias in AGAINST[side]:
        codes.append("HTF.AGAINST")
    return Assessment(q.key, x.n, x.at, x.known_at, side, "BLOCKED" if codes else "ACTIONABLE", tuple(codes),
                      zone_state, entry, stop, target, risk, bias, labels, atr5, atr15)


def assess_all(view, rejections: dict, facts: list[dict], regime: dict, inputs_end: datetime, fast: bool = True
               ) -> dict[str, tuple[Assessment, ...]]:
    """Every rejection of every zone in `view` with C <= inputs_end (the facts / regime build's end). `fast`: targets
    through Targets (doc 96 B1d); False = the reference nearest_target for every assessment (the live check)."""
    zones = {k.zone.key: k for rows in view.zones.values() for k in rows}
    targets = Targets(facts) if fast else None
    out = {}
    for key, rs in rejections.items():
        k = zones[key]
        events = tuple(e.event for e in k.events)
        got = tuple(assess(k.zone, x, facts, regime, events, targets) for x in rs if x.at <= inputs_end)
        if got:
            out[key] = got
    return out


def contract() -> dict:
    return {"version": VERSION, "layers": LAYERS, "slippage_per_fill": str(SLIPPAGE),
            "units": "price points and R only (contract multiplier unverified); spread unknown",
            "costs": "rr_net and cost_total include both fees and two slippage fills; the unknown spread is not included",
            "status": "experimental · development · provisional · not evidence", "supersedes": "zsu-0.1"}
