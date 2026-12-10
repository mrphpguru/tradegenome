"""The 'news' supervisor job and its machine commands (62_NEWS_RISK.md).

    python -m bots.tradegenome_sentinel.news run                 # the job (supervisor)
    python -m bots.tradegenome_sentinel.news once [--send]       # one cycle; prints, sends only with --send
    python -m bots.tradegenome_sentinel.news status
    python -m bots.tradegenome_sentinel.news review --market xau --open "2026-11-06 14:18" --close "2026-11-06 19:00"
                [--side long --entry 4079.77 --sl 4043 --exit 4043]   (times IST)
    python -m bots.tradegenome_sentinel.news backfill --since 2026-01-09
    python -m bots.tradegenome_sentinel.news override add|move|cancel|mute|unmute --key us_cpi:2026-11 [--at "2026-11-12 08:30"] --reason "..."
                (--at is New York time)
    python -m bots.tradegenome_sentinel.news actual --key us_jobs:2026-11 --title "Non-Farm Employment Change" --value 120K
"""
from __future__ import annotations

import argparse
import hashlib
import json
import os
import re
import subprocess
import sys
import time
from datetime import UTC, date, datetime, timedelta

from bots.tradegenome_sentinel.alerts import notify, store
from bots.tradegenome_sentinel.data import native
from bots.tradegenome_sentinel.news import alerts, calendar, candles, catalog, db, impact, reactions, review, sources

ROOT = native.STORAGE / "news"
STATE = ROOT / "calendar.json"
SENT = ROOT / "sent.json"
RAW = ROOT / "raw"           # Forex Factory files: gitignored (62 §2, D3)
RECORDS = ROOT / "records"   # derived records, git-synced to the office (no FF forecast / impact text)
LOG = native.STORAGE / "logs" / "news.log"
MIN = 60_000
FF_EVERY_MS = 30 * MIN
FF_NEAR_MS = 5 * MIN
OFFICIAL_IST_HOUR = 6        # daily, after the 06:00 archive
TICK_S = 20
URL = "http://127.0.0.1:8760/"
GIT_DROP = ("forecast", "previous", "ff_impact", "uid")


def log(*a) -> None:
    LOG.parent.mkdir(parents=True, exist_ok=True)
    with LOG.open("a", encoding="utf-8") as f:
        f.write(f"{datetime.now(UTC).isoformat(timespec='seconds')} " + " ".join(str(x) for x in a) + "\n")


def _load(path, default):
    try:
        return json.loads(path.read_text(encoding="utf-8"))
    except (OSError, ValueError):
        return default


def _save(path, obj) -> None:
    store._write(path, obj)  # atomic, fsync, waits for a reader on Windows


def now_ms() -> int:
    return int(time.time() * 1000)


def persist(records: list[dict]) -> str:
    """MySQL (or the queue), plus the git-synced daily copy without Forex Factory's own text."""
    recs = [r for r in records if r.get("kind") != "marker"]
    if not recs:
        return "empty"
    day = datetime.now(UTC).strftime("%Y-%m-%d")
    RECORDS.mkdir(parents=True, exist_ok=True)
    with (RECORDS / f"{day}.jsonl").open("a", encoding="utf-8") as f:
        for r in recs:
            f.write(json.dumps({k: v for k, v in r.items() if k not in GIT_DROP}, default=str) + "\n")
    return db.write(recs)


# ---- one cycle ---------------------------------------------------------------------------------------------------------

def ff_due(state: dict, t: int) -> bool:
    last = int(state["fetch"].get("ff_try_ms") or 0)
    back = int(state["fetch"].get("ff_backoff_ms") or 0)
    near = any(catalog.tier(e["type"], m) == 1 for _, e in calendar.upcoming(state, t, 60 * MIN) for m in catalog.MARKETS)
    return t - last >= max(FF_NEAR_MS if near else FF_EVERY_MS, back)


