"""Your real CoinDCX trades' results per setup and wallet, from the journal (66_TRADE_SETUP_TAG.md).

This reads the journal's analytics endpoint (`internal/sentinel/analytics/setups`) and formats it for Telegram.
- `/setups` answers on demand.
- The weekly, monthly and quarterly reviews add the same lines next to the rule's paper results (doc 60).

Facts and sample sizes only: no verdicts. Untagged trades are their own group.
"""
from __future__ import annotations

from datetime import date, datetime, timedelta

from bots.tradegenome_sentinel.decisions import core

SETUP_WORDS = {"ema5": "ema5", "emabuy": "emabuy", "ema-buy": "emabuy", "fvg": "ngfvg", "ngfvg": "ngfvg", "choch": "ngfvg",
               "f1": "trend200", "trend200": "trend200", "ema200": "trend200", "trendline": "trend200",
               "asiabo": "asiabo", "asia": "asiabo", "box": "asiabo",
               "asiafvg": "asiafvg", "sweep": "asiafvg",
               "newsbr": "newsbr", "news": "newsbr", "bracket": "newsbr",
               "own": "own", "untagged": "untagged", "untag": "untagged"}
BY_WORDS = {"wallet": "wallet", "wallets": "wallet", "both": "setup_wallet", "symbol": "symbol", "market": "symbol",
            "markets": "symbol", "setup": "setup", "setups": "setup"}
WALLET_WORDS = {"inr": "INR", "usdt": "USDT"}
HELP = ("/setups shows your real closed trades per setup, last 30 days. Add any of:\n"
        "  week · month · quarter · year · all (the period)\n"
        "  wallet · both · market (how to split: by wallet, setup × wallet, or market)\n"
        "  ema5 · emabuy · fvg · f1 · asia · own · untagged (one setup)\n"
        "  inr · usdt (one wallet)\n"
        "e.g. /setups month both · /setups ema5 · /setups all usdt · /tag to tag older trades")


def period_range(kind: str, period: str) -> tuple[str, str]:
    """A review period (core.period_of) → (from, to) dates, both inclusive."""
    if kind == "week":
        d = date.fromisoformat(period)
        return d.isoformat(), (d + timedelta(days=6)).isoformat()
    if kind == "month":
        y, m = map(int, period.split("-"))
        nxt = date(y + (m == 12), m % 12 + 1, 1)
        return date(y, m, 1).isoformat(), (nxt - timedelta(days=1)).isoformat()
    y, q = int(period.split(" Q")[0]), int(period.split(" Q")[1])
    first = date(y, 3 * (q - 1) + 1, 1)
    nxt = date(y + (q == 4), (3 * q) % 12 + 1, 1)
    return first.isoformat(), (nxt - timedelta(days=1)).isoformat()


def parse(text: str, today: date) -> dict:
    """`/setups month both ema5 usdt` → the query. Unknown words are ignored."""
    q = {"from": (today - timedelta(days=29)).isoformat(), "to": today.isoformat(), "by": "setup", "setup": None, "wallet": None,
         "label": "last 30 days"}
    for w in text.lower().split()[1:]:
        if w in ("week", "month", "quarter", "year", "all"):
            start = {"week": today - timedelta(days=today.weekday()), "month": today.replace(day=1),
                     "quarter": today.replace(month=(today.month - 1) // 3 * 3 + 1, day=1), "year": today.replace(month=1, day=1),
                     "all": date(2020, 1, 1)}[w]
            q.update({"from": start.isoformat(), "label": {"week": "this week", "month": "this month", "quarter": "this quarter",
                                                           "year": "this year", "all": "all time"}[w]})
        elif w in BY_WORDS:
            q["by"] = BY_WORDS[w]
        elif w in SETUP_WORDS:
            q["setup"] = SETUP_WORDS[w]
        elif w in WALLET_WORDS:
            q["wallet"] = WALLET_WORDS[w]
    if q["setup"] and q["by"] == "setup":
        q["by"] = "wallet"  # one setup: split it by wallet
    return q


def fetch(q: dict, ticket=None) -> tuple[dict | None, str | None]:
    if ticket is None:
        from bots.tradegenome_sentinel.viewer.journal import ticket  # noqa: PLC0415
    params = "&".join(f"{k}={q[k]}" for k in ("from", "to", "by", "setup", "wallet") if q.get(k))
    code, out = ticket("GET", f"analytics/setups?{params}")
    if code != 200:
        return None, str(out.get("message") or f"HTTP {code}")[:150]
    return out, None


def _pct(v) -> str:
    return f"{float(v) * 100:.0f}%" if v is not None else "–"


def lines(out: dict) -> list[str]:
    rows = out.get("rows") or []
    if not rows:
        return ["no closed real trades"]
    res = []
    for r in rows:
        r_part = f" · avg {float(r['avg_r']):+.2f}R ({r['r_sample']} with R)" if r.get("avg_r") is not None else " · no R recorded"
        res.append(f"{r['label']}: {r['trades']} {'trade' if r['trades'] == 1 else 'trades'} · {r['wins']}W {r['losses']}L · "
                   f"win {_pct(r.get('win_rate'))}{r_part} · {float(r['total_pnl']):+.2f} USDT")
    small = sum(1 for r in rows if not r.get("enough_data"))
    if small:
        res.append(f"Small sample: {small} of {len(rows)} groups have under {out.get('min_sample', 5)} trades.")
    if out.get("untagged"):
        res.append(f"{out['untagged']} of {out['total_trades']} not tagged: /tag to tag them.")
    return res


def text(query_text: str, today: date | None = None, ticket=None) -> str:
    if query_text.lower().split()[1:2] == ["help"]:
        return HELP
    q = parse(query_text, today or (datetime.now(core.UTC) + core.IST).date())
    out, why = fetch(q, ticket)
    if out is None:
        return f"The journal did not answer ({why}). Try again in a minute."
    split = {"setup": "by setup", "wallet": "by wallet", "setup_wallet": "by setup × wallet", "symbol": "by market"}[q["by"]]
    narrow = " · ".join(x for x in (q["setup"] and f"setup {q['setup']}", q["wallet"] and f"wallet {q['wallet']}") if x)
    head = f"📊 YOUR REAL TRADES (closed) · {split}{' · ' + narrow if narrow else ''}\n{q['label']}: {q['from']} to {q['to']}"
    return "\n".join([head, *lines(out), "", "/setups help for more ways to ask."])


def review_lines(kind: str, period: str, ticket=None) -> list[str]:
    """The real trades of a review period, by setup, for the weekly / monthly / quarterly review."""
    a, b = period_range(kind, period)
    out, why = fetch({"from": a, "to": b, "by": "setup"}, ticket)
    if out is None:
        return [f"Your real trades: the journal did not answer ({why})."]
    return ["Your real trades (journal), by setup:", *lines(out)]
