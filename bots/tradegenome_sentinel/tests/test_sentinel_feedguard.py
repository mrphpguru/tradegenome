"""Feed Guard (docs/api-work/17 Z1): option-chain minutes judged from the data, one re-pull in the same minute through
the other broker, one message per incident, 'OK again' when it clears, a silent run at the open reported once."""
from datetime import date, datetime, timedelta, timezone

from bots.tradegenome_sentinel.feedguard import chains
from bots.tradegenome_sentinel.feedguard.guard import ChainGuard

UTC = timezone.utc
PLAN = chains.Plan.parse({"enabled": True,
    "runs": {"nse": {"provider": "kotak", "open": "09:15", "close": "15:30", "timezone": "Asia/Kolkata"},
             "mcx": {"provider": "smartapi", "open": "09:00", "close": "23:30", "timezone": "Asia/Kolkata"}},
    "items": [{"name": "NIFTY", "run": "nse", "expiry_count": 2}, {"name": "BANKNIFTY", "run": "nse", "expiry_count": 1},
              {"name": "GOLD", "run": "mcx", "expiry_count": 1}]})
MON = date(2026, 11, 23)
OPEN_NSE = datetime(2026, 11, 23, 3, 45, tzinfo=UTC)  # 09:15 IST


class FakeDB:
    def __init__(self):
        self.rows = []  # (underlying, captured_at naive UTC, expiry, status, source)

    def add(self, name, minute, expiries=1, status="ok"):
        for e in range(expiries):
            self.rows.append((name, minute.replace(tzinfo=None), f"2026-11-2{e + 5}", status, "kotak"))

    def connect(self):
        db = self

        class Cur:
            def __enter__(self): return self
            def __exit__(self, *a): return False
            def execute(self, sql, args): self.args = args
            def fetchall(self):
                lo, hi = (datetime.strptime(a, "%Y-%m-%d %H:%M:%S") for a in self.args)
                return [r for r in db.rows if lo <= r[1] < hi]

        class Conn:
            def cursor(self): return Cur()
            def close(self): pass
        return Conn()


def guard(db, running=lambda run: False):
    alerts, repulls = [], []
    g = ChainGuard(alerts.append, logs=__import__("pathlib").Path("/tmp"), connect=db.connect, plan_loader=lambda: PLAN,
                   running=running, repull=lambda run, p: repulls.append((run, p)))
    return g, alerts, repulls


def test_minutes_are_judged_complete_partial_missing_and_sessions_follow_ist():
    assert chains.judge(2, [("a", "ok"), ("b", "ok")]) == chains.COMPLETE
    assert chains.judge(2, [("a", "ok"), ("b", "partial")]) == chains.PARTIAL
    assert chains.judge(1, []) == chains.MISSING
    mins = chains.session_minutes(PLAN.runs["nse"], MON)
    assert mins[0] == OPEN_NSE and len(mins) == 376 and mins[-1] == datetime(2026, 11, 23, 10, 0, tzinfo=UTC)
    assert chains.session_minutes(PLAN.runs["nse"], date(2026, 11, 22)) == []  # Sunday
    assert PLAN.other_provider("nse") == "smartapi" and PLAN.other_provider("mcx") == "kotak"


def healthy(db, start, minutes, skip=()):
    for k in range(minutes):
        m = start + timedelta(minutes=k)
        for n, e in (("NIFTY", 2), ("BANKNIFTY", 1), ("GOLD", 1)):
            if (n, k) not in skip:
                db.add(n, m, e)


def test_a_single_lost_minute_is_re_pulled_once_and_reported_in_the_5_minute_summary():
    db = FakeDB()
    m0 = OPEN_NSE + timedelta(minutes=30)
    healthy(db, m0 - timedelta(minutes=10), 10)
    db.add("BANKNIFTY", m0)
    db.add("GOLD", m0)
    g, alerts, repulls = guard(db)
    g.tick(m0 + timedelta(seconds=45))   # the first look: sets the starting point, says nothing
    g.tick(m0 + timedelta(seconds=50))
    assert repulls == [("nse", "smartapi")]  # NIFTY has nothing at :45, its run is done → once, the other broker
    healthy(db, m0 + timedelta(minutes=1), 8)
    for s in range(155, 7 * 60, 10):
        g.tick(m0 + timedelta(seconds=s))
    assert len(alerts) == 1 and alerts[0].startswith("Option chains: single minutes lost") \
        and "NIFTY 09:45 (re-pulled)" in alerts[0] and "BANKNIFTY" not in alerts[0]


