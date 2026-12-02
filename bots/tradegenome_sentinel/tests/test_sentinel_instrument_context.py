"""P2 acceptance (12_OPPORTUNITY_ENGINE_ARCHITECTURE.md §10 P2): the CoinDCX instrument adapter equals the existing
functions, and the point-in-time context shows only what is knowable at t.

Synthetic tests use deterministic hand-built minutes. The real-data tests read the gated 1M cache and the approved
lq-0.5 snapshot; they skip if either is missing. No network, no database."""
from __future__ import annotations

import ast
import hashlib
import inspect
import json
import re
import shutil
import subprocess
import threading
from dataclasses import replace
from datetime import datetime, timedelta, timezone
from decimal import Decimal
from pathlib import Path

import pytest

from bots.tradegenome_sentinel import definition
from bots.tradegenome_sentinel.context import snapshot as snap_mod
from bots.tradegenome_sentinel.context.market_context import (
    PROVIDERS, FactView, MarketContext, MarketHistory, ProviderNotDeclared)
from bots.tradegenome_sentinel.context.snapshot import Snapshot, SnapshotMismatch
from bots.tradegenome_sentinel.data import bars as bars_mod
from bots.tradegenome_sentinel.data import gate, native, sessions
from bots.tradegenome_sentinel.data.aggregate import aggregate
from bots.tradegenome_sentinel.data.asof import FormingBar
from bots.tradegenome_sentinel.data.bars import AGGREGATED, UTC, Bar, Timeframe
from bots.tradegenome_sentinel.data.loader import load_cache
from bots.tradegenome_sentinel.data.session_series import build
from bots.tradegenome_sentinel.facts.model import Event, Fact
from bots.tradegenome_sentinel.facts.regime import RegimeRow
from bots.tradegenome_sentinel.instrument import coindcx_xau as cx
from bots.tradegenome_sentinel.live import feed as lf
from bots.tradegenome_sentinel.live.source import LiveSource
from bots.tradegenome_sentinel.state import lifecycle
from bots.tradegenome_sentinel.store import candles

pytestmark = pytest.mark.slow  # full real-history proof: nightly + --slow (tests/conftest.py)

PKG = Path(__file__).resolve().parents[1]
REPO = PKG.parents[1]
SNAPSHOT = REPO / "storage/bot-sentinel/observer/0c6c9a4616ea/snapshot_lq-0.5_regime-0.2_dcd2bbfc5e78.json"
APP_JS = PKG / "viewer/static/app.js"
M = timedelta(minutes=1)
T0 = datetime(2026, 3, 2, 0, 0, tzinfo=UTC)  # Monday 00:00 UTC, open market, aligned to every timeframe
TFS = ("1M", "3M", "5M", "15M", "1H", "4H")
GATED_FROM = datetime(2026, 2, 18, 18, 30, tzinfo=UTC)  # development start, 2026-02-19 00:00 IST
REVIEW_DAYS = ("2026-02-19", "2026-02-20", "2026-03-03", "2026-03-09", "2026-03-23", "2026-03-27", "2026-04-03",
               "2026-04-13", "2026-04-16", "2026-06-09")  # 05_OBSERVER_FACTS_V0.md §5
REAL = gate.CACHE_1M.exists() and SNAPSHOT.exists()


# ---- deterministic synthetic market ----------------------------------------------------------------------------

def wave(n: int, start: datetime = T0) -> dict[datetime, Bar]:
    """Zig-zag minutes with periodic displacement runs, so swings, breaks, FVGs and OBs exist."""
    out, p = {}, Decimal("4000.00")
    for i in range(n):
        step = Decimal((i * 7919) % 23 - 11) / 4
        if i % 97 in (50, 51, 52):
            step = Decimal("9.00")
        if i % 211 in (150, 151, 152):
            step = Decimal("-9.50")
        o, c = p, p + step
        t = start + M * i
        out[t] = Bar(Timeframe.M1, t, o, max(o, c) + Decimal("0.40"), min(o, c) - Decimal("0.30"), c, Decimal("1"))
        p = c
    return out


