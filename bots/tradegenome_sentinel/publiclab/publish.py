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
from bots.tradegenome_sentinel.publiclab import risk as risk_mod
from bots.tradegenome_sentinel.publiclab import why as why_mod
from bots.tradegenome_sentinel.strategies import tracker

REPO = Path(__file__).resolve().parents[3]
CONFIG = REPO / "config" / "public_lab.json"
OUT = REPO / "storage" / "bot-sentinel" / "public"
DAY_MS = 86_400_000
NO_PUBLIC_ENGINES = {"rsi5232"}
REPLAY_FORMAT = 7  # 7: a box setup is shown whole · 6: summary.what_if_1 (contract v5) · 5: summary (the trade card, contract v4) · bump when replay() changes: kept replays are rebuilt (2: the window reaches the exit; 3: frame in the bars; 4: 2 h lead-in)
LEAD_MS = 2 * 3600_000  # candles shown before the story starts
V = 9  # 9: status tested|live|testing, on_paper, test block (backtest queue, doc 113) · 8: concepts, rules_since_ms, versions[].credit, still_fails_if/try_it shapes · 7: cover, gallery rule_text + pair, weekly · 6: gallery · 5: rule sheets, what-if · contract version of every file written (contracts/public_lab.schema.json)
RULES = Path(__file__).resolve().parent / "rules"  # the public rule sheet per strategy: plain full sentences (owner 12 Dec 2026)
LIBRARY = REPO / "docs" / "AiBot" / "TradeGenomeSentinel" / "strategy_library" / "entries"
RULE_PARTS = ("idea", "market_time", "setup", "entry", "stop", "target", "management", "exit", "risk", "filters", "costs")
NEEDED_PARTS = ("idea", "setup", "entry", "stop", "target", "exit", "risk", "costs")
WHAT_IF = {"start": 100_000, "choices": (0.5, 1.0, 2.0), "default": 1.0, "label": "past test, not a forecast"}
RENAME = {"Best": "Furthest in favour"}  # story fact names (doc 102) → words allowed in public (guard.py)  # option legs and premiums: not on the public site in wave 1


def config(path: Path = CONFIG) -> dict:
    return json.loads(path.read_text(encoding="utf-8"))


def tag(venue: str, cfg: dict, data_to_ms: int | None = None, on_paper: bool = True) -> dict:
    """The page's label. Not on paper (a tested-only or queued strategy): "Backtest · data to <date> · education only"
    (the lag stays the market's rule)."""
    label = cfg["lag_label"][venue]
    if not on_paper:
        from datetime import datetime, timedelta, timezone
        to = (" · data to " + datetime.fromtimestamp(data_to_ms / 1000, timezone(timedelta(hours=5, minutes=30))).strftime("%-d %b %Y")
              if data_to_ms else "")
        label = f"Backtest{to} · education only"
    return {"label": label, "lag_days": int(cfg["lag_days"][venue]),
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
                    "exit": _dec(t.get("exit")), "result": t["status"], "r": trade_r(t), "replay": None,
                    "session": t.get("ses"), "exit_kind": t.get("exit_kind"), "net_pts": _f(t.get("net_pts"))})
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
    fr, span, hour = s.get("frame") or {}, int(cfg["max_replay_minutes"]) * 60_000, 60 * 60_000
    first = min([int(x["ms"]) for x in s.get("steps") or [] if x.get("ms")] + [t["entry_ms"]])
    box = [int(p[0]) for ln in s.get("lines") or [] if ln.get("kind") == "box" for p in ln.get("points") or [] if p]
    box0 = min(box) if box else None  # a box / range setup is shown whole: the story opens where the box starts
    if box0 is not None:
        first = min(first, box0)
    hi = min(max(int(fr.get("to_ms") or 0), t["exit_ms"]) + 15 * 60_000, cut)  # Play always reaches the exit candle
    lo = max(int(fr.get("from_ms") or 0), first - hour)
    lo = min(max(lo, hi - span), first - hour)  # too long: trimmed from the start, never past the first step
    b = get_bars(conn, m.pair, lo - LEAD_MS, hi)
    if not b:
        return None
    # the story opens on candles: LEAD_MS of bars before the story's start (Sentinel shows the day before it too), and the
    # frame never starts before the data (owner 11 Dec 2026: "chart blank" when the trade page opened)
    start = max(min(int(fr.get("from_ms") or lo), box0 if box0 is not None else 1 << 62), lo, b[0][0] + LEAD_MS)
    s = {**s, "frame": {**fr, "from_ms": start, "to_ms": min(int(fr.get("to_ms") or b[-1][0]), b[-1][0] + 60_000)}}
    pause = next((int(x["ms"]) for x in s.get("steps") or [] if x.get("phase") == "entered" and x.get("ms")), None)
    return {"kind": "replay", "v": V, "id": st_id, "market": m.key, "tf": tf, "tf_ms": s.get("tf_ms"), "pause_ms": pause, "bars": b,
            "story": strip_story(s), "tag": tag(m.venue, cfg)}


