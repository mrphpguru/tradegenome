"""doc 103 step 5: NIFTY's minutes read from the platform's instrument_bars (live/db_feed.py). Same rules as the CoinDCX
feed: first copy wins, a different later copy is a revision (counted, never applied), a failed read never makes or
changes a candle; plus Laravel's arrival time and the broker of every live minute, and holes filled later picked up."""
from datetime import date, datetime, time, timedelta, timezone
from decimal import Decimal as D

from bots.tradegenome_sentinel.data import calendars
from bots.tradegenome_sentinel.data.nse_calendar import Day, NseCalendar
from bots.tradegenome_sentinel.live import db_feed
from bots.tradegenome_sentinel.live.db_feed import IST, DbFeed
from bots.tradegenome_sentinel.live.feed import DISCONNECTED, LIVE, MARKET_CLOSED, POLL_SECONDS, STALE, STALE_CANDLE_AGE, LiveFeed

UTC = timezone.utc
PAIR = "NSE:NIFTY:INDEX"
FRI = date(2026, 12, 4)
CAL = NseCalendar({FRI: Day(True, time(9, 15), time(15, 30))},
                  {"open": "09:15", "close": "15:30"})


def ist(h, m, s=0):
    return datetime(2026, 12, 4, h, m, s, tzinfo=IST).astimezone(UTC)


def ms(t):
    return int(t.timestamp() * 1000)


def row(t, close, provider="smartapi", lag_s=120):
    c = D(close)
    return (ms(t), c - 1, c + 2, c - 3, c, None, provider, ms(t) + lag_s * 1000)


class Store:
    """instrument_bars as the feed sees it: rows by open time, read from `since_ms` on."""

    def __init__(self):
        self.rows, self.fail = {}, False

    def put(self, *rows):
        for r in rows:
            self.rows[r[0]] = r

    def read(self, since_ms):
        if self.fail:
            raise ConnectionError("MySQL server has gone away")
        return [self.rows[k] for k in sorted(self.rows) if k >= since_ms]


def feed(store, clock):
    return DbFeed(ms(ist(0, 0)), read=store.read, clock=lambda: clock[0], pair=PAIR)


def test_live_minutes_keep_laravels_arrival_and_broker_and_first_copy_wins():
    store, clock = Store(), [ist(9, 20)]
    store.put(row(ist(9, 15), "26000"), row(ist(9, 16), "26001", "fyers", lag_s=95), row(ist(9, 17), "26002"))
    f = feed(store, clock)
    assert f.poll() == 3 and f.version == 1
    assert f.available_ms[ms(ist(9, 16))] == ms(ist(9, 16)) + 95_000      # Laravel stored it, not when we read it
    assert f.providers == {ms(ist(9, 15)): "smartapi", ms(ist(9, 16)): "fyers", ms(ist(9, 17)): "smartapi"}
    assert f.forming is None and f.pending == []                          # Laravel stores completed minutes only
    clock[0] = ist(9, 21)
    assert f.poll() == 0 and f.version == 1                                # the same rows again change nothing
    store.put(row(ist(9, 16), "26009", "smartapi"))                         # a later, different copy of 09:16
    assert f.poll() == 0 and f.revisions == 1
    assert f.candles[ms(ist(9, 16))].close == D("26001") and f.providers[ms(ist(9, 16))] == "fyers"
    assert f.status()["providers"] == {"smartapi": 2, "fyers": 1} and f.status()["source"] == "instrument_bars"


def test_a_hole_laravel_fills_later_is_picked_up_by_the_whole_day_reread():
    store, clock = Store(), [ist(10, 0)]
    store.put(*(row(ist(9, 15) + timedelta(minutes=k), 26000 + k) for k in range(45) if k != 5))
    f = feed(store, clock)
    f.poll()
    assert ms(ist(9, 20)) not in f.candles
    store.put(row(ist(9, 20), "26100", "fyers", lag_s=1800))                 # filled 30 minutes late
    for _ in range(db_feed.DAY_REREAD_POLLS - 1):
        clock[0] += timedelta(seconds=15)
        f.poll()
    assert ms(ist(9, 20)) not in f.candles                                   # beyond the 30-minute overlap until...
    clock[0] += timedelta(seconds=15)
    assert f.poll() == 1 and ms(ist(9, 20)) in f.candles                     # ...the whole-day re-read
    assert f.available_ms[ms(ist(9, 20))] == ms(ist(9, 20)) + 1_800_000


def test_a_failed_read_makes_no_candle_and_ages_to_disconnected():
    store, clock = Store(), [ist(9, 20)]
    store.put(row(ist(9, 15), "26000"))
    f = feed(store, clock)
    f.poll()
    store.fail = True
    clock[0] = ist(9, 21)
    assert f.poll() == 0 and f.failures == 1 and "gone away" in f.last_error and len(f.candles) == 1
    with calendars.active(CAL):
        assert f.status(ist(9, 23))["state"] == DISCONNECTED                  # no successful read for > 90 s


def test_states_follow_the_nse_session_and_laravels_two_minute_batches():
    store, clock = Store(), [ist(11, 0, 30)]
    store.put(row(ist(10, 56), "26000"))                                      # closed 10:57: 3.5 min old at 11:00:30
    f = feed(store, clock)
    f.poll()
    with calendars.active(CAL):
        assert f.status(ist(11, 0, 30))["state"] == LIVE                      # gold's 3-minute limit would say STALE
        clock[0] = ist(11, 2, 30)
        f.poll()
        assert f.status(ist(11, 2, 30))["state"] == STALE                     # 5.5 min old
        clock[0] = ist(15, 40)
        f.poll()
        assert f.status(ist(15, 40))["state"] == MARKET_CLOSED


def test_gold_keeps_its_own_feed_timings():
    g = LiveFeed(0)
    assert (g.poll_seconds, g.stale_after) == (POLL_SECONDS, STALE_CANDLE_AGE) == (10, timedelta(minutes=3))
    assert (DbFeed(0).poll_seconds, DbFeed(0).stale_after) == (15, timedelta(minutes=5))


def test_history_identity_and_broker_counts_per_ist_day():
    rows = [row(ist(9, 15), "26000"), row(ist(9, 16), "26001", "fyers"), row(ist(9, 17), "26002")]
    h = db_feed.history(rows, PAIR)
    assert h.rows == 3 and list(h.m1) == [ist(9, 15), ist(9, 16), ist(9, 17)]
    assert h.m1[ist(9, 16)].close == D("26001") and h.m1[ist(9, 16)].high == D("26003")
    assert h.by_day == {FRI: {"smartapi": 2, "fyers": 1}} and h.identity["providers"] == {"smartapi": 2, "fyers": 1}
    same = db_feed.history([(*r[:6], "x", 0) for r in rows], PAIR)           # broker / arrival are not content
    assert same.sha256 == h.sha256
    other = db_feed.history([rows[0], row(ist(9, 16), "26001.05", "fyers"), rows[2]], PAIR)
    assert other.sha256 != h.sha256
    assert db_feed.today_midnight_ist(ist(14, 0)) == datetime(2026, 12, 4, tzinfo=IST).astimezone(UTC)


def test_the_store_reader_finds_nse_markets_by_canonical_key():
    from bots.tradegenome_sentinel.store import instrument_bars
    keys = instrument_bars._keys()
    assert keys[PAIR] == "NSE:NIFTY:INDEX" and keys["B-XAU_USDT"] == "COINDCX:XAUUSDT:PERP"