def fact(kind, tf, side, price, formed, confirmed, events=(), version=definition.LQ05) -> Fact:
    f = Fact(kind, tf, side, Decimal(price), formed, confirmed, (), {"top": "1", "bottom": "0"}, list(events))
    f.version = version
    return f


def snapshot_of(facts, regime=None) -> Snapshot:
    return Snapshot("synthetic", definition.LQ05, "regime-0.2", "synthetic", "0" * 64,
                    tuple((f.id, f) for f in facts), regime or {})


SYN_FACTS = [
    fact("liq.level", "1H", "buy_side", "4010.00", T0 + M * 60, T0 + M * 240,
         [Event("taken", T0 + M * 300, {"extreme": "4011"}), Event("sweep", T0 + M * 315, {"sweep_extreme": "4012"}),
          Event("sweep_failed", T0 + M * 600)]),
    fact("liq.pool", "4H", "sell_side", "3990.00", T0, T0 + M * 480, [Event("run", T0 + M * 900)]),
    fact("fvg", "1H", "bull", "4001.00", T0 + M * 120, T0 + M * 180,
         [Event("touch", T0 + M * 200), Event("ce", T0 + M * 201), Event("mitigated", T0 + M * 680)]),
]
SYN_REGIME = {"15M": tuple(RegimeRow("15M", T0 + M * 15 * k, T0 + M * 15 * (k + 1), "ranging", "BULLISH", "normal",
                                     Decimal("3")) for k in range(200))}


def history(m1, end, facts=SYN_FACTS, regime=SYN_REGIME, declared=PROVIDERS) -> MarketHistory:
    series = cx.CoinDcxCalendar().build_series(m1, end, start=T0)
    return MarketHistory(series, m1, snapshot_of(facts, regime), declared)


def digest(ctx: MarketContext, tfs=TFS, providers=TFS) -> str:
    out = {"t": ctx.t.isoformat()}
    for tf in tfs:
        out[f"entries {tf}"] = [(e.opened_at.isoformat(), None if e.bar is None else [str(x) for x in e.bar.ohlc])
                                for e in ctx.entries(tf)]
        fb = ctx.forming(tf)
        out[f"forming {tf}"] = None if fb is None else repr(fb)
        out[f"regime {tf}"] = [repr(r) for r in ctx.regime(tf)]
    out["facts"] = [(v.id, v.state, [(e.kind, e.at.isoformat()) for e in v.events]) for v in ctx.facts()]
    for tf in providers:
        if tf == "1M":
            continue
        out[f"providers {tf}"] = [str(ctx.atr(tf)), str(ctx.ema5(tf)), ctx.structure_state(tf),
                                  [(e.at.isoformat(), e.kind, sorted(e.states)) for e in ctx.structure_events(tf)],
                                  [v.id for v in ctx.fvgs(tf)], [v.id for v in ctx.order_blocks(tf)]]
    return hashlib.sha256(json.dumps(out, sort_keys=True).encode()).hexdigest()


# ---- adapter (synthetic and constants) -------------------------------------------------------------------------

def test_adapter_identity_is_the_existing_constants():
    s = cx.SPEC
    assert (s.symbol, s.tick_size, s.price_scale) == (native.PAIR, lifecycle.TICK, candles.SCALE)
    assert s.symbol == lf.PAIR and s.instrument_id == f"coindcx:{native.PAIR}" and not s.multiplier_verified
    assert cx.DECISION_DELAY == timedelta(seconds=20)  # lq-0.1 §3.1
    assert cx.CoinDcxGatedSource.decision_delay == cx.CoinDcxLiveSource.decision_delay == cx.DECISION_DELAY
    assert cx.CoinDcxLiveSource.revision_policy == f"settle-{lf.SETTLE_SECONDS}s"


