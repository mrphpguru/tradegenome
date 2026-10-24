"""Archive → MySQL ingestion (`sentinel_fetches`, `sentinel_raw_candles`, `sentinel_candle_observations`, and the
dataset / quality records). Resumable and idempotent; never updates or deletes; archive files are read-only inputs.
One market per run (archive/daily.py MARKETS): its pair, its archive folder and its `archive_file` prefix; the state
report, dataset snapshot and quality run describe that pair only, so another market's rows never change gold's.

    python -m bots.tradegenome_sentinel.store.ingest

Per archive file (one transaction):
  1. verify the file against its manifest sha256 (raw bytes, or LF-normalised bytes for files written before the
     2026-10-13 line-ending fix) and the provenance's response sha256 — a failing file is rejected whole;
  2. one `sentinel_fetches` row (identity: response sha256 + resolution + request start + fetch time);
  3. each valid candle: new → inserted (first-seen, never overwritten); same key and same content → no-op;
     same key, different content → `sentinel_candle_observations` (kind 'conflict'), never applied;
  4. rejected rows and conflicts become data-quality findings.
After all files: missing bars per resolution (open-market vs closed window, never filled), then a content-addressed
dataset snapshot and quality run — an unchanged database yields the same identities, so a rerun writes nothing.
"""
from __future__ import annotations

import hashlib
import json
import sys
from collections import Counter, defaultdict
from dataclasses import dataclass, field
from datetime import datetime
from decimal import Decimal
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parents[3]))

from bots.tradegenome_sentinel.archive.daily import ARCHIVE_DIR, MARKETS  # noqa: E402
from bots.tradegenome_sentinel.data.native import REPO_ROOT  # noqa: E402
from bots.tradegenome_sentinel.data.bars import UTC  # noqa: E402
from bots.tradegenome_sentinel.data.sessions import closed  # noqa: E402
from bots.tradegenome_sentinel.store.candles import Candle, Rejection, parse  # noqa: E402

DEFINITION = "archive-ingest-1"
REPORT_DIR = ARCHIVE_DIR.parent / "reports" / "ingest"


def _ms(iso: str) -> int:
    return int(datetime.fromisoformat(iso).astimezone(UTC).timestamp() * 1000)


# ---- store interface ----------------------------------------------------------------------------------------------


