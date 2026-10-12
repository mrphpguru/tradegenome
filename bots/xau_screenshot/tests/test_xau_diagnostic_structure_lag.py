"""Structure-lag diagnostic: an exploratory record, never a candidate. The unchanged engine is reproduced exactly, each
variant differs from it only in what it states, every prior record stays byte-identical (the registry is only appended
to, registration first), and the recorded artifact reproduces from its own evidence."""
import csv
import json
from datetime import datetime, timedelta
from decimal import Decimal as D

import pytest

from bots.xau_screenshot.backtest import diagnostic_structure_lag as S
from bots.xau_screenshot.backtest import experiment as X
from bots.xau_screenshot.backtest import experiment_plan as P1
from bots.xau_screenshot.backtest import experiment_plan_v3 as P3
from bots.xau_screenshot.backtest.experiment_plan3_run import PreservationError
from bots.xau_screenshot.backtest.replay import WINDOW, evaluate_window
from bots.xau_screenshot.config import CHART_TZ, SWING_CONFIRM_BARS
from bots.xau_screenshot.market_data.candles import Candle
from bots.xau_screenshot.market_data.coindcx_client import CandleResponse
from bots.xau_screenshot.market_data.structure import Swing
from bots.xau_screenshot.rulebook import store

from test_xau_experiment import ALL, cache, pool  # noqa: F401
from test_xau_ladder_backtest import world  # noqa: F401

T0 = datetime(2026, 1, 5, 9, 0, tzinfo=CHART_TZ)


def _candles(closes, spread=D(1)):
    return [Candle(T0 + timedelta(minutes=15 * i), D(c), D(c) + spread, D(c) - spread, D(c))
            for i, c in enumerate(closes)]


def test_the_definition_is_fixed_and_names_the_dataset_and_rulebook():
    d = S.definition()
    assert d["kind"] == "exploratory_diagnostic" and d["dataset"] == P1.DATASET
    assert d["rule_hash"] == store.BUILTIN.hash == "4f12017437a9"
    assert d["period"][2] == str(P1.DEVELOPMENT.end) and not P1.DEVELOPMENT.sealed
    assert set(d["variants"]) == {S.BASE, S.EARLY, S.FAST} and d["swing_confirm"] == [SWING_CONFIRM_BARS, 1]
    assert S.definition_hash() == S.definition_hash() and len(S.definition_hash()) == 12


def test_early_read_needs_a_lower_high_a_falling_ema_below_price_and_a_lower_candle():
    down = _candles([100, 99, 98, 97, 96, 95, 94])
    lh, hl = [Swing(0, D(110)), Swing(3, D(105))], [Swing(1, D(90)), Swing(4, D(95))]
    assert S.early_read(down, lh, hl) == "BEAR"
    up = _candles([94, 95, 96, 97, 98, 99, 100])
    assert S.early_read(up, [Swing(0, D(105)), Swing(3, D(110))], hl) == "BULL"
    assert S.early_read(down, [Swing(0, D(105)), Swing(3, D(110))], hl) is None  # no lower swing high
    inside = down[:-1] + [Candle(down[-1].opened_at, D("95.5"), D("95.9"), D("95.1"), D("95.5"))]
    assert S.early_read(inside, lh, hl) is None  # not a lower low than the previous candle
    assert S.early_read(down[:6], lh, hl) is None  # too few candles for EMA5 and its slope


def _r(base, early=None):
    return {"t": "", "early": early, S.BASE: base}


def test_lag_counts_from_the_first_early_read_in_the_stretch_and_a_gap_ends_a_stretch():
    rows = [_r("BULLISH"), _r("NONE", "BEAR"), _r("NONE"), _r("NONE"), _r("BEARISH"),
            _r("NONE"), _r("NONE"), _r("BEARISH"), _r("BULLISH"), _r("NONE", "BEAR"), _r("BULLISH"),
            None, _r("NONE", "BULL"), _r("BULLISH")]
    s = S.lag_stats(rows)
    bear, bull = s["BEARISH"], s["BULLISH"]
    assert (bear["onsets_after_no_direction"], bear["led_by_early_read"], bear["confirmed_without_early_read"]) == \
        (2, 1, 1)
    assert bear["lag_histogram"]["3"] == 1 and bear["lag_median"] == 3 and bear["false_starts"] == 1
    assert bear["stretches_with_early_read"] == 2 and bear["direct_flips_from_bullish"] == 0
    assert (bull["onsets_after_no_direction"], bull["led_by_early_read"], bull["lag_histogram"]["1"]) == (2, 1, 1)
    assert bull["direct_flips_from_bearish"] == 1 and bull["false_starts"] == 0


