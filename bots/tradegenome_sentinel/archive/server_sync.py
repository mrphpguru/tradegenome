"""Server → T40 market archive (docs/api-work/15_SERVER_TO_T40_ARCHIVE_PLAN.md).

The production server collects; the T40 keeps every market record forever. This worker copies the server's market
tables into the T40's MySQL, proves each completed day identical (rows + checksum on both sides) and records it in
`market_archive_days`. The server may delete a day only once it is confirmed here (retention: a later step, R6).

    python -m bots.tradegenome_sentinel.archive.server_sync sync [--tables a,b] [--max-minutes N]
    python -m bots.tradegenome_sentinel.archive.server_sync verify [--days N] [--tables a,b]
    python -m bots.tradegenome_sentinel.archive.server_sync status

Market tables only: product and user data never travel this way. Nothing local is ever dropped or truncated:
- **id** tables are copied above the local id watermark with INSERT IGNORE;
- **window** tables (bars, quotes: composite keys, revisions) are re-copied over a recent time window with REPLACE;
- **new** tables (small identity tables) get their new rows once a day.
Tables other rows point at (captures, instruments, derivation runs, identity) are never REPLACEd: REPLACE deletes and
re-inserts, and their ON DELETE CASCADE / SET NULL children would lose rows or links. Their changed rows are reported.

Access: `tgsync@<server>` with the T40's own key; on the server a read-only MySQL user whose password lives only in
tgsync's ~/.my.cnf. Settings: the Laravel .env (DB_PULL_SSH_HOST, DB_ARCHIVE_SSH_USER, DB_ARCHIVE_SSH_KEY; the local
DB_* connection).
"""
from __future__ import annotations

import argparse
import fcntl
import os
import subprocess
import sys
import tempfile
import time
from dataclasses import dataclass
from datetime import date, datetime, timedelta, timezone

from bots.tradegenome_sentinel.store import db

UTC = timezone.utc
LOCK = db.REPO / "storage" / "bot-sentinel" / "logs" / "market_archive.lock"


@dataclass(frozen=True)
class Table:
    name: str
    mode: str                     # id | window | new
    day: str | None = None        # SQL expression of a row's UTC day, for verify (None: not verified per day)
    chunk: int = 200_000          # id mode: rows per dump
    window_days: int = 0          # window mode: re-copy this many days back
    ts: str = "ts_utc"            # window mode: the time column
    daily: bool = False           # new mode: once a day
    parent: bool = False          # other tables reference it: never REPLACE (see the module note)


# parents before children (foreign keys: strikes / baselines / snapshots / patterns → captures)
TABLES = (
    Table("underlyings", "new", daily=True, parent=True), Table("products", "new", daily=True, parent=True),
    Table("instruments", "new", daily=True, parent=True), Table("provider_instrument_map", "new", daily=True, parent=True),
    Table("collection_policies", "new", daily=True, parent=True), Table("provider_capabilities", "new", daily=True, parent=True),
    Table("option_chain_captures", "id", "DATE(captured_at)", 50_000, parent=True),
    Table("option_chain_strikes", "id", "STRIKES", 250_000),
    Table("option_chain_daily_baselines", "id", "trade_date"),
    Table("option_chain_commentary_snapshots", "id", "trade_date"),
    Table("option_chain_pattern_occurrences", "id", "trade_date"),
    Table("capture_completeness_daily", "id", "trade_date"),
    Table("observations", "id", "DATE(received_at)"),
    Table("provider_health_events", "id", "DATE(occurred_at)"),
    Table("structure_derivation_runs", "id", parent=True), Table("structure_facts", "id"),
    Table("structure_fact_edges", "id"),
    Table("option_structure_derivation_runs", "id", parent=True), Table("option_structure_facts", "id"),
    Table("option_structure_fact_edges", "id"),
    Table("instrument_bars", "window", "DATE(ts_utc)", window_days=3),
    Table("instrument_quotes", "window", "DATE(ts_utc)", window_days=1),
)
BY_NAME = {t.name: t for t in TABLES}


def env() -> dict:
    return db._read_env(db.LARAVEL_ENV)


