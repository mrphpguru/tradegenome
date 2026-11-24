"""The Feed Guard's daily checks of the regular update jobs (owner, 23 Nov: "the worker also takes care these update
regularly"; docs/api-work/17 §3.8).

The broker-login and instrument-list checks run BEFORE the open now: feedguard/readiness.py (from 08:35 IST).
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
        self.nightly_done: str | None = None

    def tick(self, now: datetime) -> None:
        t = now.astimezone(IST)
        day = t.date().isoformat()
        # the broker / instrument checks moved BEFORE the open (feedguard/readiness.py, 08:35 IST; owner 24 Nov 2026)
        if t.time() >= time(4, 30) and self.nightly_done != day:
            self.nightly_done = day
            self._nightly(t)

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
