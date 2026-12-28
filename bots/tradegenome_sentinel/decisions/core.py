"""The trader's decisions on Sentinel's messages (60_TRADE_DECISIONS.md): left, took, and notes, saved beside the paper
record and never changing it. Append-only file storage/bot-sentinel/decisions/decisions.jsonl; the newest left / took on
a trade is the decision. Results come from the alert loop's records, so every number on a review is the rule's paper
result, not the trader's real fill.
"""
from __future__ import annotations

import json
import re
import secrets
from datetime import UTC, datetime, timedelta
from decimal import Decimal, InvalidOperation
from pathlib import Path

from bots.tradegenome_sentinel.alerts import store
from bots.tradegenome_sentinel.data import native

ROOT = native.STORAGE / "decisions"
IST = timedelta(hours=5, minutes=30)
KEYS = {"ema5": "ema5_key", "emabuy": "emabuy_key", "ngfvg": "ngfvg_key", "trend200": "trend200_key", "rsi5232": "rsi5232_key", "asiabo": "asiabo_key", "newsbr": "newsbr_key", "asiafvg": "asiafvg_key", "trade": "trade_id",
        "ema5_near": "card"}  # a near miss is known by its card (notes only: it never asks Left / Took)
NAMES = {"ema5": "EMA5", "emabuy": "EMA buy 15M", "ngfvg": "FVG after CHoCH", "trend200": "EMA200 trendline F1",
         "rsi5232": "RSI 52/32 NIFTY options", "asiabo": "Asia box breakout", "newsbr": "News bracket", "asiafvg": "Asia sweep FVG 5M", "trade": "Your trade", "ema5_near": "EMA5 near miss"}
ASK_EVENTS = {"ema5": ("ready",), "emabuy": ("ready",), "ngfvg": ("setup", "place"), "trend200": ("ready",),
              "rsi5232": ("ready",), "asiabo": ("ready",), "newsbr": ("ready",), "asiafvg": ("ready",)}
ACTIONS = ("left", "took")
SMALL_SAMPLE = 30


def asks(row: dict) -> bool:
    """The messages that ask left or took: a trade the trader could place."""
    kind = row.get("kind")
    return row.get("event") in ASK_EVENTS.get(kind, ())


SKIP_REASONS = (("busy", "busy"), ("view", "my view"), ("bias", "bias against"), ("risk", "risk / size"), ("other", "other"))


def keyboard(row_id: str, chosen: str | None = None) -> dict:
    """One question per card (owner 9 Dec 2026): ✅ Took it (by hand) or ✋ Skip; a One-click ▶ Take it (PIN) row is added
    above by the auto job. Skip = the old Left (same record)."""
    mark = lambda a, icon, word: f"✓ {word}" if a == chosen else f"{icon} {word}"  # noqa: E731
    return {"inline_keyboard": [[{"text": mark("took", "✅", "Took it"), "callback_data": f"took|{row_id}"},
                                 {"text": mark("left", "✋", "Skip"), "callback_data": f"left|{row_id}"}]]}


def skip_reasons(row_id: str) -> dict:
    return {"inline_keyboard": [[{"text": w, "callback_data": f"lr|{k}|{row_id}"} for k, w in SKIP_REASONS[:3]],
                                [{"text": w, "callback_data": f"lr|{k}|{row_id}"} for k, w in SKIP_REASONS[3:]]]}


def trade_of(row: dict) -> tuple[str, str] | None:
    kind = row.get("kind")
    key = row.get(KEYS.get(kind, ""))
    return (kind, str(key)) if key is not None else None


def side_of(row: dict) -> str:
    m = re.search(r"\b(BUY|SELL|LONG|SHORT)\b", f"{row.get('title', '')} {row.get('text', '')}")
    return m.group(1) if m else ""


def _fired(root: Path) -> list[tuple[str, dict]]:
    return [(k, r) for k, m in store.MARKETS.items() for r in store.fired(m, root)]


def find_row(row_id: str, root: Path = store.ROOT) -> tuple[str, dict] | None:
    return next(((k, r) for k, r in _fired(root) if r.get("id") == row_id), None)


def find_by_text(message: str, root: Path = store.ROOT) -> tuple[str, dict] | None:
    """The message a reply points at, by its text as sent: title, new line, body."""
    found = [(k, r) for k, r in _fired(root) if f"{r.get('title')}\n{r.get('text')}" == message]
    return max(found, key=lambda x: x[1].get("at_utc") or "") if found else None


