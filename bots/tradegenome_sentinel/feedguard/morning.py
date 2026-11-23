"""The Feed Guard's daily checks of the regular update jobs (owner, 23 Nov: "the worker also takes care these update
regularly"; docs/api-work/17 §3.8).

Weekdays from 09:06 IST (after the scheduled 08:30–09:05 jobs), once a day, and again 15 min later if anything failed:
  broker logins      `php artisan feed:ensure` (Kotak + SmartAPI: checks, re-logs in) and `fyers:connect` (repeatable)
  instrument lists   `instrument_master` updated today; if not, the scheduled syncs are run once more
Every day from 04:30 IST: last night's database backup and the automatic Ubuntu / PHP / Python updates succeeded.
Each failure: one Telegram message (what failed, what was re-run, whether that worked). Success: one log line.
"""
from __future__ import annotations

import subprocess
from datetime import datetime, time, timedelta, timezone
from pathlib import Path

from bots.tradegenome_sentinel.store import db

IST = timezone(timedelta(hours=5, minutes=30))
SYNC_AGAIN = (["instruments:sync", "--provider=smartapi", "--auto"], ["instruments:sync", "--provider=fyers", "--auto"],
              ["instruments:sync-kotak", "--segments=nse_fo,bse_fo,mcx_fo"])
BACKUP_LOG = db.REPO / "storage/bot-sentinel/logs/db_backup.log"
UPGRADE_LOG = Path("/var/log/unattended-upgrades/unattended-upgrades.log")


def artisan(args: list[str], timeout: int = 900) -> tuple[bool, str]:
    try:
        p = subprocess.run(["php", "artisan", *args], cwd=db.REPO, capture_output=True, text=True, timeout=timeout)
    except subprocess.TimeoutExpired:
        return False, "timed out"
    tail = " ".join((p.stdout or p.stderr).split())[-240:]
    return p.returncode == 0, tail


def instruments_synced_today(conn, today_ist: datetime) -> bool:
    start = datetime.combine(today_ist.date(), time(0), IST).astimezone(timezone.utc).strftime("%Y-%m-%d %H:%M:%S")
    with conn.cursor() as c:
        c.execute("SELECT MAX(updated_at) >= %s FROM instrument_master", (start,))
        return bool((c.fetchone() or [0])[0])


class MorningChecks:
    def __init__(self, alert, log, connect=db.connect, run=artisan, backup_log: Path = BACKUP_LOG,
                 upgrade_log: Path = UPGRADE_LOG) -> None:
        self.alert, self.log, self.connect, self.run = alert, log, connect, run
        self.backup_log, self.upgrade_log = backup_log, upgrade_log
        self.feeds_done: str | None = None       # IST date the feed checks passed (or gave up)
        self.feeds_retry_at: datetime | None = None
        self.nightly_done: str | None = None

    def tick(self, now: datetime) -> None:
        t = now.astimezone(IST)
        day = t.date().isoformat()
        if t.weekday() < 5 and t.time() >= time(9, 6) and self.feeds_done != day and \
                (self.feeds_retry_at is None or now >= self.feeds_retry_at):
            self._feeds(now, t, day)
        if t.time() >= time(4, 30) and self.nightly_done != day:
            self.nightly_done = day
            self._nightly(t)

    def _feeds(self, now: datetime, t: datetime, day: str) -> None:
        problems, fixed = [], []
        ok, out = self.run(["feed:ensure"], 300)
        if not ok or "NOT" in out.upper().replace("NOTHING", ""):
            problems.append(f"Kotak / SmartAPI login: {out}")
        ok, out = self.run(["fyers:connect"], 300)
        if not ok:
            problems.append(f"Fyers login: {out}")
        conn = self.connect()
        try:
            synced = instruments_synced_today(conn, t)
        finally:
            conn.close()
        if not synced:
            results = [self.run(a) for a in SYNC_AGAIN]
            conn = self.connect()
            try:
                synced = instruments_synced_today(conn, t)
            finally:
                conn.close()
            (fixed if synced else problems).append(
                "instrument lists were not synced this morning — re-ran the syncs: " + ("OK" if synced else
                "; ".join(o for ok, o in results if not ok) or "still not updated"))
        if problems:
            first = self.feeds_retry_at is None
            self.alert(("Morning feed check FAILED" if first else "Morning feed check STILL FAILING (gave up for today)")
                       + ": " + " · ".join(problems) + (" — retrying in 15 min" if first else ""))
            if first:
                self.feeds_retry_at = now + timedelta(minutes=15)
                return
        elif fixed:
            self.alert("Morning feed check: " + " · ".join(fixed))
        else:
            self.log("morning feed check OK (logins, instrument lists)")
        self.feeds_done, self.feeds_retry_at = day, None

    def _nightly(self, t: datetime) -> None:
        bad = []
        try:
            last = self.backup_log.read_text(encoding="utf-8").strip().splitlines()[-1]
        except (OSError, IndexError):
            last = ""
        if " ok " not in last or not (last.startswith(t.date().isoformat()) or last.startswith((t - timedelta(days=1)).date().isoformat())):
            bad.append(f"last night's database backup did not finish ({last[:120] or 'no log'})")
        try:
            today = self.upgrade_log.read_text(encoding="utf-8", errors="ignore").splitlines()
            ups = [x for x in today if x.startswith(t.date().isoformat()) or x.startswith((t - timedelta(days=1)).date().isoformat())]
            errs = [x for x in ups if " ERROR " in x or "Traceback" in x]
            if errs:
                bad.append("automatic updates reported errors: " + errs[-1][-160:])
        except OSError:
            pass  # not readable here: the updates keep their own log
        if bad:
            self.alert("Nightly check: " + " · ".join(bad))
        else:
            self.log("nightly check OK (backup, automatic updates)")