EXIT_KIND = {"stop": "stop", "sl": "stop", "be": "stop", "target": "target", "tp": "target", "1R": "target", "2R": "target",
             "3R": "target", "time": "time", "trail": "trail"}
WEEKDAY = ("Monday", "Tuesday", "Wednesday", "Thursday", "Friday", "Saturday", "Sunday")
BIAS_WORDS = {"with": "with the higher-timeframe trend", "against": "against the higher-timeframe trend",
              "wait": "higher timeframes mixed"}


def _level(story_: dict, kind: str) -> dict | None:
    return next((x for x in story_.get("levels") or [] if x.get("kind") == kind), None)


def exit_reason(t: dict, story_: dict) -> tuple[str, str | None]:
    """stop | target | time | trail | other, and the story's own words for the exit (doc 102)."""
    end = next((x for x in reversed(story_.get("steps") or []) if x.get("phase") == "ended"), None)
    words = (end or {}).get("text") or ((_level(story_, "exit") or {}).get("tip"))
    kind = EXIT_KIND.get(str(t.get("exit_kind")))
    if kind is None:
        w = (words or "").lower()
        kind = ("time" if "time exit" in w or "out at" in w else "trail" if "trail" in w else
                "target" if "target" in w or "tp " in w else "stop" if "sl " in w or "stop" in w or "sl hit" in w else None)
    if kind is None and t.get("exit") is not None:
        kind = "stop" if t["exit"] == t.get("stop") else "target" if t["exit"] == t.get("target") else "other"
    return kind or "other", words


def excursion(t: dict, bars_: list[list]) -> tuple[float | None, float | None]:
    """Furthest in favour and against, in R, from the 1M candles between the entry and the exit."""
    try:
        e, sl = float(t["entry"]), float(t["stop"])
    except (TypeError, ValueError, KeyError):
        return None, None
    risk = abs(e - sl)
    inside = [b for b in bars_ if t["entry_ms"] <= b[0] < t["exit_ms"]]
    if not risk or not inside:
        return None, None
    hi, lo = max(float(b[2]) for b in inside), min(float(b[3]) for b in inside)
    best, worst = ((hi - e), (e - lo)) if t["side"] == "long" else ((e - lo), (hi - e))
    return round(max(best, 0) / risk, 2), round(-max(worst, 0) / risk, 2)


def summary(t: dict, rp: dict, bt: list[dict], bstats: dict, bias: dict | None) -> dict:
    """The trade card at the end of the story (doc 111 §8.4, contract v4): past facts about one trade, no advice."""
    st_ = rp["story"]
    reason, words = exit_reason(t, st_)
    best, worst = excursion(t, rp["bars"])
    sl, tp = _level(st_, "sl"), _level(st_, "tp") or _level(st_, "target")
    rs = sorted((x["r"] for x in bt if x["r"] is not None), reverse=True)
    rank = {"n": 1 + sum(1 for x in rs if x > t["r"]), "of": len(rs)} if t.get("r") is not None and rs else None
    rel = BIAS_WORDS.get(bias.get("relation")) if bias else None
    from datetime import timedelta, timezone
    wd = WEEKDAY[datetime.fromtimestamp(t["entry_ms"] / 1000, timezone(timedelta(hours=5, minutes=30))).weekday()]
    n = bstats.get("trades") or 0
    return {"side": t["side"], "result": t["result"], "r": t.get("r"), "net_pts": t.get("net_pts"), "fees_pts": None,
            "entry": {"ms": t["entry_ms"], "price": t.get("entry")},
            "stop": {"price": t.get("stop"), "words": (sl or {}).get("tip")},
            "target": None if t.get("target") is None else {"price": t["target"], "words": (tp or {}).get("tip")},
            "exit": {"ms": t["exit_ms"], "price": t.get("exit"), "reason": reason, "words": words},
            "held_ms": t["exit_ms"] - t["entry_ms"], "best_r": best, "worst_r": worst,
            "session": t.get("session"), "weekday": wd, "bias": rel, "rank": rank,
            "strategy": {"trades": n, "avg_r": round(bstats["net_r"] / n, 3) if bstats.get("net_r") is not None and n else None,
                         "win_pct": bstats.get("win_pct")}}


