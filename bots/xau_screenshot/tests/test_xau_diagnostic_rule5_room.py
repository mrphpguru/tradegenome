"""Rule 5 room diagnostic: an exploratory record, never a candidate. The base reading is the engine exactly; each
hypothesis changes only Rule 5's opposing level, from decision-time data, with the rulebook's own room as its only
threshold; a blocked setup is exactly "Rule 5 alone"; prior records stay byte-identical (registration first); and the
recorded artifact reproduces from its own evidence."""
import csv
import json
from datetime import datetime, timedelta
from decimal import Decimal as D

import pytest

from bots.xau_screenshot.backtest import diagnostic_rule5_room as R
from bots.xau_screenshot.backtest import experiment as X
from bots.xau_screenshot.backtest import experiment_plan as P1
from bots.xau_screenshot.backtest import experiment_plan_v3 as P3
from bots.xau_screenshot.backtest.experiment_plan3_run import PreservationError
from bots.xau_screenshot.backtest.replay import WINDOW, evaluate_window
from bots.xau_screenshot.config import CHART_TZ
from bots.xau_screenshot.market_data.candles import Candle
from bots.xau_screenshot.market_data.structure import Swing
from bots.xau_screenshot.models import Signal
from bots.xau_screenshot.rulebook import store

from test_xau_experiment import ALL, cache, pool  # noqa: F401
from test_xau_ladder_backtest import world  # noqa: F401

T0 = datetime(2026, 1, 5, 9, 0, tzinfo=CHART_TZ)


def _c(i, o, h, lo, c):
    return Candle(T0 + timedelta(minutes=15 * i), D(o), D(h), D(lo), D(c))


def test_the_definition_names_dataset_rulebook_and_uses_only_the_rulebook_room():
    d = R.definition()
    assert d["dataset"] == P1.DATASET and d["rule_hash"] == store.BUILTIN.hash == "4f12017437a9"
    assert d["min_room"] == str(store.BUILTIN.rules.min_room) == "10.00" and d["kind"] == "exploratory_diagnostic"
    assert set(d["variants"]) == {R.BASE, R.R5_OFF, R.H1, R.H2, R.H3}
    assert "reference only" in d["variants"][R.R5_OFF] and len(R.definition_hash()) == 12


def test_levels_carry_reaction_until_the_break_age_and_broken_from_decision_time_candles_only():
    w = [_c(0, 100, 101, 99, 100),
         _c(1, 100, 100, 90, 92),  # swing low 90
         _c(2, 92, 104, 91, 103),
         _c(3, 103, 103, 89.5, 89.8),  # closes below 90: broken; reaction before the break = 104 - 90 = 14
         _c(4, 90, 96, 90, 95),
         _c(5, 95, 95, 94, 94.5)]  # decision close 94.5
    lows = [Swing(1, D(90)), Swing(4, D(90))]
    levels = R.opposing_levels(w, lows, True, D("10.00"))
    assert [(lv.price, lv.index) for lv in levels] == [(D(90), 1), (D(90), 4)] or \
        [(lv.price, lv.index) for lv in levels] == [(D(90), 4), (D(90), 1)]
    first = next(lv for lv in levels if lv.index == 1)
    assert (first.reaction, first.broken, first.significant, first.age) == (D(14), True, True, 4)
    recent = next(lv for lv in levels if lv.index == 4)
    assert (recent.reaction, recent.broken, recent.significant, recent.age) == (D(5), False, False, 1)  # 95 - 90
    highs = [Swing(2, D(104))]
    (res,) = R.opposing_levels(w, highs, False, D("10.00"))
    assert (res.reaction, res.broken) == (D("14.5"), False)  # 104 - 89.5; no later close above 104


def _lv(price, significant, broken):
    return R.Level(D(price), 0, 1, D(0), broken, significant)


def test_each_hypothesis_chooses_exactly_its_stated_level():
    levels = [_lv(98, False, True), _lv(95, False, False), _lv(90, True, False)]
    assert R.choose(levels, R.BASE).price == 98
    assert R.choose(levels, R.H1) is None  # nearest is minor: no block
    assert R.choose(levels, R.H2).price == 90  # nearest significant
    assert R.choose(levels, R.H3).price == 95  # nearest unbroken
    assert R.choose(levels, R.R5_OFF) is None and R.choose([], R.H2) is None
    sig = [_lv(98, True, True)] + levels[1:]
    assert R.choose(sig, R.H1).price == R.choose(sig, R.H2).price == 98