def test_costs_and_risk_policy_are_the_lq01_values():
    assert cx.FEES.per_fill("buy", Decimal("4200"), "market")[0].points == Decimal("0.42")  # lq-0.1 §4
    assert cx.FEES_GST.per_fill("sell", Decimal("4200"), "market")[0].points == Decimal("0.4956")
    assert cx.FEES.per_fill("buy", Decimal("4200"), "market")[1].points is None  # spread unknown, never zero
    r = cx.RISK_POLICY
    assert (r.min_room, r.min_rr, r.stop_sanity_atr) == (Decimal("10.00"), Decimal("1.5"), ("15M", Decimal("0.25")))
    assert (r.max_entries_per_day, r.daily_stop_r, r.max_hold) == (4, Decimal("-3"), timedelta(hours=3))


def test_calendar_selects_its_definition_per_call_and_restores_the_global():
    good_friday = datetime(2026, 4, 3, 12, 0, tzinfo=UTC)
    before = definition.current()
    assert cx.CoinDcxCalendar(definition.LQ05).closed(good_friday) == definition.THIN_MARKET  # lq-0.3 closure
    assert cx.CoinDcxCalendar(definition.LQ02).closed(good_friday) is None
    assert definition.current() == before
    with pytest.raises(KeyError):
        cx.CoinDcxCalendar("lq-9.9")


def test_calendar_series_equal_the_direct_build():
    m1, end = wave(3 * 1440), T0 + M * 3 * 1440
    got = cx.CoinDcxCalendar().build_series(m1, end, start=T0)
    with definition.active(definition.LQ05):
        aggs = {tf: aggregate(m1, tf) for tf in AGGREGATED}
        want = {tf.label: build(tf, m1, aggs, end, start=T0) for tf in (Timeframe.M1, *AGGREGATED)}
    assert {k: v.entries for k, v in got.items()} == {k: v.entries for k, v in want.items()}


class _Feed:
    def __init__(self, candles_by_ms):
        self.lock, self.candles = threading.Lock(), candles_by_ms


def _candle(t: datetime, c: str) -> lf.Candle:
    return lf.Candle(lf.PAIR, "1", int(t.timestamp() * 1000), Decimal("1"), Decimal("9"), Decimal("0.5"), Decimal(c),
                     Decimal("1"))


def test_live_source_keeps_the_existing_precedence_gated_then_archive_then_live():
    m = wave(30)
    gated_end = T0 + M * 10
    gated = {t: b for t, b in m.items() if t < gated_end}
    archive = {t: b for t, b in m.items() if gated_end <= t < T0 + M * 20}
    archive[T0 + M * 3] = replace(m[T0 + M * 3], close=Decimal("1"))  # before the gated end: ignored
    live = {c.open_ms: c for c in (_candle(T0 + M * k, "2") for k in (5, 15, 25, 26))}  # 5 gated, 15 archived
    src = LiveSource(gated, gated_end, archive, _Feed(live), None, {})
    adapter = cx.CoinDcxLiveSource(src)
    assert adapter.history_m1(T0, T0 + M * 100) == src.merged_m1()
    got = adapter.history_m1(T0, T0 + M * 100)
    assert got[T0 + M * 3] == m[T0 + M * 3] and got[T0 + M * 5] == m[T0 + M * 5] and got[T0 + M * 15] == m[T0 + M * 15]
    # live minutes before the gated end are skipped outright; only minute 15 (archived) counts as a conflict
    assert got[T0 + M * 25].close == Decimal("2") and src.conflicts == 1
    assert adapter.data_end == T0 + M * 27


# ---- context: causality (synthetic) ----------------------------------------------------------------------------

def test_only_completed_bars_and_a_separately_typed_forming_bar():
    m1 = wave(1440)
    h = history(m1, T0 + M * 1440)
    t = T0 + timedelta(hours=9, minutes=37)  # inside a 4H, 1H, 15M, 5M and 3M bucket
    ctx = h.at(t)
    for tf in TFS:
        assert ctx.bars(tf) and all(b.closes_at <= t for b in ctx.bars(tf))
        assert all(e.closes_at <= t for e in ctx.entries(tf))
    assert ctx.bars("4H")[-1].closes_at == T0 + timedelta(hours=8)
    fb = ctx.forming("4H")
    assert isinstance(fb, FormingBar) and not isinstance(fb, Bar)
    assert (fb.opened_at, fb.minutes_closed) == (T0 + timedelta(hours=8), 97)
    assert fb.close == m1[t - M].close  # built from minutes closed by t only
    assert h.at(T0 + timedelta(hours=8)).forming("4H") is None  # exactly on a boundary: nothing is forming


