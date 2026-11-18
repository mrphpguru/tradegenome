"""The coach's shadow week (82_DECISION_COACH_C1_PLAN.md §9 step 6): what the card said, minute by minute, recorded only
when it changes, then compared with the Telegram messages and the trader's journal.

    record   each viewer, once a minute: a row whenever a setup appears, changes stage or verdict, or goes away
             → storage/bot-sentinel/coach/shadow/<market>/<YYYY-MM-DD>.jsonl (UTC date), append-only
    python -m bots.tradegenome_sentinel.coach.shadow report [--days 7]
             → the comparison: Telegram ready / setup messages with no coach card near them, coach READY cards with no
               Telegram message, the verdicts and their reasons, and each journal trade against the card at its entry

Read-only towards trading: nothing here sends, orders or changes a rule.
"""
from __future__ import annotations

import json
import sys
from collections import Counter
from datetime import datetime, timedelta, timezone
from pathlib import Path

from bots.tradegenome_sentinel.data import native

UTC = timezone.utc
ROOT = native.STORAGE / "coach" / "shadow"
TELEGRAM = {"ema5": ("ready",), "emabuy": ("ready",), "trend200": ("ready", "filled"), "ngfvg": ("setup",)}
NEAR_MS = 10 * 60_000  # a Telegram message and a coach card of the same strategy this close are the same setup


def _sig(c: dict) -> tuple:
    return c["setup"]["stage"], c["verdict"]["state"], c["verdict"]["reason"]


def transitions(prev: dict, answer: dict, now_ms: int) -> tuple[list[dict], dict]:
    """prev: {setup key: signature} from the last minute. → (rows to record, the new state). An answer with an error
    records nothing and keeps the state (no false 'gone')."""
    if not answer or answer.get("error") or "cards" not in answer:
        return [], prev
    rows, cur = [], {}
    for c in answer["cards"]:
        s, v = c["setup"], c["verdict"]
        k = f"{s['engine']}|{s['key']}"
        cur[k] = _sig(c)
        if prev.get(k) != cur[k]:
            rows.append({"at_ms": now_ms, "market": answer.get("market"), "engine": s["engine"], "key": s["key"],
                         "side": s["side"], "stage": s["stage"], "state": v["state"], "reason": v["reason"],
                         "entry": s.get("entry"), "stop": s.get("stop"), "target": s.get("target"),
                         "setup_ms": s.get("at_ms"), "size": (c.get("size") or {}).get("qty"),
                         "blocked": (c.get("size") or {}).get("blocked"), "rules_version": answer.get("rules_version"),
                         "first": k not in prev})
    for k in prev.keys() - cur.keys():
        eng, _, key = k.partition("|")
        rows.append({"at_ms": now_ms, "market": answer.get("market"), "engine": eng, "key": key, "stage": "gone",
                     "state": None, "reason": None})
    return rows, cur


def path_for(market: str, at_ms: int, root: Path = ROOT) -> Path:
    return root / market / f"{datetime.fromtimestamp(at_ms / 1000, UTC):%Y-%m-%d}.jsonl"


def append(rows: list[dict], root: Path = ROOT) -> None:
    for r in rows:
        p = path_for(r["market"], r["at_ms"], root)
        p.parent.mkdir(parents=True, exist_ok=True)
        with p.open("a", encoding="utf-8") as f:
            f.write(json.dumps(r, ensure_ascii=False) + "\n")


def read(market: str, start_ms: int, end_ms: int, root: Path = ROOT) -> list[dict]:
    out = []
    for p in sorted((root / market).glob("*.jsonl")):
        for line in p.read_text(encoding="utf-8").splitlines():
            if line.strip():
                r = json.loads(line)
                if start_ms <= r["at_ms"] < end_ms:
                    out.append(r)
    return out


def telegram(fired_rows: list[dict], start_ms: int, end_ms: int) -> list[dict]:
    """The strategies' ready / setup messages: {at_ms, engine, event, title}."""
    out = []
    for r in fired_rows:
        if r.get("event") not in TELEGRAM.get(r.get("kind"), ()):
            continue
        at = int(datetime.fromisoformat(r["at_utc"]).timestamp() * 1000)
        if start_ms <= at < end_ms:
            out.append({"at_ms": at, "engine": r["kind"], "event": r["event"], "title": r.get("title")})
    return out