def _evaluable(pool):  # noqa: F811
    data = pool.get(P1.BASE.rules())
    idx = {c.opened_at: i for i, c in enumerate(data.candles)}
    return data, [(data.candles[idx[p.candle.opened_at] - WINDOW + 1: idx[p.candle.opened_at] + 1], p)
                  for p in data.points if p.signal is not None]


def test_the_base_reading_is_the_engine_and_variant_a_changes_only_directionless_candles(pool):  # noqa: F811
    _, evaluable = _evaluable(pool)
    for window, p in evaluable:
        r = S.read(window, p.entry_price)
        engine, _ = evaluate_window(window, p.entry_price)
        assert r.evaluations[S.BASE] == engine and engine.signal is p.signal
        if S.direction(engine) != "NONE" or r.early is None:
            assert r.evaluations[S.EARLY] == engine
        else:
            assert S.direction(r.evaluations[S.EARLY]) == ("BEARISH" if r.early == "BEAR" else "BULLISH")
    assert evaluable


def test_variant_b_is_the_engine_when_confirmation_is_set_back(pool, monkeypatch):  # noqa: F811
    monkeypatch.setattr(S, "FAST_CONFIRM", SWING_CONFIRM_BARS)
    _, evaluable = _evaluable(pool)
    for window, p in evaluable[:: max(1, len(evaluable) // 60)]:
        r = S.read(window, p.entry_price)
        assert r.evaluations[S.FAST] == r.evaluations[S.BASE]


def test_end_to_end_appends_only_registers_first_and_reproduces_the_base(cache, pool, tmp_path,  # noqa: F811
                                                                          monkeypatch):
    monkeypatch.setattr(S, "DEVELOPMENT", ALL)
    out = tmp_path / "out"
    (out / "earlier_run").mkdir(parents=True)
    (out / "earlier_run" / "report.txt").write_text("frozen\n", encoding="utf-8")
    prior = json.dumps({"batch": "batch1", "status": "ok"}) + "\n"
    (out / "registry.jsonl").write_text(prior, encoding="utf-8")
    rules_before = sorted(store.RULES_DIR.glob("**/*")) if store.RULES_DIR.exists() else []

    folder = S.run_diagnostic(out, pool, cache_dir=cache, expected=None, require_prior=False)

    assert (out / "earlier_run" / "report.txt").read_text(encoding="utf-8") == "frozen\n"
    lines = (out / "registry.jsonl").read_text(encoding="utf-8").splitlines(keepends=True)
    assert lines[0] == prior
    new = [json.loads(x) for x in lines[1:]]
    assert [r["status"] for r in new] == ["registered"] * 3 + ["ok"] * 4
    assert [r["variant"] for r in new[:3]] == list(S.VARIANTS) == [r["variant"] for r in new[3:6]]
    assert all(r["batch"] == S.DIAG_ID and r["kind"] == S.KIND and r["candidate"] is False
               and r["promoted"] is False and r["rule_hash"] == store.BUILTIN.hash
               and r["definition_hash"] == S.definition_hash() for r in new)
    reference = X.metrics(X.run(P1.BASE, pool, ALL), S.COSTS, primary=S.PRIMARY)
    assert (new[3]["closed"], new[3]["gross"]) == (reference.closed, str(reference.gross))

    rows = [None if x == "null" else json.loads(x)
            for x in (folder / "per_candle.jsonl").read_text(encoding="utf-8").splitlines()]
    assert S.lag_stats(rows) == json.loads(json.dumps(new[6]["lag"]))
    assert json.loads((folder / "preservation.json").read_text(encoding="utf-8"))["after_problems"] == []
    assert json.loads((folder / "definition.json").read_text(encoding="utf-8"))["definition_hash"] == \
        S.definition_hash()
    text = (folder / "report.txt").read_text(encoding="utf-8")
    assert text.startswith("EXPLORATORY DIAGNOSTIC") and "Not a strategy candidate" in text
    assert (sorted(store.RULES_DIR.glob("**/*")) if store.RULES_DIR.exists() else []) == rules_before


def test_the_diagnostic_refuses_without_the_prior_records(tmp_path, pool, monkeypatch):  # noqa: F811
    monkeypatch.setattr(X, "dataset_id", lambda cache_dir=None: P1.DATASET)
    (tmp_path / "registry.jsonl").write_text("", encoding="utf-8")
    with pytest.raises(PreservationError, match="missing"):
        S.run_diagnostic(tmp_path, pool, cache_dir=tmp_path)
    assert not list(tmp_path.glob(f"{S.DIAG_ID}_*"))
    assert (tmp_path / "registry.jsonl").read_text(encoding="utf-8") == ""


# --- the recorded run (storage/bot-backtest/experiments, tracked in git) ---------------------------------------------

RECORDED = sorted(X.EXPERIMENT_DIR.glob(f"{S.DIAG_ID}_*"))
needs_record = pytest.mark.skipif(not RECORDED, reason="no recorded structure-lag diagnostic in this checkout")


def _registry():
    return [json.loads(x) for x in (X.EXPERIMENT_DIR / "registry.jsonl").read_text(encoding="utf-8").splitlines()]


@needs_record
def test_the_recorded_diagnostic_is_registered_as_a_diagnostic_and_matches_this_code():
    folder = RECORDED[-1]
    mine = [r for r in _registry() if r.get("batch") == S.DIAG_ID]
    assert mine and all(r["candidate"] is False and r["promoted"] is False and r["kind"] == S.KIND for r in mine)
    assert all(r["dataset"] == P1.DATASET and r["rule_hash"] == "4f12017437a9" for r in mine)
    assert {r["definition_hash"] for r in mine} == {S.definition_hash()}  # the code that made it is the code here
    statuses = [r["status"] for r in mine]
    assert statuses.index("ok") > max(i for i, s in enumerate(statuses) if s == "registered")
    assert json.loads((folder / "preservation.json").read_text(encoding="utf-8"))["after_problems"] == []


@needs_record
def test_the_recorded_base_is_the_stored_batch_1_base():
    with (X.EXPERIMENT_DIR / P3.BATCH_1_RUN / "screening.csv").open(encoding="utf-8") as f:
        stored = next(r for r in csv.DictReader(f) if r["experiment"] == P1.BASE.id)
    with (RECORDED[-1] / "variants.csv").open(encoding="utf-8") as f:
        base = next(r for r in csv.DictReader(f) if r["variant"] == S.BASE)
    assert (base["closed"], base["gross"]) == (stored["closed"], stored["gross"])


@needs_record
def test_the_recorded_lag_reproduces_from_the_recorded_per_candle_evidence():
    folder = RECORDED[-1]
    rows = [None if x == "null" else json.loads(x)
            for x in (folder / "per_candle.jsonl").read_text(encoding="utf-8").splitlines()]
    lag = next(r for r in _registry() if r.get("batch") == S.DIAG_ID and r["variant"] == "lag_measurement")["lag"]
    assert S.lag_stats(rows) == lag
    assert json.loads((folder / "results.json").read_text(encoding="utf-8"))["lag"] == lag


@needs_record
def test_the_12_october_case_reproduces_from_its_recorded_candles():
    folder = RECORDED[-1]
    rows = S.case_rows(CandleResponse.from_file(folder / "case_20261012_coindcx.json"))
    with (folder / "case_20261012.csv").open(encoding="utf-8") as f:
        assert [{k: v or "" for k, v in r.items()} for r in csv.DictReader(f)] == \
            [{k: "" if v is None else str(v) for k, v in r.items()} for r in rows]
    case = S.case_summary(rows)
    assert (case["first_bearish_early_read"], case["engine_bearish_confirmation"], case["lag_candles"]) == \
        ("08:00", "09:15", 5)
    assert case["signals"][S.BASE] == case["signals"][S.EARLY] == []
    assert case["variant_a_bearish_candles_blocked_by_rule_5"]
    recorded = next(r for r in _registry() if r.get("batch") == S.DIAG_ID and r["variant"] == "case_2026-10-12")
    assert recorded["case"] == json.loads(json.dumps(case))