def _evaluable(pool):  # noqa: F811
    data = pool.get(P1.BASE.rules())
    idx = {c.opened_at: i for i, c in enumerate(data.candles)}
    return data, [(data.candles[idx[p.candle.opened_at] - WINDOW + 1: idx[p.candle.opened_at] + 1], p)
                  for p in data.points if p.signal is not None]


def test_base_is_the_engine_and_hypotheses_only_add_signals_where_rule_5_alone_blocked(pool):  # noqa: F811
    _, evaluable = _evaluable(pool)
    blocked = 0
    for window, p in evaluable:
        r = R.read(window, p.entry_price)
        engine, snap = evaluate_window(window, p.entry_price)
        assert r.evaluations[R.BASE] == engine and engine.signal is p.signal
        base_levels = R._levels_model(R.choose(r.supports, R.BASE), R.choose(r.resistances, R.BASE), len(window))
        assert base_levels == snap.facts.levels  # the engine's own nearest levels, recomputed
        for v in (R.H1, R.H2, R.H3, R.R5_OFF):
            ev = r.evaluations[v]
            if engine.signal is not Signal.WAIT:
                assert ev.signal is engine.signal  # never removes a v1.0 signal
            elif ev.signal is not Signal.WAIT:
                assert R.blocked_side(r) == ev.signal.value  # only where Rule 5 alone blocked
            assert (ev.control, ev.structure, ev.close_vs_ema, ev.structural_sl) == \
                (engine.control, engine.structure, engine.close_vs_ema, engine.structural_sl)
        blocked += R.blocked_side(r) is not None
    assert evaluable and blocked


def test_excursion_is_measured_on_minutes_from_entry_to_exit():
    t = [T0 + timedelta(minutes=i) for i in range(4)]
    bar = lambda tt, h, lo: type("B", (), {"opened_at": tt, "high": D(h), "low": D(lo)})  # noqa: E731
    m = R.Minutes({t[0]: bar(t[0], 101, 99), t[1]: bar(t[1], 103, 100), t[2]: bar(t[2], 102, 95),
                   t[3]: bar(t[3], 120, 80)})
    assert R.excursion(m, "BUY", D(100), t[0], t[3]) == (D(3), D(5), D(95), D(103))  # t[3] is after the exit
    assert R.excursion(m, "SELL", D(100), t[0], t[3]) == (D(5), D(3), D(95), D(103))


def test_end_to_end_appends_only_registers_first_and_reproduces_the_base(cache, pool, tmp_path,  # noqa: F811
                                                                          monkeypatch):
    monkeypatch.setattr(R, "DEVELOPMENT", ALL)
    out = tmp_path / "out"
    (out / "earlier_run").mkdir(parents=True)
    (out / "earlier_run" / "report.txt").write_text("frozen\n", encoding="utf-8")
    prior = json.dumps({"batch": "batch1", "status": "ok"}) + "\n"
    (out / "registry.jsonl").write_text(prior, encoding="utf-8")
    rules_before = sorted(store.RULES_DIR.glob("**/*")) if store.RULES_DIR.exists() else []

    folder = R.run_diagnostic(out, pool, cache_dir=cache, expected=None, require_prior=False)

    assert (out / "earlier_run" / "report.txt").read_text(encoding="utf-8") == "frozen\n"
    lines = (out / "registry.jsonl").read_text(encoding="utf-8").splitlines(keepends=True)
    assert lines[0] == prior
    new = [json.loads(x) for x in lines[1:]]
    assert [r["status"] for r in new] == ["registered"] * 5 + ["ok"] * 6
    assert [r["variant"] for r in new[:5]] == list(R.VARIANTS) == [r["variant"] for r in new[5:10]]
    assert all(r["batch"] == R.DIAG_ID and r["candidate"] is False and r["promoted"] is False
               and r["definition_hash"] == R.definition_hash() for r in new)
    reference = X.metrics(X.run(P1.BASE, pool, ALL), R.COSTS, primary=R.PRIMARY)
    assert (new[5]["closed"], new[5]["gross"]) == (reference.closed, str(reference.gross))
    setups = [json.loads(x) for x in (folder / "setups.jsonl").read_text(encoding="utf-8").splitlines()]
    assert R.phase_a_summary(setups) == json.loads((folder / "phase_a_summary.json").read_text(encoding="utf-8"))
    assert new[10]["setups"] == len(setups) and all(s["side"] in ("BUY", "SELL") for s in setups)
    assert json.loads((folder / "preservation.json").read_text(encoding="utf-8"))["after_problems"] == []
    assert "Not a strategy candidate" in (folder / "report.txt").read_text(encoding="utf-8")
    assert (sorted(store.RULES_DIR.glob("**/*")) if store.RULES_DIR.exists() else []) == rules_before


