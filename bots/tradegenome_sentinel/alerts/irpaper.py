"""Paper trading for block rules (control panel phase 2, SB-3 §4d; owner 14 Dec 2026: "means Sentinel will deploy as
others like gold EMA").

The owner puts an approved rule version on paper from its control panel (Laravel `strategy_stage_changes`). The alerts
job, the one shared strategy runner, asks Laravel at most once a minute (`php artisan strategy:stages`: every version x
market whose newest stage is "paper"; paused ones are left out, so a pause takes effect at the next refresh) and, on each
new settled minute of that market, runs the rule (strategies/ir_eval.py, live mode) over the recorder's last 3 days:
  * one Telegram card per setup (doc 86): order placed (ready, with entry / SL / TP) -> in the trade -> result; an order
    that expires unfilled ends the card silently;
  * the paper record for the panel: storage/bot-sentinel/strategy-paper/v<version_id>__<market>.json = {since,
    updated_at, summary {trades, win_pct, net_r, avg_r}, trades [...]}, every closed trade since the stage began, with
    the bench's fees (strategies/bench.py priced).
Closed trades are kept in the alerts state (the 3-day window moves on; the record does not).
"""
from __future__ import annotations

import json
import time
from datetime import datetime, timezone
from pathlib import Path

from bots.tradegenome_sentinel.strategies import ir_eval, tracker

PAPER = tracker.REPO / "storage" / "bot-sentinel" / "strategy-paper"
REFRESH_S = 60
WINDOW_DAYS = 3
_stages: dict = {"at": 0.0, "rows": []}
_minutes: dict[str, tuple[int, dict]] = {}
_exports: dict[str, tuple[int, dict]] = {}


def stages(now_s: float | None = None, runner=None) -> list[dict]:
    """The paper entries, refreshed at most once a minute (the last good answer kept when Laravel can't answer)."""
    now_s = now_s or time.time()
    if now_s - _stages["at"] < REFRESH_S:
        return _stages["rows"]
    _stages["at"] = now_s
    if runner is None:
        from bots.tradegenome_sentinel.publiclab import draft
        runner = draft.artisan
    out = runner("strategy:stages")
    rows = out[0] if out and isinstance(out[0], list) else None
    if rows is not None:
        _stages["rows"] = [r for r in rows if r.get("stage") == "paper" and r.get("ir_file")]
    return _stages["rows"]


def export(path: str) -> dict | None:
    p = Path(path)
    try:
        mt = p.stat().st_mtime_ns
    except OSError:
        return None
    hit = _exports.get(path)
    if hit and hit[0] == mt:
        return hit[1]
    e = json.loads(p.read_text(encoding="utf-8"))
    _exports[path] = (mt, e)
    return e


def market_minutes(key: str, now: datetime) -> dict:
    """The recorder's settled minutes of the last WINDOW_DAYS (as the other engines read them), once per minute."""
    from bots.tradegenome_sentinel.alerts import ema5, store
    minute = int(now.timestamp()) // 60
    hit = _minutes.get(key)
    if hit and hit[0] == minute:
        return hit[1]
    root = store._live_dir(key)
    now_ms = int(now.timestamp() * 1000)
    mins = {t: v for t, v in ema5.recent_minutes(now, days=WINDOW_DAYS, root=root).items() if t < now_ms} if root else {}
    _minutes[key] = (minute, mins)
    return mins


def since_ms(row: dict) -> int:
    try:
        return int(datetime.fromisoformat(str(row["since"]).replace("Z", "+00:00")).timestamp() * 1000)
    except (KeyError, ValueError):
        return 0


def record(vid: int, market: str, since: int, closed: list[dict], folder: Path | None = None) -> Path:
    """The paper record for the panel (SB-3 §4d), with the bench's fees."""
    from bots.tradegenome_sentinel.strategies import bench
    ts = bench.priced(closed, market)
    n = len(ts)
    net = round(sum(t["r"] for t in ts), 2) if n else 0.0
    body = {"since": datetime.fromtimestamp(since / 1000, timezone.utc).isoformat(timespec="seconds") if since else None,
            "updated_at": datetime.now(timezone.utc).isoformat(timespec="seconds"),
            "summary": {"trades": n, "win_pct": round(100 * sum(t["status"] == "win" for t in ts) / n, 1) if n else None,
                        "net_r": net, "avg_r": round(net / n, 3) if n else None},
            "trades": ts}
    folder = folder or PAPER
    folder.mkdir(parents=True, exist_ok=True)
    p = folder / f"v{vid}__{market}.json"
    tmp = p.with_suffix(".tmp")
    tmp.write_text(json.dumps(body, indent=1), encoding="utf-8")
    tmp.replace(p)
    return p


def step(state: dict, row: dict, minutes: dict, now: datetime, send, folder: Path | None = None) -> list[str]:
    """One paper entry on the newest minutes: the cards to send (each once) and the record. `send(step, x)`."""
    e = export(row["ir_file"])
    if not e:
        return []
    vid = int(row["version_id"])
    st = state.setdefault(f"v{vid}", {"sent": [], "closed": {}})
    since = since_ms(row)
    newest = max(minutes) if minutes else None
    if newest is None or st.get("newest") == newest:
        return []
    st["newest"] = newest
    rows = ir_eval.past_ir(e["ir"], minutes, since_ms=max(since, min(minutes)), live=True)["setups"]
    sent, done = set(st["sent"]), []
    for x in rows:
        if x.get("conf_ms") is None or x["conf_ms"] < since:
            continue
        k = f"{vid}|{x['conf_ms']}"
        for name, due in (("ready", True), ("entered", x["status"] in ("open", "win", "loss")), ("result", x["status"] in ("win", "loss"))):
            if due and f"{k}|{name}" not in sent:
                sent.add(f"{k}|{name}")
                send(name, x, e)
                done.append(f"{k}|{name}")
        if x["status"] in ("win", "loss"):
            st["closed"][str(x["entry_ms"])] = x
    st["sent"] = sorted(sent)[-500:]
    if done or not (folder or PAPER).joinpath(f"v{vid}__{row['market']}.json").exists():
        record(vid, row["market"], since, sorted(st["closed"].values(), key=lambda t: t["entry_ms"]), folder)
    return done


def text(step_name: str, x: dict, e: dict, label: str) -> str:
    ir = e["ir"]
    side = "BUY" if x["side"] == "long" else "SELL"
    when = lambda ms: datetime.fromtimestamp(ms / 1000, timezone.utc).astimezone(tz=None).strftime("%H:%M")  # noqa: E731
    if step_name == "ready":
        return (f"{label} · {ir['name']} (paper)\n{side} {x.get('order', 'order')} at {x['entry']}"
                + (f" · SL {x['stop']}" if x.get("stop") else "") + (f" · TP {x['target']}" if x.get("target") else "")
                + f"\nSignal candle closed {when(x['conf_ms'])}. Paper only: no real order.")
    if step_name == "entered":
        return f"{label} · {ir['name']} (paper)\nIn the trade: {side} at {x['entry']} · SL {x['stop']}" + (f" · TP {x['target']}" if x.get("target") else "")
    r = float(x["net_pts"]) / abs(float(x["entry"]) - float(x["stop"])) if x.get("net_pts") and float(x["entry"]) != float(x["stop"]) else None
    return (f"{label} · {ir['name']} (paper)\nResult: {x['status']} at {x['exit']} ({x['exit_kind']})"
            + (f", {r:+.2f}R before fees" if r is not None else ""))
