"""The weekly strategy review in TradeGenome Lens (doc 101 §6; owner 30 Nov 2026: "that must go to TradeGenome Lens";
"no decoration, facts based on data").

Per live strategy × market, the same three facts as the strategy page (the tracker's answer, never recomputed):
  Q1 market    paper vs backtest (the tracker's health)
  Q2 execution real − paper R on the same setups, by how taken (hand · One-click · Auto)
  Q3 missed    setups not traded since live, the reasons and what they made on paper
then three lines: What deviated · Why · What we do. Nothing is judged under MIN_N (20) — it says "too early (n = …)".
Sent by Lens every Monday 07:30 IST, and on request ("weekly review"). Read-only.
"""
from __future__ import annotations

from datetime import UTC, date, datetime, timedelta

MIN_N = 20
COST_R = 2.0      # a reason whose missed setups made ≥ 2 R on paper is a deviation worth acting on
GAP_R = -0.10     # execution worse than paper by more than 0.1 R a trade (≥ 20 trades) is a deviation
SEND_AT = (7, 30)  # Monday, IST
IST = timedelta(hours=5, minutes=30)
HOW = {"hand": "by hand", "one_click": "One-click", "auto": "Auto"}
REASON = {"outside_window": "outside the tested window", "offer_expired": "▶ Place not tapped in time", "refused": "refused at the PIN",
          "not_filled": "limit not filled", "left": "you chose Left", "offered_not_placed": "offered, not placed",
          "no_answer": "card with no tap", "took_unlinked": "Took with no matching trade", "unknown": "no record of why"}


def _r(v) -> str:
    return "—" if v is None else f"{v:+.2f} R"


def _reason(k: str) -> str:
    return f"safety check {k[6:]}" if k.startswith("check:") else REASON.get(k, k)


def _act(k: str, v: dict, cell: str) -> str | None:
    """What we do about a missed-setup reason that cost (or saved) real R, in plain words."""
    r, n = v["paper_r"], v["setups"]
    if k == "no_answer" and r > 0:
        return f"{cell}: switch on One-click — {n} cards with no tap made {_r(r)} on paper"
    if k == "unknown" and abs(r) >= COST_R:
        return f"{cell}: find out why {n} setups have no record ({_r(r)} on paper)"
    if k == "took_unlinked":
        return f"{cell}: check {n} trades you tapped Took on — late entry, or another wallet?"
    if k == "left" and r > 0:
        return f"{cell}: read your Left notes — Left cost {_r(r)} on {n} setups"
    if k == "offer_expired" and r > 0:
        return f"{cell}: tap ▶ Place sooner — {n} offers expired ({_r(r)} on paper)"
    if k.startswith("check:"):
        return f"{cell}: the {k[6:]} check {'cost' if r > 0 else 'saved'} {_r(abs(r))} on {n} setups — keep or review"
    return None


def block(card: dict, full: dict | None, week_start_ms: int) -> tuple[list[str], list[tuple[str, str, str]]]:
    """One strategy × market: its lines, and its findings (what deviated, why, what we do)."""
    name, market = card.get("name") or card["id"], (card.get("market") or {}).get("label") or (card.get("market") or {}).get("key")
    cell = f"{name} {market}"
    lines, found = [f"▪️ {cell}"], []
    if not full:
        return [*lines, "   ⚪ tracker not answering"], found
    p = full.get("paper") or {}
    n = ((p.get("since_live") or {}).get("trades")) or 0
    week = [x for x in p.get("setups") or [] if x.get("entry_ms", 0) >= week_start_ms and not x.get("skipped")]
    h = full.get("health") or {}
    lvl = h.get("level")
    q1 = "too early" if n < MIN_N else {"ok": "as backtest", "watch": "watch", "alert": "OUTSIDE the backtest range"}.get(lvl, lvl or "—")
    lines.append(f"   Market: {q1} (paper n = {n}) · this week {len(week)} setup{"" if len(week) == 1 else "s"}")
    if n >= MIN_N and lvl == "alert":
        found.append((f"{cell}: paper outside the backtest range", h.get("text") or "the market changed",
                      f"{cell}: research a new version or retire it (your decision)"))
    by = ((full.get("real") or {}).get("by_how") or {})
    parts = [f"{HOW[k]} {v['trades']} · {_r(v.get('gap_r'))}/trade" + (" (too early)" if v["trades"] < MIN_N else "")
             for k, v in by.items() if v.get("trades")]
    lines.append("   Execution vs paper: " + (", ".join(parts) if parts else "no linked trades"))
    for k, v in by.items():
        if v.get("trades", 0) >= MIN_N and v.get("gap_r") is not None and v["gap_r"] < GAP_R:
            found.append((f"{cell}: {HOW[k]} trades {_r(v['gap_r'])} a trade vs paper", "entry / exit off the rule, costs",
                          f"{cell}: look at the {HOW[k]} entries and exits; One-click if by hand"))
    bias_line, bias_found = _bias(full, cell)
    if bias_line:
        lines.append(bias_line)
    found += bias_found
    m = full.get("missed") or {}
    if m.get("setups"):
        top = sorted((m.get("by_reason") or {}).items(), key=lambda kv: -abs(kv[1]["paper_r"]))[:3]
        tot = sum(v["paper_r"] for v in (m.get("by_reason") or {}).values())
        lines.append(f"   Not traded: {m['setups']} → {_r(tot)} on paper" + (" (too early)" if m.get("early") else ""))
        lines.append("   " + " · ".join(f"{_reason(k)} {v['setups']} ({_r(v['paper_r'])})" for k, v in top))
        if not m.get("early"):
            for k, v in top:
                act = _act(k, v, cell)
                if act and abs(v["paper_r"]) >= COST_R:
                    found.append((f"{cell}: {v['setups']} setups not traded — {_reason(k)}", f"{_reason(k)} ({_r(v['paper_r'])} on paper)", act))
    else:
        lines.append("   Not traded: none")
    return lines, found