def bias_at(pair: str, trades: list[dict], conn) -> dict[int, dict]:
    """entry ms → {"relation": with | against | wait}, from the bias record (doc 106); {} when it cannot be read."""
    try:
        from bots.tradegenome_sentinel.context import bias_record as br
        from bots.tradegenome_sentinel.marks import bias as mark_bias
        snaps = mark_bias.snaps_at(pair, sorted({t["entry_ms"] for t in trades}), conn=conn)
        return {ms: {"relation": br.relation(next((t["side"] for t in trades if t["entry_ms"] == ms), None), sn)}
                for ms, sn in snaps.items() if sn}
    except Exception:  # noqa: BLE001 - the card shows no bias line
        return {}


def backtest_trades(bt: list[dict], cut: int) -> list[dict]:
    """The backtest's closed trades before the cut, with R; the curve and the backtest numbers come from these."""
    out = []
    for t in bt or []:
        if t.get("skipped") or t.get("status") not in ("win", "loss", "flat") or not t.get("exit_ms") or int(t["exit_ms"]) >= cut:
            continue
        out.append({"entry_ms": int(t["entry_ms"]) if t.get("entry_ms") else None, "exit_ms": int(t["exit_ms"]),
                    "side": "long" if t.get("side") in ("long", "buy") else "short",
                    "entry": _dec(t.get("entry")), "stop": _dec(t.get("stop")), "target": _dec(t.get("target")),
                    "exit": _dec(t.get("exit")), "result": t["status"], "r": trade_r(t), "net_pts": _f(t.get("net_pts")),
                    "replay": None, "session": t.get("ses"), "exit_kind": t.get("exit_kind"), "risk_pts": _f(t.get("risk_pts"))})
    return sorted(out, key=lambda x: x["exit_ms"])


def equity_curve(trades: list[dict], max_points: int = 300) -> dict:
    """Cumulative R after each trade (points when a trade has no R), thinned to max_points, last point kept."""
    unit = "R" if trades and all(t["r"] is not None for t in trades) else "pts"
    pts, total = [], 0.0
    for t in trades:
        total += (t["r"] if unit == "R" else (t["net_pts"] or 0.0))
        pts.append([t["exit_ms"], round(total, 3)])
    if len(pts) > max_points:
        step = len(pts) / max_points
        pts = [pts[int(i * step)] for i in range(max_points - 1)] + [pts[-1]]
    return {"unit": unit, "points": pts}


VERDICT_WORDS = {
    "held_up": "Held up in this test (after fees, ahead of same-risk random entries)",
    "did_not_hold_up": "Did not hold up in this test",
    "mixed": "Mixed result in this test",
    "only_in": "Held up only on {markets} in this test",
    "gained_in_test": "Gained in this test after fees (not compared with random entries)",
    "lost_in_test": "Lost in this test after fees",
    "watching": "Watching on paper (no full backtest yet)",
}


VERDICT_SHORT = {"held_up": "✅ Held up in our test", "did_not_hold_up": "❌ Did not hold up",
                 "watching": "👀 Watching on paper", "only_in": "✅ Held up only in this market",
                 "gained_in_test": "📈 Gained after fees", "lost_in_test": "📉 Lost after fees", "mixed": "〰 Mixed result"}


def verdict(net_r: float | None, net_pts: float | None, random_pct: float | None, pub: dict, others: list[dict],
            paper_trades: int = 0) -> dict:
    """Past facts about the test, never advice (doc 111 §6). A verdict set in the registry's public block wins."""
    if pub.get("verdict") in VERDICT_WORDS:
        code, basis = pub["verdict"], pub.get("verdict_basis") or "set by the research record"
    else:
        net = net_r if net_r is not None else net_pts
        if net is None and paper_trades:
            code, basis = "watching", "no closed backtest trades; the paper record is running"
        elif net is None:
            code, basis = "mixed", "no closed backtest trades"
        elif random_pct is None:
            code, basis = ("gained_in_test" if net > 0 else "lost_in_test"), "backtest net after fees"
        elif net > 0 and random_pct >= 95:
            code, basis = "held_up", f"net after fees > 0 and ahead of {random_pct:g} % of random runs"
        elif net <= 0 or random_pct < 80:
            code, basis = "did_not_hold_up", f"net after fees {net:+g}, ahead of {random_pct:g} % of random runs"
        else:
            code, basis = "mixed", f"net after fees {net:+g}, ahead of {random_pct:g} % of random runs"
        losing_elsewhere = [o for o in others if o.get("net") is not None and o["net"] <= 0]
        if code == "held_up" and losing_elsewhere:
            code = "only_in"
    words = VERDICT_WORDS[code]
    return {"code": code, "words": words.replace("{markets}", "this market"), "short": VERDICT_SHORT[code], "basis": basis}


