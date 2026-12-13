"""The backtest queue check (doc 113; owner 13 Dec 2026: "Build as planned").

Nightly, read-only: the public site's lab_test_requests on the Hetzner server (SELECT only, as tgsync with the
archive key, the same route as archive/server_sync.py), set against the registry and the bench results here. One short
Telegram note to the owner (memory feedback-telegram-conversation-not-dashboard), from the Lab bot, only when
something is new since the last note:
  * a new request in the queue (its link and votes);
  * a request the owner marked "testing" that has no strategy yet: its rules need writing (strategies/lab/<engine>.py
    + a registry entry with status "testing" and request_id);
  * a Gemini draft of a queued video's rules (publiclab/draft.py, capped, never public): its one-line summary;
  * a request whose bench result is ready (verdict, trades, R): mark it tested in the admin when the page looks right.
Nothing is written to the server and nothing goes on paper or live.

    python -m bots.tradegenome_sentinel.publiclab queue [--dry]
"""
from __future__ import annotations

import json
from pathlib import Path

from bots.tradegenome_sentinel.publiclab import channel, publish

STATE = publish.REPO / "storage" / "bot-sentinel" / "public-channel" / "queue.json"
SQL = ("SELECT id, status, votes, IFNULL(strategy_key, ''), REPLACE(REPLACE(url, '\\t', ' '), '\\n', ' ') "
       "FROM lab_test_requests WHERE status IN ('queued', 'testing') ORDER BY id")


def server_rows() -> list[dict]:
    from bots.tradegenome_sentinel.archive import server_sync
    rows = server_sync.remote_rows(server_sync.env(), SQL)
    return [{"id": int(r[0]), "status": r[1], "votes": int(r[2] or 0), "strategy_key": r[3] or None, "url": r[4]}
            for r in rows if len(r) >= 5]


def benched(registry: dict, bench_dir: Path) -> dict[int, dict]:
    """request id -> its bench result (key, verdict, trades, net R) for registry markets that carry a request_id."""
    out = {}
    for st in registry["strategies"]:
        for mk, ms in st["markets"].items():
            rid = ms.get("request_id") or st.get("request_id")
            p = bench_dir / f"{st['id']}__{mk}.json"
            if not rid or not p.is_file():
                continue
            try:
                b = json.loads(p.read_text(encoding="utf-8"))
            except (OSError, ValueError):
                continue
            s = (b.get("baseline") or {}).get("stats") or {}
            out[int(rid)] = {"key": f"{st['id']}__{mk}", "verdict": (b.get("public") or {}).get("verdict"),
                             "trades": s.get("trades"), "net_r": s.get("net_r"), "version": b.get("version")}
    return out


def has_strategy(registry: dict) -> set[int]:
    return {int(ms.get("request_id") or st.get("request_id")) for st in registry["strategies"] for ms in st["markets"].values()
            if ms.get("request_id") or st.get("request_id")}


def lines(rows: list[dict], registry: dict, bench_dir: Path, seen: dict, drafts_dir: Path | None = None) -> tuple[list[str], dict]:
    """The note's lines for what is new, and the new 'seen' state."""
    from bots.tradegenome_sentinel.publiclab import draft
    res, have = benched(registry, bench_dir), has_strategy(registry)
    out, now = [], {}
    for r in rows:
        rid = r["id"]
        if r["status"] == "queued":
            now[f"q{rid}"] = 1
            if f"q{rid}" not in seen:
                out.append(f"New request #{rid} ({r['votes']} vote{'s' if r['votes'] != 1 else ''}): {r['url']}")
            d = draft.summary(rid, drafts_dir)
            if d:
                now[f"d{rid}"] = 1
                if f"d{rid}" not in seen:
                    out.append(("draft", rid, d))
        elif rid in res:
            b = res[rid]
            k = f"b{rid}:{b['version']}"
            now[k] = 1
            if k not in seen:
                out.append(f"Request #{rid} is tested: {publish.VERDICT_SHORT.get(b['verdict'], b['verdict'])}, "
                           f"{b['trades']} trades, {b['net_r']:+g}R after fees. Check its page, then mark it tested in the admin.")
        elif rid not in have:
            now[f"t{rid}"] = 1
            if f"t{rid}" not in seen:
                out.append(f"Request #{rid} is marked testing and is ready for rules: {r['url']}")
    return out, now


def check(dry: bool = False, rows: list[dict] | None = None, registry: dict | None = None, bench_dir: Path | None = None,
          state_path: Path = STATE, call=channel.api, drafts_dir: Path | None = None, make_drafts=None) -> dict:
    from bots.tradegenome_sentinel.publiclab import draft
    from bots.tradegenome_sentinel.strategies import bench, tracker
    rows = server_rows() if rows is None else rows
    registry = registry or bench.with_ir(tracker.registry())
    todo = [r for r in rows if r["id"] not in has_strategy(registry)]  # a request with rules written needs no draft
    drafted = (make_drafts or draft.run)(todo, drafts_dir) if not dry else None  # Gemini drafts of queued videos (capped)
    registry = registry or tracker.registry()
    try:
        seen = json.loads(state_path.read_text(encoding="utf-8"))
    except (OSError, ValueError):
        seen = {}
    found, now = lines(rows, registry, bench_dir or bench.OUT, seen, drafts_dir)
    out = [x for x in found if isinstance(x, str)]
    cards = [x for x in found if not isinstance(x, str)]  # one message per draft, with its buttons
    every = out + [c[2] for c in cards]
    if not every:
        return {"sent": False, "lines": [], "drafts": drafted}
    text = "🧪 Lab test queue\n\n" + "\n\n".join(out)
    if dry:
        return {"sent": False, "lines": every, "text": text}
    tok, owner = channel.token(), channel.owner_chat()
    if not tok or not owner:
        return {"sent": False, "lines": every, "why": "no Lab bot token or owner chat"}
    oks = []
    if out:
        oks.append(channel.send(tok, owner, {"caption": text[:4000]}, call=call))
    for _, rid, body in cards:
        oks.append(channel.send(tok, owner, {"caption": body[:4000]}, draft.buttons(rid, drafts_dir), call=call))
    ok = all(r.get("ok") for r in oks)
    if ok:
        state_path.parent.mkdir(parents=True, exist_ok=True)
        state_path.write_text(json.dumps({**seen, **now}), encoding="utf-8")
    bad = next((r.get("description") for r in oks if not r.get("ok")), None)
    return {"sent": ok, "lines": every, "drafts": drafted, "error": bad}