def compare(market: str, coach_rows: list[dict], tg: list[dict], trades: list[dict]) -> dict:
    """Pure: the mismatches and counts of one market."""
    coach_rows = [r for r in coach_rows if r["stage"] != "start"]
    shown = [r for r in coach_rows if r["stage"] in ("ready", "open")]
    missed = [m for m in tg if not any(r["engine"] == m["engine"] and abs(r["at_ms"] - m["at_ms"]) <= NEAR_MS for r in shown)]
    ready = [r for r in coach_rows if r["stage"] == "ready" and r.get("state") == "READY"]
    seen_ready, quiet = set(), []
    for r in ready:
        k = (r["engine"], r["key"])
        if k in seen_ready:
            continue
        seen_ready.add(k)
        if not any(m["engine"] == r["engine"] and abs(m["at_ms"] - r["at_ms"]) <= NEAR_MS for m in tg):
            quiet.append(r)
    verdicts = Counter(r["state"] for r in coach_rows if r["stage"] == "ready")
    reasons = Counter(r["reason"].split(" (")[0] for r in coach_rows if r.get("state") == "STAND_ASIDE")
    by_trade = []
    for t in trades:
        at = t.get("opened_ms")
        if not at:
            continue
        before = [r for r in coach_rows if r["at_ms"] <= at + 60_000]
        last: dict[tuple, dict] = {}
        for r in before:
            last[(r["engine"], r["key"])] = r
        live = [r for r in last.values() if r["stage"] in ("ready", "open") and at - r["at_ms"] <= 3 * 3_600_000]
        side = "long" if str(t.get("direction")).lower() in ("long", "buy") else "short"
        match = [r for r in live if r.get("side") == side]
        by_trade.append({"id": t.get("id"), "opened_ms": at, "side": side, "pnl": t.get("realized_pnl"),
                         "coach": "no setup on the card (off-plan)" if not match else
                         f"{match[-1]['engine']} {match[-1]['stage']}: {match[-1]['state']}" +
                         (f" ({match[-1]['reason']})" if match[-1]['state'] == 'STAND_ASIDE' else "")})
    return {"market": market, "telegram": len(tg), "coach_rows": len(coach_rows), "missed": missed, "quiet": quiet,
            "verdicts": dict(verdicts), "stand_aside_reasons": dict(reasons), "trades": by_trade}


def _hm(ms: int) -> str:
    return datetime.fromtimestamp(ms / 1000, timezone(timedelta(hours=5, minutes=30))).strftime("%d %b %H:%M IST")


def report(days: int = 7, now: datetime | None = None) -> str:
    from bots.tradegenome_sentinel.alerts import store
    from bots.tradegenome_sentinel.coach import rules as cr
    from bots.tradegenome_sentinel.viewer import journal
    now = now or datetime.now(UTC)
    end_ms = int(now.timestamp() * 1000)
    start_ms = end_ms - days * 86_400_000
    lines = [f"Coach shadow report · last {days} days to {_hm(end_ms)}"]
    for mk in cr.live_engines():
        m = store.MARKETS[mk]
        fired = []
        p = store.folder(m) / "fired.jsonl"
        if p.exists():
            fired = [json.loads(x) for x in p.read_text(encoding="utf-8").splitlines() if x.strip()]
        try:
            trades = journal.trades_between(mk, datetime.fromtimestamp(start_ms / 1000, UTC), now)  # noqa: E501
        except Exception as e:  # noqa: BLE001 - the report says the journal was not read
            trades, lines = [], lines + [f"{m.label}: journal not read ({type(e).__name__})"]
        rows = read(mk, start_ms, end_ms)
        starts = [r["at_ms"] for r in rows if r["stage"] == "start"]
        if not starts:
            lines.append(f"\n{m.label}: no coach record in this window yet")
            continue
        s0 = min(starts)  # compare only from when the recorder ran; a restart is a short gap, named below
        trades = [t for t in trades if (t.get("opened_ms") or 0) >= s0]
        c = compare(mk, [r for r in rows if r["stage"] != "start"], telegram(fired, s0, end_ms), trades)
        lines.append(f"\n{m.label}: recorded since {_hm(s0)} · {len(starts)} viewer start(s)")
        lines.append(f"  {c['telegram']} Telegram setup messages · {c['coach_rows']} coach changes · "
                     f"ready verdicts {c['verdicts'] or 'none'}")
        for x in c["missed"]:
            lines.append(f"  MISMATCH Telegram {x['engine']} {x['event']} {_hm(x['at_ms'])} with no coach card within 10 min")
        for x in c["quiet"]:
            lines.append(f"  MISMATCH coach READY {x['engine']} {_hm(x['at_ms'])} with no Telegram message within 10 min")
        for k, n in c["stand_aside_reasons"].items():
            lines.append(f"  stand aside × {n}: {k}")
        for t in c["trades"]:
            lines.append(f"  your trade #{t['id']} {t['side']} {_hm(t['opened_ms'])} (P&L {t['pnl']}): {t['coach']}")
    return "\n".join(lines)


if __name__ == "__main__":
    args = sys.argv[1:]
    if args[:1] == ["report"]:
        d = int(args[args.index("--days") + 1]) if "--days" in args else 7
        print(report(d))
    else:
        print(__doc__)