def test_an_outage_is_reported_at_once_and_ok_again_once():
    db = FakeDB()
    m0 = OPEN_NSE + timedelta(minutes=30)
    healthy(db, m0 - timedelta(minutes=10), 10)
    healthy(db, m0, 3, skip={("NIFTY", 0), ("NIFTY", 1), ("NIFTY", 2)})
    g, alerts, _ = guard(db)
    g.tick(m0)  # starting point
    for s in range(10, 5 * 60, 10):
        g.tick(m0 + timedelta(seconds=s))
    now_missing = [a for a in alerts if "MISSING now" in a]
    assert len(now_missing) == 1 and "NIFTY: no capture since 09:45 IST" in now_missing[0]
    healthy(db, m0 + timedelta(minutes=3), 3)
    for s in range(5 * 60, 7 * 60, 10):
        g.tick(m0 + timedelta(seconds=s))
    ok = [a for a in alerts if "OK again" in a]
    assert len(ok) == 1 and "NIFTY from 09:48 IST — missed 3 min" in ok[0]


def test_no_re_pull_while_the_run_is_still_running():
    db = FakeDB()
    g, alerts, repulls = guard(db, running=lambda run: True)
    g.tick(OPEN_NSE + timedelta(minutes=30, seconds=45))
    assert repulls == []


def test_a_whole_run_silent_at_the_open_is_one_message():
    db = FakeDB()
    g, alerts, _ = guard(db)
    for s in range(0, 20 * 60, 10):  # 09:05 → 09:25 IST
        g.tick(OPEN_NSE - timedelta(minutes=10) + timedelta(seconds=s))
    nse = [a for a in alerts if "nse (" in a]
    assert len(nse) == 1 and "holiday, or a kotak feed fault?" in nse[0]


def test_nothing_is_judged_from_minutes_it_did_not_read():
    db = FakeDB()
    g, alerts, _ = guard(db)
    g.judged["NIFTY"] = OPEN_NSE  # as if the last tick was long ago
    for n, e in (("NIFTY", 2), ("BANKNIFTY", 1), ("GOLD", 1)):
        for k in range(10):
            db.add(n, OPEN_NSE + timedelta(minutes=110 + k), e)
    g.tick(OPEN_NSE + timedelta(minutes=120))
    assert alerts == []  # the hour before the read window is not called missing


class SyncDB:
    def __init__(self, synced):
        self.synced = synced

    def connect(self):
        db = self

        class Cur:
            def __enter__(self): return self
            def __exit__(self, *a): return False
            def execute(self, sql, args): pass
            def fetchone(self): return (1 if db.synced else 0,)

        class Conn:
            def cursor(self): return Cur()
            def close(self): pass
        return Conn()


def morning(db, results):
    from bots.tradegenome_sentinel.feedguard.morning import MorningChecks
    alerts, logs, calls = [], [], []

    def run(args, timeout=900):
        calls.append(args[0])
        if args[0].startswith("instruments:"):
            db.synced = True
        return results.get(args[0], (True, "CONNECTED"))
    import tempfile
    from pathlib import Path
    d = Path(tempfile.mkdtemp())
    (d / "backup.log").write_text("2026-11-22 22:04:06Z ok 3.0G /home/x/backups/tradegenome-2026-11-23.sql.gz\n")
    return MorningChecks(alerts.append, logs.append, connect=db.connect, run=run, backup_log=d / "backup.log",
                         upgrade_log=d / "none.log"), alerts, logs, calls


NINE_SIX = datetime(2026, 11, 23, 3, 36, tzinfo=UTC)  # 09:06 IST