def versions(st: dict) -> list[dict]:
    cur = str(st.get("version"))
    return [{"version": str(h.get("version")), "date": h.get("date"), "change": h.get("change"),
             "current": str(h.get("version")) == cur, "credit": h.get("credit")} for h in st.get("history") or []]


def rules_since_ms(st: dict) -> int | None:
    """When the current rule version first appeared (its first history date, 00:00 IST): the 48-hour public rule
    review counts from here (doc 111 §3.6)."""
    cur = str(st.get("version"))
    days = sorted(str(h["date"]) for h in st.get("history") or [] if str(h.get("version")) == cur and h.get("date"))
    if not days:
        return None
    from datetime import timedelta, timezone
    try:
        d = datetime.fromisoformat(days[0][:10]).replace(tzinfo=timezone(timedelta(hours=5, minutes=30)))
    except ValueError:
        return None
    return int(d.timestamp() * 1000)


def next_session_ms(session: dict | None, now_ms: int) -> int | None:
    """The next start of the strategy's own session window ({tz, start "HH:MM", days: Mon=0}), UTC ms."""
    if not session:
        return None
    from datetime import timedelta
    from zoneinfo import ZoneInfo
    tz = ZoneInfo(session["tz"])
    hh, mm = (int(x) for x in session["start"].split(":"))
    now = datetime.fromtimestamp(now_ms / 1000, tz)
    for d in range(0, 8):
        day = (now + timedelta(days=d)).date()
        if day.weekday() not in session.get("days", range(7)):
            continue
        at = datetime(day.year, day.month, day.day, hh, mm, tzinfo=tz)
        if at.timestamp() * 1000 > now_ms:
            return int(at.timestamp() * 1000)
    return None


def grids(st_id: str, market: str, version: str | None = None) -> dict:
    """Pre-computed variation tables the research wrote for the public page (doc 111 §3.1 / §3.6), if any:
    storage/bot-sentinel/public-variants/<id>__<market>.json (variants.py, nightly) or a research grid in
    docs/AiBot/TradeGenomeSentinel/strategy_library/entries/<id>/public/<market>_grid.json = {"still_fails_if": [...], "try_it": {...}}."""
    for p in (REPO / "storage" / "bot-sentinel" / "public-variants" / f"{st_id}__{market}.json",  # publiclab variants (nightly)
              LIBRARY / st_id / "public" / f"{market}_grid.json"):                               # hand-made research grid
        try:
            g = json.loads(p.read_text(encoding="utf-8"))
        except (OSError, ValueError):
            continue
        if version is None or g.get("version") in (None, version):  # made for another rule version: not shown
            return g
    return {}


def rule_sheet(st: dict, market: str, folder: Path | None = None) -> tuple[list[dict] | None, str | None]:
    """The public rule sheet (doc 111 §8.6): rules/<id>.json, written for the strategy's current version, every needed
    part present; {name} is filled from the sheet's per-market values. (None, why) = the strategy is refused."""
    if st.get("engine", "").startswith("ir:"):  # Laravel's plain-words sheet, written with the approved version
        d = {**(st.get("sheet") or {}), "version": st.get("version")}
        if not d.get("rules"):
            return None, "no plain-words sheet in the rule version export (strategy-ir/<key>.v<id>.json)"
    else:
        try:
            d = json.loads(((folder or RULES) / f"{st['id']}.json").read_text(encoding="utf-8"))
        except (OSError, ValueError):
            return None, "no public rule sheet (publiclab/rules/<id>.json)"
    if str(d.get("version")) != str(st.get("version")):
        return None, f"rule sheet is for version {d.get('version')}, the strategy is {st.get('version')}"
    vals = (d.get("values") or {}).get(market) or {}
    out = []
    for r in d.get("rules") or []:
        if r.get("part") not in RULE_PARTS or not r.get("text"):
            return None, f"rule sheet part {r.get('part')!r} unknown or empty"
        text = r["text"]
        for k, v in vals.items():
            text = text.replace("{" + k + "}", str(v))
        if "{" in text:
            return None, f"rule sheet: no {market} value in {r['part']}"
        out.append({"part": r["part"], "title": r.get("title") or r["part"], "text": text, "at": r.get("at")})
    missing = [p for p in NEEDED_PARTS if p not in {r["part"] for r in out}]
    return (None, "rule sheet misses " + ", ".join(missing)) if missing else (out, None)


