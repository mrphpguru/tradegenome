"""The Feed Guard's store check (docs/api-work/17): the newest minute STORED for each CoinDCX market.

The charts follow the feed bus, so they stayed live on 23 Nov while the copy into instrument_bars had silently stopped
(a scheduler lock left by a restart, 08:45–09:30 UTC). Once a minute: a market whose newest stored minute is more than
STALE_MIN old → one Telegram message for all such markets; one "OK again" when they are current. CoinDCX trades all
week, so there is no session to wait for.
"""
from __future__ import annotations

from datetime import datetime, timedelta, timezone

from bots.tradegenome_sentinel.store import db, instrument_bars

STALE_MIN = 5


class StoreWatch:
    def __init__(self, alert, connect=db.connect, pairs=None) -> None:
        self.alert, self.connect = alert, connect
        self.pairs = pairs
        self.stale: set[str] = set()
        self.last_minute: datetime | None = None

    def tick(self, now: datetime) -> dict | None:
        minute = now.astimezone(timezone.utc).replace(second=0, microsecond=0)
        if self.last_minute == minute:
            return None
        self.last_minute = minute
        pairs = self.pairs or list(instrument_bars._keys())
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
        new, back = late - self.stale, self.stale - late
        if new:
            self.alert("CoinDCX bars NOT being stored — newest minute: " + " · ".join(
                f"{p} {newest[p]:%H:%M} UTC" if newest[p] else f"{p} none" for p in sorted(new))
                + " (the charts may still look live: they follow the feed directly)")
        if back:
            self.alert("CoinDCX bars stored again: " + ", ".join(sorted(back)))
        self.stale = late
        return {p: (t.isoformat() if t else None) for p, t in newest.items()}
