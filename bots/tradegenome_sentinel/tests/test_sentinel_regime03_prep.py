"""Phase B preparation for the proposed regime-0.3 (23_REGIME_0_3_DESIGN.md): regime-0.2 rules over 1D / 4H / 1H /
30M / 15M / 5M; 3M and 1M stay chart-only. No production code is changed by this file.

Proved today, against the current code:
  · regime-0.2's 4H / 1H / 15M rows on a fixed deterministic market are pinned field for field (golden hashes over
    opened_at, at, label, structure, volatility and the exact ATR decimal — no tolerance, the stored contract is exact);
  · the loaded lq-0.5 snapshot's 4H / 1H / 15M regime rows are pinned the same way (skipped if the file is absent);
  · evaluating regime-0.2 on an extra timeframe — 5M, the one proposed timeframe the pipeline can already build —
    leaves the 4H / 1H / 15M rows and the input series unchanged, in either order;
  · coverage today is exactly 15M / 1H / 4H, lq-0.5 uses regime-0.2, and 3M / 1M are not covered;
  · the viewer's alignment summary uses 4H / 1H / 15M only, whatever 1D / 30M / 5M show.
Pending (skipped with a PENDING reason until the implementation exists — never a pass): regime-0.3's own 4H / 1H /
15M rows equal these pins, its coverage excludes 3M / 1M, and the 1D / 30M timeframes and boundaries exist."""
from __future__ import annotations

import hashlib
import json
import shutil
import subprocess
from pathlib import Path

import pytest

from bots.tradegenome_sentinel import definition
from bots.tradegenome_sentinel.data.bars import Timeframe, bucket_open
from bots.tradegenome_sentinel.facts import regime as regime_mod
from bots.tradegenome_sentinel.facts.regime import REGIME_02, REGIME_TFS, regime
from bots.tradegenome_sentinel.tests.test_sentinel_facts import noisy, series_from, utc

pytestmark = pytest.mark.slow  # full real-history proof: nightly + --slow (tests/conftest.py)

PKG = Path(__file__).resolve().parents[1]
REPO = PKG.parents[1]
SNAPSHOT = REPO / "storage/bot-sentinel/observer/0c6c9a4616ea/snapshot_lq-0.5_regime-0.2_dcd2bbfc5e78.json"
MTF_JS = PKG / "viewer/static/mtf.js"
PRIMARY = (Timeframe.H4, Timeframe.H1, Timeframe.M15)
PROPOSED_03 = ("1D", "4H", "1H", "30M", "15M", "5M")  # 23_ proposal (alignment test: viewer-side only)
APPROVED_03 = ("4H", "1H", "30M", "15M", "5M")  # Gate 5 (2026-10-16): 1D deferred until B-1
CHART_ONLY = ("3M", "1M")  # no regime; 1M / 3M get structure events (struct-0.1), not regime rows

# A fixed market: 2026-03-02 → 2026-04-17 of deterministic minutes, built under lq-0.5 (the definition whose regime
# version is regime-0.2, Good Friday closed). Long enough for 1H / 15M volatility to leave `unknown`.
START, END = utc(2026, 3, 2, 0, 0), utc(2026, 4, 17, 0, 0)

# Computed from the current production code (regime-0.2) on 2026-10-16; see 23_REGIME_0_3_DESIGN.md §8.
GOLDEN = {
    "4H": (204, "2e9fca09de78a988241aac1596d72200cd57fcf57a78fd50a7de72438a8e00b9"),
    "1H": (760, "29d44168ee70ecec8f4439c9e3abeb8517d454347685ac1b693cd65ddad25d57"),
    "15M": (3040, "6412fb7fdbad596022e218aa417a489dc2b33efaea7c6eb7b03adae51e71f8af"),
}
# The lq-0.5 / regime-0.2 snapshot as loaded (dataset 0c6c9a4616ea; 1,168 + 4,334 + 17,336 = 22,838 rows, HANDOVER.md).
SNAPSHOT_PIN = {
    "4H": (1168, "6d40bfc35a58d199a4990ece1e6753406f67d36645022e3434e2275ad49645f4"),
    "1H": (4334, "7c91a630d6c10fb98c32fb8edfb42295ec462c1aa6e1539ef3510a32c6f363ce"),
    "15M": (17336, "2e61960ca5e1d904cfb895749a845ca68078d52a653f8426c8be0dbc44b4f626"),
}


def canon(rows) -> list[dict]:
    """Every RegimeRow field, as the snapshot stores it (ATR as its exact decimal string)."""
    return [{"tf": r.tf, "opened_at": r.opened_at.isoformat(), "at": r.at.isoformat(), "label": r.label,
             "structure": r.structure, "volatility": r.volatility, "atr": None if r.atr is None else str(r.atr)}
            for r in rows]


