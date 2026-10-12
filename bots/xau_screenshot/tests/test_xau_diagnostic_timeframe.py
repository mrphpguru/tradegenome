"""Timeframe diagnostic: an exploratory record, never a candidate. The rebuilt timeframes keep every price exact and
pass the canonical validation, the time mapping is the identity at 15 minutes (the canonical result, trade for trade),
the scaled distances follow the fixed square-root rule, prior records stay byte-identical (registration first), and
the recorded run matches this code."""
import csv
import json
from datetime import datetime, timedelta
from decimal import Decimal as D

import pytest

from bots.xau_screenshot.backtest import diagnostic_timeframe as T
from bots.xau_screenshot.backtest import experiment as X
from bots.xau_screenshot.backtest import experiment_plan as P1
from bots.xau_screenshot.backtest import experiment_plan_v3 as P3
from bots.xau_screenshot.backtest.experiment_plan3_run import PreservationError
from bots.xau_screenshot.backtest.history import Bar, validate
from bots.xau_screenshot.backtest.ladder import CLOSE_ALL, FIXED
from bots.xau_screenshot.backtest.ladder_backtest import LadderConfig, run_points
from bots.xau_screenshot.backtest.ladder_inputs import verified_minutes
from bots.xau_screenshot.config import CHART_TZ
from bots.xau_screenshot.rulebook import store
from bots.xau_screenshot.rulebook.builtin import V1

from test_xau_experiment import ALL, cache, pool  # noqa: F401
from test_xau_ladder_backtest import world  # noqa: F401

MIDNIGHT = datetime(2026, 1, 5, 0, 0, tzinfo=CHART_TZ)


def test_the_scaled_distances_follow_the_fixed_square_root_rule_and_nothing_else_changes():
    assert T.scaled_rules(15) == V1
    for tf, f in ((3, D("0.2").sqrt()), (5, (D(1) / 3).sqrt()), (60, D(2)), (240, D(4))):
        r = T.scaled_rules(tf)
        assert T.factor(tf) == f
        for k in T.DISTANCE_FIELDS:
            assert getattr(r, k) == (getattr(V1, k) * f).quantize(D("0.01"))
        changed = {k for k, v in r.to_dict().items() if V1.to_dict()[k] != v}
        assert changed == set(T.DISTANCE_FIELDS)
    assert (T.scaled_rules(60).min_room, T.scaled_rules(60).m3_points) == (D("20.00"), D("30.00"))


def test_the_definition_names_dataset_rulebook_and_every_configuration():
    d = T.definition()
    assert d["dataset"] == P1.DATASET and d["rule_hash"] == store.BUILTIN.hash == "4f12017437a9"
    assert [c["id"] for c in d["configs"]] == [c[0] for c in T.configs()]
    assert len(T.configs()) == 9 and ("tf15_v1.0", 15, "v1.0") in T.configs()
    assert not any(c[1] == 15 and c[2] == T.SCALED for c in T.configs())


def test_the_mapping_is_linear_aligned_and_reversible():
    for tf in T.TIMEFRAMES:
        m = T.Mapping(MIDNIGHT, tf)
        t = MIDNIGHT + timedelta(minutes=tf * 37)
        syn = m.to_synthetic(t)
        assert m.to_real(syn) == t and (syn - MIDNIGHT) == timedelta(minutes=15 * 37)
    assert T.Mapping(MIDNIGHT, 15).to_synthetic(MIDNIGHT + timedelta(hours=7)) == MIDNIGHT + timedelta(hours=7)


def _minutes(n, start=MIDNIGHT, skip=()):
    out = {}
    for i in range(n):
        if i in skip:
            continue
        t = start + timedelta(minutes=i)
        p = D(100) + D(i % 17) - D(i % 5) / 2
        out[t] = Bar(t, p, p + D("0.7"), p - D("0.4"), p + D("0.1"))
    return out