def what_if(trades: list[dict]) -> tuple[dict | None, dict[int, dict]]:
    """₹1,00,000, risking a share of the balance on each trade (compounding), from each trade's R after costs (doc 111
    §8.6). A past fact about the test, labelled so; (block, entry ms → {before, after, change} at the default share)."""
    rs = [t for t in trades if t.get("r") is not None]
    if not rs:
        return None, {}
    choices, per = [], {}
    for pct in WHAT_IF["choices"]:
        bal = peak = float(WHAT_IF["start"])
        dd, months = 0.0, {}
        for t in rs:
            before = bal
            bal = max(bal + bal * pct / 100 * t["r"], 0.0)
            peak = max(peak, bal)
            dd = max(dd, (peak - bal) / peak * 100 if peak else 0.0)
            mo = datetime.fromtimestamp(t["exit_ms"] / 1000, UTC).strftime("%Y-%m")
            months[mo] = months.get(mo, 1.0) * (bal / before if before else 1.0)
            if pct == WHAT_IF["default"] and t.get("entry_ms"):
                per[t["entry_ms"]] = {"before": round(before), "after": round(bal), "change": round(bal) - round(before)}
        worst = min(months.items(), key=lambda kv: kv[1]) if months else None
        choices.append({"risk_pct": pct, "end": round(bal), "max_drawdown_pct": round(dd, 1),
                        "worst_month": {"month": worst[0], "change_pct": round((worst[1] - 1) * 100, 1)} if worst and worst[1] < 1 else None})
    return {"start": WHAT_IF["start"], "default_risk_pct": WHAT_IF["default"], "choices": choices, "trades": len(rs),
            "sizing": "each trade risks the chosen share of the balance at that time (compounding); R after fees and slippage",
            "label": WHAT_IF["label"]}, per