def story_row(market: str, card_id: str, alerts_root: Path = store.ROOT) -> dict | None:
    """The fired alert a story's note is saved on (89_TRADE_STORY.md): the card's step that asked Left / Took, else its
    newest step that names a trade."""
    m = store.MARKETS.get(market)
    if m is None:
        return None
    rows = [r for r in store.fired(m, alerts_root) if r.get("card") == card_id and trade_of(r)]
    return next((r for r in reversed(rows) if asks(r)), None) or (rows[-1] if rows else None)


def notes_of(market: str, row: dict, root: Path = ROOT) -> list[dict]:
    """Every note saved on that trade (Telegram replies and story notes), oldest first."""
    t = trade_of(row)
    return [{"at": d["at_utc"], "text": d["text"], "source": d.get("source")} for d in load(root)
            if t and d["market"] == market and d["engine"] == t[0] and str(d["key"]) == t[1] and d.get("text")]


def chosen(row_id: str, root: Path = ROOT) -> str | None:
    """The trader's newest Left / Took on a fired alert, so a card that is edited later keeps its ✓."""
    acts = [d for d in load(root) if d.get("fired_id") == row_id and d.get("action") in ACTIONS]
    return acts[-1]["action"] if acts else None


def find_by_message(message_id, root: Path = store.ROOT) -> tuple[str, dict] | None:
    """The setup a reply points at through its Telegram message: a setup card or a step under it (alerts/cards.py).
    A card's text changes at every step, so its text cannot be matched; its message ids can."""
    from bots.tradegenome_sentinel.alerts import cards
    if not message_id:
        return None
    for key in store.MARKETS:
        c = cards.find_by_message(key, root, int(message_id))
        if not c:
            continue
        for rid in [c.get("ask_row"), *[s.get("row") for s in reversed(c.get("steps") or [])]]:
            found = find_row(rid, root) if rid else None
            if found and trade_of(found[1]):
                return found
    return None


def record(market: str, row: dict, action: str, text: str = "", source: str = "telegram", now: datetime | None = None,
           root: Path = ROOT, result: dict | None = None, journal: str | None = None) -> dict:
    kind, key = trade_of(row)
    out = {"id": f"d-{int((now or datetime.now(UTC)).timestamp() * 1000)}-{secrets.token_hex(2)}", "at_utc": (now or datetime.now(UTC)).isoformat(timespec="seconds"),
           "market": market, "engine": kind, "key": key, "side": side_of(row), "action": action, "text": text[:1500], "source": source,
           "fired_id": row.get("id"), "fired_at": row.get("at_utc"), "url": row.get("url")}
    if result:
        out["result"] = result
    if journal:
        out["journal"] = journal
    root.mkdir(parents=True, exist_ok=True)
    with open(root / "decisions.jsonl", "a", encoding="utf-8", newline="\n") as f:
        f.write(json.dumps(out, default=str) + "\n")
    return out


def load(root: Path = ROOT) -> list[dict]:
    p = root / "decisions.jsonl"
    if not p.exists():
        return []
    return [json.loads(line) for line in p.read_text(encoding="utf-8").splitlines() if line.strip()]


# ---- results: what the rule's paper trade did ------------------------------------------------------------------------


def _risk_r(pts: float, entry, stop) -> float | None:
    try:
        risk = abs(Decimal(str(entry)) - Decimal(str(stop)))
    except (InvalidOperation, TypeError):
        return None
    return round(pts / float(risk), 3) if risk else None


def result_of_trade(tr: dict) -> dict:
    """An EMA5 or EMA buy trade closed by the alert loop."""
    pts = float(tr["net_pts"])
    return {"won": tr["status"] == "win", "pts": pts, "usd": float(tr["net_usd"]), "r": _risk_r(pts, tr["entry"], tr["stop"])}


def result_of_book(x: dict) -> dict:
    """A closed FVG after CHoCH trade."""
    return {"won": x["r"] > 0, "r": round(float(x["r"]), 3), "usd": float(x["usdt"])}


NO_TRADE = {"void": "void", "skip": "skipped", "no trade": "no trade", "cancelled": "not filled", "skipped": "skipped", "dead": "no trade"}