# ---- the two ends -------------------------------------------------------------------------------------------------
def ssh_base(e: dict) -> list[str]:
    key = os.path.expanduser(e.get("DB_ARCHIVE_SSH_KEY", "~/.ssh/tg_archive_ed25519"))
    return ["ssh", "-C", "-i", key, "-o", "BatchMode=yes", "-o", "IdentitiesOnly=yes", "-o", "ConnectTimeout=20",
            f"{e.get('DB_ARCHIVE_SSH_USER', 'tgsync')}@{e['DB_PULL_SSH_HOST']}", "nice", "-n", "10", "bash", "-s"]


def remote(e: dict, script: str, timeout: int = 600) -> str:
    """Run a bash script on the server as tgsync; its stdout."""
    p = subprocess.run(ssh_base(e), input=script, capture_output=True, text=True, timeout=timeout)
    if p.returncode != 0:
        raise RuntimeError(f"server: {p.stderr.strip()[:300]}")
    return p.stdout


def remote_rows(e: dict, sql: str, database: str = "tradegenome") -> list[list[str]]:
    out = remote(e, f"mysql -N -B {database} <<'SQL'\n{sql}\nSQL\n")
    return [line.split("\t") for line in out.splitlines() if line]


class Local:
    """The T40's MySQL, with the Laravel app's credentials (the archive writes Laravel-owned tables)."""

    def __init__(self, e: dict) -> None:
        self.e = e
        self.conn = db.connect(db.Settings(e.get("DB_HOST", "127.0.0.1"), int(e.get("DB_PORT", 3306)),
                                           e["DB_DATABASE"], e["DB_USERNAME"], e.get("DB_PASSWORD", ""), "Laravel .env"))
        self.conn.autocommit(True)

    def one(self, sql: str, args=()):
        with self.conn.cursor() as c:
            c.execute(sql, args)
            return c.fetchone()

    def all(self, sql: str, args=()):
        with self.conn.cursor() as c:
            c.execute(sql, args)
            return c.fetchall()

    def mysql_cmd(self, cnf: str) -> list[str]:
        return ["mysql", f"--defaults-extra-file={cnf}", "--max-allowed-packet=512M", self.e["DB_DATABASE"]]

    def cnf(self) -> str:
        f = tempfile.NamedTemporaryFile("w", suffix=".cnf", delete=False)
        os.chmod(f.name, 0o600)
        f.write(f"[client]\nuser={self.e['DB_USERNAME']}\npassword={self.e.get('DB_PASSWORD', '')}\n"
                f"host={self.e.get('DB_HOST', '127.0.0.1')}\nport={self.e.get('DB_PORT', 3306)}\n")
        f.close()
        return f.name


def dump_script(table: str, where: str | None, how: str) -> str:
    """mysqldump of `table` rows (`where`) as INSERT IGNORE (how=ignore) or REPLACE (how=replace), data only."""
    flag = "--insert-ignore" if how == "ignore" else "--replace"
    w = "" if where is None else " --where=" + "'" + where.replace("'", "'\\''") + "'"
    return (f"mysqldump --single-transaction --no-tablespaces --set-gtid-purged=OFF --skip-comments --compact "
            f"--no-create-info --skip-triggers --complete-insert {flag}{w} tradegenome {table}\n")


def copy(e: dict, local: Local, table: str, where: str | None, how: str) -> None:
    """Stream the server's rows straight into the local table (ssh → mysql); raises on any failure."""
    cnf = local.cnf()
    try:
        dump = subprocess.Popen(ssh_base(e), stdin=subprocess.PIPE, stdout=subprocess.PIPE, stderr=subprocess.PIPE)
        load = subprocess.Popen(["nice", "-n", "10"] + local.mysql_cmd(cnf), stdin=dump.stdout,
                                stdout=subprocess.DEVNULL, stderr=subprocess.PIPE)
        dump.stdout.close()
        dump.stdin.write(dump_script(table, where, how).encode())
        dump.stdin.close()
        _, lerr = load.communicate()
        derr = dump.stderr.read()
        dump.wait()
        if dump.returncode != 0 or load.returncode != 0:
            raise RuntimeError(f"{table}: dump {dump.returncode} {derr.decode()[:200]} · load {load.returncode} {lerr.decode()[:200]}")
    finally:
        os.unlink(cnf)


