"""Sentinel alerts (34_ALERTS.md). Read-only market data, no orders.

  python -m bots.tradegenome_sentinel.alerts                 the loop (supervisor job "alerts"): every 10 s, both markets
  python -m bots.tradegenome_sentinel.alerts test [xau|natgas]   one test alert through every channel
  python -m bots.tradegenome_sentinel.alerts telegram-setup  finds your chat id (message the bot first), saves it, tests
  python -m bots.tradegenome_sentinel.alerts notify <xau|natgas|system> <title> <text>   a health alert (supervisor)
"""
from __future__ import annotations

import sys
import time
import traceback
from datetime import UTC, datetime, timedelta
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parents[3]))

from bots.tradegenome_sentinel.alerts import engine, notify, store  # noqa: E402
from bots.tradegenome_sentinel.data.sessions import closed  # noqa: E402

POLL_SECONDS = 10
WINDOW = timedelta(minutes=15)  # candles fetched per pass (covers a missed pass or two)
SYSTEM = store.Market("system", "SENTINEL", "", 8766, 2, store.ROOT, ())


def log(*a) -> None:
    try:  # a log file opened in the Windows code page cannot take ▲ / ↑: never let logging break an alert pass
        print(datetime.now(UTC).isoformat(timespec="seconds"), *a, flush=True)
    except UnicodeEncodeError:
        line = " ".join(str(x) for x in (datetime.now(UTC).isoformat(timespec="seconds"), *a))
        print(line.encode("ascii", "backslashreplace").decode("ascii"), flush=True)


def tracker_records(m: store.Market, since_day: str | None = None) -> list[dict]:
    import json
    out = []
    if not m.tracker.exists():
        return out
    for p in sorted(m.tracker.glob("*.jsonl")):
        if since_day and p.stem < since_day:
            continue
        for line in p.read_text(encoding="utf-8").splitlines():
            if line.strip():
                try:
                    out.append(json.loads(line))
                except ValueError:
                    continue
    return out


def chart_url(m: store.Market, at_ms: int, tf: str | None = None) -> str:
    t = datetime.fromtimestamp(at_ms / 1000, UTC)
    return f"http://127.0.0.1:{m.port}/?date={t:%Y-%m-%d}&at={t.isoformat()}" + (f"&tf={tf}" if tf else "")


def fire(m: store.Market, kind: str, title: str, text: str, url: str, root: Path, push: bool = True, **ids) -> dict:
    row = {"id": f"{kind}-{int(time.time() * 1000)}", "kind": kind, "at_utc": store.now_iso(), "title": title,
           "text": text, "url": url, **ids}
    row["notified"] = notify.send(title, text, url) if push else {"skipped": "late"}
    store.record(m, row, root)
    log("ALERT", m.key, text, row["notified"])
    return row


def initial_state(m: store.Market) -> dict:
    """First run: every setup already recorded counts as seen, so starting the loop never floods old setups."""
    return {"setups_seen": [r["id"] for r in tracker_records(m) if r.get("id")], "alerts": {}}