BIAS_ORDER = ("with", "wait", "against")


def _bias(full: dict, cell: str) -> tuple[str | None, list[tuple[str, str, str]]]:
    """Doc 106 (owner 9 Dec 2026: the bias in the Monday review): the paper trades by the bias at entry — with / wait /
    against — from the tracker's own table. A finding only when both with and against have MIN_N trades and against
    lost while with made money."""
    b = ((full.get("by_condition") or {}).get("bias") or {}).get("paper") or {}
    if not b:
        return None, []
    def part(k):
        v = b.get(k)
        if not v:
            return None
        n = v["trades"]
        return f"{k} {n} · {round(v['win_pct'])}% · {'+' if v['net_usd'] >= 0 else '−'}${abs(v['net_usd']):.0f}" + ("*" if n < MIN_N else "")
    parts = [x for x in (part(k) for k in BIAS_ORDER) if x]
    line = "   Bias at entry (paper): " + " | ".join(parts) + (" (* under 20: too early)" if any(p.endswith("*") for p in parts) else "")
    w, a = b.get("with"), b.get("against")
    found = []
    if w and a and w["trades"] >= MIN_N and a["trades"] >= MIN_N and a["net_usd"] < 0 < w["net_usd"]:
        found.append((f"{cell}: against the bias lost on paper ({a['trades']} trades, −${abs(a['net_usd']):.0f})",
                      "selling into a rising bias (or buying into a falling one)",
                      f"{cell}: test a version that skips or halves against-bias setups (your decision, doc 81)"))
    return line, found


def week_start_ms(today: date) -> int:
    """Monday 00:00 IST of `today`'s week, in UTC ms."""
    monday = today - timedelta(days=today.weekday())
    return int((datetime(monday.year, monday.month, monday.day, tzinfo=UTC) - IST).timestamp() * 1000)


def text(src, today: date) -> str:
    data, why = src.strategies()
    if not data:
        return f"📋 WEEKLY REVIEW\n⚪ Tracker not answering ({why})."
    cards = [c for c in data.get("cards") or [] if c.get("status") == "live"]
    ws = week_start_ms(today)
    out, findings = [f"📋 WEEKLY REVIEW · week of {today - timedelta(days=today.weekday()):%d %b}",
                     "Facts since each strategy went live; nothing judged under 20 trades."], []
    for c in cards:
        full, _ = src.strategy_detail(c["id"], c["market"]["key"])
        lines, found = block(c, full, ws)
        out += ["", *lines]
        findings += found
    out.append("")
    if findings:
        out.append("🔎 What deviated: " + "; ".join(f[0] for f in findings[:4]))
        out.append("❓ Why: " + "; ".join(f[1] for f in findings[:4]))
        out.append("✅ What we do: " + "; ".join(f[2] for f in findings[:4]))
    else:
        out += ["🔎 What deviated: nothing beyond noise (most cells under 20 trades).", "❓ Why: —",
                "✅ What we do: keep collecting; One-click on the cells you want traded."]
    out += learn(src, ws)
    return "\n".join(out)[:4000]


def pick(stories: list[dict], since_ms: int) -> list[dict]:
    """Doc 102 (owner 1 Dec 2026): three stories of the week to learn from — the latest win, the latest loss, and one that
    did not trade (VOID first, then a skip) — this week only (strategies count in R or points, so recency, not size).
    Fewer when the week had fewer."""
    week = sorted([x for x in stories if (x.get("at_ms") or 0) >= since_ms], key=lambda x: -(x.get("at_ms") or 0))
    wins = [x for x in week if (x.get("r") or 0) > 0]
    losses = [x for x in week if x.get("r") is not None and x["r"] < 0]
    other = [x for x in week if x.get("stage") == "void"] + [x for x in week if str(x.get("stage")) in ("skipped",) or "skipped" in str(x.get("outcome"))]
    return [x for x in (wins[:1] + losses[:1] + other[:1])]


def learn(src, since_ms: int) -> list[str]:
    stories, _ = src.stories() if hasattr(src, "stories") else (None, None)
    chosen = pick(stories or [], since_ms)
    if not chosen:
        return []
    when = lambda ms: (datetime.fromtimestamp(ms / 1000, UTC) + IST).strftime("%d %b %H:%M")  # noqa: E731
    lines = ["", "📖 Learn from 3 stories (tap one; in its notes, one line: why it formed · what you were told · what you did · how it ended)"]
    for x in chosen:
        side = "BUY" if x.get("side") == "buy" else "SELL"
        lines.append(f"• {x['market']} {x['strategy']} {side} {when(x['at_ms'])} · {x['outcome']}\n  {x['link']}")
    return lines


def due(st: dict, now: datetime) -> bool:
    """Once a week, from Monday 07:30 IST (later in the week if Lens was down then). The first run only marks this week,
    so a deploy never sends a surprise message."""
    t = now + IST
    week = f"{t.isocalendar().year}-W{t.isocalendar().week:02d}"
    if "review_week" not in st:
        st["review_week"] = week
        return False
    if st["review_week"] == week or (t.weekday() == 0 and (t.hour, t.minute) < SEND_AT):
        return False
    st["review_week"] = week
    return True