def build(now_ms: int | None = None, out: Path = OUT, cfg: dict | None = None, conn=None, answers=None,
          get_story=story, get_bars=bars, registry=None, get_bias=bias_at) -> dict:
    """Write every public file; returns what was written and what was refused (by the guard)."""
    cfg = cfg or config()
    now_ms = now_ms or int(time.time() * 1000)
    if registry is None:
        from bots.tradegenome_sentinel.strategies import bench as _bench
        registry = _bench.with_ir(tracker.registry())  # + the Laravel-approved rule versions (SB-3)
    private = {st["id"] for st in registry["strategies"] if str(st.get("engine", "")).startswith("ir:") and not st.get("public")}
    registry = {**registry, "strategies": [st for st in registry["strategies"] if st["id"] not in private]}
    withdraw(out, private)
    answers = answers or _answer
    if conn is None:
        from bots.tradegenome_sentinel.store import db
        conn = db.connect()
    written, refused, index, docs = [], [], [], []
    for st in registry["strategies"]:
        if st.get("engine") in NO_PUBLIC_ENGINES:
            continue
        for mk, ms in st["markets"].items():
            from bots.tradegenome_sentinel.strategies import bench as _b
            if mk in _b.PRIVATE and str(st.get("engine", "")).startswith("ir:"):  # the owner's private block-rule tests (Nifty)
                continue
            m = markets.get(mk)
            bench_res = bench_of(st, mk) if not ms.get("baseline") else None
            if not ms.get("baseline") and bench_res is None:
                if ms.get("status") == "testing":  # in the test queue: its rules and status only
                    rules, why = rule_sheet(st, mk)
                    if rules is None:
                        refused.append({"id": st["id"], "market": mk, "why": [why]})
                        continue
                    docs.append((st, mk, m, cut_ms(m.venue, now_ms, cfg), ms.get("public") or {}, testing_doc(st, ms, m, rules, now_ms, cfg)))
                continue
            if bench_res is not None:  # tested on the bench, not on paper (doc 113)
                ans = {"out": {"baseline": bench_res["baseline"], "backtest_trades": bench_res["baseline"]["trades"]}, "raw": {"rows": []}}
                ms = {**ms, "status": "tested", "since": None, "public": {**(ms.get("public") or {}), **bench_res["public"]}}
                rid = ms.get("request_id") or st.get("request_id")
                if rid and ms["public"].get("test") and not ms["public"]["test"].get("request"):
                    ms["public"]["test"] = {**ms["public"]["test"], "request": {"id": int(rid)}}
            else:
                ans = answers(st["id"], mk)
            if ans is None:
                continue
            o = ans.get("out") or {}
            cut = cut_ms(m.venue, now_ms, cfg)
            trades = public_trades(((ans.get("raw") or {}).get("rows")), cut)
            bt = backtest_trades(o.get("backtest_trades"), cut)
            bstats = backtest_stats(o.get("baseline"))
            if bt and bstats.get("net_r") is None and all(t["r"] is not None for t in bt):
                bstats["net_r"] = round(sum(t["r"] for t in bt), 2)
            pub = ms.get("public") or {}
            g = grids(st["id"], mk, str(st.get("version")))
            rules, why = rule_sheet(st, mk)
            if rules is None:
                refused.append({"id": st["id"], "market": mk, "why": [why]})
                continue
            bt_wi, bt_per = what_if(bt)
            for t in bt:
                t["what_if_1"] = bt_per.get(t["entry_ms"])
            pp_wi, pp_per = what_if(trades)
            for t in trades:
                t["what_if_1"] = pp_per.get(t["entry_ms"])
            doc = {"kind": "strategy", "v": V, "published_ms": now_ms, "id": st["id"], "version": str(st.get("version")),
                   "name": st["name"], "idea": st.get("idea") or "", "timeframe": st.get("timeframe"),
                   "status": ms.get("status") or "tested", "on_paper": _since(ms) is not None,
                   "market": {"key": m.key, "name": m.name, "venue": m.venue},
                   "source": pub.get("source") or st.get("source"),
                   "rules": rules,
                   "evidence": [{k: e.get(k) for k in ("period", "result")} for e in st.get("evidence") or []],
                   "backtest": bstats,
                   "what_if": bt_wi,
                   "equity_curve": equity_curve(bt),
                   "backtest_trades": bt,
                   "random_beaten_pct": _f(pub.get("random_beaten_pct")),
                   "random_note": pub.get("random_note"),
                   "versions": versions(st),
                   "rules_since_ms": rules_since_ms(st),
                   "still_fails_if": (pub.get("rule_variants") or []) + (g.get("still_fails_if") or []) or None,
                   "try_it": g.get("try_it"),
                   "session": pub.get("session"),
                   "next_session_ms": next_session_ms(pub.get("session"), now_ms),
                   "paper": {"stats": stats_of(trades), "since_ms": _since(ms), "shown_until_ms": cut, "trades": trades,
                             "what_if": pp_wi},
                   "test": pub.get("test"),
                   "tag": tag(m.venue, cfg)}
            if not doc["on_paper"]:
                doc["paper"] = {"stats": {**stats_of([]), "trades": 0}, "since_ms": None, "shown_until_ms": None, "trades": [],
                                "what_if": None}
                doc["tag"] = tag(m.venue, cfg, (pub.get("test") or {}).get("to_ms") or (o.get("baseline") or {}).get("data", {}).get("to_ms"), False)
            docs.append((st, mk, m, cut, pub, doc))
    by_strategy: dict[str, list] = {}
    for st, mk, _m, _c, _p, doc in docs:
        if doc["status"] == "testing":
            by_strategy.setdefault(st["id"], [])
            continue
        by_strategy.setdefault(st["id"], []).append({"market": mk, "name": doc["market"]["name"], "status": doc["status"],
                                                      "trades": doc["backtest"]["trades"], "net_r": doc["backtest"]["net_r"],
                                                      "net_pts": doc["backtest"]["net_pts"],
                                                      "net": doc["backtest"]["net_r"] if doc["backtest"]["net_r"] is not None else doc["backtest"]["net_pts"]})
    for st, mk, m, cut, pub, doc in docs:
        if doc["status"] == "testing":
            if guard.check(doc, cfg):
                refused.append({"id": st["id"], "market": mk, "why": guard.check(doc, cfg)[:5]})
                continue
            _write(out, f"strategy/{st['id']}__{mk}.json", doc)
            written.append(f"{st['id']}__{mk}")
            index.append(index_row(st, mk, m, doc))
            continue
        others = [x for x in by_strategy[st["id"]] if x["market"] != mk]
        for mk2, ms2 in st["markets"].items():  # tested elsewhere without a public page: listed with its status only
            if mk2 != mk and not ms2.get("baseline") and ms2.get("status") not in (None, "not tested"):
                others.append({"market": mk2, "name": markets.get(mk2).name, "status": ms2["status"], "trades": None,
                               "net_r": None, "net_pts": None, "net": None})
        doc["other_markets"] = [{k: v for k, v in x.items() if k != "net"} for x in others]
        doc["gallery"] = with_rule_text(gallery_items(out, f"{st['id']}__{mk}", doc["version"]), doc["rules"])
        doc["cover"] = cover_of(out, f"{st['id']}__{mk}")
        from bots.tradegenome_sentinel.publiclab import concepts as _concepts  # (imports publish: late)
        doc["concepts"] = _concepts.strategy_concepts(st["id"], out)
        from bots.tradegenome_sentinel.publiclab import sessions as _sessions
        doc["sessions"] = _sessions.listing(out, f"{st['id']}__{mk}")
        doc["verdict"] = verdict(doc["backtest"]["net_r"], doc["backtest"]["net_pts"], doc["random_beaten_pct"], pub, others,
                                 paper_trades=doc["paper"]["stats"]["trades"])
        doc["why"] = why_mod.where_from(doc["backtest_trades"], mk, doc["random_beaten_pct"], others)
        doc["risk"] = risk_mod.risk_box(doc["backtest_trades"])
        bad = guard.check(doc, cfg)
        if bad:
            refused.append({"id": st["id"], "market": mk, "why": bad[:5]})
            continue
        reps = []
        wanted = doc["paper"]["trades"][-int(cfg["max_replays_per_market"]):] + \
            [t for t in doc["backtest_trades"] if t["entry_ms"]][-int(cfg["max_backtest_replays"]):]
        if not doc["on_paper"] and st.get("engine") not in tracker.ENGINES:
            wanted = []  # a bench engine has no viewer story yet: its trades are listed without a replay
        for t in wanted:  # a format-5 replay only lacks summary.what_if_1: added in place, no story call (speed rule)
            _upgrade(out / f"replay/{st['id']}__{mk}__{t['entry_ms']}.json", doc["version"], t.get("what_if_1"))
        todo = [t for t in wanted if not _kept(out / f"replay/{st['id']}__{mk}__{t['entry_ms']}.json", doc["version"])]
        biases = get_bias(m.pair, todo, conn) if todo else {}
        for t in wanted:
            name = f"replay/{st['id']}__{mk}__{t['entry_ms']}.json"
            if t not in todo:  # a closed trade's replay never changes: built once (speed rule)
                t["replay"] = name
                continue
            rp = replay(conn, st["id"], m, st["engine"], st.get("timeframe") or "1M", t, cut, cfg, get_story, get_bars)
            if rp is None:
                continue
            rp["summary"] = summary(t, rp, doc["backtest_trades"], doc["backtest"], biases.get(t["entry_ms"]))
            rp["summary"]["what_if_1"] = t.get("what_if_1")
            if guard.check(rp, cfg):
                continue
            rp["version"], rp["format"] = doc["version"], REPLAY_FORMAT
            t["replay"] = name
            reps.append((name, rp))
        _write(out, f"strategy/{st['id']}__{mk}.json", doc)
        for name, rp in reps:
            _write(out, name, rp)
        written.append(f"{st['id']}__{mk}")
        index.append(index_row(st, mk, m, doc))
    try:
        lessons = json.loads((out / "concepts" / "index.json").read_text(encoding="utf-8")).get("concepts") or []
    except (OSError, ValueError):
        lessons = []
    _write(out, "index.json", {"kind": "index", "v": V, "published_ms": now_ms, "strategies": index, "concepts": lessons})
    return {"written": written, "refused": refused}


