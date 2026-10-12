"""The strategy experiment framework (research only): experiments run through the existing engine unchanged, never
touch the rulebook store, respect the period split and the holdout seal, filters read decision-time data only, costs
are an exact overlay on the recorded fills, and every attempt — failed ones included — is recorded."""
import json
from dataclasses import replace
from datetime import timedelta
from decimal import Decimal as D
from types import SimpleNamespace

import pytest

from bots.xau_screenshot.backtest import experiment as X
from bots.xau_screenshot.backtest import experiment_cli as C
from bots.xau_screenshot.backtest import experiment_plan as P
from bots.xau_screenshot.backtest.history import CACHE_FILES
from bots.xau_screenshot.backtest.ladder import STRUCTURAL
from bots.xau_screenshot.backtest.ladder_backtest import LadderConfig, prepare, run_points
from bots.xau_screenshot.models import Signal, StructureState
from bots.xau_screenshot.rulebook import store

from test_xau_ladder_backtest import world  # noqa: F401


@pytest.fixture(scope="module")
def pool(world):  # noqa: F811
    endpoint, now, _, _ = world
    calls = []

    def loader(version):
        calls.append(version.rules.min_room)
        return prepare(endpoint.rows["15"], endpoint.rows["1"], as_of=now, source="synthetic", version=version)

    p = X.DataPool(loader)
    p.calls = calls
    return p


ALL = X.Period("all", None, None)


