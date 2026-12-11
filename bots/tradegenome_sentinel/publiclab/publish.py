"""The public strategy lab's publisher (doc 111, contract contracts/public_lab.schema.json).

Writes the ready-made files the public site reads: index.json (every strategy x market), strategy/<id>__<market>.json
(rules, test numbers, closed paper trades) and replay/<id>__<market>__<entry ms>.json (1-minute bars + the engine's own
story, for the replay and the "Would you take it?" challenge). Education only (doc 111 §6, memory truth-lab):

  · a paper trade is published only once closed AND older than its venue's lag (config/public_lab.json: NSE / MCX 30
    days, SEBI circular 8 May 2026; CoinDCX 1 day); replay bars never reach past that cut;
  · no money of the owner's: no real trades, wallets, quantities or USD; R and points only;
  · every text field passes guard.check() (forbidden words), or nothing is written for that strategy.

Inputs are read, never changed: strategies/registry.json, the strategy-stats job's answers (doc 110 §4), the stored
1-minute bars (store/instrument_bars) and the market viewer's /api/story (the engine's own story, doc 102).
"""
from __future__ import annotations

import json
import os
import pickle
import time
import urllib.parse
import urllib.request
from datetime import UTC, datetime
from decimal import Decimal
from pathlib import Path

from bots.tradegenome_sentinel import appmap, markets
from bots.tradegenome_sentinel.publiclab import guard
from bots.tradegenome_sentinel.strategies import tracker

REPO = Path(__file__).resolve().parents[3]
CONFIG = REPO / "config" / "public_lab.json"
OUT = REPO / "storage" / "bot-sentinel" / "public"
DAY_MS = 86_400_000
NO_PUBLIC_ENGINES = {"rsi5232"}
RENAME = {"Best": "Furthest in favour"}  # story fact names (doc 102) → words allowed in public (guard.py)  # option legs and premiums: not on the public site in wave 1


def config(path: Path = CONFIG) -> dict:
    return json.loads(path.read_text(encoding="utf-8"))


def tag(venue: str, cfg: dict) -> dict:
    return {"label": cfg["lag_label"][venue], "lag_days": int(cfg["lag_days"][venue]),
            "rule_link": cfg["rule_link"] if venue in ("nse", "mcx") else None, "disclaimer": cfg["disclaimer"]}


def cut_ms(venue: str, now_ms: int, cfg: dict) -> int:
    """Nothing at or after this instant may be public for this venue."""
    return now_ms - int(cfg["lag_days"][venue]) * DAY_MS


def _f(v) -> float | None:
    try:
        return None if v is None else round(float(v), 4)
    except (TypeError, ValueError):
        return None


def _dec(v) -> str | None:
    if v is None:
        return None
    try:
        return format(Decimal(str(v)).normalize(), "f")
    except ArithmeticError:
        return None


def trade_r(t: dict) -> float | None:
    if t.get("r") is not None:
        return _f(t["r"])
    try:
        return round(float(t["net_pts"]) / float(t["risk_pts"]), 4) if t.get("net_pts") is not None and float(t["risk_pts"]) else None
    except (KeyError, TypeError, ValueError, ZeroDivisionError):
        return None


def public_trades(rows: list[dict], cut: int) -> list[dict]:
    """Closed paper trades that ended before the cut, oldest first."""
    out = []
    for t in rows or []:
        if t.get("skipped") or t.get("status") not in ("win", "loss", "flat") or not t.get("exit_ms") or not t.get("entry_ms"):
            continue
        if int(t["exit_ms"]) >= cut:
            continue
        out.append({"entry_ms": int(t["entry_ms"]), "exit_ms": int(t["exit_ms"]),
                    "side": "long" if t.get("side") in ("long", "buy") else "short",
                    "entry": _dec(t.get("entry")), "stop": _dec(t.get("stop")), "target": _dec(t.get("target")),
                    "exit": _dec(t.get("exit")), "result": t["status"], "r": trade_r(t), "replay": None})
    return sorted(out, key=lambda x: x["entry_ms"])


def stats_of(trades: list[dict]) -> dict:
    rs = [t["r"] for t in trades if t["r"] is not None]
    streak = worst = 0
    for t in trades:
        streak = streak + 1 if t["result"] == "loss" else 0
        worst = max(worst, streak)
    wins = sum(1 for t in trades if t["result"] == "win")
    return {"trades": len(trades), "wins": wins, "win_pct": round(100 * wins / len(trades), 1) if trades else None,
            "net_r": round(sum(rs), 2) if rs else None, "avg_r": round(sum(rs) / len(rs), 3) if rs else None,
            "worst_losing_streak": worst if trades else None, "fees_included": True}


def backtest_stats(base: dict | None) -> dict:
    s = (base or {}).get("stats") or {}
    return {"trades": int(s.get("trades") or 0), "wins": int(s.get("wins") or 0), "win_pct": _f(s.get("win_pct")),
            "net_r": _f(s.get("net_r")), "net_pts": _f(s.get("net_pts")), "worst_losing_streak": s.get("worst_streak"),
            "fees_included": True}


def story(market_key: str, engine: str, entry_ms: int, timeout: float = 20) -> dict | None:
    """The engine's own story of one trade, from its market viewer (read-only)."""
    sid = f"{engine}|entry|{entry_ms}"
    url = appmap.local_url(markets.get(market_key).port, "/api/story?id=" + urllib.parse.quote(sid, safe=""))
    try:
        with urllib.request.urlopen(url, timeout=timeout) as r:
            return (json.loads(r.read().decode("utf-8")) or {}).get("story")
    except Exception:  # noqa: BLE001 - no story: the trade is listed without a replay
        return None