def _results(alerts_root: Path, rows: dict | None = None) -> dict[tuple, dict]:
    """Each trade's paper result, or {"no_trade": why} for a setup that never became a trade. The alert loop's state
    keeps only the newest trades, so the result stored on each fired message is read too and wins. rows: market → its fired
    messages, when the caller has read them already."""
    out: dict[tuple, dict] = {}
    for k, m in store.MARKETS.items():
        st = store.load_state(m, alerts_root) or {}
        for eng in ("ema5", "emabuy", "trend200", "asiabo", "newsbr", "asiafvg"):
            for tr in (st.get(eng) or {}).get("trades") or []:
                if tr.get("status") in ("win", "loss"):
                    out[(k, eng, str(tr["key"]))] = result_of_trade(tr)
                elif tr.get("status") in NO_TRADE:
                    out[(k, eng, str(tr["key"]))] = {"no_trade": NO_TRADE[tr["status"]]}
        for x in (st.get("ngfvg") or {}).get("last") or []:
            if x.get("stage") == "closed" and "r" in x:
                out[(k, "ngfvg", str(x["key"]))] = result_of_book(x)
            elif x.get("stage") in NO_TRADE:
                out[(k, "ngfvg", str(x["key"]))] = {"no_trade": NO_TRADE[x["stage"]]}
        for r in store.fired(m, alerts_root) if rows is None else rows.get(k, []):
            t = trade_of(r)
            if not t:
                continue
            if r.get("event") == "result" and r.get("result"):
                out[(k, *t)] = r["result"]
            elif r.get("event") in NO_TRADE and "won" not in out.get((k, *t), {}):
                out[(k, *t)] = {"no_trade": NO_TRADE[r["event"]]}
    return out


# ---- the review: week, month, quarter --------------------------------------------------------------------------------


def _ist(iso: str) -> datetime:
    return datetime.fromisoformat(iso.replace("Z", "+00:00")).astimezone(UTC) + IST


def period_of(when: datetime, kind: str) -> str:
    if kind == "week":
        return (when - timedelta(days=when.weekday())).strftime("%Y-%m-%d")
    if kind == "month":
        return when.strftime("%Y-%m")
    return f"{when.year} Q{(when.month - 1) // 3 + 1}"


def trades(root: Path = ROOT, alerts_root: Path = store.ROOT) -> list[dict]:
    """One row per trade Sentinel offered or the trader decided on, newest first. `setup` is False for rows that only
    hold notes (a reply on your own trade, or on a message that never asked): listed, never counted in a review."""
    rows: dict[tuple, dict] = {}
    for k, r in _fired(alerts_root):
        t = trade_of(r)
        if t and asks(r) and r.get("ask"):
            rows.setdefault((k, *t), {"market": k, "engine": t[0], "key": t[1], "side": side_of(r), "at": r.get("at_utc"), "url": r.get("url"), "action": None, "notes": [], "result": None,
                                      "setup": t[0] != "trade"})
    for d in load(root):
        id_ = (d["market"], d["engine"], str(d["key"]))
        row = rows.setdefault(id_, {"market": d["market"], "engine": d["engine"], "key": d["key"], "side": d.get("side"), "at": d.get("fired_at") or d["at_utc"], "url": d.get("url"), "action": None, "notes": [], "result": None,
                                                 "setup": False})
        if d["action"] in ACTIONS:
            row["action"] = d["action"]
            row["setup"] = row["setup"] or d["engine"] != "trade"
        if d.get("text"):
            row["notes"].append({"at": d["at_utc"], "text": d["text"], "journal": d.get("journal")})
        if d.get("result"):
            row["result"] = d["result"]
    found = _results(alerts_root)
    for id_, row in rows.items():
        row["result"] = found.get(id_) or row["result"]
        row["label"] = store.MARKETS[row["market"]].label if row["market"] in store.MARKETS else row["market"]
        row["name"] = NAMES.get(row["engine"], row["engine"])
    return sorted(rows.values(), key=lambda r: r["at"] or "", reverse=True)


def outcome(res: dict | None) -> str:
    """open, no trade, won, breakeven or lost."""
    if not res:
        return "open"
    if res.get("no_trade"):
        return "no trade"
    if res.get("won"):
        return "won"
    return "breakeven" if res.get("r") == 0 else "lost"


