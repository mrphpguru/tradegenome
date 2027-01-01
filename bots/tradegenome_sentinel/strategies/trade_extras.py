"""The trade report's extras for a backtest made before each trade's level and best move were recorded (phase 1 trade
report, owner 1 Jan 2027). The rule is run again over the run's own days (the same engine gives the same trades: matched
by signal time) and, for each stored trade, its level (ir_eval level), best move your way in R (bench.priced mfe_r)
and the market around it (strategies/trade_context.py ctx_*)
are written beside the run: storage/bot-sentinel/strategy-test-runs/run-<id>-extras.json = {"trades": {conf_ms: {level, mfe_r}}}.
Laravel's TradeReport reads it when the stored trades lack them. Nothing in the stored result changes.

    python -m bots.tradegenome_sentinel.strategies.trade_extras <run id> [<run id> …]
"""
from __future__ import annotations

import json
import sys
from pathlib import Path

from bots.tradegenome_sentinel.strategies import bench, ir_eval, tracker

FOLDER = tracker.REPO / "storage" / "bot-sentinel" / "strategy-test-runs"
DAY_MS = 86_400_000


def extras(ir: dict, market: str, trades: list[dict], minutes_of=None) -> dict:
    """{conf_ms (str): {"level", "mfe_r"}} for the stored trades that the rule finds again."""
    ts = [t for t in trades if t.get("entry_ms") and t.get("conf_ms")]
    if not ts:
        return {}
    lo, hi = min(int(t["entry_ms"]) for t in ts), max(int(t.get("exit_ms") or t["entry_ms"]) for t in ts) + DAY_MS
    mk = ir_eval.MARKET.get(market, market)
    f = (minutes_of or bench.load_minutes)(mk, lo - max(ir_eval.warm_days(ir) + 2, 30) * DAY_MS, hi)  # 30: the context reads 20 days of ranges and the 1-hour EMA(200)
    rows = ir_eval.past_ir(ir, f, since_ms=lo - DAY_MS)["setups"]
    from bots.tradegenome_sentinel.strategies import trade_context
    priced = bench.priced(rows, mk, minutes=f, ir=ir)
    found = {str(t["conf_ms"]): t for t in trade_context.add(priced, f, mk, ir) if t.get("conf_ms") is not None}
    keys = ("level", "mfe_r", *trade_context.KEYS)
    return {str(t["conf_ms"]): {k: found[str(t["conf_ms"])].get(k) for k in keys} for t in ts if str(t["conf_ms"]) in found}


def for_run(run_id: int, conn=None, folder: Path | None = None) -> Path:
    from bots.tradegenome_sentinel.store import db
    own = conn is None
    conn = conn or db.connect()
    try:
        cur = conn.cursor()
        cur.execute("SELECT r.market, r.result, v.ir FROM strategy_test_runs r JOIN strategy_versions v ON v.id = r.strategy_version_id WHERE r.id = %s", (run_id,))
        market, result, ir = cur.fetchone()
    finally:
        if own:
            conn.close()
    d = folder or FOLDER
    res = json.loads(result or "{}")
    trades = res.get("trade_list")
    if not isinstance(trades, list):
        trades = json.loads((d / f"run-{run_id}.json").read_text(encoding="utf-8")).get("trade_list") or []
    body = {"run": run_id, "trades": extras(json.loads(ir), market, trades)}
    p = d / f"run-{run_id}-extras.json"
    p.write_text(json.dumps(body), encoding="utf-8")
    return p


if __name__ == "__main__":
    for a in sys.argv[1:]:
        p = for_run(int(a))
        print(p, len(json.loads(p.read_text())["trades"]), "trades")