def bars(conn, pair: str, from_ms: int, to_ms: int) -> list[list]:
    from bots.tradegenome_sentinel.store import instrument_bars
    return [[int(r[0]), _dec(r[1]), _dec(r[2]), _dec(r[3]), _dec(r[4])] for r in instrument_bars.minutes_sourced(conn, pair, from_ms, to_ms)]


def strip_story(st: dict) -> dict:
    """The story without anything about the owner (notes, real fills, quantities, money)."""
    drop = {"notes", "real", "fills", "position", "qty", "lots", "usd", "net_usd", "wallet", "pnl", "pnl_usd", "pnl_inr"}

    def clean(v):
        if isinstance(v, dict):
            out = {k: clean(x) for k, x in v.items() if k not in drop}
            if out.get("name") in RENAME:  # engine labels said in the public site's descriptive words
                out["name"] = RENAME[out["name"]]
            return out
        if isinstance(v, list):
            return [clean(x) for x in v]
        return v
    return clean(st)


def replay(conn, st_id: str, m: markets.Market, engine: str, tf: str, t: dict, cut: int, cfg: dict,
           get_story=story, get_bars=bars) -> dict | None:
    s = get_story(m.key, engine, t["entry_ms"])
    if not s:
        return None
    fr, span = s.get("frame") or {}, int(cfg["max_replay_minutes"]) * 60_000
    lo = max(int(fr.get("from_ms") or 0), t["entry_ms"] - span // 2)  # the setup and the entry are always inside
    hi = min(int(fr.get("to_ms") or t["exit_ms"]) + 15 * 60_000, t["exit_ms"] + 60 * 60_000, lo + span, cut)
    b = get_bars(conn, m.pair, lo, hi)
    if not b:
        return None
    pause = next((int(x["ms"]) for x in s.get("steps") or [] if x.get("phase") == "entered" and x.get("ms")), None)
    return {"kind": "replay", "v": 1, "id": st_id, "market": m.key, "tf": tf, "pause_ms": pause, "bars": b,
            "story": strip_story(s), "tag": tag(m.venue, cfg)}


def build(now_ms: int | None = None, out: Path = OUT, cfg: dict | None = None, conn=None, answers=None,
          get_story=story, get_bars=bars, registry=None) -> dict:
    """Write every public file; returns what was written and what was refused (by the guard)."""
    cfg = cfg or config()
    now_ms = now_ms or int(time.time() * 1000)
    registry = registry or tracker.registry()
    answers = answers or _answer
    if conn is None:
        from bots.tradegenome_sentinel.store import db
        conn = db.connect()
    written, refused, index = [], [], []
    for st in registry["strategies"]:
        if st.get("engine") in NO_PUBLIC_ENGINES:
            continue
        for mk, ms in st["markets"].items():
            if not ms.get("baseline"):
                continue
            m = markets.get(mk)
            ans = answers(st["id"], mk)
            if ans is None:
                continue
            cut = cut_ms(m.venue, now_ms, cfg)
            trades = public_trades(((ans.get("raw") or {}).get("rows")), cut)
            doc = {"kind": "strategy", "v": 1, "published_ms": now_ms, "id": st["id"], "version": str(st.get("version")),
                   "name": st["name"], "idea": st.get("idea") or "", "timeframe": st.get("timeframe"),
                   "status": ms.get("status") or "tested",
                   "market": {"key": m.key, "name": m.name, "venue": m.venue},
                   "source": st.get("source"),
                   "rules": [{"step": r.get("step", ""), "text": r.get("text", "")} for r in st.get("rules") or []],
                   "evidence": [{k: e.get(k) for k in ("period", "result")} for e in st.get("evidence") or []],
                   "backtest": backtest_stats((ans.get("out") or {}).get("baseline")),
                   "paper": {"stats": stats_of(trades), "since_ms": _since(ms), "shown_until_ms": cut, "trades": trades},
                   "tag": tag(m.venue, cfg)}
            bad = guard.check(doc, cfg)
            if bad:
                refused.append({"id": st["id"], "market": mk, "why": bad[:5]})
                continue
            reps = []
            for t in trades[-int(cfg["max_replays_per_market"]):]:
                rp = replay(conn, st["id"], m, st["engine"], st.get("timeframe") or "1M", t, cut, cfg, get_story, get_bars)
                if rp is None or guard.check(rp, cfg):
                    continue
                name = f"replay/{st['id']}__{mk}__{t['entry_ms']}.json"
                t["replay"] = name
                reps.append((name, rp))
            _write(out, f"strategy/{st['id']}__{mk}.json", doc)
            for name, rp in reps:
                _write(out, name, rp)
            written.append(f"{st['id']}__{mk}")
            index.append({"id": st["id"], "market": mk, "name": st["name"], "status": doc["status"],
                          "timeframe": doc["timeframe"], "backtest": doc["backtest"], "paper": doc["paper"]["stats"],
                          "tag": doc["tag"]})
    _write(out, "index.json", {"kind": "index", "v": 1, "published_ms": now_ms, "strategies": index})
    return {"written": written, "refused": refused}


def _since(ms: dict) -> int | None:
    s = ms.get("since")
    return int(datetime.fromisoformat(s).replace(tzinfo=UTC).timestamp() * 1000) if s else None


def _answer(sid: str, market: str) -> dict | None:
    try:
        return pickle.loads(tracker.stats_path(sid, market).read_bytes())  # our own strategy-stats job's file
    except (FileNotFoundError, EOFError, pickle.UnpicklingError):
        return None


def _write(out: Path, name: str, obj: dict) -> None:
    p = out / name
    p.parent.mkdir(parents=True, exist_ok=True)
    tmp = p.with_suffix(".tmp")
    tmp.write_text(json.dumps(obj, ensure_ascii=False, separators=(",", ":"), default=str), encoding="utf-8")
    os.replace(tmp, p)