@pytest.mark.parametrize("tf", [3, 5, 15, 60, 240])
def test_built_candles_aggregate_real_minutes_and_pass_the_canonical_validation(tf):
    minutes = _minutes(480 + 240, skip={481})  # one minute missing: that bucket is dropped, never bridged
    b = T.build(tf, minutes, MIDNIGHT)
    assert b.incomplete == 1 and b.candles == (720 // tf) - 1
    v, candles, bars = validate(b.rows15, b.rows1)
    assert len(v.valid) == b.candles and not v.parity_mismatched
    real = {b.mapping.to_real(c.opened_at): c for c in candles}
    for start, c in real.items():
        group = [minutes[start + timedelta(minutes=k)] for k in range(tf)]
        assert (c.open, c.high, c.low, c.close) == (group[0].open, max(g.high for g in group),
                                                    min(g.low for g in group), group[-1].close)
    if tf < 15:
        last = sorted(bars)[-1]
        assert bars[last].open == bars[last].high == bars[last].low == bars[last].close  # flat padding at the close


def test_at_15_minutes_the_rebuilt_pipeline_is_the_canonical_one_trade_for_trade(world, monkeypatch):  # noqa: F811
    endpoint, now, data, _ = world
    monkeypatch.setattr(T, "DEVELOPMENT", ALL)
    v, _, minutes = validate(endpoint.rows["15"], endpoint.rows["1"], now)
    verified = verified_minutes(minutes, v.valid)
    origin = min(verified).replace(hour=0, minute=0)
    b = T.build(15, verified, origin)
    rebuilt = T.prepare_tf(b, V1, now, "tf15")
    canonical = run_points(data, LadderConfig(FIXED, CLOSE_ALL))
    mine = run_points(rebuilt, LadderConfig(FIXED, CLOSE_ALL))
    assert canonical.trades and [(t.signal_open, t.final) for t in mine.trades] == \
        [(t.signal_open, t.final) for t in canonical.trades]


def test_end_to_end_appends_only_registers_first_and_passes_the_identity_check(cache, pool, world, tmp_path,  # noqa
                                                                               monkeypatch):
    endpoint, now, _, _ = world
    monkeypatch.setattr(T, "DEVELOPMENT", ALL)
    v, _, minutes = validate(endpoint.rows["15"], endpoint.rows["1"], now)
    verified = verified_minutes(minutes, v.valid)
    source = lambda: (verified, min(verified).replace(hour=0, minute=0), now)  # noqa: E731
    out = tmp_path / "out"
    (out / "earlier_run").mkdir(parents=True)
    (out / "earlier_run" / "report.txt").write_text("frozen\n", encoding="utf-8")
    prior = json.dumps({"batch": "batch1", "status": "ok"}) + "\n"
    (out / "registry.jsonl").write_text(prior, encoding="utf-8")

    folder = T.run_diagnostic(out, pool, cache_dir=cache, expected=None, require_prior=False, timeframes=(15, 60),
                              source=source)

    assert (out / "earlier_run" / "report.txt").read_text(encoding="utf-8") == "frozen\n"
    lines = (out / "registry.jsonl").read_text(encoding="utf-8").splitlines(keepends=True)
    assert lines[0] == prior
    new = [json.loads(x) for x in lines[1:]]
    assert [r["status"] for r in new] == ["registered"] * 3 + ["ok"] * 4
    assert [r["variant"] for r in new[:3]] == ["tf15_v1.0", "tf60_v1.0", "tf60_sqrt_scaled"]
    assert all(r["batch"] == T.DIAG_ID and r["candidate"] is False and r["promoted"] is False
               and r["definition_hash"] == T.definition_hash() for r in new)
    assert new[-1]["variant"] == "timeframe_quality" and set(new[-1]["quality"]) == {"15", "60"}
    assert json.loads((folder / "preservation.json").read_text(encoding="utf-8"))["after_problems"] == []
    assert "Not a strategy candidate" in (folder / "report.txt").read_text(encoding="utf-8")


def test_the_diagnostic_refuses_without_the_prior_records(tmp_path, monkeypatch):
    monkeypatch.setattr(X, "dataset_id", lambda cache_dir=None: P1.DATASET)
    (tmp_path / "registry.jsonl").write_text("", encoding="utf-8")
    with pytest.raises(PreservationError, match="missing"):
        T.run_diagnostic(tmp_path, cache_dir=tmp_path)
    assert not list(tmp_path.glob(f"{T.DIAG_ID}_*"))
    assert (tmp_path / "registry.jsonl").read_text(encoding="utf-8") == ""


# --- the recorded run -------------------------------------------------------------------------------------------------

RECORDED = sorted(X.EXPERIMENT_DIR.glob(f"{T.DIAG_ID}_*"))
needs_record = pytest.mark.skipif(not RECORDED, reason="no recorded timeframe diagnostic in this checkout")


@needs_record
def test_the_recorded_diagnostic_is_registered_first_and_matches_this_code():
    rows = [json.loads(x) for x in (X.EXPERIMENT_DIR / "registry.jsonl").read_text(encoding="utf-8").splitlines()]
    mine = [r for r in rows if r.get("batch") == T.DIAG_ID]
    assert mine and all(r["candidate"] is False and r["promoted"] is False and r["kind"] == T.KIND for r in mine)
    assert all(r["dataset"] == P1.DATASET and r["rule_hash"] == "4f12017437a9" for r in mine)
    assert {r["definition_hash"] for r in mine} == {T.definition_hash()}
    statuses = [r["status"] for r in mine]
    assert statuses[:9] == ["registered"] * 9 and "registered" not in statuses[9:] and "failed" not in statuses
    assert json.loads((RECORDED[-1] / "preservation.json").read_text(encoding="utf-8"))["after_problems"] == []


@needs_record
def test_the_recorded_15_minute_row_is_the_stored_batch_1_base():
    with (X.EXPERIMENT_DIR / P3.BATCH_1_RUN / "screening.csv").open(encoding="utf-8") as f:
        stored = next(r for r in csv.DictReader(f) if r["experiment"] == P1.BASE.id)
    with (RECORDED[-1] / "variants.csv").open(encoding="utf-8") as f:
        tf15 = next(r for r in csv.DictReader(f) if r["config"] == "tf15_v1.0")
    assert (tf15["closed"], tf15["gross"]) == (stored["closed"], stored["gross"])