def do_ff(state: dict, t: int, fetch=sources.fetch) -> list[dict]:
    st = state["fetch"]
    st["ff_try_ms"] = t
    f = fetch(sources.FF_JSON, t, st.get("ff_etag", ""))
    recs = [{"kind": "fetch", "source": "ff_json", "url": f.url, "at_ms": t, "http_status": f.status, "etag": f.etag,
             "not_modified": f.not_modified, "rows": 0, "sha256": f.sha256, "client_version": sources.CLIENT_VERSION, "error": f.error}]
    if f.error:
        st["ff_fails"] = int(st.get("ff_fails") or 0) + 1
        st["ff_backoff_ms"] = min(6 * 60 * MIN, FF_EVERY_MS * (2 ** min(st["ff_fails"], 4)))
        log("ff failed:", f.error, "backoff min", st["ff_backoff_ms"] // MIN)
        return recs
    st["ff_fails"], st["ff_backoff_ms"], st["ff_ok_ms"] = 0, 0, t
    if f.not_modified:
        return recs
    st["ff_etag"] = f.etag
    RAW.mkdir(parents=True, exist_ok=True)
    (RAW / f"ff_{datetime.now(UTC):%Y%m%dT%H%M%S}.json").write_bytes(f.body)
    try:
        rows, span = sources.parse_ff_json(f.body)
    except ValueError as e:
        log("ff json unreadable:", e)
        recs[0]["error"] = f"unreadable: {e}"[:500]
        return recs
    ics = fetch(sources.FF_ICS, t)
    recs.append({"kind": "fetch", "source": "ff_ics", "url": ics.url, "at_ms": t, "http_status": ics.status, "etag": ics.etag,
                 "not_modified": False, "rows": 0, "sha256": ics.sha256, "client_version": sources.CLIENT_VERSION, "error": ics.error})
    if ics.body:
        (RAW / f"ff_{datetime.now(UTC):%Y%m%dT%H%M%S}.ics").write_bytes(ics.body)
        rows = sources.attach_uids(rows, sources.parse_ff_ics(ics.body))
    recs[0]["rows"] = len(rows)
    vers = calendar.merge_ff(state, rows, span, t)
    for v in vers:
        if v["kind"] == "version" and v["source"] == "ff_json":
            v["fetch_ref"] = {"source": "ff_json", "at_ms": t}
    return recs + vers


def official_due(state: dict, t: int) -> bool:
    last = int(state["fetch"].get("official_ms") or 0)
    today6 = datetime.combine(datetime.fromtimestamp(t / 1000, catalog.IST).date(),
                              datetime.min.time().replace(hour=OFFICIAL_IST_HOUR), catalog.IST)
    return last < int(today6.timestamp() * 1000) <= t or t - last > 26 * 60 * MIN


def eia_gas_rule(mondays: list[date]) -> list[dict]:
    """Natural gas storage: Thursday 10:30 New York (EIA's page refuses automated reads; holidays come from FF/overrides)."""
    out = []
    for mon in mondays:
        d = datetime.combine(mon + timedelta(days=3), datetime.min.time().replace(hour=10, minute=30), catalog.NY)
        ms = int(d.timestamp() * 1000)
        out.append(sources._row("eia_rule", catalog.BY_KEY["eia_gas"], "Natural Gas Storage", ms, d.isoformat(timespec="minutes")))
    return out


def mondays(start: date, end: date) -> list[date]:
    d = start - timedelta(days=start.weekday())
    out = []
    while d <= end:
        out.append(d)
        d += timedelta(days=7)
    return out


def do_official(state: dict, t: int, since: date | None = None, fetch=sources.fetch) -> list[dict]:
    """Fed + EIA oil (pages), BLS (hand list), EIA gas (rule). Only from `since` (default: this week) to 8 weeks out."""
    state["fetch"]["official_ms"] = t
    today = datetime.fromtimestamp(t / 1000, catalog.NY).date()
    since = since or (today - timedelta(days=today.weekday()))
    weeks = mondays(since, today + timedelta(days=56))
    lo = int(datetime.combine(since, datetime.min.time(), catalog.NY).timestamp() * 1000)
    hi = int(datetime.combine(today + timedelta(days=63), datetime.min.time(), catalog.NY).timestamp() * 1000)
    recs, rows = [], []
    for src, url, parse in (("fed", sources.FED, lambda b: sources.parse_fed(b)),
                            ("eia_wpsr", sources.EIA_WPSR, lambda b: sources.parse_eia_wpsr(b, weeks))):
        f = fetch(url, t)
        got = parse(f.body) if f.body else []
        if f.body and not got:
            log(f"official {src}: page read but nothing parsed (layout changed?)")
        recs.append({"kind": "fetch", "source": src, "url": url, "at_ms": t, "http_status": f.status, "etag": f.etag,
                     "not_modified": False, "rows": len(got), "sha256": f.sha256, "client_version": sources.CLIENT_VERSION,
                     "error": f.error or ("" if got or not f.body else "nothing parsed")})
        rows += got
    rows += sources.bls_rows() + eia_gas_rule(weeks)
    rows = [r for r in rows if lo <= r["utc_ms"] < hi]
    return recs + calendar.merge_official(state, rows, t)


def do_reactions(state: dict, t: int) -> list[dict]:
    """Each release is measured on all four markets once T+30 has closed; a gap is retried for 3 days, then noted."""
    recs = []
    for key, ev in state["events"].items():
        ms = ev.get("scheduled_ms")
        if ms is None or ev.get("status") == "cancelled" or not (t - 3 * 24 * 60 * MIN <= ms <= t - reactions.WAIT_AFTER_MS):
            continue
        done = ev.setdefault("measured", {})
        for m in catalog.MARKETS:
            if m in done:
                continue
            r = reactions.measure(m, ms)
            if r is not None:
                recs.append({"kind": "reaction", "event_key": key, **r, "measured_ms": t})
                impact.add([recs[-1]])
                done[m] = "ok"
            elif t - ms > 3 * 24 * 60 * MIN - 30 * MIN:
                done[m] = "gap"
        recs += excursions_for(key, ev, t)
    return recs


def excursions_for(key: str, ev: dict, t: int) -> list[dict]:
    """The stop-comparison path of a release on each market, once (62 §15)."""
    out = []
    ms = ev.get("scheduled_ms")
    done = ev.setdefault("excursion", {})
    for m in catalog.MARKETS:
        if m in done or ms is None:
            continue
        x = reactions.excursion(m, ms)
        if x is not None:
            out.append({"kind": "excursion", "event_key": key, **x, "measured_ms": t})
            done[m] = "ok"
        elif t - ms > 3 * 24 * 60 * MIN - 30 * MIN:
            done[m] = "gap"
    impact.add_exc(out)
    return out


ENTRY_RE = re.compile(r"Entry(?: limit)?:? ≈? ?(-?[0-9]+(?:\.[0-9]+)?)")
SL_RE = re.compile(r"(?<![A-Za-z])SL:? ≈? ?(-?[0-9]+(?:\.[0-9]+)?)")


def setup_of(row: dict) -> dict:
    """What a setup message says, read-only: strategy, side, and its rule stop distance when the message gives it."""
    title = row.get("title", "").replace("TradeGenome · ", "")
    side = "long" if " BUY" in title else "short" if " SELL" in title else None
    e, s = ENTRY_RE.search(row.get("text") or ""), SL_RE.search(row.get("text") or "")
    dist = abs(float(e.group(1)) - float(s.group(1))) if e and s else None
    return {"title": title, "engine": row.get("kind"), "side": side, "stop_dist": dist}


def forming_setups(t: int) -> dict[str, dict]:
    """market → the latest setup message of the last 20 minutes that is still forming / ready (read-only)."""
    out = {}
    for k, m in store.MARKETS.items():
        for row in reversed(store.fired(m, limit=40)):
            at = datetime.fromisoformat(row["at_utc"]).timestamp() * 1000
            if t - at > 20 * MIN:
                break
            if row.get("kind") in ("ema5", "emabuy", "ngfvg") and row.get("event") in ("heads_up", "ready", "setup"):
                out[k] = setup_of(row)
                break
    return out


def load_stats() -> dict:
    """(event type, market) → past impact, from the local reactions file (works without MySQL)."""
    from bots.tradegenome_sentinel.news import impact
    return impact.all_stats()


def rule_stops_due(t: int, cache: dict) -> None:
    """Each strategy's typical rule stop, refreshed once a day after 06:45 IST in its own process (it replays every
    rule, about 90 s), so the warnings are never held up."""
    rs = impact.rule_stops()
    newest = max((int(v["computed_ms"]) for m in rs.values() for v in m.values()), default=0)
    after = int(datetime.combine(datetime.fromtimestamp(t / 1000, catalog.IST).date(),
                                 datetime.min.time().replace(hour=6, minute=45), catalog.IST).timestamp() * 1000)
    if newest >= after or t < after or t - cache.get("rule_spawned", 0) < 60 * MIN:
        return
    cache["rule_spawned"] = t
    subprocess.Popen([sys.executable, "-I", "-c", "import sys, runpy; sys.path.insert(0, r'%s'); sys.argv=['news', 'rule-stops'];"
                      " runpy.run_module('bots.tradegenome_sentinel.news', run_name='__main__')" % native.REPO_ROOT],
                     stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, creationflags=getattr(subprocess, "CREATE_NO_WINDOW", 0))
    log("rule stops refresh started")


def cycle(state: dict, sent: dict, send: bool, cache: dict) -> list[alerts.Message]:
    t = now_ms()
    recs: list[dict] = []
    if official_due(state, t):
        recs += do_official(state, t)
    if ff_due(state, t):
        recs += do_ff(state, t)
    recs += do_reactions(state, t)
    if t - cache.get("stats_ms", 0) > 60 * MIN:
        cache["stats"], cache["stats_ms"] = load_stats(), t
        cache["exc"], cache["rule"] = impact.load_exc(), impact.rule_stops()
    rule_stops_due(t, cache)
    from bots.tradegenome_sentinel.account import live as account_live
    views, stale = account_live.lot_views()
    positions = {} if stale else alerts.positions_from_lots(views, {k: m.pair for k, m in store.MARKETS.items()})
    if stale:
        cache.setdefault("stale_logged", 0)
        if t - cache["stale_logged"] > 60 * MIN:
            log("positions unknown:", stale)
            cache["stale_logged"] = t
    prices = {m: (candles.last_price(m, t) or (0, None))[1] for m in catalog.MARKETS}
    msgs = alerts.decide(state, t, positions, forming_setups(t), prices, cache.get("stats", {}), set(sent), url=URL,
                         exc=cache.get("exc"), rule=cache.get("rule"))
    for msg in msgs:
        tg = "dry"
        if send:
            res = notify.send(msg.title, msg.text, msg.url)
            tg = str(res.get("telegram", ""))[:16]
        sha = hashlib.sha256(f"{msg.title}\n{msg.text}".encode()).hexdigest()
        if not send:  # a dry cycle never marks a warning as sent, so the real one still goes out
            log("would send", msg.title)
            continue
        for r in msg.rows:
            sent[r["dedup_key"]] = t
            r.update(telegram=tg, text_sha256=sha)
        recs += msg.rows
        log("sent", msg.title, "|", tg)
    state["updated_ms"] = t
    _save(STATE, state)
    _save(SENT, {k: v for k, v in sent.items() if t - v < 30 * 24 * 60 * MIN})
    out = persist(recs)
    if out not in ("ok", "empty"):
        log("db:", out)
    return msgs


def run() -> int:
    log("news job up")
    state, sent, cache = _load(STATE, calendar.empty()), _load(SENT, {}), {}
    while True:
        try:
            cycle(state, sent, True, cache)
        except Exception as e:  # noqa: BLE001 - the job must keep running; the error is logged
            log("cycle failed:", type(e).__name__, str(e)[:300])
        time.sleep(TICK_S)


# ---- machine commands ------------------------------------------------------------------------------------------------

def _ist_ms(s: str) -> int:
    return int(datetime.strptime(s, "%Y-%m-%d %H:%M").replace(tzinfo=catalog.IST).timestamp() * 1000)


def _ny_ms(s: str) -> int:
    return int(datetime.strptime(s, "%Y-%m-%d %H:%M").replace(tzinfo=catalog.NY).timestamp() * 1000)


def cmd_status() -> int:
    state = _load(STATE, calendar.empty())
    f = state["fetch"]
    t = now_ms()
    age = lambda k: f"{(t - int(f[k])) // MIN} min ago" if f.get(k) else "never"  # noqa: E731
    print(f"Forex Factory: last OK {age('ff_ok_ms')}, last try {age('ff_try_ms')}, fails {f.get('ff_fails', 0)}")
    print(f"Official: last read {age('official_ms')}")
    try:
        pend = sum(1 for _ in db.PENDING.open(encoding="utf-8"))
    except OSError:
        pend = 0
    print(f"Queued for MySQL: {pend} batch(es)")
    print("Next 7 days (tier 1):")
    for k, e in calendar.upcoming(state, t, 7 * 24 * 60 * MIN):
        ms = [m for m in catalog.MARKETS if catalog.tier(e["type"], m) == 1]
        if ms:
            print(f"  {catalog.ist(e['scheduled_ms'], '%a %d %b %H:%M')} IST · {e['name']} · {','.join(ms)} · {e['verdict']} · {k}")
    return 0


def cmd_review(a) -> int:
    state = _load(STATE, calendar.empty())
    tr = review.Trade(a.market, _ist_ms(a.open), _ist_ms(a.close), a.side or "", a.entry, a.sl, a.exit, a.note or "")
    measured, warned, actuals = {}, [], {}
    try:
        for key, m, *vals in db.query(
                "SELECT e.event_key, r.market, r.release_ms, r.pre5_pts, r.first_open, r.first_high, r.first_low, r.first_close, "
                "r.max_1m_range_pts, r.range_x, r.volume_x, r.move_30m_pts, r.back_inside_ms FROM sentinel_news_reactions r "
                "JOIN sentinel_news_events e ON e.id=r.event_id WHERE r.market=%s AND r.release_ms BETWEEN %s AND %s",
                (a.market, tr.open_ms - 10 * MIN, tr.close_ms + 10 * MIN)):
            names = ("release_ms", "pre5_pts", "first_open", "first_high", "first_low", "first_close", "max_1m_range_pts",
                     "range_x", "volume_x", "move_30m_pts", "back_inside_ms")
            measured[(key, m)] = {n: (float(v) if v is not None and n not in ("release_ms", "back_inside_ms") else v)
                                  for n, v in zip(names, vals)}
        warned = [{"event_key": k, "stage": s, "sent_ms": int(ms)} for k, s, ms in db.query(
            "SELECT e.event_key, a.stage, a.sent_ms FROM sentinel_news_alerts a JOIN sentinel_news_events e ON e.id=a.event_id "
            "WHERE a.market IN (%s,'all') AND a.sent_ms BETWEEN %s AND %s ORDER BY a.sent_ms", (a.market, tr.open_ms - 24 * 60 * MIN, tr.close_ms))]
        for k, ti, v in db.query("SELECT e.event_key, x.title, x.actual FROM sentinel_news_actuals x JOIN sentinel_news_events e "
                                 "ON e.id=x.event_id ORDER BY x.id"):
            actuals.setdefault(k, {})[ti] = v
    except Exception as e:  # noqa: BLE001
        print(f"(MySQL not available: {type(e).__name__}; measured from the candles instead)")
    print(review.text(tr, state, measured, warned, load_stats(), {k: list(v.items()) for k, v in actuals.items()},
                      impact.load_exc()))
    return 0


def cmd_backfill(a) -> int:
    """History for the stats and the review: official events since `since` (Fed page, BLS hand list, EIA oil and gas
    by rule), their reactions on all four markets, and the gold / silver shock scan with attribution."""
    state = _load(STATE, calendar.empty())
    t = now_ms()
    since = date.fromisoformat(a.since)
    recs = do_official(state, t, since=since)
    for key, ev in state["events"].items():
        ms = ev.get("scheduled_ms")
        if ms is None or ms > t - reactions.WAIT_AFTER_MS or ms < int(datetime.combine(since, datetime.min.time(), catalog.NY).timestamp() * 1000):
            continue
        done = ev.setdefault("measured", {})
        for m in catalog.MARKETS:
            if m not in done:
                r = reactions.measure(m, ms)
                done[m] = "ok" if r else "gap"
                if r:
                    recs.append({"kind": "reaction", "event_key": key, **r, "measured_ms": t})
                    impact.add([recs[-1]])
    releases = [(k, e["scheduled_ms"]) for k, e in state["events"].items() if e.get("scheduled_ms")]
    start = int(datetime.combine(since, datetime.min.time(), catalog.NY).timestamp() * 1000)
    for m in ("xau", "xag"):
        for s in reactions.shocks(m, start, t):
            k, off, how = reactions.attribute(s["shock_ms"], releases)
            recs.append({"kind": "shock", **s, "event_key": k, "offset_s": off, "attribution": how,
                         "method_version": reactions.SHOCK_VERSION, "run_ms": t})
    _save(STATE, state)
    n = {k: sum(r["kind"] == k for r in recs) for k in ("version", "reaction", "shock")}
    print(f"backfill: {n} → {persist(recs)}")
    return 0


def cmd_override(a) -> int:
    state = _load(STATE, calendar.empty())
    t = now_ms()
    ov = {"kind": "override", "event_key": a.key, "action": a.action, "event_type": a.key.split(":", 1)[0],
          "scheduled_utc_ms": _ny_ms(a.at) if a.at else None, "markets": a.markets or "", "tier": None,
          "reason": a.reason, "entered_ms": t}
    recs = [ov] + calendar.apply_override(state, ov, t)
    _save(STATE, state)
    print(f"override {a.action} {a.key}: {persist(recs)}")
    return 0


def cmd_actual(a) -> int:
    print(persist([{"kind": "actual", "event_key": a.key, "title": a.title, "actual": a.value, "source": "manual",
                    "note": a.note or "", "entered_ms": now_ms()}]))
    return 0


def cmd_rule_stops() -> int:
    from bots.tradegenome_sentinel.news import rule_stops
    d = rule_stops.compute()
    rule_stops.save(d)
    log("rule stops:", {m: {k: (v["median"], v["n"]) for k, v in x.items()} for m, x in d.items()})
    for m, x in d.items():
        for k, v in x.items():
            print(f"{m} {v['label']}: median {v['median']} over {v['n']} rule trades")
    return 0


def cmd_excursions(a) -> int:
    """The stop-comparison path for every stored release since `since` (history; live releases get it automatically)."""
    state = _load(STATE, calendar.empty())
    t = now_ms()
    lo = int(datetime.combine(date.fromisoformat(a.since), datetime.min.time(), catalog.NY).timestamp() * 1000)
    recs = []
    for key, ev in state["events"].items():
        ms = ev.get("scheduled_ms")
        if ms is None or ev.get("status") == "cancelled" or not (lo <= ms <= t - reactions.WAIT_AFTER_MS):
            continue
        recs += excursions_for(key, ev, t)
    _save(STATE, state)
    print(f"excursions: {len(recs)} → {persist(recs)}")
    return 0


def main(argv: list[str]) -> int:
    p = argparse.ArgumentParser(prog="news")
    sub = p.add_subparsers(dest="cmd", required=True)
    sub.add_parser("run")
    sub.add_parser("book")
    sub.add_parser("rule-stops")
    ex = sub.add_parser("excursions")
    ex.add_argument("--since", required=True)
    o = sub.add_parser("once")
    o.add_argument("--send", action="store_true")
    sub.add_parser("status")
    r = sub.add_parser("review")
    r.add_argument("--market", required=True, choices=catalog.MARKETS)
    r.add_argument("--open", required=True)
    r.add_argument("--close", required=True)
    r.add_argument("--side", choices=("long", "short"))
    r.add_argument("--entry", type=float)
    r.add_argument("--sl", type=float)
    r.add_argument("--exit", type=float)
    r.add_argument("--note")
    b = sub.add_parser("backfill")
    b.add_argument("--since", required=True)
    ov = sub.add_parser("override")
    ov.add_argument("action", choices=("add", "move", "cancel", "mute", "unmute"))
    ov.add_argument("--key", required=True)
    ov.add_argument("--at")
    ov.add_argument("--markets")
    ov.add_argument("--reason", required=True)
    ac = sub.add_parser("actual")
    ac.add_argument("--key", required=True)
    ac.add_argument("--title", required=True)
    ac.add_argument("--value", required=True)
    ac.add_argument("--note")
    a = p.parse_args(argv)
    if a.cmd == "run":
        return run()
    if a.cmd == "book":
        from bots.tradegenome_sentinel.news import book
        return book.run()
    if a.cmd == "once":
        state, sent = _load(STATE, calendar.empty()), _load(SENT, {})
        for msg in cycle(state, sent, a.send, {}):
            print(f"--- {msg.title}\n{msg.text}\n")
        return 0
    return {"status": lambda: cmd_status(), "review": lambda: cmd_review(a), "backfill": lambda: cmd_backfill(a),
            "override": lambda: cmd_override(a), "actual": lambda: cmd_actual(a), "rule-stops": cmd_rule_stops,
            "excursions": lambda: cmd_excursions(a)}[a.cmd]()


if __name__ == "__main__":
    os.environ.setdefault("PYTHONIOENCODING", "utf-8")
    sys.exit(main(sys.argv[1:]))