def test_morning_login_failure_alerts_retries_once_then_gives_up_for_the_day():
    m, alerts, logs, calls = morning(SyncDB(True), {"fyers:connect": (False, "totp rejected")})
    m.tick(NINE_SIX)
    assert len(alerts) == 1 and "FAILED" in alerts[0] and "Fyers login: totp rejected" in alerts[0]
    m.tick(NINE_SIX + timedelta(minutes=5))
    assert calls.count("fyers:connect") == 1  # waits the 15 minutes
    m.tick(NINE_SIX + timedelta(minutes=16))
    assert len(alerts) == 2 and "STILL FAILING" in alerts[1]
    m.tick(NINE_SIX + timedelta(minutes=40))
    assert calls.count("fyers:connect") == 2  # done for the day


def test_instrument_lists_not_synced_are_re_run_and_reported():
    m, alerts, logs, calls = morning(SyncDB(False), {})
    m.tick(NINE_SIX)
    assert "instruments:sync" in calls and "instruments:sync-kotak" in calls
    assert len(alerts) == 1 and "re-ran the syncs: OK" in alerts[0]


def test_the_nightly_check_alerts_when_the_backup_did_not_finish():
    m, alerts, logs, _ = morning(SyncDB(True), {})
    m.backup_log.write_text("2026-11-22 22:04:06Z FAILED\n")
    m.tick(datetime(2026, 11, 23, 0, 0, tzinfo=UTC))  # 05:30 IST
    assert len(alerts) == 1 and "backup did not finish" in alerts[0]


class FakeRedis(dict):
    def get(self, k):
        return super().get(k)

    def mget(self, keys):
        return [super(FakeRedis, self).get(k) for k in keys]


def test_requests_near_or_over_a_limit_are_reported_once_and_never_repeated_within_the_hour():
    from pathlib import Path
    from bots.tradegenome_sentinel.feedguard.usage import UsageWatch
    r = FakeRedis({"md:usage:fyers:m:202611230600": "45", "md:usage:fyers:d:20261123": "1200",
                   "md:usage:smartapi:m:202611230600": "10"})
    doc = {"usage": {"prefix": "md:usage", "providers": ["fyers", "smartapi"], "limits": {
        "fyers": {"per_minute": {"value": 50, "source": "vendor_documented", "note": "Standard plan"},
                  "per_day": {"value": 5000, "source": "vendor_documented"}},
        "smartapi": {"per_minute": {"value": 500, "source": "internal_documented"}}}}}
    alerts = []
    w = UsageWatch(alerts.append, Path("/tmp"), redis_factory=lambda: r)
    out = w.tick(datetime(2026, 11, 23, 6, 1, 5, tzinfo=UTC), doc)
    assert out["fyers"] == {"last_minute": 45, "today": 1200, "peak_second": 0, "peak_at_second": None,
                            "limits": {"per_minute": 50, "per_day": 5000}}
    assert len(alerts) == 1 and alerts[0].startswith("fyers requests last minute: 45 of 50 allowed (90%)")
    r["md:usage:fyers:m:202611230601"] = "52"
    w.tick(datetime(2026, 11, 23, 6, 2, 5, tzinfo=UTC), doc)
    assert len(alerts) == 2 and "OVER the limit" in alerts[1]
    r["md:usage:fyers:m:202611230602"] = "47"
    w.tick(datetime(2026, 11, 23, 6, 3, 5, tzinfo=UTC), doc)
    assert len(alerts) == 2  # "near" already said within the hour


def test_the_peak_second_of_the_last_minute_is_reported():
    from pathlib import Path
    from bots.tradegenome_sentinel.feedguard.usage import UsageWatch
    r = FakeRedis({"md:usage:kotak:s:20261123060005": "12", "md:usage:kotak:s:20261123060006": "3",
                   "md:usage:kotak:m:202611230600": "15"})
    doc = {"usage": {"prefix": "md:usage", "providers": ["kotak"], "limits": {}}}
    out = UsageWatch(lambda m: None, Path("/tmp"), redis_factory=lambda: r).tick(datetime(2026, 11, 23, 6, 1, 5, tzinfo=UTC), doc)
    assert (out["kotak"]["peak_second"], out["kotak"]["peak_at_second"]) == (12, 5)


