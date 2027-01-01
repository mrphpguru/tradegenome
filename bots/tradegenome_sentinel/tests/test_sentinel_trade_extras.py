"""Phase 1 trade report (owner 1 Jan 2027): an older run's trades get their level and best move by running the rule again."""
from __future__ import annotations

from bots.tradegenome_sentinel.strategies import bench, ir_eval, trade_extras
from bots.tradegenome_sentinel.tests.test_sentinel_marks import MIN, _sweep_rule, ms


def test_an_older_runs_trades_get_their_level_and_best_move():
    f, t0 = {}, ms(2026, 1, 13, 19)
    for k in range(240):
        f[t0 + k * MIN] = (3712.0, 3713.0, 3711.0, 3712.0)
    f[t0 + 30 * MIN] = (3745.0, 3751.0, 3744.0, 3746.0)  # the sweep of 3750 -> sell
    f[t0 + 120 * MIN] = (3701.0, 3702.0, 3690.0, 3695.0)  # the target is reached
    rule = _sweep_rule(["round:50"])
    stored = [{k: v for k, v in t.items() if k not in ("level", "mfe_r")}
              for t in bench.priced(ir_eval.past_ir(rule, f, since_ms=t0 - 3_600_000)["setups"], "xau", minutes=f, ir=rule)]
    assert stored and "level" not in stored[0]
    got = trade_extras.extras(rule, "xau", stored, minutes_of=lambda mk, lo, hi: f)
    one = got[str(stored[0]["conf_ms"])]
    assert {k: one[k] for k in ("level", "mfe_r")} == {"level": "round number 3750", "mfe_r": 0.56}  # sold 3712, stop 3751, lowest 3690 before the 3700 target: 22 of 39 points