def _middle(pool):
    pts = [p for p in pool.get(P.BASE.rules()).points if p.signal in (Signal.BUY, Signal.SELL)]
    return pts[len(pts) // 2].candle.opened_at


def _same(a, b):
    return [(t.signal_open, t.final) for t in a.trades] == [(t.signal_open, t.final) for t in b.trades]


# --- the engine, the rulebook and the store are untouched ----------------------------------------------------------


def test_the_baseline_experiment_is_exactly_the_ladder_backtest(pool, world):  # noqa: F811
    _, _, data, reference = world
    er = X.run(P.BASE, pool, ALL)
    assert _same(er.result, reference) and er.result.trades
    assert er.result.version.rules == data.rules and er.result.version.id == "v1.0"


def test_experiments_never_reach_the_rulebook_store(pool, tmp_path):
    before = sorted(store.RULES_DIR.glob("**/*")) if store.RULES_DIR.exists() else []
    for exp in P.BATCH_1:
        X.run(exp, pool, ALL)
    after = sorted(store.RULES_DIR.glob("**/*")) if store.RULES_DIR.exists() else []
    assert after == before
    from bots.xau_screenshot.rulebook import current

    active = current().version
    assert active.id == "v1.0" and active.rules == P.BASE.rules()


def test_every_batch_configuration_is_a_valid_rule_set_with_its_own_hash():
    hashes = {e.config_hash for e in P.BATCH_1}
    assert len(hashes) == len(P.BATCH_1)
    assert P.BATCH_1[0].rules() == store.BUILTIN.rules
    e1 = next(e for e in P.BATCH_1 if e.id == "e1_only").rules()
    assert (e1.e1_qty, e1.e2_qty, e1.e3_qty) == (D("0.30"), D("0"), D("0"))
    assert next(e for e in P.BATCH_1 if e.id == "stop8").rules().initial_stop == D("8.00")
    with pytest.raises(X.ExperimentError, match="Milestones must increase"):
        X.Experiment("bad", "x", "x", (("m1_points", "20.00"),)).rules()
    with pytest.raises(X.ExperimentError, match="locked"):
        X.Experiment("bad", "x", "x", (("ema_length", "8"),)).rules()  # the six rules stay locked
    with pytest.raises(X.ExperimentError, match="unknown filter"):
        X.Experiment("bad", "x", "x", entry_filter="nope").rules()
    with pytest.raises(X.ExperimentError, match="takes exactly"):
        X.Experiment("bad", "x", "x", entry_filter="not_range").rules()  # its values must be in the plan
    assert P.plan_hash() == P.plan_hash()


def test_one_factor_changes_only_its_own_rule_value():
    base = store.BUILTIN.rules.to_dict()
    for exp in P.BATCH_1[1:]:
        changed = {k for k, v in exp.rules().to_dict().items() if base[k] != v}
        assert changed == {k for k, _ in exp.overrides}, exp.id


# --- periods and the holdout seal -----------------------------------------------------------------------------------


def test_the_holdout_is_sealed_except_for_one_named_finalist(pool):
    with pytest.raises(X.SealedPeriod):
        X.run(P.BASE, pool, P.HOLDOUT)
    with pytest.raises(X.SealedPeriod):
        X.run(P.BASE, pool, P.HOLDOUT, unseal="finalist:room15")
    X.run(P.BASE, pool, P.HOLDOUT, unseal="finalist:base")


def test_periods_partition_the_signals_chronologically(pool):
    cut = _middle(pool)
    a = X.run(P.BASE, pool, X.Period("a", None, cut))
    b = X.run(P.BASE, pool, X.Period("b", cut, None))
    full = X.run(P.BASE, pool, ALL)
    assert a.result.trades and b.result.trades
    assert all(t.signal_open < cut for t in a.result.trades) and all(t.signal_open >= cut for t in b.result.trades)
    for side in ("BUY", "SELL"):
        assert a.result.signals[side] + b.result.signals[side] == full.result.signals[side]


def test_the_plan_periods_are_contiguous_and_the_holdout_comes_last():
    assert P.DEVELOPMENT.end == P.VALIDATION.start and P.VALIDATION.end == P.HOLDOUT.start
    assert P.HOLDOUT.sealed and not P.DEVELOPMENT.sealed and not P.VALIDATION.sealed
    assert P.DEV_THIRDS[0].end == P.DEV_THIRDS[1].start and P.DEV_THIRDS[-1].end == P.DEVELOPMENT.end


# --- filters --------------------------------------------------------------------------------------------------------


def test_efficiency_ratio_values():
    assert X.efficiency_ratio([D(0), D(1), D(2), D(3)]) == 1
    assert X.efficiency_ratio([D(0), D(1), D(0), D(1)]) == D(1) / 3
    assert X.efficiency_ratio([D(5)] * 5) == 0


@pytest.mark.parametrize("name", sorted(X.FILTERS))
def test_filters_only_remove_signals_and_read_no_later_candle(pool, name):
    base = pool.get(P.BASE.rules())
    exp = next(e for e in P.BATCH_1 if e.entry_filter == name)
    params = dict(exp.filter_params)
    er = X.run(exp, pool, ALL)
    full = X.run(P.BASE, pool, ALL)
    assert sum(er.result.signals.values()) + sum(er.filtered.values()) == sum(full.result.signals.values())
    kept = {t.signal_open for t in er.result.trades}
    signals = {p.candle.opened_at for p in base.points if p.signal in (Signal.BUY, Signal.SELL)}
    assert kept <= signals
    keep = X.FILTERS[name]
    for p in [p for p in base.points if p.signal in (Signal.BUY, Signal.SELL)][:12]:
        i = base.candles.index(p.candle)
        cut = replace(base, candles=base.candles[: i + 1])  # nothing after the signal candle exists
        assert keep(cut, p, params) == keep(base, p, params)


def test_strict_structure_keeps_only_hh_hl_buys(pool):
    from bots.xau_screenshot.backtest.replay import evaluate_window, WINDOW

    base = pool.get(P.BASE.rules())
    for p in [p for p in base.points if p.signal is Signal.BUY][:20]:
        ev, _ = evaluate_window(base.context(p.candle.opened_at, WINDOW - 1), p.entry_price, base.rules.min_room)
        assert X.strict_structure(base, p, {}) == (ev.structure is StructureState.HH_HL)


# --- costs and metrics ----------------------------------------------------------------------------------------------


def test_costs_are_exact_on_the_recorded_fills():
    from test_xau_ladder_analysis import crafted

    trade, _, _ = crafted("BUY", [(0, 0, 0, 0), (0, 5.5, 0, 5.2), (5.2, 5.2, -5, -5)])  # +5 booked, m1 stop
    got = [(e.kind, e.price, e.qty) for e in X.fills(trade)]
    assert got == [("fill", D("4000.00"), D("0.30")), ("book", D("4005.00"), D("0.09")),
                   ("stop", D("3995.00"), D("0.21"))]
    assert trade.final.realized == D("-0.60") and X.filled_lots(trade) == D("0.30")
    assert P.COST_A.cost(trade) == (D("1200.00") + D("360.45") + D("838.95")) * D("0.0002") + D("0.10") * D("0.60")
    assert P.GROSS.cost(trade) == 0


def test_exits_conserve_the_filled_quantity_for_every_closed_trade(pool):
    for t in X.run(P.BASE, pool, ALL).result.trades:
        if t.end == "closed":
            exits = sum(e.qty for e in X.fills(t) if e.kind != "fill")
            assert exits == X.filled_lots(t) == t.final.filled_qty


def _stub(nets, lots="0.30"):
    t0 = __import__("datetime").datetime(2026, 1, 1)
    return [SimpleNamespace(final=SimpleNamespace(realized=D(n), events=(
        SimpleNamespace(kind="fill", qty=D(lots), price=D("4000")),)), exit_at=t0 + timedelta(hours=i),
        signal_open=t0 + timedelta(hours=i), rules=SimpleNamespace(contract_size=D("1.0"))) for i, n in enumerate(nets)]


def test_drawdown_streak_profit_factor_and_averages():
    m = X._cost_metrics(_stub(["3", "-1", "-2", "0", "4", "-5", "1"]), P.GROSS)
    assert m.net == 0 and m.expectancy == 0
    assert m.max_drawdown == D("-5")  # peak 3 → 0, then 4 → -1
    assert m.losing_streak == 3  # -1, -2, 0 (a zero result is not a win)
    assert m.profit_factor == D(8) / D(8) and m.avg_win == D(8) / 3 and m.avg_loss == D(-8) / 4
    assert m.per_lot == 0 and m.win_rate == 3 / 7


def test_wilson_and_the_multiple_testing_adjustment():
    lo, hi = X.wilson(60, 100)
    assert round(lo, 3) == 0.502 and round(hi, 3) == 0.691
    assert X.bonferroni_z(1) == pytest.approx(1.95996, abs=1e-4)
    lo15, hi15 = X.wilson(60, 100, X.bonferroni_z(15))
    assert lo15 < lo and hi15 > hi
    assert X.wilson(0, 0) == (0.0, 0.0)


def test_promotion_rule(pool):
    base = X.metrics(X.run(P.BASE, pool, ALL), P.COSTS, primary=P.PRIMARY)
    assert X.promising(base, base, P.PRIMARY) == (False, "baseline")
    a = base.cost(P.PRIMARY)
    better = replace(base, experiment="x", closed=150, costs=tuple(
        replace(c, per_lot=c.per_lot + 1) if c.cost == P.PRIMARY else c for c in base.costs))
    assert X.promising(better, base, P.PRIMARY) == (True, "promising")
    few = replace(better, closed=99)
    assert X.promising(few, base, P.PRIMARY)[1].startswith("too few")
    deep = replace(better, costs=tuple(replace(c, max_drawdown=a.max_drawdown * D("1.3") - 1)
                                       if c.cost == P.PRIMARY else c for c in better.costs))
    assert "drawdown" in X.promising(deep, base, P.PRIMARY)[1]


def test_metrics_milestones_come_from_the_journey_events(pool):
    from bots.xau_screenshot.backtest import ladder_journey as J

    er = X.run(P.BASE, pool, ALL)
    m = X.metrics(er, P.COSTS, primary=P.PRIMARY)
    rows = {r.key: r.count for r in next(s for s in J.journey_report(er.result).sides if s.side == J.ALL).rows}
    assert m.milestones["m1"] == rows["m1"] and m.milestones["never"] + m.milestones["m1"] == m.closed
    assert m.gross == m.cost("gross").net


def test_the_data_pool_replays_each_room_once(pool):
    pool.calls.clear()
    pool._by_room.clear()
    for exp in P.BATCH_1:
        X.run(exp, pool, ALL)
    assert sorted(pool.calls) == [D("10.00"), D("15.00"), D("20.00")]
    r15 = X.run(next(e for e in P.BATCH_1 if e.id == "room15"), pool, ALL)
    assert r15.result.data.rules.min_room == D("15.00")
    assert all(t.rules.min_room == D("15.00") for t in r15.result.trades)


# --- reports and the registry ---------------------------------------------------------------------------------------


@pytest.fixture
def cache(tmp_path, world):  # noqa: F811
    endpoint, _, _, _ = world
    for res, name in CACHE_FILES.items():
        rows = endpoint.rows[res]
        (tmp_path / name).write_text(json.dumps({"rows": rows, "from": "a", "to": "2026-01-01T00:00:00",
                                                 "downloaded_at": "2026-01-01T00:00:00"}), encoding="utf-8")
    return tmp_path


def test_a_different_dataset_is_refused(cache, pool, tmp_path):
    with pytest.raises(C.DatasetMismatch):
        C.screen(tmp_path / "out", pool, cache_dir=cache)


def test_screening_records_every_attempt_including_failures(cache, pool, tmp_path, monkeypatch):
    monkeypatch.setattr(P, "DEVELOPMENT", ALL)
    batch = (P.BASE, next(e for e in P.BATCH_1 if e.id == "stop8"),
             X.Experiment("broken", "x", "invalid on purpose", (("m1_points", "20.00"),)),
             X.Experiment("structural", "C", "Structural", policy=STRUCTURAL))
    out = tmp_path / "out"
    folder = C.screen(out, pool, batch, cache_dir=cache, expected=None)
    registry = [json.loads(x) for x in (out / "registry.jsonl").read_text(encoding="utf-8").splitlines()]
    assert [r["experiment"]["id"] for r in registry] == ["base", "stop8", "broken", "structural"]
    assert [r["status"] for r in registry] == ["ok", "ok", "failed", "ok"]
    text = (folder / "screening.txt").read_text(encoding="utf-8")
    assert "broken         FAILED — ExperimentError" in text and "Validation and holdout were not run" in text
    rows = (folder / "screening.csv").read_text(encoding="utf-8").splitlines()
    assert len(rows) == 1 + 3
    assert (folder / "rules_v1.0.json").exists() and (folder / "experiment_stop8.json").exists()
    assert not list(folder.glob("rules_exp*")) and json.loads((folder / "configs.json").read_text())["dataset"]
    C.screen(out, pool, batch[:1], cache_dir=cache, expected=None, name="again")
    assert len((out / "registry.jsonl").read_text(encoding="utf-8").splitlines()) == 5  # appended, never rewritten


def test_the_baseline_freeze_is_reproducible(cache, pool, tmp_path, monkeypatch, world):  # noqa: F811
    monkeypatch.setattr(P, "DEVELOPMENT", ALL)
    _, _, _, reference = world
    a = C.baseline(tmp_path / "a", pool, cache, expected=None)
    b = C.baseline(tmp_path / "b", pool, cache, expected=None)
    assert a.name == b.name and (a / "trades.jsonl").read_bytes() == (b / "trades.jsonl").read_bytes()
    assert (a / "baseline.txt").read_text(encoding="utf-8") == (b / "baseline.txt").read_text(encoding="utf-8")
    manifest = json.loads((a / "manifest.json").read_text(encoding="utf-8"))
    assert manifest["rule_set"] == "v1.0" and manifest["rule_hash"] == store.BUILTIN.hash
    trades = [json.loads(x) for x in (a / "trades.jsonl").read_text(encoding="utf-8").splitlines()]
    assert len(trades) == len(reference.trades)
    assert sum(D(t["realized"]) for t in trades if t["end"] == "closed") == \
        sum(t.final.realized for t in reference.trades if t.end == "closed")
    assert all(t["events"] for t in trades)


def test_experiment_snapshots_cannot_be_imported_into_the_rulebook(tmp_path):
    from bots.xau_screenshot.rulebook.model import RuleError
    from bots.xau_screenshot.rulebook.store import parse_document

    for exp in P.BATCH_1[1:]:
        path = X.write_snapshot(exp, tmp_path)
        doc = json.loads(path.read_text(encoding="utf-8"))
        assert doc["rule_hash"] == exp.rules().hash and doc["experiment"]["id"] == exp.id
        with pytest.raises(RuleError, match="not a rulebook file"):
            parse_document(doc)
    assert (tmp_path / "experiment_e1_only.json").exists()  # a 0 quantity is fine here, never in the rulebook