class MySQLStore:
    def __init__(self, conn) -> None:
        self.conn = conn

    def fetch_id(self, f: dict) -> tuple[int, bool]:
        """(id, created). Identity: response_sha256 + resolution + req_from_ms + fetched_at_ms."""
        with self.conn.cursor() as c:
            key = (f["response_sha256"], f["resolution"], f["req_from_ms"], f["fetched_at_ms"])
            c.execute("SELECT id FROM sentinel_fetches WHERE response_sha256=%s AND resolution=%s AND req_from_ms=%s "
                      "AND fetched_at_ms=%s", key)
            row = c.fetchone()
            if row:
                return row[0], False
            c.execute("INSERT INTO sentinel_fetches (source, endpoint, pair, resolution, req_from_ms, req_to_ms, "
                      "fetched_at_ms, http_status, payload_status, rows_returned, response_sha256, client_version, "
                      "archive_file, error) VALUES (%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s)",
                      (f["source"], f["endpoint"], f["pair"], f["resolution"], f["req_from_ms"], f["req_to_ms"],
                       f["fetched_at_ms"], f["http_status"], f["payload_status"] or "", f["rows_returned"],
                       f["response_sha256"], f["client_version"], f["archive_file"], f["error"] or ""))
            return c.lastrowid, True

    def existing(self, pair: str, resolution: str, keys: list[int]) -> dict[int, tuple[int, str]]:
        if not keys:
            return {}
        with self.conn.cursor() as c:
            c.execute("SELECT open_ms, id, content_sha256 FROM sentinel_raw_candles WHERE pair=%s AND resolution=%s "
                      "AND open_ms BETWEEN %s AND %s", (pair, resolution, min(keys), max(keys)))
            return {r[0]: (r[1], r[2]) for r in c.fetchall()}

    def insert_candles(self, rows: list[Candle], fetch_id: int) -> int:
        if not rows:
            return 0
        with self.conn.cursor() as c:
            return c.executemany(
                "INSERT IGNORE INTO sentinel_raw_candles (pair, resolution, open_ms, open, high, low, close, volume, "
                "content_sha256, first_fetch_id) VALUES (%s,%s,%s,%s,%s,%s,%s,%s,%s,%s)",
                [(x.pair, x.resolution, x.open_ms, x.open, x.high, x.low, x.close, x.volume, x.content_sha256, fetch_id)
                 for x in rows])

    def insert_observations(self, rows: list[tuple[int, Candle]], fetch_id: int, kind: str) -> int:
        if not rows:
            return 0
        with self.conn.cursor() as c:
            return c.executemany(
                "INSERT IGNORE INTO sentinel_candle_observations (raw_candle_id, fetch_id, kind, open, high, low, close, "
                "volume, content_sha256) VALUES (%s,%s,%s,%s,%s,%s,%s,%s,%s)",
                [(rid, fetch_id, kind, x.open, x.high, x.low, x.close, x.volume, x.content_sha256) for rid, x in rows])

    def commit(self) -> None:
        self.conn.commit()

    def rollback(self) -> None:
        self.conn.rollback()

    def resolutions(self, pair: str) -> list[str]:
        with self.conn.cursor() as c:
            c.execute("SELECT DISTINCT resolution FROM sentinel_raw_candles WHERE pair=%s", (pair,))
            return [r[0] for r in c.fetchall()]

    def known_ingest_findings(self) -> list[dict]:
        with self.conn.cursor() as c:
            c.execute("SELECT DISTINCT check_code, kind, at_ms, detail FROM sentinel_quality_findings WHERE check_code='INGEST'")
            return [{"check": r[0], "kind": r[1], "at_ms": r[2], "detail": json.loads(r[3]) if r[3] else None}
                    for r in c.fetchall()]

    def ingested_files(self) -> set[str]:
        with self.conn.cursor() as c:
            c.execute("SELECT DISTINCT archive_file FROM sentinel_fetches WHERE archive_file <> ''")
            return {r[0] for r in c.fetchall()}

    # whole-table views used after ingestion
    def open_times(self, pair: str, resolution: str) -> list[int]:
        with self.conn.cursor() as c:
            c.execute("SELECT open_ms FROM sentinel_raw_candles WHERE pair=%s AND resolution=%s ORDER BY open_ms",
                      (pair, resolution))
            return [r[0] for r in c.fetchall()]

    def candle_digest(self, pair: str = "B-XAU_USDT") -> tuple[int, int, str]:
        """(rows, max id, sha256 over every candle's identity + content, in key order) for one pair."""
        h = hashlib.sha256()
        n = max_id = 0
        with self.conn.cursor() as c:
            c.execute("SELECT id, pair, resolution, open_ms, content_sha256 FROM sentinel_raw_candles WHERE pair=%s "
                      "ORDER BY pair, resolution, open_ms", (pair,))
            for rid, pair, res, open_ms, sha in c.fetchall():
                h.update(f"{pair}|{res}|{open_ms}|{sha}\n".encode())
                n += 1
                max_id = max(max_id, rid)
        return n, max_id, h.hexdigest()

    def counts(self, pair: str = "B-XAU_USDT") -> dict:
        """Fetches, candles, observations and coverage of one pair; the dataset / quality tables in total."""
        with self.conn.cursor() as c:
            out = {}
            for t, sql in (("sentinel_fetches", "SELECT COUNT(*) FROM sentinel_fetches WHERE pair=%s"),
                           ("sentinel_raw_candles", "SELECT COUNT(*) FROM sentinel_raw_candles WHERE pair=%s"),
                           ("sentinel_candle_observations", "SELECT COUNT(*) FROM sentinel_candle_observations o "
                            "JOIN sentinel_raw_candles r ON r.id = o.raw_candle_id WHERE r.pair=%s")):
                c.execute(sql, (pair,))
                out[t] = c.fetchone()[0]
            for t in ("sentinel_datasets", "sentinel_quality_runs", "sentinel_quality_findings"):
                c.execute(f"SELECT COUNT(*) FROM {t}")
                out[t] = c.fetchone()[0]
            c.execute("SELECT resolution, COUNT(*), MIN(opened_at), MAX(opened_at) FROM sentinel_raw_candles WHERE pair=%s "
                      "GROUP BY resolution ORDER BY resolution+0", (pair,))
            out["coverage"] = {r[0]: {"rows": r[1], "first_utc": str(r[2]), "last_utc": str(r[3])} for r in c.fetchall()}
            return out

    def record_state(self, dataset: dict, report: dict, report_sha: str, report_file: str,
                     findings: list[dict]) -> tuple[bool, bool]:
        """Insert the dataset snapshot and quality run if new (content-addressed); findings only with a new run."""
        with self.conn.cursor() as c:
            c.execute("SELECT id FROM sentinel_datasets WHERE dataset_key=%s", (dataset["dataset_key"],))
            row = c.fetchone()
            new_dataset = row is None
            if new_dataset:
                c.execute("INSERT INTO sentinel_datasets (dataset_key, definition, history_start_ms, params, raw_max_id, "
                          "content_sha256) VALUES (%s,%s,%s,%s,%s,%s)",
                          (dataset["dataset_key"], dataset["definition"], dataset["history_start_ms"],
                           json.dumps(dataset["params"], sort_keys=True), dataset["raw_max_id"],
                           dataset["content_sha256"]))
                dataset_id = c.lastrowid
            else:
                dataset_id = row[0]
            c.execute("SELECT id FROM sentinel_quality_runs WHERE report_sha256=%s", (report_sha,))
            if c.fetchone():
                self.conn.commit()
                return new_dataset, False
            c.execute("INSERT INTO sentinel_quality_runs (dataset_id, definition, verdict, report_sha256, report_file) "
                      "VALUES (%s,%s,%s,%s,%s)", (dataset_id, DEFINITION, report["verdict"], report_sha, report_file))
            run_id = c.lastrowid
            c.executemany("INSERT INTO sentinel_quality_findings (run_id, check_code, kind, at_ms, detail) "
                          "VALUES (%s,%s,%s,%s,%s)",
                          [(run_id, f["check"], f["kind"], f.get("at_ms"), json.dumps(f.get("detail"), default=str))
                           for f in findings])
            self.conn.commit()
            return new_dataset, True