def test_facts_are_visible_from_confirmation_with_events_and_state_only_up_to_t():
    h = history(wave(1440), T0 + M * 1440)
    level = SYN_FACTS[0]
    assert h.at(T0 + M * 240 - timedelta(seconds=1)).fact(level.id) is None  # before confirmation: invisible
    for t, state, kinds in ((T0 + M * 240, "active", []), (T0 + M * 300, "taken", ["taken"]),
                            (T0 + M * 314, "taken", ["taken"]), (T0 + M * 315, "swept", ["taken", "sweep"]),
                            (T0 + M * 600, "sweep_failed", ["taken", "sweep", "sweep_failed"])):
        v = h.at(t).fact(level.id)
        assert (v.state, [e.kind for e in v.events]) == (state, kinds)
        assert v.state == level.state_at(t)
    ctx = h.at(T0 + M * 250)
    assert [v.id for v in ctx.facts()] == [SYN_FACTS[2].id, level.id]  # the 4H pool confirms at 480
    assert all(e.at <= ctx.t for v in ctx.facts() for e in v.events)
    assert [v.id for v in ctx.facts(kinds={"fvg"})] == [SYN_FACTS[2].id]
    assert len(ctx.regime("15M")) == 16 and ctx.regime("15M")[-1].at <= ctx.t and ctx.regime("1H") == ()


def test_fact_views_are_read_only():
    v = history(wave(600), T0 + M * 600).at(T0 + M * 500).fact(SYN_FACTS[0].id)
    with pytest.raises(Exception):
        v.state = "active"
    with pytest.raises(TypeError):
        v.attributes["top"] = "2"
    with pytest.raises(TypeError):
        v.events[0].attributes["extreme"] = "0"
    assert SYN_FACTS[0].events[0].attributes == {"extreme": "4011"}


def test_future_data_and_future_events_change_nothing_before_the_cut():
    """Truncation invariance: data ending at the cut vs. data running on (with altered future minutes and future
    events) give identical contexts at every t <= cut."""
    full = wave(3 * 1440)
    cut = T0 + timedelta(hours=30, minutes=7)
    future = {t: replace(b, high=b.high + 50, close=b.close + 1) if t >= cut else b for t, b in full.items()}
    past = {t: b for t, b in full.items() if t < cut}
    late = [fact("liq.level", "1H", "sell_side", "3900.00", cut - M * 30, cut - M * 5,
                 [Event("taken", cut + M * 1)]),
            fact("liq.level", "4H", "buy_side", "4100.00", cut, cut + M * 10)]
    full_facts = SYN_FACTS + late
    cut_facts = [replace_events(f, cut) for f in full_facts if f.confirmed_at <= cut]
    a = history(future, T0 + M * 3 * 1440, facts=full_facts)
    b = history(past, cut, facts=cut_facts)
    for t in [T0 + timedelta(hours=h, minutes=m) for h, m in ((1, 0), (7, 33), (16, 5), (22, 30), (29, 59))] + [cut]:
        assert digest(a.at(t)) == digest(b.at(t)), t


def replace_events(f: Fact, cut: datetime) -> Fact:
    g = fact(f.kind, f.tf, f.side, str(f.price), f.formed_at, f.confirmed_at, [e for e in f.events if e.at <= cut])
    assert g.id == f.id
    return g