def pass_market(m: store.Market, state: dict, now: datetime, get, root: Path = store.ROOT) -> dict:
    d = store.load(m, root)
    s = d["settings"]
    # Stage A setups (the tracker's records), on the switched-on timeframes
    seen = set(state.get("setups_seen") or [])
    for rec in tracker_records(m, (now - timedelta(days=2)).strftime("%Y-%m-%d")):
        sid = rec.get("id")
        if not sid or sid in seen:
            continue
        seen.add(sid)
        state["setups_seen"] = sorted(seen)  # before sending: a failure later in the pass never re-sends this one
        if rec.get("tf") in s["setup_tfs"] and engine.page_pass(rec):
            close_ms = int(datetime.fromisoformat(rec["close_utc"].replace("Z", "+00:00")).timestamp() * 1000)
            fire(m, "setup", f"TradeGenome · {m.label} {rec['tf']} setup", engine.setup_text(m.label, rec, m.dp),
                 chart_url(m, close_ms, rec["tf"]), root, push=not engine.is_late(rec), setup_id=sid)
    state["setups_seen"] = sorted(seen)[-5000:] if len(seen) > 5000 else sorted(seen)
    # the trader's price / zone alerts
    done = {r.get("alert_id") for r in store.fired(m, root) if r.get("alert_id")}
    active = [a for a in d["alerts"] if a["repeat"] or a["id"] not in done]
    st_all = state.setdefault("alerts", {})
    for k in [k for k in st_all if k not in {a["id"] for a in d["alerts"]}]:
        del st_all[k]  # deleted on the page
    if active and not (s["session_only"] and closed(now)):
        now_ms = int(now.timestamp() * 1000)
        fetch = get(now - WINDOW, now, m.pair)
        if fetch.payload is None:
            log("price fetch failed", m.key, fetch.error)
        else:
            cs = engine.candles_from(fetch.payload, now_ms)
            for a in active:
                c, st_all[a["id"]] = engine.step(a, st_all.get(a["id"]), cs)
                if c is None:
                    continue
                if a["kind"] == "price":
                    text, tf = engine.price_text(m.label, a, c, m.dp), None
                else:
                    text, tf = engine.zone_text(m.label, a, c, m.dp), a["zone"].get("tf") or None
                if a.get("note"):
                    text += f" · {a['note']}"
                fire(m, a["kind"], f"TradeGenome · {m.label} {a['kind']} alert", text, chart_url(m, c.open_ms, tf), root,
                     alert_id=a["id"])
    return state


def loop() -> None:
    from bots.tradegenome_sentinel.live.feed import http_get
    states = {k: store.load_state(m) or initial_state(m) for k, m in store.MARKETS.items()}
    for k, m in store.MARKETS.items():
        store.save_state(m, states[k])
    log(f"alerts up: {', '.join(m.label for m in store.MARKETS.values())}; telegram "
        f"{'on' if all(notify.telegram_config()) else 'off'}")
    while True:
        for k, m in store.MARKETS.items():
            try:
                states[k] = pass_market(m, states[k], datetime.now(UTC), http_get)
                store.save_state(m, states[k])
            except Exception:  # one market's problem never stops the other or the loop
                log("pass failed", k, traceback.format_exc(limit=3))
        time.sleep(POLL_SECONDS)


def telegram_setup() -> int:
    from bots.tradegenome_sentinel.store.db import SENTINEL_ENV, _read_env
    token, chat = notify.telegram_config()
    if not token:
        print("Add SENTINEL_TELEGRAM_TOKEN=<token from @BotFather> to bots/tradegenome_sentinel/.env first.")
        return 2
    if not chat:
        chats = notify.find_chat_id(token)
        if not chats:
            print("No chat found: open your bot in Telegram, send it any message (e.g. /start), then run this again.")
            return 2
        chat = chats[-1]["id"]
        env = _read_env(SENTINEL_ENV)
        if "SENTINEL_TELEGRAM_CHAT_ID" not in env:
            with open(SENTINEL_ENV, "a", encoding="utf-8") as f:
                f.write(f"\nSENTINEL_TELEGRAM_CHAT_ID={chat}\n")
        print(f"chat {chats[-1]['name'] or chat} saved")
    print("test:", notify.telegram("TradeGenome Sentinel: Telegram alerts are on."))
    return 0


def main(argv: list[str]) -> int:
    if not argv:
        loop()
        return 0
    cmd = argv[0]
    if cmd == "test":
        m = store.MARKETS.get(argv[1] if len(argv) > 1 else "natgas", store.MARKETS["natgas"])
        fire(m, "test", f"TradeGenome · {m.label} test alert", f"{m.label} test alert · alerts reach you here",
             f"http://127.0.0.1:{m.port}/?mode=live", store.ROOT)
        return 0
    if cmd == "telegram-setup":
        return telegram_setup()
    if cmd == "notify" and len(argv) >= 4:
        m = store.MARKETS.get(argv[1], SYSTEM)
        fire(m, "health", argv[2], argv[3], f"http://127.0.0.1:{m.port}/?mode=live", store.ROOT)
        return 0
    print(__doc__)
    return 2


if __name__ == "__main__":
    raise SystemExit(main(sys.argv[1:]))