def test_the_diagnostic_refuses_without_the_prior_records(tmp_path, pool, monkeypatch):  # noqa: F811
    monkeypatch.setattr(X, "dataset_id", lambda cache_dir=None: P1.DATASET)
    (tmp_path / "registry.jsonl").write_text("", encoding="utf-8")
    with pytest.raises(PreservationError, match="missing"):
        R.run_diagnostic(tmp_path, pool, cache_dir=tmp_path)
    assert not list(tmp_path.glob(f"{R.DIAG_ID}_*"))
    assert (tmp_path / "registry.jsonl").read_text(encoding="utf-8") == ""


# --- the recorded run -------------------------------------------------------------------------------------------------

RECORDED = sorted(X.EXPERIMENT_DIR.glob(f"{R.DIAG_ID}_*"))
needs_record = pytest.mark.skipif(not RECORDED, reason="no recorded Rule 5 room diagnostic in this checkout")


def _mine():
    rows = [json.loads(x) for x in (X.EXPERIMENT_DIR / "registry.jsonl").read_text(encoding="utf-8").splitlines()]
    return [r for r in rows if r.get("batch") == R.DIAG_ID]


@needs_record
def test_the_recorded_diagnostic_is_registered_first_as_a_diagnostic_and_matches_this_code():
    mine = _mine()
    assert mine and all(r["candidate"] is False and r["promoted"] is False and r["kind"] == R.KIND for r in mine)
    assert all(r["dataset"] == P1.DATASET and r["rule_hash"] == "4f12017437a9" for r in mine)
    assert {r["definition_hash"] for r in mine} == {R.definition_hash()}
    statuses = [r["status"] for r in mine]
    assert statuses[:5] == ["registered"] * 5 and "registered" not in statuses[5:]
    assert json.loads((RECORDED[-1] / "preservation.json").read_text(encoding="utf-8"))["after_problems"] == []


@needs_record
def test_the_recorded_base_is_the_stored_batch_1_base_and_phase_a_reproduces():
    folder = RECORDED[-1]
    with (X.EXPERIMENT_DIR / P3.BATCH_1_RUN / "screening.csv").open(encoding="utf-8") as f:
        stored = next(r for r in csv.DictReader(f) if r["experiment"] == P1.BASE.id)
    with (folder / "variants.csv").open(encoding="utf-8") as f:
        base = next(r for r in csv.DictReader(f) if r["variant"] == R.BASE)
    assert (base["closed"], base["gross"]) == (stored["closed"], stored["gross"])
    setups = [json.loads(x) for x in (folder / "setups.jsonl").read_text(encoding="utf-8").splitlines()]
    assert R.phase_a_summary(setups) == json.loads((folder / "phase_a_summary.json").read_text(encoding="utf-8"))
    phase_a = next(r for r in _mine() if r["variant"] == "phase_a_blocked_setups")
    assert phase_a["setups"] == len(setups)


@needs_record
def test_the_12_october_case_reproduces_from_its_recorded_history():
    folder = RECORDED[-1]
    recorded = json.loads((folder / "case_20261012.json").read_text(encoding="utf-8"))
    assert R.case_study(folder / "case_20261012_history.json") == recorded
    assert recorded["not_evaluable"] == 0