# ---- sync -----------------------------------------------------------------------------------------------------------
def record(local: Local, t: Table, mode: str, frm, to, rows: int, seconds: float, ok: bool, error: str | None) -> None:
    local.one("INSERT INTO market_sync_runs (table_name, mode, from_mark, to_mark, `rows`, seconds, ok, error, started_at) "
              "VALUES (%s,%s,%s,%s,%s,%s,%s,%s,%s)", (t.name, mode, None if frm is None else str(frm),
                                                      None if to is None else str(to), rows, round(seconds, 2), ok,
                                                      None if error is None else error[:500],
                                                      datetime.now(UTC).replace(tzinfo=None)))


def sync_id(e: dict, local: Local, t: Table, deadline: float) -> None:
    server_max = int(remote_rows(e, f"SELECT COALESCE(MAX(id),0) FROM {t.name}")[0][0])
    mark = int(local.one(f"SELECT COALESCE(MAX(id),0) FROM {t.name}")[0])
    while mark < server_max and time.monotonic() < deadline:
        upto = min(mark + t.chunk, server_max)
        t0 = time.monotonic()
        copy(e, local, t.name, f"id > {mark} AND id <= {upto}", "ignore")
        record(local, t, "id", mark, upto, upto - mark, time.monotonic() - t0, True, None)
        mark = upto


def sync_window(e: dict, local: Local, t: Table, deadline: float) -> None:
    last = local.one(f"SELECT MAX({t.ts}) FROM {t.name}")[0]
    start = (last.date() if last else date(2021, 1, 1)) - timedelta(days=t.window_days)
    today = datetime.now(UTC).date()
    day = start
    while day <= today and time.monotonic() < deadline:  # one day per dump: a long gap catches up in bounded steps
        t0 = time.monotonic()
        nxt = day + timedelta(days=1)
        copy(e, local, t.name, f"{t.ts} >= '{day} 00:00:00' AND {t.ts} < '{nxt} 00:00:00'", "replace")
        record(local, t, "window", day, nxt, 0, time.monotonic() - t0, True, None)
        day = nxt


def sync_new(e: dict, local: Local, t: Table) -> None:
    if t.daily:
        done = local.one("SELECT MAX(started_at) FROM market_sync_runs WHERE table_name=%s AND ok=1", (t.name,))[0]
        if done is not None and datetime.now(UTC).replace(tzinfo=None) - done < timedelta(hours=20):
            return
    t0 = time.monotonic()
    copy(e, local, t.name, None, "ignore")
    record(local, t, "new", None, None, 0, time.monotonic() - t0, True, None)


def sync(tables: list[Table], max_minutes: float) -> int:
    e = env()
    local = Local(e)
    deadline = time.monotonic() + max_minutes * 60
    failed = 0
    for t in tables:
        t0 = time.monotonic()
        try:
            {"id": lambda: sync_id(e, local, t, deadline), "window": lambda: sync_window(e, local, t, deadline),
             "new": lambda: sync_new(e, local, t)}[t.mode]()
        except Exception as ex:  # one table failing never stops the others; recorded and reported
            failed += 1
            record(local, t, t.mode, None, None, 0, time.monotonic() - t0, False, f"{type(ex).__name__}: {ex}")
            print(f"FAILED {t.name}: {ex}", file=sys.stderr, flush=True)
    return failed


# ---- verify: rows + checksum per table per day ----------------------------------------------------------------------
def columns(e: dict, local: Local, table: str) -> list[str]:
    q = ("SELECT column_name FROM information_schema.columns WHERE table_schema = {} AND table_name = '{}' "
         "ORDER BY column_name")
    srv = {r[0] for r in remote_rows(e, q.format("DATABASE()", table))}
    loc = {r[0] for r in local.all(q.format("DATABASE()", table))}
    return sorted(srv & loc)


def checksum_sql(table: str, cols: list[str], where: str) -> str:
    body = ",".join(f"COALESCE(`{c}`,'\\\\N')" for c in cols)
    return f"SELECT COUNT(*), COALESCE(SUM(CRC32(CONCAT_WS('|',{body}))),0) FROM {table} WHERE {where}"