def digest(rows: list[dict]) -> tuple[int, str]:
    return len(rows), hashlib.sha256(json.dumps(rows, sort_keys=True).encode()).hexdigest()


@pytest.fixture(scope="module")
def market():
    with definition.active(definition.LQ05):
        return series_from(noisy(START, END), START, END)


def primary_rows(series, version=REGIME_02) -> dict[str, list[dict]]:
    with definition.active(definition.LQ05):
        return {tf.label: canon(regime(series[tf], version)) for tf in PRIMARY}


# ---- proved today -----------------------------------------------------------------------------------------------

def test_regime_02_primary_rows_are_pinned(market):
    rows = primary_rows(market)
    assert {tf: digest(r) for tf, r in rows.items()} == GOLDEN
    # the pin is meaningful: several labels, and volatility that is not only `unknown`
    for tf in ("1H", "15M"):
        assert len({r["label"] for r in rows[tf]}) >= 3, tf
        assert {"compression", "normal", "expansion"} <= {r["volatility"] for r in rows[tf]}, tf
        assert any(r["atr"] is not None for r in rows[tf]), tf


@pytest.mark.skipif(not SNAPSHOT.exists(), reason="lq-0.5 snapshot not present on this machine")
def test_loaded_snapshot_primary_rows_are_pinned():
    body = json.loads(SNAPSHOT.read_text(encoding="utf-8"))
    assert body["definition"] == "lq-0.5" and body["regime_version"] == "regime-0.2"
    assert sorted(body["regime"]) == ["15M", "1H", "4H"]  # no 3M / 1M (or any other) regime rows in the evidence
    pins = {}
    for tf in ("4H", "1H", "15M"):
        rows = [{"tf": tf, **{k: r[k] for k in ("opened_at", "at", "label", "structure", "volatility", "atr")}}
                for r in body["regime"][tf]]
        pins[tf] = digest(rows)
    assert pins == SNAPSHOT_PIN


def test_evaluating_an_extra_timeframe_leaves_primary_rows_and_inputs_unchanged(market):
    before_entries = {tf: list(market[tf].entries) for tf in market}
    baseline = primary_rows(market)
    with definition.active(definition.LQ05):
        extra = regime(market[Timeframe.M5], REGIME_02)
    assert extra and all(r.tf == "5M" for r in extra)
    after = primary_rows(market)
    assert after == baseline
    assert {tf: digest(r) for tf, r in after.items()} == GOLDEN
    for tf, entries in before_entries.items():  # regime() never mutates its input series
        assert market[tf].entries == entries and all(a is b for a, b in zip(market[tf].entries, entries)), tf


def test_extra_timeframe_first_gives_the_same_primary_rows():
    with definition.active(definition.LQ05):
        s = series_from(noisy(START, END), START, END)
        regime(s[Timeframe.M5], REGIME_02)
    assert {tf: digest(r) for tf, r in primary_rows(s).items()} == GOLDEN


def test_coverage_today_is_15m_1h_4h_and_lq05_uses_regime_02():
    assert REGIME_TFS == (Timeframe.M15, Timeframe.H1, Timeframe.H4)
    assert Timeframe.M3 not in REGIME_TFS and Timeframe.M1 not in REGIME_TFS and Timeframe.M5 not in REGIME_TFS
    assert definition.REGIME_VERSION[definition.LQ05] == REGIME_02 == "regime-0.2"
    for v in (definition.LQ02, definition.LQ03, definition.LQ04):
        assert definition.REGIME_VERSION[v] == "regime-0.1"