# ---- ingestion ------------------------------------------------------------------------------------------------------


@dataclass
class FileResult:
    path: str
    resolution: str
    status: str  # ingested | already_ingested | rejected
    reason: str = ""
    rows_read: int = 0
    inserted: int = 0
    identical: int = 0
    conflicts: int = 0
    in_file_duplicates: int = 0
    rejected_rows: list[Rejection] = field(default_factory=list)
    warnings: list[Rejection] = field(default_factory=list)


def verify_file(root: Path, entry: dict) -> tuple[bool, str, dict | None]:
    path = root / entry["path"]
    if not path.exists():
        return False, "file missing", None
    b = path.read_bytes()
    if hashlib.sha256(b).hexdigest() != entry["sha256"] and \
            hashlib.sha256(b.replace(b"\r\n", b"\n")).hexdigest() != entry["sha256"]:
        return False, "sha256 does not match the manifest", None
    rec = json.loads(b.decode("utf-8"))
    body = rec.get("response_body")
    if body is None or hashlib.sha256(body.encode("utf-8")).hexdigest() != rec["provenance"].get("response_sha256"):
        return False, "response body does not match its recorded sha256", None
    return True, "", rec


def ingest_file(store, root: Path, entry: dict, prefix: str = "") -> FileResult:
    ok, reason, rec = verify_file(root, entry)
    res = entry.get("resolution", "?")
    name = prefix + norm(entry["path"]) if prefix else entry["path"]
    if not ok:
        return FileResult(name, res, "rejected", reason)
    p = rec["provenance"]
    payload = json.loads(rec["response_body"], parse_float=Decimal)
    rows = payload.get("data") or []
    fetch = {**p, "req_from_ms": _ms(p["req_from"]), "req_to_ms": _ms(p["req_to"]), "fetched_at_ms": _ms(p["fetched_at"]),
             "archive_file": prefix + norm(entry["path"])}
    candles, rejected, warnings = parse(rows, p["pair"], p["resolution"], fetch["fetched_at_ms"])
    out = FileResult(name, p["resolution"], "ingested", rows_read=len(rows), rejected_rows=rejected,
                     warnings=warnings)
    try:
        fetch_id, created = store.fetch_id(fetch)
        existing = store.existing(p["pair"], p["resolution"], [c.open_ms for c in candles])
        new: dict[int, Candle] = {}
        conflicts: list[tuple[int | None, Candle]] = []
        for c in candles:
            sha = c.content_sha256
            if c.open_ms in existing:
                if existing[c.open_ms][1] == sha:
                    out.identical += 1
                else:
                    conflicts.append((existing[c.open_ms][0], c))
            elif c.open_ms in new:
                if new[c.open_ms].content_sha256 == sha:
                    out.in_file_duplicates += 1
                else:
                    conflicts.append((None, c))  # same file, same minute, different content: first one stays raw
            else:
                new[c.open_ms] = c
        out.inserted = store.insert_candles(list(new.values()), fetch_id)
        if any(rid is None for rid, _ in conflicts):
            ids = store.existing(p["pair"], p["resolution"], [c.open_ms for _, c in conflicts])
            conflicts = [(rid if rid is not None else ids[c.open_ms][0], c) for rid, c in conflicts]
        store.insert_observations(conflicts, fetch_id, "conflict")
        out.conflicts = len(conflicts)
        store.commit()
        if not created and not out.inserted and not out.conflicts:
            out.status = "already_ingested"
    except Exception:
        store.rollback()
        raise
    return out