def test_the_forming_higher_timeframe_bar_never_reaches_completed_values():
    m1 = wave(2 * 1440)
    t = T0 + timedelta(hours=20, minutes=50)  # the 4H bucket 20:00–24:00 is forming
    inside = {k: replace(b, high=b.high + 80, low=b.low - 80) if T0 + timedelta(hours=20) <= k < t else b
              for k, b in m1.items()}
    after = {k: replace(b, close=b.close + 7) if k >= t else b for k, b in m1.items()}
    base, a, b = (history(x, T0 + M * 2 * 1440).at(t) for x in (m1, inside, after))
    for ctx in (a, b):
        assert ctx.bars("4H") == base.bars("4H") and ctx.atr("4H") == base.atr("4H")
        assert ctx.structure_state("4H") == base.structure_state("4H")
        assert [v.id for v in ctx.order_blocks("1H")] == [v.id for v in base.order_blocks("1H")]
    assert a.forming("4H") != base.forming("4H")  # only the forming bar sees the minutes inside the bucket
    assert b.forming("4H") == base.forming("4H") and digest(b) == digest(base)


def test_providers_must_be_declared_and_compute_on_the_truncated_series():
    h = history(wave(1440), T0 + M * 1440, declared={"atr"})
    ctx = h.at(T0 + timedelta(hours=10))
    assert ctx.atr("15M") is not None
    with pytest.raises(ProviderNotDeclared):
        ctx.fvgs("3M")
    with pytest.raises(ValueError):
        history(wave(10), T0 + M * 10, declared={"probability"})
    full = history(wave(1440), T0 + M * 1440).at(T0 + timedelta(hours=10))
    assert all(v.confirmed_at <= full.t for tf in ("3M", "5M") for v in full.fvgs(tf) + full.order_blocks(tf))
    assert full.fvgs("3M") and full.order_blocks("5M")  # the synthetic market produces both


def test_a_context_answers_only_for_its_own_time():
    for name, fn in inspect.getmembers(MarketContext, inspect.isfunction):
        if name.startswith("_"):
            continue
        params = [p for p in inspect.signature(fn).parameters if p != "self"]
        assert not set(params) & {"t", "at", "time", "when", "as_of", "asof"}, name
    public = {n for n in dir(MarketContext) if not n.startswith("_")}
    assert public == {"t", "entries", "bars", "forming", "facts", "fact", "regime", "atr", "ema5", "structure_state",
                      "structure_events", "fvgs", "order_blocks"}


# ---- boundaries: imports and instrument neutrality --------------------------------------------------------------

def _imports(path: Path) -> set[str]:
    names = set()
    for node in ast.walk(ast.parse(path.read_text(encoding="utf-8"))):
        if isinstance(node, ast.Import):
            names.update(a.name for a in node.names)
        elif isinstance(node, ast.ImportFrom) and node.module:
            names.add(node.module)
    return names


S = "bots.tradegenome_sentinel."
NEUTRAL = [PKG / "context" / f for f in ("__init__.py", "market_context.py", "snapshot.py")] + \
          [PKG / "instrument" / f for f in ("__init__.py", "spec.py", "calendar.py", "sources.py", "costs.py", "risk.py")]


def test_context_reads_no_market_specific_or_mutable_global_layer():
    banned = [S + p for p in ("live", "store", "viewer", "observer", "definition", "data.sessions", "data.gate",
                              "data.native", "instrument", "archive")]
    for f in (PKG / "context").glob("*.py"):
        bad = {m for m in _imports(f) if any(m == b or m.startswith(b + ".") for b in banned)}
        assert not bad, (f.name, bad)


def test_neutral_contracts_import_no_adapter():
    for f in NEUTRAL:
        assert not {m for m in _imports(f) if "coindcx" in m or m.startswith(S + "live") or m.startswith(S + "store")}


def test_engine_and_modules_can_reach_market_data_only_through_the_context():
    """Enforced from P3 on: engine/ and modules/ may import context and instrument contracts, never the fact layer,
    series, snapshots, caches or the adapter. Vacuous until those packages exist."""
    banned = [S + p for p in ("facts", "data", "state", "live", "store", "viewer", "observer", "definition",
                              "instrument.coindcx_xau", "archive", "context.snapshot")]
    for pkg in ("engine", "modules"):
        for f in (PKG / pkg).rglob("*.py") if (PKG / pkg).exists() else ():
            bad = {m for m in _imports(f) if any(m == b or m.startswith(b + ".") for b in banned)}
            assert not bad, (str(f), bad)