@pytest.mark.skipif(shutil.which("node") is None, reason="node not installed")
def test_alignment_summary_ignores_the_proposed_timeframes():
    """The viewer summary with regime rows for 1D / 30M / 5M opposing 4H / 1H / 15M: unchanged state, used set and
    detail. MTF.COVERED is widened in memory only (the viewer file is not changed)."""
    day = {"regime": {}, "bars": {}}
    t_close = 1772438400  # 2026-03-02 08:00 UTC, aligned to every timeframe
    for tf, label, sec in (("1D", "trending_down", 86400), ("4H", "trending_up", 14400), ("1H", "trending_up", 3600),
                           ("30M", "trending_down", 1800), ("15M", "trending_up", 900), ("5M", "trending_down", 300)):
        day["regime"][tf] = [{"opened_at": _iso(t_close - sec), "at": _iso(t_close), "label": label,
                              "structure": "x", "volatility": "normal", "atr": "1"}]
        day["bars"][tf] = [{"t": t_close - sec, "ct": t_close}]
    script = (
        'const MTF = new Function(require("fs").readFileSync(process.argv[1], "utf8") + "; return MTF;")();\n'
        f"const d = {json.dumps(day)}, at = {t_close};\n"
        "const today = MTF.alignment(MTF.rows(d, at));\n"
        f"MTF.COVERED = {json.dumps(list(PROPOSED_03))};\n"
        "const rows = MTF.rows(d, at), proposed = MTF.alignment(rows);\n"
        "process.stdout.write(JSON.stringify({ today, proposed, rows }));")
    out = json.loads(subprocess.run(["node", "-e", script, str(MTF_JS)], capture_output=True, text=True, encoding="utf-8",
                                    check=True).stdout)
    for k in ("state", "title", "detail", "used"):
        assert out["proposed"][k] == out["today"][k], k
    assert out["proposed"]["state"] == "aligned_bullish" and out["proposed"]["used"] == ["4H", "1H", "15M"]
    assert out["proposed"]["notCovered"] == list(CHART_ONLY)
    by = {r["tf"]: r for r in out["rows"]}
    assert all(by[tf]["status"] == "closed" for tf in PROPOSED_03)
    assert all(by[tf]["status"] == "unavailable" for tf in CHART_ONLY)


def _iso(sec: int) -> str:
    from datetime import datetime, timezone
    return datetime.fromtimestamp(sec, timezone.utc).isoformat()


# ---- pending: need the regime-0.3 implementation (never reported as a pass before it exists) -------------------

def test_regime_03_reproduces_regime_02_primary_rows(market):
    v = getattr(regime_mod, "REGIME_03", None)
    if v is None:
        pytest.skip("PENDING regime-0.3: facts/regime.py has no REGIME_03 yet (23_REGIME_0_3_DESIGN.md §8, T-3)")
    assert {tf: digest(r) for tf, r in primary_rows(market, v).items()} == GOLDEN


def test_regime_03_coverage_is_the_approved_set():
    tfs = getattr(regime_mod, "REGIME_03_TFS", None)
    if tfs is None:
        pytest.skip("PENDING regime-0.3: facts/regime.py has no REGIME_03_TFS yet (23_REGIME_0_3_DESIGN.md §8, T-4)")
    assert sorted(tf.label for tf in tfs) == sorted(APPROVED_03)
    assert not {tf.label for tf in tfs} & set(CHART_ONLY)
    assert "1D" not in {tf.label for tf in tfs}


def test_30m_timeframe_and_boundaries_and_aggregated_unchanged():
    from bots.tradegenome_sentinel.data.bars import AGGREGATED
    assert Timeframe.M30.label == "30M" and Timeframe.M30.minutes == 30
    t = utc(2026, 3, 4, 13, 47)
    assert bucket_open(t, Timeframe.M30) == utc(2026, 3, 4, 13, 30)
    # the data-quality gate, resolution, observer facts and live facts keep their timeframe set
    assert AGGREGATED == (Timeframe.M3, Timeframe.M5, Timeframe.M15, Timeframe.H1, Timeframe.H4)


def test_pending_daily_timeframe():
    if not hasattr(Timeframe, "D1"):
        pytest.skip("PENDING: 1D deferred until the day-boundary decision B-1 (23_REGIME_0_3_DESIGN.md §2)")
    assert Timeframe.D1.label == "1D"


@pytest.mark.skipif(not SNAPSHOT.exists(), reason="lq-0.5 snapshot not present on this machine")
def test_t9_regime_03_on_the_real_gated_data_equals_the_loaded_regime_02_snapshot():
    """T-9: regime-0.3 4H / 1H / 15M rebuilt in memory from the gated 1M cache equal the loaded regime-0.2 rows, every
    field (pins of test_loaded_snapshot_primary_rows_are_pinned). Read-only: nothing is written or loaded."""
    from bots.tradegenome_sentinel.data import gate
    from bots.tradegenome_sentinel.data.aggregate import MINUTE, aggregate
    from bots.tradegenome_sentinel.data.loader import load_cache
    from bots.tradegenome_sentinel.data.session_series import build
    if not gate.CACHE_1M.exists():
        pytest.skip("gated 1M cache not present on this machine")
    m1 = load_cache(gate.CACHE_1M, Timeframe.M1)
    end = m1.last + MINUTE
    v = getattr(regime_mod, "REGIME_03")
    pins = {}
    with definition.active(definition.LQ05):
        for tf in PRIMARY:
            s = build(tf, m1.bars, {tf: aggregate(m1.bars, tf)}, end)
            rows = [{k: r[k] for k in ("tf", "opened_at", "at", "label", "structure", "volatility", "atr")}
                    for r in canon(regime(s, v))]
            pins[tf.label] = digest(rows)
    assert pins == SNAPSHOT_PIN