def missing_bars(open_times: list[int], resolution: str) -> tuple[list[int], int]:
    """Open times absent inside [first, last]: (open-market ones, count in closed windows). Nothing is filled."""
    if not open_times:
        return [], 0
    step = int(resolution) * 60_000
    have = set(open_times)
    open_mkt, closed_n = [], 0
    t = open_times[0]
    while t <= open_times[-1]:
        if t not in have:
            if closed(datetime.fromtimestamp(t / 1000, UTC)):
                closed_n += 1
            else:
                open_mkt.append(t)
        t += step
    return open_mkt, closed_n


def manifest_entries(root: Path) -> list[dict]:
    return [json.loads(line) for line in (root / "manifest.jsonl").read_text(encoding="utf-8").splitlines() if line.strip()]


def norm(path: str) -> str:
    return path.replace("\\", "/")


def pending_paths(store, root: Path = ARCHIVE_DIR, prefix: str = "") -> set[str]:
    """Manifest entries not yet recorded in sentinel_fetches (new days, new observations, or days a failed run missed),
    as stored names (`prefix` + normalised path)."""
    done = store.ingested_files()
    return {prefix + norm(e["path"]) for e in manifest_entries(root)} - done


def _mine(f: dict, prefix: str) -> bool:
    """A recorded ingestion finding belongs to this market: its file carries the market's prefix (gold: no other's)."""
    file = str((f.get("detail") or {}).get("file", ""))
    if prefix:
        return file.startswith(prefix)
    return not any(m.prefix and file.startswith(m.prefix) for m in MARKETS.values())