def test_no_market_literal_outside_the_adapter():
    market = re.compile(r"XAU|USDT|coindcx|B-XAU|NIFTY|MCX", re.I)
    for f in NEUTRAL:
        tree = ast.parse(f.read_text(encoding="utf-8"))
        for node in ast.walk(tree):
            if isinstance(node, ast.Call) and getattr(node.func, "id", None) == "Decimal" and node.args:
                a = node.args[0]
                assert not (isinstance(a, ast.Constant) and re.search(r"\d", str(a.value))), (f.name, ast.unparse(node))
            if isinstance(node, ast.Constant) and isinstance(node.value, float):
                raise AssertionError((f.name, node.value))
            if isinstance(node, ast.Constant) and isinstance(node.value, str) and market.search(node.value):
                if not isinstance(getattr(node, "parent", None), ast.Expr):
                    docstring = any(isinstance(n, (ast.Module, ast.ClassDef, ast.FunctionDef)) and n.body
                                    and isinstance(n.body[0], ast.Expr) and n.body[0].value is node
                                    for n in ast.walk(tree))
                    assert docstring, (f.name, node.value)


# ---- real data: adapter parity, viewer parity, causality, repeatability ----------------------------------------

@pytest.fixture(scope="module")
def real():
    if not REAL:
        pytest.skip("gated cache or lq-0.5 snapshot not present")
    x = cx.CoinDcxXau()
    src = x.gated_source()
    m1 = src.all_m1()
    end = src.data_end
    series = x.calendar.build_series(m1, end)
    snap = snap_mod.load(SNAPSHOT)
    return {"x": x, "src": src, "m1": m1, "end": end, "series": series, "snap": snap,
            "history": MarketHistory(series, m1, snap, PROVIDERS)}


def review_instants() -> list[datetime]:
    days = [datetime.fromisoformat(d).replace(tzinfo=UTC) for d in REVIEW_DAYS]
    return [d + timedelta(minutes=144 * k) for d in days for k in range(10)]


def test_adapter_calendar_equals_the_existing_functions_over_the_gated_range(real):
    cal, end = real["x"].calendar, real["end"]
    n, t, days = 0, GATED_FROM, set()
    with definition.active(definition.LQ05):
        direct_closed, direct_day = sessions.closed, sessions.trading_day
        while t < end:
            assert cal.closed(t) == direct_closed(t) and cal.trading_day(t) == direct_day(t), t
            for tf in TFS:
                assert cal.bucket_open(t, tf) == bars_mod.bucket_open(t, cx.timeframe(tf))
            d = direct_day(t)
            if d is not None:
                days.add(d)
            n += 1
            t += M
        for d in sorted(days):
            assert cal.trading_day_close(d) == sessions.trading_day_close(d)
            assert cal.next_trading_day(d) == sessions.next_trading_day(d)
    assert definition.current() == definition.LQ02
    assert n == int((end - GATED_FROM) / M) and len(days) >= 160
    print(f"calendar parity: {n} minutes, {len(days)} trading days, {n * len(TFS)} bucket alignments")


def test_adapter_history_series_and_identity_equal_the_existing_build(real):
    raw = load_cache(gate.CACHE_1M, Timeframe.M1)
    assert real["end"] == raw.last + M  # the viewer's gated_end
    assert real["src"].history_m1(GATED_FROM, real["end"]) == {t: b for t, b in raw.bars.items() if t >= GATED_FROM}
    with definition.active(definition.LQ05):
        aggs = {tf: aggregate(raw.bars, tf) for tf in AGGREGATED}
        direct = {tf.label: build(tf, raw.bars, aggs, raw.last + M) for tf in (Timeframe.M1, *AGGREGATED)}
    for tf in TFS:
        assert real["series"][tf].entries == direct[tf].entries, tf
    assert real["src"].identity(definition.LQ05)["lq02_dataset_id"] == real["snap"].dataset_id == "0c6c9a4616ea"
    print("series parity:", {tf: len(direct[tf].entries) for tf in TFS})