def withdraw(out: Path, ids: set[str]) -> list[str]:
    """Removes every public file of these strategies (their pages, replays, sessions, gallery, cover) from the folder the
    server copy mirrors (deploy/public-site/push.sh: rsync --delete-after), so they leave the server at the next push."""
    import shutil
    gone = []
    if not ids or not out.is_dir():
        return gone
    for p in sorted(out.rglob("*"), key=lambda q: -len(q.parts)):
        if p.name.partition("__")[0] in ids and "__" in p.name and p.exists():
            shutil.rmtree(p) if p.is_dir() else p.unlink()
            gone.append(str(p.relative_to(out)))
    return gone


def index_row(st: dict, mk: str, m, doc: dict) -> dict:
    return {"id": st["id"], "market": mk, "market_name": m.name, "name": st["name"], "status": doc["status"],
            "on_paper": doc["on_paper"], "timeframe": doc["timeframe"], "backtest": doc["backtest"],
            "paper": (doc.get("paper") or {}).get("stats"), "verdict": doc["verdict"], "random_beaten_pct": doc["random_beaten_pct"],
            "next_session_ms": doc["next_session_ms"], "tag": doc["tag"],
            "cover": {"thumb": doc["cover"]["thumb"]} if doc.get("cover") else None}


BENCH = REPO / "storage" / "bot-sentinel" / "public-bench"


def bench_of(st: dict, mk: str, folder: Path | None = None) -> dict | None:
    """The test bench's result for this rule version (strategies/bench.py, doc 113), or None."""
    try:
        b = json.loads(((folder or BENCH) / f"{st['id']}__{mk}.json").read_text(encoding="utf-8"))
    except (OSError, ValueError):
        return None
    return b if b.get("version") == str(st.get("version")) and b.get("baseline") else None