def run(store, root: Path = ARCHIVE_DIR, write_reports: bool = True, only: set[str] | None = None,
        pair: str = "B-XAU_USDT", prefix: str = "") -> dict:
    """Ingest every manifest entry of one market, or only those in `only` (stored names, see pending_paths). The state
    report, dataset snapshot and quality run always describe that pair's whole data, so a run that adds nothing writes
    nothing. Gold (the defaults) keeps its identities from before natural gas was added."""
    entries = manifest_entries(root)
    selected = entries if only is None else [e for e in entries if prefix + norm(e["path"]) in only]
    results = [ingest_file(store, root, e, prefix) for e in sorted(selected, key=lambda e: (e.get("kind", ""), e["path"]))]
    report_dir = root.parent / "reports" / "ingest"
    findings = []
    for r in results:
        if r.status == "rejected":
            findings.append({"check": "INGEST", "kind": "file_rejected", "detail": {"file": r.path, "reason": r.reason}})
        for x in r.rejected_rows:
            findings.append({"check": "INGEST", "kind": f"row_{x.reason}", "at_ms": x.open_ms,
                             "detail": {"file": r.path, "row": x.row_index, "detail": x.detail}})
        for x in r.warnings:
            findings.append({"check": "INGEST", "kind": x.reason, "at_ms": x.open_ms, "detail": {"file": r.path}})
    # ingestion findings are cumulative: those already recorded by earlier runs plus this run's (de-duplicated), so
    # every quality run is a full snapshot and an unchanged database reproduces the same state
    merged = {}
    for f in [f for f in store.known_ingest_findings() if _mine(f, prefix)] + findings:
        merged[(f["kind"], f.get("at_ms"), json.dumps(f.get("detail"), sort_keys=True, default=str))] = f
    findings = [merged[k] for k in sorted(merged, key=lambda k: (k[0], k[1] or 0, k[2]))]
    gaps = {}
    for res in sorted(store.resolutions(pair), key=int):
        open_mkt, closed_n = missing_bars(store.open_times(pair, res), res)
        gaps[res] = {"open_market": len(open_mkt), "closed_window": closed_n}
        findings += [{"check": "COVERAGE", "kind": "missing_bar_open_market", "at_ms": t,
                      "detail": {"resolution": res}} for t in open_mkt]
    conflicts_total = sum(r.conflicts for r in results)  # this run; the DB total is in counts
    counts = store.counts(pair)
    n, max_id, digest = store.candle_digest(pair)
    # state report: describes the database + archive, not this run, so an unchanged rerun hashes identically
    state = {
        "definition": DEFINITION,
        "manifest_sha256": hashlib.sha256((root / "manifest.jsonl").read_bytes()).hexdigest(),
        "files": len(entries), "files_rejected": sorted(f["detail"]["file"] for f in findings if f["kind"] == "file_rejected"),
        "raw_candles": n, "raw_max_id": max_id, "candle_digest": digest,
        "observations": counts["sentinel_candle_observations"], "fetches": counts["sentinel_fetches"],
        "coverage": counts["coverage"], "missing_bars": gaps,
        "rejected_rows": dict(Counter(f["kind"] for f in findings if f["kind"].startswith("row_"))),
        "warnings": dict(Counter(f["kind"] for f in findings if f["kind"] == "missing_volume")),
    }
    state["verdict"] = "clean" if not (state["files_rejected"] or state["observations"] or state["rejected_rows"]) \
        else "findings"
    state_text = json.dumps(state, sort_keys=True, indent=1, default=str)
    state_sha = hashlib.sha256(state_text.encode()).hexdigest()
    rel = report_dir.relative_to(REPO_ROOT).as_posix() if report_dir.is_relative_to(REPO_ROOT) else report_dir.name
    report_file = f"{rel}/state_{state_sha[:12]}.json"
    if write_reports:
        report_dir.mkdir(parents=True, exist_ok=True)
        path = report_dir / f"state_{state_sha[:12]}.json"
        if not path.exists():
            path.write_bytes(state_text.encode())
    first = min((t for res in counts["coverage"] for t in store.open_times(pair, res)[:1]), default=0)
    dataset = {"dataset_key": f"arc-{prefix.rstrip('/')}-{digest[:12]}" if prefix else f"arc-{digest[:12]}", "definition": DEFINITION, "history_start_ms": first,
               "params": {"pair": pair, "resolutions": sorted(counts["coverage"], key=int), "files": len(entries),
                          "manifest_sha256": state["manifest_sha256"]},
               "raw_max_id": max_id, "content_sha256": digest}
    new_dataset, new_run = store.record_state(dataset, state, state_sha, report_file, findings)
    per_res = defaultdict(Counter)
    for r in results:
        c = per_res[r.resolution]
        c["files"] += 1
        c[f"files_{r.status}"] += 1
        for k in ("rows_read", "inserted", "identical", "conflicts", "in_file_duplicates"):
            c[k] += getattr(r, k)
        c["rejected_rows"] += len(r.rejected_rows)
        c["missing_volume"] += len(r.warnings)
    summary = {"by_resolution": {k: dict(v) for k, v in sorted(per_res.items(), key=lambda kv: int(kv[0]))},
               "conflicts_this_run": conflicts_total, "state": state, "state_sha256": state_sha,
               "new_dataset_row": new_dataset, "new_quality_run": new_run, "dataset_key": dataset["dataset_key"],
               "findings": len(findings)}
    if write_reports:
        stamp = datetime.now(UTC).strftime("%Y%m%dT%H%M%SZ")
        (report_dir / f"run_{stamp}.json").write_text(json.dumps(summary, indent=1, default=str), encoding="utf-8")
    return summary


def main() -> int:
    from bots.tradegenome_sentinel.store.db import connect, settings

    cfg = settings()
    print(f"target: {cfg.describe()}")
    conn = connect(cfg)
    try:
        s = run(MySQLStore(conn))
    finally:
        conn.close()
    print(json.dumps({k: s[k] for k in ("by_resolution", "conflicts_this_run", "new_dataset_row", "new_quality_run",
                                        "dataset_key", "findings")}, indent=1, default=str))
    print(json.dumps({k: s["state"][k] for k in ("raw_candles", "observations", "fetches", "coverage", "missing_bars",
                                                 "rejected_rows", "warnings", "files_rejected", "verdict")},
                     indent=1, default=str))
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