def test_snapshot_is_verified_and_tampering_is_refused(real, tmp_path):
    s = real["snap"]
    assert (len(s.facts), sum(len(f.events) for _, f in s.facts), sum(len(r) for r in s.regime.values())) == \
        (2591, 6756, 22838)  # HANDOVER §1
    body = json.loads(SNAPSHOT.read_text(encoding="utf-8"))
    body["facts"][0]["price"] = "1.00"
    bad = tmp_path / "s.json"
    bad.write_text(json.dumps(body), encoding="utf-8")
    with pytest.raises(SnapshotMismatch):
        snap_mod.load(bad)


@pytest.mark.skipif(shutil.which("node") is None, reason="node not installed")
def test_context_states_equal_the_viewer_stateAt_at_ten_instants_per_review_day(real, tmp_path):
    js = APP_JS.read_text(encoding="utf-8")
    state_at = re.search(r"^function stateAt\(f, t\) \{.*?^\}$", js, re.S | re.M).group(0)
    ts = re.search(r"^const ts = .*;$", js, re.M).group(0)
    instants = review_instants()
    facts = [{"id": fid, "confirmed_at": f.confirmed_at.isoformat(),
              "events": [{"kind": e.kind, "at": e.at.isoformat()} for e in f.events]} for fid, f in real["snap"].facts]
    data = tmp_path / "in.json"
    data.write_text(json.dumps({"facts": facts, "instants": [int(t.timestamp()) for t in instants]}), encoding="utf-8")
    script = ts + "\n" + state_at + """
const d = JSON.parse(require("fs").readFileSync(process.argv[1], "utf8"));
process.stdout.write(JSON.stringify(d.instants.map((t) => d.facts.map((f) => stateAt(f, t)))));
"""
    js_states = json.loads(subprocess.run(["node", "-e", script, str(data)], capture_output=True, text=True,
                                          check=True).stdout)
    compared = visible = 0
    for t, row in zip(instants, js_states):
        ctx = {v.id: v.state for v in real["history"].at(t).facts()}
        want = {f["id"]: s for f, s in zip(facts, row) if s != "pending"}
        assert ctx == want, t
        compared += len(row)
        visible += len(ctx)
    assert len(instants) == 100 and compared == 100 * 2591
    print(f"stateAt parity: {len(instants)} instants, {compared} fact-instant pairs, {visible} visible")


def test_real_context_never_shows_anything_after_t(real):
    h, snap = real["history"], real["snap"]
    instants = review_instants()
    for t in instants:
        ctx = h.at(t)
        assert all(v.confirmed_at <= t and all(e.at <= t for e in v.events) for v in ctx.facts())
        assert all(r.at <= t for tf in ("15M", "1H", "4H") for r in ctx.regime(tf))
        assert all(b.closes_at <= t for tf in TFS for b in ctx.bars(tf))
        fb = ctx.forming("4H")
        assert fb is None or (fb.opened_at < t < fb.opened_at + timedelta(hours=4) and fb.as_of == t)
    events = [(fid, e) for fid, f in snap.facts for e in f.events][::50]  # every 50th event: an exact boundary
    for fid, e in events:
        before = h.at(e.at - timedelta(seconds=1)).fact(fid)
        at = h.at(e.at).fact(fid)
        assert any(ev.kind == e.kind and ev.at == e.at for ev in at.events)  # visible at its own time
        assert before is None or all(ev.at < e.at for ev in before.events)  # never one second earlier
    print(f"causality: {len(instants)} instants, {len(events)} event boundaries")


def test_real_context_is_repeatable(real):
    instants = review_instants()
    sample = instants[::10]
    first = [digest(real["history"].at(t), providers=("15M", "1H", "4H")) for t in sample]
    rebuilt = MarketHistory(real["x"].calendar.build_series(real["src"].all_m1(), real["end"]), real["m1"],
                            snap_mod.load(SNAPSHOT), PROVIDERS)
    second = [digest(rebuilt.at(t), providers=("15M", "1H", "4H")) for t in sample]
    assert first == second
    print("repeatability digest:", hashlib.sha256("".join(first).encode()).hexdigest()[:16])