def testing_doc(st: dict, ms: dict, m, rules: list[dict], now_ms: int, cfg: dict) -> dict:
    """A strategy in the test queue (contract v9): its rules and status only."""
    rid = ms.get("request_id") or st.get("request_id")
    return {"kind": "strategy", "v": V, "published_ms": now_ms, "id": st["id"], "version": str(st.get("version")),
            "name": st["name"], "idea": st.get("idea") or "", "timeframe": st.get("timeframe"), "status": "testing",
            "on_paper": False, "market": {"key": m.key, "name": m.name, "venue": m.venue},
            "source": (ms.get("public") or {}).get("source") or st.get("source"), "rules": rules, "evidence": [],
            "backtest": None, "what_if": None, "equity_curve": [], "backtest_trades": [], "random_beaten_pct": None,
            "random_note": None, "versions": versions(st), "rules_since_ms": rules_since_ms(st), "still_fails_if": None,
            "try_it": None, "session": None, "next_session_ms": None, "paper": None,
            "test": {"request": {"id": int(rid)}} if rid else None, "tag": tag(m.venue, cfg, None, False),
            "other_markets": [], "gallery": [], "cover": None, "concepts": [], "sessions": [], "verdict": None, "why": None,
            "risk": None}


def _since(ms: dict) -> int | None:
    s = ms.get("since")
    return int(datetime.fromisoformat(s).replace(tzinfo=UTC).timestamp() * 1000) if s else None


def _answer(sid: str, market: str) -> dict | None:
    try:
        return pickle.loads(tracker.stats_path(sid, market).read_bytes())  # our own strategy-stats job's file
    except (FileNotFoundError, EOFError, pickle.UnpicklingError):
        return None


def _kept(p: Path, version: str) -> bool:
    try:
        d = json.loads(p.read_text(encoding="utf-8"))
    except (OSError, ValueError):
        return False
    if d.get("v") not in (3, 4, 5, 6, 7, V) or d.get("version") != version:
        return False
    return d.get("format") == REPLAY_FORMAT


def _upgrade(p: Path, version: str, wi: dict | None) -> None:
    try:
        d = json.loads(p.read_text(encoding="utf-8"))
    except (OSError, ValueError):
        return
    if d.get("format") == 5 and d.get("v") == 4 and d.get("version") == version and isinstance(d.get("summary"), dict):
        d["summary"]["what_if_1"], d["v"], d["format"] = wi, V, REPLAY_FORMAT
        _write(p.parent.parent, f"replay/{p.name}", d)


def gallery_items(out: Path, key: str, version: str) -> list[dict]:
    """The strategy file's `gallery` (doc 111 §8.7): the manifest gallery.py wrote, when it is for this version and every
    picture exists; captions pass the guard with the rest of the file."""
    try:
        man = json.loads((out / "gallery" / key / "gallery.json").read_text(encoding="utf-8"))
    except (OSError, ValueError):
        return []
    if man.get("version") != version:
        return []
    return [i for i in man.get("items") or [] if all(i.get(k) and (out / i[k]).is_file() for k in ("light", "dark"))]


def with_rule_text(items: list[dict], rules: list[dict]) -> list[dict]:
    """v7: each picture carries its rule part's sentence (the picture story page), and the Win vs Loss pair is marked:
    the win's exit / target picture and the loss's stop picture."""
    text = {r["part"]: r["text"] for r in rules if r.get("part")}
    out = []
    for i in items:
        part = i.get("part")
        pair = "win" if part in ("exit", "target") and i.get("result") == "win" else "loss" if part == "stop" else None
        out.append({**i, "rule_text": text.get(part) or (text.get("exit") if part == "target" else None), "pair": pair})
    return out


def cover_of(out: Path, key: str) -> dict | None:
    """v7: the cover covers.py made (cover/<key>.json), when both files exist."""
    try:
        c = json.loads((out / "cover" / f"{key}.json").read_text(encoding="utf-8"))
    except (OSError, ValueError):
        return None
    if not all(c.get(k) and (out / c[k]).is_file() for k in ("og", "thumb")):
        return None
    crowd = c.get("crowd") if c.get("crowd") and (out / c["crowd"]).is_file() else None  # share card "I beat the crowd"
    return {"og": c["og"], "thumb": c["thumb"], "crowd": crowd, "w": 1200, "h": 630, "thumb_w": 480, "thumb_h": 270}


def _write(out: Path, name: str, obj: dict) -> None:
    p = out / name
    p.parent.mkdir(parents=True, exist_ok=True)
    tmp = p.with_suffix(".tmp")
    tmp.write_text(json.dumps(obj, ensure_ascii=False, separators=(",", ":"), default=str), encoding="utf-8")
    os.replace(tmp, p)
