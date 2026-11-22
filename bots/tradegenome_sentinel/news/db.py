"""MySQL record of the News Risk Engine (62_NEWS_RISK.md §7). INSERT only, as the other Sentinel tables; the DDL is
applied by Laravel migrations (php artisan migrate; DDL in database/migrations/sentinel), never from here.

Writes go in batches, one transaction each. If MySQL is down the batch is queued in news/pending.jsonl and replayed in
order next time; foreign keys are resolved from event keys at write time, so a replayed batch needs no ids.
"""
from __future__ import annotations

import hashlib
import json
import os
from pathlib import Path

from bots.tradegenome_sentinel.data import native
from bots.tradegenome_sentinel.news import catalog

ROOT = native.STORAGE / "news"
PENDING = ROOT / "pending.jsonl"


def _event_id(c, key: str, rec: dict) -> int:
    c.execute("SELECT id FROM sentinel_news_events WHERE event_key=%s", (key,))
    row = c.fetchone()
    if row:
        return int(row[0])
    t = catalog.BY_KEY[key.split(":", 1)[0]]
    c.execute("INSERT IGNORE INTO sentinel_news_events (event_key, event_type, country, catalog_version, first_seen_ms) "
              "VALUES (%s,%s,%s,%s,%s)", (key, t.key, t.country, catalog.CATALOG_VERSION,
                                          int(rec.get("observed_ms") or rec.get("checked_ms") or rec.get("sent_ms")
                                              or rec.get("measured_ms") or rec.get("entered_ms") or rec.get("run_ms") or 0)))
    c.execute("SELECT id FROM sentinel_news_events WHERE event_key=%s", (key,))
    return int(c.fetchone()[0])


def _latest_version(c, event_id: int) -> int | None:
    c.execute("SELECT MAX(id) FROM sentinel_news_event_versions WHERE event_id=%s", (event_id,))
    row = c.fetchone()
    return int(row[0]) if row and row[0] is not None else None


def _fetch_id(c, ref: dict | None) -> int | None:
    if not ref:
        return None
    c.execute("SELECT MAX(id) FROM sentinel_news_fetches WHERE source=%s AND fetched_at_ms=%s", (ref["source"], ref["at_ms"]))
    row = c.fetchone()
    return int(row[0]) if row and row[0] is not None else None


