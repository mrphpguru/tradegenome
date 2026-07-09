"""Durability tests for Step 4: Tick WAL, Outbox, and restart replay (Market Data v1 §5B).

Uses on-disk SQLite in a temp dir so 'reopen' genuinely re-reads persisted state (proving a crash
loses nothing), not just in-memory objects.
"""
from __future__ import annotations

from datetime import datetime, timedelta, timezone

from candle_aggregator import Candle, Tick
from outbox import Outbox
from tick_replay import restore_aggregator
from tick_wal import TickWal

UTC = timezone.utc
M = datetime(2026, 7, 6, 9, 15, tzinfo=UTC)


# --------------------------------------------------------------------------- Tick WAL

def test_wal_persists_ticks_across_reopen(tmp_path):
    p = str(tmp_path / "wal.db")
    wal = TickWal(p)
    wal.append(Tick("NIFTY", M + timedelta(seconds=5), 100.0))
    wal.append(Tick("NIFTY", M + timedelta(seconds=9), 101.0))
    wal.close()

    reopened = TickWal(p)   # simulate a restart
    ticks = list(reopened.replay())
    assert [t.ltp for t in ticks] == [100.0, 101.0]
    assert reopened.count() == 2


def test_wal_truncate_before_drops_durable_minutes(tmp_path):
    wal = TickWal(str(tmp_path / "wal.db"))
    wal.append(Tick("NIFTY", M + timedelta(seconds=30), 100.0))          # minute 09:15
    wal.append(Tick("NIFTY", M + timedelta(minutes=1, seconds=5), 102))  # minute 09:16
    removed = wal.truncate_before(M + timedelta(minutes=1))              # drop < 09:16
    assert removed == 1
    assert [t.ltp for t in wal.replay()] == [102]


# --------------------------------------------------------------------------- Outbox

def _candle(ts, close=100.0, vol=None):
    return Candle("NIFTY", "m1", ts, 100.0, 101.0, 99.0, close, vol, None)


def test_outbox_add_is_idempotent_on_identity(tmp_path):
    ob = Outbox(str(tmp_path / "ob.db"))
    assert ob.add(_candle(M)) is True
    assert ob.add(_candle(M, close=999.0)) is False   # same identity -> ignored, no duplicate
    pend = ob.pending()
    assert len(pend) == 1
    assert pend[0].close == 100.0                      # first write wins; no duplicate row


def test_outbox_pending_ack_and_depth_survive_reopen(tmp_path):
    p = str(tmp_path / "ob.db")
    ob = Outbox(p)
    ob.add(_candle(M))
    ob.add(_candle(M + timedelta(minutes=1)))
    ob.close()

    ob2 = Outbox(p)                                    # restart: pending survives
    assert ob2.depth() == 2
    assert ob2.ack("NIFTY", "m1", M) == 1
    assert ob2.ack("NIFTY", "m1", M) == 0              # already acked
    assert ob2.depth() == 1


# --------------------------------------------------------------------------- Restart replay

def test_restart_replays_in_flight_minute_with_correct_volume(tmp_path):
    """Crash mid-minute: WAL + checkpoint let the reconstructed minute keep a correct volume delta."""
    wal = TickWal(str(tmp_path / "wal.db"))
    # minute 09:15 already finalized before the crash: baseline cum = 800, WAL truncated past it
    wal.set_cum_checkpoint("CRUDE", 800)
    # in-flight minute 09:16 ticks that were received but not yet finalized
    wal.append(Tick("CRUDE", M + timedelta(minutes=1, seconds=10), 102.0, cum_volume=900, oi=15))
    wal.append(Tick("CRUDE", M + timedelta(minutes=1, seconds=40), 103.0, cum_volume=1100, oi=16))
    wal.close()

    agg = restore_aggregator(TickWal(str(tmp_path / "wal.db")))
    (c,) = list(agg.flush_all())
    assert c.ts == M + timedelta(minutes=1)
    assert (c.open, c.close) == (102.0, 103.0)
    assert c.volume == 300            # 1100 - 800 baseline, NOT the full 1100
    assert c.oi == 16