def summarise(rows: list[dict]) -> dict:
    def part(xs: list[dict]) -> dict:
        kinds = [outcome(x["result"]) for x in xs]
        done = [x["result"] for x, o in zip(xs, kinds) if o in ("won", "breakeven", "lost")]
        with_r = [d["r"] for d in done if d.get("r") is not None]
        return {"n": len(xs), "closed": len(done), "open": kinds.count("open"), "no_trade": kinds.count("no trade"),
                "won": kinds.count("won"), "breakeven": kinds.count("breakeven"), "lost": kinds.count("lost"),
                "r": round(sum(with_r), 2), "r_n": len(with_r), "usd": round(sum(d.get("usd") or 0 for d in done), 2),
                "missed": round(sum(v for v in with_r if v > 0), 2), "missed_n": sum(v > 0 for v in with_r),
                "avoided": round(-sum(v for v in with_r if v < 0), 2), "avoided_n": sum(v < 0 for v in with_r)}
    rows = [r for r in rows if r.get("setup", True)]
    return {"all": part(rows), "took": part([r for r in rows if r["action"] == "took"]), "left": part([r for r in rows if r["action"] == "left"]),
            "open_choice": part([r for r in rows if r["action"] is None])}


def review(root: Path = ROOT, alerts_root: Path = store.ROOT) -> dict:
    rows = trades(root, alerts_root)
    setups = [r for r in rows if r["setup"]]
    periods = {}
    for kind in ("week", "month", "quarter"):
        groups: dict[str, list[dict]] = {}
        for r in setups:
            if r["at"]:
                groups.setdefault(period_of(_ist(r["at"]), kind), []).append(r)
        periods[kind] = [{"period": p, **summarise(xs)} for p, xs in sorted(groups.items(), reverse=True)]
    return {"total": summarise(setups), "periods": periods, "trades": rows, "small_sample": SMALL_SAMPLE}


def _signed(v: float, unit: str = "R") -> str:
    return f"{v:+.2f}{unit}"


def _plural(n: int, word: str) -> str:
    return f"{n} {word}{'' if n == 1 else 's'}"


def _group(name: str, g: dict) -> str:
    """One group's paper results; every setup in it is accounted for (won + breakeven + lost + open + no trade = n)."""
    bits = [f"{g['won']} won", *([f"{g['breakeven']} breakeven"] if g["breakeven"] else []), f"{g['lost']} lost", _signed(g["r"])]
    rest = [*([f"{g['open']} still open"] if g["open"] else []), *([f"{g['no_trade']} ended with no trade"] if g["no_trade"] else [])]
    return f"{name} (paper result): {', '.join(bits)}" + (f"; {', '.join(rest)}" if rest else "")


def summary_text(title: str, s: dict) -> str:
    """One review as a Telegram message. Facts and sample sizes only, no verdict."""
    t, lf, o, a = s["took"], s["left"], s["open_choice"], s["all"]
    lines = [title, f"Setups {a['n']}: took {t['n']}, left {lf['n']}, no decision {o['n']}", _group("Took", t), _group("Left", lf)]
    if o["n"]:
        lines.append(_group("No decision", o))
    if lf["r_n"]:
        net = "net 0.00R" if not lf["r"] else f"net {'missed' if lf['r'] > 0 else 'avoided'} {abs(lf['r']):.2f}R"
        lines.append(f"Effect of leaving: missed {lf['missed']:.2f}R on {_plural(lf['missed_n'], 'winner')}, "
                     f"avoided {lf['avoided']:.2f}R on {_plural(lf['avoided_n'], 'loser')}, {net}")
    no_r = a["closed"] - a["r_n"]
    lines.append(f"All setups, as the rule: {_signed(a['r'])} over {a['r_n']} closed" + (f" ({no_r} more closed with no R)" if no_r else ""))
    if s["all"]["closed"] < SMALL_SAMPLE:
        lines.append(f"Small sample: {s['all']['closed']} closed, need {SMALL_SAMPLE} before reading much into it.")
    return "\n".join(lines)


def last_finished(kind: str, now: datetime) -> str:
    """The newest period of this kind that has ended, at IST time `now` (IST-shifted)."""
    if kind == "week":
        return period_of(now - timedelta(days=7), "week")
    first = now.replace(day=1)
    if kind == "month":
        return period_of(first - timedelta(days=1), "month")
    start = first.replace(month=(now.month - 1) // 3 * 3 + 1)
    return period_of(start - timedelta(days=1), "quarter")