def _one(c, r: dict) -> None:
    k = r["kind"]
    if k == "fetch":
        c.execute("INSERT INTO sentinel_news_fetches (source, url, fetched_at_ms, http_status, etag, not_modified, rows_returned, "
                  "response_sha256, client_version, error) VALUES (%s,%s,%s,%s,%s,%s,%s,%s,%s,%s)",
                  (r["source"], r["url"][:255], r["at_ms"], r["http_status"], r["etag"][:128], int(r["not_modified"]),
                   r["rows"], r["sha256"], r["client_version"], r["error"][:500]))
    elif k == "version":
        eid = _event_id(c, r["event_key"], r)
        c.execute("INSERT INTO sentinel_news_event_versions (event_id, fetch_id, source, source_uid, title, status, scheduled_utc_ms, "
                  "tz_name, local_time, ff_impact, forecast, previous, observed_ms) VALUES (%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s)",
                  (eid, _fetch_id(c, r.get("fetch_ref")), r["source"], str(r.get("uid") or "")[:64], r["title"][:160], r["status"],
                   r.get("utc_ms"), r.get("tz_name") or "America/New_York", (r.get("local_time") or "")[:25],
                   (r.get("ff_impact") or "")[:10], (r.get("forecast") or "")[:24], (r.get("previous") or "")[:24], r["observed_ms"]))
    elif k == "verification":
        eid = _event_id(c, r["event_key"], r)
        c.execute("INSERT INTO sentinel_news_verifications (event_id, verdict, ff_utc_ms, official_utc_ms, official_source, detail, checked_ms) "
                  "VALUES (%s,%s,%s,%s,%s,%s,%s)", (eid, r["verdict"], r.get("ff_utc_ms"), r.get("official_utc_ms"),
                                                     r.get("official_source") or "", r.get("detail") or "", r["checked_ms"]))
    elif k == "override":
        c.execute("INSERT INTO sentinel_news_overrides (event_key, action, event_type, scheduled_utc_ms, markets, tier, reason, entered_ms) "
                  "VALUES (%s,%s,%s,%s,%s,%s,%s,%s)", (r["event_key"], r["action"], r.get("event_type") or "", r.get("scheduled_utc_ms"),
                                                       r.get("markets") or "", r.get("tier"), r["reason"][:255], r["entered_ms"]))
    elif k == "alert":
        eid = _event_id(c, r["event_key"], r)
        vid = _latest_version(c, eid)
        if vid is None:  # a rule-made event (the daily reopen) gets its one version row here
            c.execute("INSERT INTO sentinel_news_event_versions (event_id, source, title, status, scheduled_utc_ms, tz_name, local_time, observed_ms) "
                      "VALUES (%s,'session_rule',%s,'scheduled',%s,'America/New_York',%s,%s)",
                      (eid, r.get("title") or "", r.get("scheduled_ms"), (r.get("local_time") or "")[:25], r["sent_ms"]))
            vid = _latest_version(c, eid)
        c.execute("INSERT IGNORE INTO sentinel_news_alerts (dedup_key, event_id, version_id, market, stage, reason, position_key, "
                  "stop_distance_pts, sent_ms, telegram, text_sha256) VALUES (%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s)",
                  (r["dedup_key"][:160], eid, vid, r["market"], r["stage"], r["reason"], (r.get("position_key") or "")[:96],
                   r.get("stop_distance_pts"), r["sent_ms"], r["telegram"][:16], r["text_sha256"]))
    elif k == "reaction":
        eid = _event_id(c, r["event_key"], r)
        c.execute("INSERT IGNORE INTO sentinel_news_reactions (event_id, market, release_ms, pre5_pts, first_open, first_high, first_low, "
                  "first_close, max_1m_range_pts, max_1m_at_ms, direction, range_x, volume_x, move_30m_pts, back_inside_ms, "
                  "candles_sha256, method_version, measured_ms) VALUES (%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s)",
                  (eid, r["market"], r["release_ms"], r["pre5_pts"], r["first_open"], r["first_high"], r["first_low"], r["first_close"],
                   r["max_1m_range_pts"], r["max_1m_at_ms"], r["direction"], r["range_x"], r.get("volume_x"), r["move_30m_pts"],
                   r.get("back_inside_ms"), r["candles_sha256"], r["method_version"], r["measured_ms"]))
    elif k == "excursion":
        eid = _event_id(c, r["event_key"], r)
        path = json.dumps(r["path"], separators=(",", ":"))
        c.execute("INSERT IGNORE INTO sentinel_news_excursions (event_id, market, release_ms, ref_close, down_1m, up_1m, down_5m, up_5m, "
                  "path_json, path_sha256, method_version, measured_ms) VALUES (%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s)",
                  (eid, r["market"], r["release_ms"], r["ref_close"], r["down_1m"], r["up_1m"], r["down_5m"], r["up_5m"],
                   path, hashlib.sha256(path.encode()).hexdigest(), r["method_version"], r["measured_ms"]))
    elif k == "shock":
        eid = _event_id(c, r["event_key"], r) if r.get("event_key") else None
        c.execute("INSERT IGNORE INTO sentinel_news_shocks (market, shock_ms, range_pts, range_x, volume_x, net_pts, nearest_event_id, "
                  "offset_s, attribution, method_version, run_ms) VALUES (%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s)",
                  (r["market"], r["shock_ms"], r["range_pts"], r["range_x"], r.get("volume_x"), r["net_pts"], eid, r.get("offset_s"),
                   r["attribution"], r["method_version"], r["run_ms"]))
    elif k == "actual":
        eid = _event_id(c, r["event_key"], r)
        c.execute("INSERT INTO sentinel_news_actuals (event_id, title, actual, source, note, entered_ms) VALUES (%s,%s,%s,%s,%s,%s)",
                  (eid, r["title"][:160], r["actual"][:24], r["source"][:32], (r.get("note") or "")[:255], r["entered_ms"]))
    else:
        raise ValueError(f"unknown record kind {k}")


def _connect():
    from bots.tradegenome_sentinel.store.db import connect
    return connect()


def _write_batch(batch: list[dict], connect=_connect) -> None:
    conn = connect()
    try:
        c = conn.cursor()
        for r in batch:
            _one(c, r)
        conn.commit()
    except Exception:
        conn.rollback()
        raise
    finally:
        conn.close()


def _queue(batch: list[dict], path: Path) -> None:
    path.parent.mkdir(parents=True, exist_ok=True)
    with path.open("a", encoding="utf-8") as f:
        f.write(json.dumps(batch, default=str) + "\n")
        f.flush()
        os.fsync(f.fileno())


def write(batch: list[dict], connect=_connect, path: Path = PENDING) -> str:
    """'ok', 'queued: why' or 'empty'. Older queued batches go first, so the record stays in order."""
    if not batch:
        return "empty"
    if replay(connect, path) != "ok":
        _queue(batch, path)
        return "queued: earlier batches still waiting"
    try:
        _write_batch(batch, connect)
        return "ok"
    except Exception as e:  # noqa: BLE001 - MySQL down or a bug: never lose the record, never stop the job
        _queue(batch, path)
        return f"queued: {type(e).__name__}: {str(e)[:160]}"


def replay(connect=_connect, path: Path = PENDING) -> str:
    try:
        lines = [ln for ln in path.read_text(encoding="utf-8").splitlines() if ln.strip()]
    except OSError:
        return "ok"
    done = 0
    try:
        for ln in lines:
            _write_batch(json.loads(ln), connect)
            done += 1
    except Exception as e:  # noqa: BLE001
        rest = lines[done:]
        tmp = path.with_suffix(".tmp")
        tmp.write_text("\n".join(rest) + "\n", encoding="utf-8")
        os.replace(tmp, path)
        return f"waiting: {type(e).__name__}"
    path.unlink(missing_ok=True)
    return "ok"


def query(sql: str, args: tuple = (), connect=_connect) -> list[tuple]:
    conn = connect()
    try:
        c = conn.cursor()
        c.execute(sql, args)
        return list(c.fetchall())
    finally:
        conn.close()
