"""Strategy library (doc 48): the standard measures, the format check (frozen versions, sealed periods, folder ids),
the like-for-like key, and the review write staying inside the library."""
from __future__ import annotations

import json

import pytest

from bots.tradegenome_sentinel.library import metrics, server, store


def _t(i, side, result, net, entry="2026-03-02T10:00:00Z", exit_="2026-03-02T10:30:00Z", risk="10"):
    return {"id": f"T{i:03d}", "signal": f"{side}-20260302T{i:04d}", "side": side, "entry_time": entry, "exit_time": exit_,
            "entry": "100", "exit": "110", "stop": "90", "target": "110", "risk_pts": risk, "result": result,
            "net_pts": net, "net_usd": str(float(net) * 0.4), "fees_pts": "1", "minutes": 30}


def test_measures_breakeven_drawdown_streak_and_splits():
    trades = [_t(1, "long", "win", "9"), _t(2, "long", "loss", "-11"), _t(3, "short", "loss", "-11"),
              _t(4, "short", "win", "9", entry="2026-04-01T13:00:00Z", exit_="2026-04-01T13:20:00Z")]
    m = metrics.measures(trades)
    assert (m["trades"], m["wins"], m["losses"], m["win_pct"]) == (4, 2, 2, 50.0)
    assert m["breakeven_win_pct"] == 55.0  # 11 / (9 + 11)
    assert m["total_net_pts"] == -4.0 and m["avg_net_r"] == -0.1
    assert m["worst_losing_streak"] == 2
    assert m["max_drawdown_usd"] == 8.8  # peak 3.6 → trough −5.2
    assert m["profit_factor"] == round(18 / 22, 2)
    assert m["by_side"]["long"]["trades"] == 2 and m["by_session"]["London"]["trades"] == 3
    assert set(m["by_month"]) == {"2026-03", "2026-04"}


def test_win_that_loses_after_fees_has_no_breakeven():
    m = metrics.measures([_t(1, "long", "win", "-0.2"), _t(2, "long", "loss", "-1.1")])
    assert m["breakeven_win_pct"] is None and m["breakeven_note"] == "a win still loses money after fees"


def test_empty_run():
    assert metrics.measures([]) == {"trades": 0}


def _lib(tmp_path, period="development"):
    e = tmp_path / "entries" / "demo"
    v = e / "versions" / "0.1"
    r = v / "runs" / "r1"
    r.mkdir(parents=True)
    store.write(e / "entry.json", {"id": "demo", "kind": "strategy", "name": "Demo", "status": "tested", "focus_run": "0.1/r1"})
    store.write(v / "version.json", {"id": "0.1", "rules": "buy dips", "parameters": {"stop": 10}})
    store.write(r / "run.json", {"id": "r1", "entry": "demo", "version": "0.1", "market": "xau", "timeframe": "3M",
                                 "period": {"name": period, "from": "2026-02-19T00:00:00Z", "to": "2026-06-24T00:00:00Z"},
                                 "costs": {"fee_per_fill": "0.0001", "slippage_pts": "0"}, "data": {"sha256": "abc"}})
    store.write(r / "trades.json", {"trades": [_t(1, "long", "win", "9"), _t(2, "short", "loss", "-11")]})
    return tmp_path


def test_build_writes_measures_fingerprint_and_key(tmp_path):
    root = _lib(tmp_path)
    errs, warns, n = store.build(root)
    assert (errs, warns, n) == ([], [], 1)
    run = store.read(root / "entries/demo/versions/0.1/runs/r1/run.json")
    assert run["measures"]["trades"] == 2 and len(run["comparable_key"]) == 10
    assert store.read(root / "entries/demo/versions/0.1/version.json")["fingerprint"]


def test_rules_frozen_once_a_version_has_runs(tmp_path):
    root = _lib(tmp_path)
    store.build(root)
    vp = root / "entries/demo/versions/0.1/version.json"
    v = store.read(vp)
    v["parameters"]["stop"] = 12
    store.write(vp, v)
    errs, _ = store.check(root)
    assert any("make a new version" in e for e in errs)


def test_sealed_period_warns_and_bad_ids_fail(tmp_path):
    root = _lib(tmp_path, period="holdout")
    errs, warns = store.check(root)
    assert errs == [] and any("sealed holdout" in w for w in warns)
    store.write(root / "entries/demo/entry.json", {"id": "other", "kind": "idea", "name": "x", "status": "tested"})
    errs, _ = store.check(root)
    assert any("folder name" in e for e in errs) and any("kind" in e for e in errs)


def test_comparable_key_changes_with_costs():
    a = {"market": "xau", "timeframe": "3M", "period": {"from": "a", "to": "b"}, "costs": {"slippage_pts": "0"}, "data": {}}
    b = json.loads(json.dumps(a))
    b["costs"]["slippage_pts"] = "0.10"
    assert store.comparable_key(a) != store.comparable_key(b)


def test_review_write_stays_inside_the_library(tmp_path, monkeypatch):
    root = _lib(tmp_path)
    monkeypatch.setattr(store, "ROOT", root)
    out = server.save_review({"who": "owner", "run": "entries/demo/versions/0.1/runs/r1", "signal": "long-20260302T0001",
                              "verdict": "match", "note": "clean"})
    doc = store.read(root / "entries/demo/versions/0.1/reviews/owner.json")
    assert doc["signals"]["long-20260302T0001"]["verdict"] == "match" and out["saved"]
    with pytest.raises(ValueError):
        server.save_review({"who": "owner", "run": "../../etc", "signal": "x", "verdict": "match"})
    with pytest.raises(ValueError):
        server.save_review({"who": "../x", "run": "entries/demo/versions/0.1/runs/r1", "signal": "x", "verdict": "match"})
    server.save_review({"who": "owner", "run": "entries/demo/versions/0.1/runs/r1", "signal": "long-20260302T0001",
                        "verdict": None, "note": ""})
    assert store.read(root / "entries/demo/versions/0.1/reviews/owner.json")["signals"] == {}
