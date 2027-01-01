"""Why a rule's trades lose and why they win (the phase 1 trade report of the plan "From idea to paper", owner 1 Jan 2027:
"analyse all losing trades and find the cause … analysis on winning trade"). Learning days only, by code: the trades pass
through exam_guard.learning_only first, so a report never sees an exam day unless the scoring pipeline asks (allow).

    report(trades, tz="Asia/Kolkata", who="report", allow=None) -> {"trades", "net_r", "hidden", "splits": {name: [rows]}}
    trades: priced trades (bench.priced: entry_ms, exit_ms, side, exit_kind, r, level, mfe_r); each split row {key, n, r, won}.
Laravel's App\Domain\Strategy\Support\TradeReport shows the same report on the rule page.
"""
from __future__ import annotations

from collections import defaultdict
from datetime import datetime
from zoneinfo import ZoneInfo

from bots.tradegenome_sentinel.strategies import exam_guard


def _rows(trades: list[dict], key) -> list[dict]:
    g: dict = defaultdict(list)
    for t in trades:
        g[key(t)].append(float(t.get("r") or 0.0))
    return [{"key": k, "n": len(v), "r": round(sum(v), 2), "won": round(100 * sum(x > 0 for x in v) / len(v))} for k, v in sorted(g.items(), key=lambda kv: str(kv[0]))]


def report(trades: list[dict], tz: str = "Asia/Kolkata", who: str = "report", allow: str | None = None, now_ms: int | None = None, log=None) -> dict:
    seen = exam_guard.learning_only(trades, who, allow, now_ms, log)
    z = ZoneInfo(tz)
    when = lambda t: datetime.fromtimestamp(int(t["entry_ms"]) / 1000, z)  # noqa: E731
    mins = lambda t: round((int(t.get("exit_ms") or t["entry_ms"]) - int(t["entry_ms"])) / 60_000)  # noqa: E731
    return {"trades": len(seen), "net_r": round(sum(float(t.get("r") or 0.0) for t in seen), 2), "hidden": len(trades) - len(seen),
            "splits": {"hour": _rows(seen, lambda t: f"{when(t):%H}:xx"), "side": _rows(seen, lambda t: t.get("side")),
                       "exit": _rows(seen, lambda t: t.get("exit_kind") or "?"), "weekday": _rows(seen, lambda t: f"{when(t):%a}"),
                       "time_in_trade": _rows(seen, lambda t: "under 10 min" if mins(t) < 10 else "10-60 min" if mins(t) <= 60 else "over 60 min"),
                       "level": _rows(seen, lambda t: t.get("level") or "not named"),
                       "best_move": _rows(seen, lambda t: "?" if t.get("mfe_r") is None else "under +0.5R" if t["mfe_r"] < 0.5 else "+0.5R to +1R" if t["mfe_r"] < 1 else "+1R to +2R" if t["mfe_r"] < 2 else "+2R or more"),
                       "half": _rows(seen, lambda t: "first half" if seen and int(t["entry_ms"]) < (int(seen[0]["entry_ms"]) + int(seen[-1]["entry_ms"])) / 2 else "second half")}}