def test_a_market_whose_stored_bars_stop_is_reported_once_and_ok_again_once():
    from bots.tradegenome_sentinel.feedguard.store import StoreWatch
    newest = {"B-XAU_USDT": datetime(2026, 11, 23, 8, 45), "B-BTC_USDT": datetime(2026, 11, 23, 9, 0)}

    class Conn:
        def cursor(self):
            conn = self

            class C:
                def __enter__(self): return self
                def __exit__(self, *a): return False
                def execute(self, sql, args): self.id = args[0]
                def fetchone(self): return (newest[conn.ids[self.id]],)
            return C()

        def close(self): pass

    conn = Conn()
    import bots.tradegenome_sentinel.store.instrument_bars as ib
    ids = {"B-XAU_USDT": 1, "B-BTC_USDT": 2}
    conn.ids = {v: k for k, v in ids.items()}
    orig = ib.instrument_id
    ib.instrument_id = lambda c, pair: ids[pair]
    try:
        alerts = []
        w = StoreWatch(alerts.append, connect=lambda: conn, pairs=list(ids))
        w.tick(datetime(2026, 11, 23, 9, 1, tzinfo=UTC))
        w.tick(datetime(2026, 11, 23, 9, 2, tzinfo=UTC))
        assert len(alerts) == 1 and "B-XAU_USDT 08:45 UTC" in alerts[0] and "BTC" not in alerts[0]
        newest["B-XAU_USDT"] = datetime(2026, 11, 23, 9, 2)
        w.tick(datetime(2026, 11, 23, 9, 3, tzinfo=UTC))
        assert len(alerts) == 2 and alerts[1] == "CoinDCX bars stored again: B-XAU_USDT"
    finally:
        ib.instrument_id = orig


def test_pages_watch_releases_a_lock_stale_twice_and_reports_page_problems_once():
    from bots.tradegenome_sentinel.feedguard.pages import PagesWatch
    calls, alerts = [], []
    health = {"candles": {"ok": True, "rows": [{"name": "BANKNIFTY", "key": "NSE:BANKNIFTY:INDEX", "status": "stale", "open": True, "age": 9, "today": 0, "expected": 348}]},
              "scheduler": {"ok": True, "rows": []}, "feeds": {"ok": True, "rows": [{"key": "kotakneo", "label": "Kotak Neo", "status": "down"}]}}

    def run_json(args):
        calls.append(args)
        if args[0] == "market:health-json":
            return health
        if "--dry" in args:
            return {"stale": ["marketdata:ingest-coindcx-bus"]}
        return {"released": args[1].split("=", 1)[1].split(",")}

    w = PagesWatch(alerts.append, run_json=run_json, run_text=lambda a: (True, "CONNECTED"))
    t0 = datetime(2026, 11, 23, 9, 0, tzinfo=UTC)
    w.tick(t0)
    assert not any("--release=" in " ".join(c) for c in calls)  # stale once: a job may just be starting
    assert len(alerts) == 1 and "bars NSE BANKNIFTY index: newest bar 9 min old" in alerts[0] and "feed Kotak Neo: session down — re-login done" in alerts[0]
    w.tick(t0 + timedelta(minutes=2))
    assert any(c == ["schedule:release-stale-locks", "--release=marketdata:ingest-coindcx-bus"] for c in calls)
    assert len(alerts) == 2 and "Released leftover scheduler lock" in alerts[1]
    health["candles"]["rows"][0]["status"] = "live"
    health["feeds"]["rows"][0]["status"] = "ok"
    w.tick(t0 + timedelta(minutes=4))
    assert alerts[-1] == "Market data OK again — bars NSE BANKNIFTY index, feed Kotak Neo"


def test_alerts_name_the_exact_market_and_contract():
    from bots.tradegenome_sentinel.feedguard.pages import market_label
    assert market_label({"name": "GOLD", "key": "MCX:GOLD:FUT:20261204"}) == "MCX GOLD futures (4 Dec 2026 contract)"
    assert market_label({"name": "XAUUSDT", "key": "COINDCX:XAUUSDT:PERP"}) == "CoinDCX XAUUSDT (USDT perpetual)"
    assert market_label({"name": "SENSEX", "key": "BSE:SENSEX:INDEX"}) == "BSE SENSEX index"
    assert market_label({"name": "GOLD"}) == "GOLD"