def day_where(e: dict, t: Table, day: date) -> str | None:
    if t.day == "STRIKES":  # strikes have no time: the day's capture id range (identical ids on both sides)
        lo, hi = remote_rows(e, "SELECT COALESCE(MIN(id),0), COALESCE(MAX(id),0) FROM option_chain_captures "
                                f"WHERE captured_at >= '{day}' AND captured_at < '{day + timedelta(days=1)}'")[0]
        return None if lo == "0" else f"capture_id BETWEEN {lo} AND {hi}"
    if t.day.startswith("DATE("):
        col = t.day[5:-1]
        return f"{col} >= '{day}' AND {col} < '{day + timedelta(days=1)}'"
    return f"{t.day} = '{day}'"


def verify_day(e: dict, local: Local, t: Table, day: date, cols: list[str]) -> str:
    where = day_where(e, t, day)
    if where is None:
        return "empty"
    sql = checksum_sql(t.name, cols, where)
    s_rows, s_sum = remote_rows(e, sql)[0]
    l_rows, l_sum = local.one(sql)
    status = "confirmed" if (int(s_rows), str(s_sum)) == (int(l_rows), str(l_sum)) else "different"
    if status == "different":  # copy the day again (server wins; a parent table only gains missing rows) and check
        copy(e, local, t.name, where, "ignore" if t.parent else "replace")
        l_rows, l_sum = local.one(sql)
        status = "recopied" if (int(s_rows), str(s_sum)) == (int(l_rows), str(l_sum)) else "different"
    local.one("INSERT INTO market_archive_days (table_name, day, server_rows, local_rows, server_checksum, "
              "local_checksum, status, checked_at) VALUES (%s,%s,%s,%s,%s,%s,%s,UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE "
              "server_rows=VALUES(server_rows), local_rows=VALUES(local_rows), server_checksum=VALUES(server_checksum), "
              "local_checksum=VALUES(local_checksum), status=VALUES(status), checked_at=VALUES(checked_at)",
              (t.name, day, int(s_rows), int(l_rows), str(s_sum), str(l_sum), status))
    return status


def verify(tables: list[Table], days: int) -> int:
    """Every completed day of the last `days` not yet confirmed (yesterday back); returns the count still different."""
    e = env()
    local = Local(e)
    bad = 0
    today = datetime.now(UTC).date()
    for t in tables:
        if t.day is None:
            continue
        cols = columns(e, local, t.name)
        done = {r[0] for r in local.all("SELECT day FROM market_archive_days WHERE table_name=%s AND status IN "
                                        "('confirmed','recopied')", (t.name,))}
        for k in range(1, days + 1):
            d = today - timedelta(days=k)
            if d in done:
                continue
            st = verify_day(e, local, t, d, cols)
            bad += st == "different"
            if st != "empty":
                print(f"{t.name} {d}: {st}", flush=True)
    return bad


def status() -> None:
    e = env()
    local = Local(e)
    for t in TABLES:
        r = local.one("SELECT MAX(started_at), SUM(ok=0) FROM market_sync_runs WHERE table_name=%s", (t.name,))
        c = local.one("SELECT COUNT(*), MAX(day) FROM market_archive_days WHERE table_name=%s AND status IN "
                      "('confirmed','recopied')", (t.name,))
        print(f"{t.name:36s} last sync {r[0]}  failures {r[1] or 0}  confirmed days {c[0]} (to {c[1]})")


def main(argv: list[str] | None = None) -> int:
    ap = argparse.ArgumentParser(prog="server_sync", description=__doc__.split("\n\n")[0])
    sub = ap.add_subparsers(dest="cmd", required=True)
    s = sub.add_parser("sync")
    s.add_argument("--tables")
    s.add_argument("--max-minutes", type=float, default=12)
    v = sub.add_parser("verify")
    v.add_argument("--tables")
    v.add_argument("--days", type=int, default=3)
    sub.add_parser("status")
    a = ap.parse_args(argv)
    if a.cmd == "status":
        status()
        return 0
    chosen = [BY_NAME[n] for n in a.tables.split(",")] if getattr(a, "tables", None) else list(TABLES)
    LOCK.parent.mkdir(parents=True, exist_ok=True)
    with open(LOCK, "w") as lf:
        try:
            fcntl.flock(lf, fcntl.LOCK_EX | fcntl.LOCK_NB)
        except BlockingIOError:
            print("another archive run is still working; this one exits", flush=True)
            return 0
        if a.cmd == "sync":
            return 1 if sync(chosen, a.max_minutes) else 0
        return 1 if verify(chosen, a.days) else 0


if __name__ == "__main__":
    sys.exit(main())
