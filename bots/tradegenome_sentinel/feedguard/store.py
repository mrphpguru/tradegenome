"""The Feed Guard's store check (docs/api-work/17): the newest minute STORED for each CoinDCX market.

The charts follow the feed bus, so they stayed live on 23 Nov while the copy into instrument_bars had silently stopped
(a scheduler lock left by a restart, 08:45–09:30 UTC). Once a minute: markets whose newest stored minute is more than
STALE_MIN old → ONE incident message (feedguard/incident.py) and a repair: the copy job (marketdata:ingest-coindcx-bus)
is run by the guard itself, again every 3 min while it stays stale; FIXED when every market is current again (owner
24 Nov 2026: the worker repairs, not only reports). CoinDCX trades all week: no session to wait for.
CoinDCX markets ONLY: the copy job writes nothing else. NSE / MCX minutes are watched by feedguard/pages.py (_bars), which
knows their hours and holidays and runs their own sync (28 Dec 2026: NIFTY, checked here, alerted after every NSE close).
"""
from __future__ import annotations

import subprocess
from datetime import datetime, timedelta, timezone

from bots.tradegenome_sentinel.feedguard.incident import Board, Incident, page_link, telegram_board
from bots.tradegenome_sentinel.store import db, instrument_bars

STALE_MIN = 5
REPAIR_EVERY = timedelta(minutes=3)
KEY = "store:coindcx"


def run_ingest() -> tuple[bool, str]:
    try:
        p = subprocess.run(["php", "artisan", "marketdata:ingest-coindcx-bus"], cwd=db.REPO, capture_output=True,
                           text=True, timeout=240)
    except subprocess.TimeoutExpired:
        return False, "no answer in 240 s"
    return p.returncode == 0, " ".join((p.stdout or p.stderr).split())[-140:] or "done"


class StoreWatch:
    def __init__(self, alert, connect=db.connect, pairs=None, board: Board | None = None, ingest=run_ingest,
                 link=page_link) -> None:
        self.alert, self.connect = alert, connect
        self.pairs = pairs
        self.board = board if board is not None else telegram_board(name="store")
        self.ingest, self.link = ingest, link
        self.stale: set[str] = set()
        self.last_minute: datetime | None = None
        self.repaired_at: datetime | None = None

    def tick(self, now: datetime) -> dict | None:
        minute = now.astimezone(timezone.utc).replace(second=0, microsecond=0)
        if self.last_minute == minute:
            return None
        self.last_minute = minute
        pairs = self.pairs or instrument_bars.venue_pairs("COINDCX")
        conn = self.connect()
        try:
            newest = {}
            for pair in pairs:
                with conn.cursor() as c:
                    c.execute("SELECT MAX(ts_utc) FROM instrument_bars WHERE instrument_id=%s AND granularity='m1'",
                              (instrument_bars.instrument_id(conn, pair),))
                    v = c.fetchone()[0]
                newest[pair] = None if v is None else v.replace(tzinfo=timezone.utc)
        finally:
            conn.close()
        late = {p for p, t in newest.items() if t is None or minute - t > timedelta(minutes=STALE_MIN)}
        detail = "newest stored minute: " + " · ".join(f"{p} {newest[p]:%H:%M} UTC" if newest[p] else f"{p} none"
                                                        for p in sorted(late)) + \
            "\n(the charts may still look live: they follow the feed directly — this is the copy into the database)"
        inc = self.board.get(KEY)
        if inc is not None and not any(p in inc.title for p in pairs):  # kept from before a deploy, about a market not watched here
            self.board.dismiss(KEY, now, "this check is for CoinDCX markets only; NSE and MCX minutes have their own check, "
                                         "which knows their market hours and holidays")
            inc = self.repaired_at = None
        if late:
            if inc is None:
                inc = Incident(KEY, "CoinDCX minutes not being stored — " + ", ".join(sorted(late)), detail, now,
                               cause="store_stale", kind="store", link=self.link("admin/market-data/candles"))
            else:
                inc.detail = detail
            if self.repaired_at is None or now - self.repaired_at >= REPAIR_EVERY:
                self.repaired_at = now
                ok, out = self.ingest()
                inc.act(now, f"ran the copy job myself (marketdata:ingest-coindcx-bus) → {'✔ done' if ok else 'FAILED'}: {out}")
            if KEY in self.board.open:
                self.board.show(inc, now)
            else:
                self.board.start(inc, now)
        elif inc is not None:
            inc.act(now, "✔ every CoinDCX market's newest minute is stored again")
            self.board.fix(KEY, now)
            self.repaired_at = None
        self.stale = late
        return {p: (t.isoformat() if t else None) for p, t in newest.items()}
