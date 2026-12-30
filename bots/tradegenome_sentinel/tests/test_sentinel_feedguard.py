"""Feed Guard (docs/api-work/17 Z1): option-chain minutes judged from the data, one re-pull in the same minute through
the other broker, one message per incident, 'OK again' when it clears, a silent run at the open reported once."""
from datetime import date, datetime, timedelta, timezone

from bots.tradegenome_sentinel.feedguard import chains
from bots.tradegenome_sentinel.feedguard.guard import ChainGuard

UTC = timezone.utc
PLAN = chains.Plan.parse({"enabled": True,
    "runs": {"nse": {"provider": "kotak", "open": "09:15", "close": "15:30", "timezone": "Asia/Kolkata"},
             "mcx": {"provider": "smartapi", "open": "09:00", "close": "23:30", "timezone": "Asia/Kolkata"}},
    "items": [{"name": "NIFTY", "run": "nse", "segment": "nse_fo", "expiry_count": 2},
              {"name": "BANKNIFTY", "run": "nse", "segment": "nse_fo", "expiry_count": 1},
              {"name": "GOLD", "run": "mcx", "segment": "mcx_fo", "expiry_count": 1}]})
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


class Proc:
    def poll(self): return 0
    def kill(self): pass


class Answers:
    """What each repair capture prints (market:capture-chains output), in order; default: nothing useful."""
    def __init__(self, *texts):
        self.texts, self.calls = list(texts), []

    def __call__(self, run, provider, force, logs):
        self.calls.append((run, provider, force))
        f = __import__("pathlib").Path("/tmp") / f"fg_test_{run}_{len(self.calls)}.out"
        f.write_text(self.texts.pop(0) if self.texts else "", encoding="utf-8")
        return Proc(), f


class FakeBoardIO:
    def __init__(self):
        self.messages = {}   # id -> latest text
        self.posts = 0

    def post(self, text, bot):
        self.posts += 1
        self.messages[self.posts] = text
        return "sent", self.posts

    def edit(self, mid, text, bot):
        self.messages[mid] = text


def guard(db, running=lambda run: False, answers=None, trading=True, relog=None, age=lambda run: None, stopped=None, **kw):
    from bots.tradegenome_sentinel.feedguard.incident import Board
    alerts, io = [], FakeBoardIO()
    answers = answers or Answers()
    relog = relog if relog is not None else []
    g = ChainGuard(alerts.append, logs=__import__("pathlib").Path("/tmp"), connect=db.connect, plan_loader=lambda: PLAN,
                   running=running, repull=answers, board=Board(io.post, io.edit),
                   relogin=lambda: (relog.append(1) or (True, "CONNECTED")), trading=lambda *a: trading,
                   age=age, stop=lambda run: (stopped.append(run) if stopped is not None else None) or [4242], **kw)
    g.io, g.answers = io, answers
    return g, alerts, answers.calls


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
    assert repulls == [("nse", "smartapi", False)]  # NIFTY has nothing at :45, its run is done → once, the other broker
    healthy(db, m0 + timedelta(minutes=1), 8)
    for s in range(155, 7 * 60, 10):
        g.tick(m0 + timedelta(seconds=s))
    assert len(alerts) == 1 and alerts[0].startswith("ℹ️ Option chains: single minutes lost") \
        and "• NIFTY 09:45 IST (repair tried)" in alerts[0] and "BANKNIFTY" not in alerts[0]
    assert g.io.posts == 0  # a single lost minute is no incident message


def test_an_outage_is_reported_at_once_and_ok_again_once():
    db = FakeDB()
    m0 = OPEN_NSE + timedelta(minutes=30)
    healthy(db, m0 - timedelta(minutes=10), 10)
    healthy(db, m0, 3, skip={("NIFTY", 0), ("NIFTY", 1), ("NIFTY", 2)})
    g, alerts, _ = guard(db)
    g.tick(m0)  # starting point
    for s in range(10, 5 * 60, 10):
        g.tick(m0 + timedelta(seconds=s))
    assert g.io.posts == 1   # one message for the run, then only edits
    text = g.io.messages[1]
    assert text.startswith("🔴 NSE option chains not captured") and "NIFTY · BANKNIFTY — run nse, broker Kotak Neo" in text
    assert "What the guard did:" in text and "repair capture via SmartAPI" in text and "Status: NOT FIXED yet" in text
    assert "What you can do:" in text
    healthy(db, m0 + timedelta(minutes=3), 3)
    for s in range(5 * 60, 7 * 60, 10):
        g.tick(m0 + timedelta(seconds=s))
    text = g.io.messages[1]
    assert g.io.posts == 1 and text.startswith("✅") and "Status: FIXED at" in text and "lost 3 min (09:45–09:47)" in text
    assert "What you can do" not in text and alerts == []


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
    nse = [t for t in g.io.messages.values() if "NSE option chains" in t]
    assert len(nse) == 1 and "nothing since the open 09:15 IST — a holiday, or a feed fault?" in nse[0]


def test_a_run_that_captured_the_open_then_stalled_is_an_outage_not_nothing_since_the_open():
    """30 Nov 2026 09:00 IST: MCX 09:00 was captured, 09:01 and 09:03 lost — never 'nothing since the open'."""
    db = FakeDB()
    open_mcx = datetime(2026, 11, 23, 3, 30, tzinfo=UTC)
    db.add("GOLD", open_mcx)
    healthy_from = open_mcx + timedelta(minutes=4)
    g, alerts, _ = guard(db)
    g.tick(open_mcx - timedelta(minutes=1))
    for s in range(0, 4 * 60, 10):
        g.tick(open_mcx + timedelta(seconds=s))
    for k in range(6):
        db.add("GOLD", healthy_from + timedelta(minutes=k))
    for s in range(4 * 60, 10 * 60, 10):
        g.tick(open_mcx + timedelta(seconds=s))
    texts = [t for t in g.io.messages.values() if "MCX" in t]
    assert not any("nothing since the open" in t for t in texts)


def test_a_capture_run_stuck_past_its_minute_is_stopped_and_named_as_the_cause():
    """The run is alive 2 min later (blocked on database locks): stop it, say so, capture again on the main broker."""
    db = FakeDB()
    m0 = datetime(2026, 11, 23, 3, 30, tzinfo=UTC) + timedelta(minutes=30)
    healthy(db, m0 - timedelta(minutes=10), 10)
    healthy(db, m0, 4, skip={("GOLD", 0), ("GOLD", 1), ("GOLD", 2), ("GOLD", 3)})
    ages, stopped = {"mcx": 130.0}, []
    g, alerts, repulls = guard(db, age=lambda run: ages.get(run), stopped=stopped,
                               answers=Answers(*["GOLD 2026-12-31 ok 450"] * 10))
    g.running = lambda run: ages.get(run) is not None
    g.tick(m0)
    assert stopped == ["mcx"]
    ages.clear()
    for s in range(10, 5 * 60, 10):
        g.tick(m0 + timedelta(seconds=s))
    assert ("mcx", "smartapi", False) in repulls   # captured again on the main broker, not swapped away
    text = next(t for t in g.io.messages.values() if "MCX" in t)
    assert "stuck for 130 s" in text and "stopped it" in text
    assert "busy with an earlier minute" in text and "Both brokers answered" not in text


def test_a_run_inside_its_minute_is_never_stopped():
    db = FakeDB()
    stopped = []
    g, _, _ = guard(db, age=lambda run: 40.0, stopped=stopped)
    for s in range(0, 120, 10):
        g.tick(datetime(2026, 11, 23, 4, 0, tzinfo=UTC) + timedelta(seconds=s))
    assert stopped == []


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


def readiness(db, results, active=lambda u: True, res=(True, "load 1.0/4 cores"), state_file=None, history=None):
    from bots.tradegenome_sentinel.feedguard.incident import Board
    from bots.tradegenome_sentinel.feedguard.readiness import Readiness
    io, calls, restarts = FakeBoardIO(), [], []

    def run(args, timeout=900):
        calls.append(args[0])
        r = results.get(args[0], (True, "kotakneo CONNECTED attempts=1 already live smartapi CONNECTED attempts=1 already live"))
        return r.pop(0) if isinstance(r, list) else r
    r = Readiness(Board(io.post, io.edit), connect=db.connect, run=run, active=active,
                  restart=lambda u: (restarts.append(u) or (True, "done")), res=lambda: res,
                  plan_loader=lambda: PLAN, link=lambda p: f"https://app.test/{p}", state_file=state_file,
                  run_json=lambda a, t=0: (history or {"written": [], "unknown": []}) if a[0] == "market:calendar-history"
                  else {"filled": [], "today": [], "gaps": [], "errors": []})
    return r, io, calls, restarts


PRE = datetime(2026, 11, 24, 3, 12, tzinfo=UTC)   # 08:42 IST


def test_readiness_all_green_is_one_ready_message_before_the_open():
    r, io, calls, _ = readiness(SyncDB(True), {})
    first = []
    io.post = (lambda orig: (lambda text, bot: (first.append(text), orig(text, bot))[1]))(io.post)
    r.board.post = io.post
    r.tick(PRE)
    r.tick(PRE + timedelta(minutes=5))
    assert first[0].startswith("✅")   # the notification itself is green, never a red flash
    assert io.posts == 1 and io.messages[1].startswith("✅ Ready for the open — Tue 24 Nov (MCX 09:00, NSE 09:15)")
    assert "✔ broker sessions: Kotak Neo live, SmartAPI live" in io.messages[1] and "Status: READY (08:42 IST)" in io.messages[1]
    assert "nothing needed — every check passed" in io.messages[1]
    assert calls.count("feed:ensure") == 1   # done for the day


def test_readiness_fixes_what_fails_and_follows_until_ready():
    down = {"tradegenome-sidecar-kotak"}
    results = {"feed:ensure": [(False, "kotakneo FAILED attempts=3 smartapi CONNECTED attempts=1 already live"),
                               (False, "kotakneo FAILED attempts=3 smartapi CONNECTED attempts=1 already live"),
                               (True, "kotakneo CONNECTED attempts=1 logged in smartapi CONNECTED attempts=1 already live")]}
    r, io, calls, restarts = readiness(SyncDB(True), results, active=lambda u: u not in down)
    down.clear()   # the restart brings the gateway back
    r.tick(PRE)
    assert io.messages[1].startswith("🔴 NOT ready for the open — Tue 24 Nov: broker sessions")
    assert "tradegenome-sidecar-kotak was not running → restart → ✔ done" in io.messages[1] or "tradegenome-sidecar-kotak" in restarts
    assert "Kotak still down → restart its gateway" in io.messages[1] and "Status: NOT READY yet" in io.messages[1]
    assert "Open: https://app.test/admin/market-data/feed" in io.messages[1]
    r.tick(PRE + timedelta(minutes=3))
    assert io.posts == 1 and io.messages[1].startswith("✅ Ready for the open") and "Status: READY (08:45 IST)" in io.messages[1]


def test_a_guard_restart_after_ready_never_sends_a_second_readiness_message(tmp_path):
    f = tmp_path / "day.txt"
    r, io, _, _ = readiness(SyncDB(True), {}, state_file=f)
    r.tick(PRE)
    assert io.posts == 1
    r2, io2, calls2, _ = readiness(SyncDB(True), {}, res=(False, "load 7.0"), state_file=f)   # the guard restarted
    r2.tick(PRE + timedelta(minutes=11))
    assert io2.posts == 0 and calls2 == []


def test_busy_t40_says_what_is_busy_and_that_there_is_no_automatic_fix():
    r, io, _, _ = readiness(SyncDB(True), {}, res=(False, "load 7.0 over 5 min on 4 cores — busiest: viewer-btc 70% (started 3 min ago)"))
    r.tick(PRE)
    text = io.messages[1]
    assert text.startswith("🔴 NOT ready for the open — Tue 24 Nov: T40 resources") and "nothing needed" not in text
    assert "no automatic fix for load / memory / disk" in text and "viewer-btc 70% (started 3 min ago)" in text
    assert "Likely cause: The T40 is busy" in text


def test_instrument_lists_not_synced_by_08_57_are_re_run_before_the_open():
    db = SyncDB(False)
    r, io, calls, _ = readiness(db, {})
    r.tick(PRE)   # 08:42: the scheduled syncs may not have run yet — waiting, no message
    assert "instruments:sync" not in calls and io.posts == 0
    r.tick(PRE + timedelta(minutes=15))   # 08:57: not synced → the guard re-runs them
    assert "instruments:sync" in calls and "instruments:sync-kotak" in calls
    assert io.posts == 1 and "instrument lists not updated today → re-ran the syncs" in io.messages[1]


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


def test_coindcx_minutes_not_stored_are_repaired_by_running_the_copy_job_and_followed_until_fixed():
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
        from bots.tradegenome_sentinel.feedguard.incident import Board
        alerts, io, runs = [], FakeBoardIO(), []

        def ingest():
            runs.append(1)
            if len(runs) == 2:   # the second run of the copy job catches up
                newest["B-XAU_USDT"] = datetime(2026, 11, 23, 9, 4)
            return True, "wrote 19 minutes"
        w = StoreWatch(alerts.append, connect=lambda: conn, pairs=list(ids), board=Board(io.post, io.edit), ingest=ingest,
                       link=lambda p: f"https://app.test/{p}")
        for k in range(1, 6):
            w.tick(datetime(2026, 11, 23, 9, k, tzinfo=UTC))
        assert runs == [1, 1] and io.posts == 1 and alerts == []
        text = io.messages[1]
        assert text.startswith("✅ CoinDCX minutes not being stored — B-XAU_USDT") and "BTC" not in text.splitlines()[0]
        assert "ran the copy job myself (marketdata:ingest-coindcx-bus) → ✔ done: wrote 19 minutes" in text
        assert "Status: FIXED at" in text and "Open: https://app.test/admin/market-data/candles" in text
    finally:
        ib.instrument_id = orig


class StoredMinutes:
    """instrument_bars as the store check reads it: pair -> newest stored minute (naive UTC, as MySQL returns it)."""

    def __init__(self, newest, monkeypatch):
        import bots.tradegenome_sentinel.store.instrument_bars as ib
        self.newest, self.asked = newest, []
        monkeypatch.setattr(ib, "instrument_id", lambda c, pair: pair)

    def cursor(self):
        db = self

        class C:
            def __enter__(self): return self
            def __exit__(self, *a): return False
            def execute(self, sql, args): self.pair = args[0]; db.asked.append(self.pair)
            def fetchone(self): return (db.newest[self.pair],)
        return C()

    def close(self): pass


def test_the_coindcx_store_check_leaves_nse_to_its_own_check_and_still_catches_coindcx(monkeypatch):
    """28 Dec 2026: NIFTY was in this list, so every NSE close rang "CoinDCX minutes not being stored"."""
    from bots.tradegenome_sentinel.feedguard.incident import Board
    from bots.tradegenome_sentinel.feedguard.store import StoreWatch
    from bots.tradegenome_sentinel.store import instrument_bars
    now = datetime(2026, 12, 28, 10, 15, tzinfo=UTC)  # 15:45 IST, NSE closed at 15:30
    db = StoredMinutes({p: datetime(2026, 12, 28, 10, 14) for p in instrument_bars._keys()}, monkeypatch)
    db.newest["NSE:NIFTY:INDEX"] = datetime(2026, 12, 28, 9, 59)
    io, runs = FakeBoardIO(), []
    w = StoreWatch(lambda m: None, connect=lambda: db, board=Board(io.post, io.edit),
                   ingest=lambda: (runs.append(1) or True, "done"), link=lambda p: None)
    w.tick(now)
    assert "B-XAU_USDT" in db.asked and not any(p.startswith("NSE:") for p in db.asked)
    assert io.posts == 0 and runs == []
    db.newest["B-XAU_USDT"] = datetime(2026, 12, 28, 10, 0)  # a real CoinDCX stop still rings and is repaired
    w.tick(now + timedelta(minutes=1))
    assert runs == [1] and io.messages[1].startswith("🔴 CoinDCX minutes not being stored — B-XAU_USDT")


def test_an_open_nifty_store_alert_is_closed_as_not_a_fault_after_the_restart(tmp_path, monkeypatch):
    from bots.tradegenome_sentinel.feedguard.incident import Board, Incident
    from bots.tradegenome_sentinel.feedguard.store import KEY, StoreWatch
    from bots.tradegenome_sentinel.store import instrument_bars
    now, path = datetime(2026, 12, 28, 11, 30, tzinfo=UTC), tmp_path / "incidents_store.json"
    io = FakeBoardIO()
    Board(io.post, io.edit, path=path).start(Incident(KEY, "CoinDCX minutes not being stored — NSE:NIFTY:INDEX", "x", now,
                                                      cause="store_stale", kind="store"), now)
    db = StoredMinutes({p: datetime(2026, 12, 28, 11, 29) for p in instrument_bars._keys()}, monkeypatch)
    board = Board(io.post, io.edit, path=path)  # the restarted guard
    StoreWatch(lambda m: None, connect=lambda: db, board=board, ingest=lambda: (True, "done"), link=lambda p: None).tick(now)
    assert io.posts == 1 and not board.open and io.messages[1].startswith("⚪")
    assert "not a fault" in io.messages[1] and board.playbook.data == {}
    assert not Board(io.post, io.edit, path=path).open


def test_nifty_bars_ring_under_their_own_nse_name_only_while_nse_is_open():
    from bots.tradegenome_sentinel.feedguard.incident import Board
    from bots.tradegenome_sentinel.feedguard.pages import PagesWatch
    row = {"name": "NIFTY", "key": "NSE:NIFTY:INDEX", "status": "idle", "open": False, "age": 16, "today": 375, "expected": 375}

    def run_json(args):
        if args[0] == "market:health-json":
            return {"candles": {"ok": True, "rows": [row]}}
        return {"stale": [], "today": [], "errors": []}
    io, syncs = FakeBoardIO(), []
    w = PagesWatch(lambda m: None, run_json=run_json, run_text=lambda a: (True, ""), board=Board(io.post, io.edit),
                   sync_running=lambda: False, start_sync=lambda: syncs.append(1), link=lambda p: None)
    w.tick(datetime(2026, 12, 28, 10, 15, tzinfo=UTC))   # 15:45 IST: quiet
    assert io.posts == 0 and syncs == []
    row.update(status="stale", open=True, age=12, today=100, expected=112)
    w.tick(datetime(2026, 12, 29, 5, 37, tzinfo=UTC))    # 11:07 IST: a real gap
    assert io.messages[1].startswith("🔴 Bars not arriving — NSE NIFTY index") and syncs == [1]
    assert "CoinDCX" not in io.messages[1]


def test_pages_watch_every_problem_is_one_tracked_message_with_steps_status_and_a_link():
    """Owner 24 Nov: proper format; the guard fixes what it can; else the cause, what to do and the page to open;
    one message per problem, followed until fixed."""
    from bots.tradegenome_sentinel.feedguard.incident import Board
    from bots.tradegenome_sentinel.feedguard.pages import PagesWatch
    calls, alerts = [], []
    health = {"candles": {"ok": True, "rows": [{"name": "BANKNIFTY", "key": "NSE:BANKNIFTY:INDEX", "status": "stale", "open": True, "age": 9, "today": 0, "expected": 348}]},
              "scheduler": {"ok": True, "rows": []}, "feeds": {"ok": True, "rows": [{"key": "kotakneo", "label": "Kotak Neo (sidecar)", "status": "down"}]}}
    ensure = ["kotakneo CONNECTED attempts=1 already live smartapi CONNECTED attempts=1 logged in Feed ready",
              "kotakneo FAILED attempts=3 login refused: invalid TOTP smartapi CONNECTED attempts=1 already live Feed ready",
              "kotakneo FAILED attempts=3 login refused: invalid TOTP Feed ready"]

    def run_json(args):
        calls.append(args)
        if args[0] == "market:health-json":
            return health
        if args[0] == "market:calendar-keep":
            return {"filled": [], "today": [], "gaps": [], "errors": []}
        if "--dry" in args:
            return {"stale": ["marketdata:ingest-coindcx-bus"]}
        return {"released": args[1].split("=", 1)[1].split(",")}

    io, syncs = FakeBoardIO(), []
    w = PagesWatch(alerts.append, run_json=run_json, run_text=lambda a: (True, ensure.pop(0) if ensure else "kotakneo CONNECTED attempts=1 logged in"),
                   board=Board(io.post, io.edit), sync_running=lambda: False, start_sync=lambda: syncs.append(1),
                   link=lambda path: f"https://app.test/{path}")
    t0 = datetime(2026, 11, 23, 9, 0, tzinfo=UTC)
    w.tick(t0)
    assert not any("--release=" in " ".join(c) for c in calls)  # stale once: a job may just be starting
    assert io.posts == 1 and io.messages[1].startswith("🔴 Bars not arriving — NSE BANKNIFTY index")  # the Kotak blip: no message
    assert "started a catch-up sync" in io.messages[1] and syncs == [1]
    assert "Open: https://app.test/admin/market-data/candles" in io.messages[1]
    w.tick(t0 + timedelta(minutes=2))   # lock released (fixed at once); Kotak really down now: re-login fails
    lock = next(t for t in io.messages.values() if "marketdata:ingest-coindcx-bus" in t)
    assert lock.startswith("✅ Scheduled job stuck — marketdata:ingest-coindcx-bus") and "✔ released the leftover lock" in lock
    feed = next(t for t in io.messages.values() if "Broker session down" in t)
    assert feed.startswith("🔴 Broker session down — Kotak Neo (sidecar)") and "FAILED: FAILED attempts=3 login refused: invalid TOTP" in feed
    assert "Status: NOT FIXED yet" in feed and "Open: https://app.test/admin/market-data/feed" in feed
    w.tick(t0 + timedelta(minutes=4))   # tries again
    w.tick(t0 + timedelta(minutes=6))   # re-login works
    feed = next(t for t in io.messages.values() if "Broker session down" in t)
    assert feed.startswith("✅") and feed.count("re-login (feed:ensure)") == 3 and "Status: FIXED at" in feed
    health["candles"]["rows"][0]["status"] = "live"
    health["feeds"]["rows"][0]["status"] = "ok"
    w.tick(t0 + timedelta(minutes=8))
    assert io.messages[1].startswith("✅ Bars not arriving — NSE BANKNIFTY index") and "bars arriving again" in io.messages[1]
    assert alerts == [] and io.posts == 3   # three problems, three messages; everything else is edits
    lock = next(t for t in io.messages.values() if "marketdata:ingest-coindcx-bus" in t)
    assert "the same problem is back" in lock   # the lock leftover again within 30 min: its message continues


def test_the_playbook_remembers_what_fixed_a_problem_and_says_so_next_time(tmp_path):
    from bots.tradegenome_sentinel.feedguard.incident import Board, Incident, Playbook
    io = FakeBoardIO()
    t0 = datetime(2026, 11, 23, 9, 0, tzinfo=UTC)
    b = Board(io.post, io.edit, playbook=Playbook(tmp_path / "pb.json"))
    inc = b.start(Incident("chains:mcx", "MCX option chains not captured", "GOLD", t0, cause="no_data", kind="chains"), t0)
    inc.act(t0, "repair capture via Kotak Neo → ✔ captured GOLD")
    b.fix("chains:mcx", t0 + timedelta(minutes=3))
    b2 = Board(io.post, io.edit, playbook=Playbook(tmp_path / "pb.json"))   # a restart keeps what it learned
    assert b2.playbook.best("chains", "no_data") == "repair capture via Kotak Neo"
    b2.start(Incident("chains:mcx", "MCX option chains not captured", "GOLD", t0 + timedelta(hours=1), cause="no_data", kind="chains"),
             t0 + timedelta(hours=1))
    assert 'Seen before: 1 time(s), fixed 1; last 23 Nov 14:33 IST, fixed by "repair capture via Kotak Neo" in 3 min' in io.messages[2]

def test_alerts_name_the_exact_market_and_contract():
    from bots.tradegenome_sentinel.feedguard.pages import market_label
    assert market_label({"name": "GOLD", "key": "MCX:GOLD:FUT:20261204"}) == "MCX GOLD futures (4 Dec 2026 contract)"
    assert market_label({"name": "XAUUSDT", "key": "COINDCX:XAUUSDT:PERP"}) == "CoinDCX XAUUSDT (USDT perpetual)"
    assert market_label({"name": "SENSEX", "key": "BSE:SENSEX:INDEX"}) == "BSE SENSEX index"
    assert market_label({"name": "GOLD"}) == "GOLD"


def test_the_guard_reads_each_repair_answer_and_takes_the_next_step_until_fixed():
    """23 Nov 23:30–23:55 IST: the re-pull was refused ("No markets open": our MCX close was wrong) and nobody knew.
    Now: refused while the bars show trading → --force; no broker session → re-login, then capture again."""
    db = FakeDB()
    m0 = datetime(2026, 11, 23, 12, 0, tzinfo=UTC)  # 17:30 IST, MCX open
    for k in range(-10, 0):
        db.add("GOLD", m0 + timedelta(minutes=k))
    answers = Answers("No markets open — nothing captured.", "No live broker session and reconnect failed — skipping capture.",
                      "  GOLD   2026-11-27  ok  legs=440 strikes=220 src=smartapi")
    relog = []
    g, alerts, calls = guard(db, answers=answers, relog=relog)
    g.tick(m0)
    for s in range(10, 6 * 60, 10):
        g.tick(m0 + timedelta(seconds=s))
    assert calls[0] == ("mcx", "kotak", False)            # first: the other broker
    assert calls[1] == ("mcx", "smartapi", True)          # refused by our clock, bars trading → --force
    assert calls[2] == ("mcx", "smartapi", False) and relog == [1]   # no session → re-login first
    text = g.io.messages[1]
    assert 'refused: "No markets open"' in text and "with --force (bars show trading)" in text
    assert "re-login (feed:ensure) → ✔ done" in text and "✔ captured GOLD" in text


def test_a_session_that_ends_with_the_incident_open_gets_a_closing_summary():
    db = FakeDB()
    m0 = datetime(2026, 11, 23, 17, 50, tzinfo=UTC)  # 23:20 IST; the test plan closes MCX at 23:30
    for k in range(-10, 0):
        db.add("GOLD", m0 + timedelta(minutes=k))
    g, alerts, _ = guard(db, answers=Answers(*["No markets open — nothing captured."] * 20), trading=False)
    g.tick(m0)
    for s in range(10, 20 * 60, 10):
        g.tick(m0 + timedelta(seconds=s))
    text = g.io.messages[1]
    assert text.startswith("⚠️ MCX option chains not captured") and "NOT FIXED before the market closed — lost" in text
    assert "Likely cause: TradeGenome's market hours say this market is closed" in text
    assert "not forcing a capture" in text and g.board.open == {}


def test_after_a_repair_captures_the_next_minute_repeats_what_worked():
    db = FakeDB()
    m0 = datetime(2026, 11, 23, 12, 0, tzinfo=UTC)
    for k in range(-10, 0):
        db.add("GOLD", m0 + timedelta(minutes=k))
    ok = "  GOLD   2026-11-27  ok  legs=440 strikes=220 src=smartapi"
    g, _, calls = guard(db, answers=Answers("No markets open — nothing captured.", ok, ok, ok))
    g.tick(m0)
    for s in range(10, 4 * 60, 10):
        g.tick(m0 + timedelta(seconds=s))
    assert calls[1:4] == [("mcx", "smartapi", True)] * 3


def test_a_problem_on_a_holiday_closes_with_the_reason_not_as_fixed():
    """24 Nov 2026 (Guru Nanak Jayanti): 'Bars not arriving — MCX SILVER' was a closed market, not a fault."""
    from bots.tradegenome_sentinel.feedguard.incident import Board
    from bots.tradegenome_sentinel.feedguard.pages import PagesWatch
    row = {"name": "SILVER", "key": "MCX:SILVER:FUT:20261204", "status": "stale", "open": True, "age": 560, "today": 0, "expected": 14}
    health = {"candles": {"ok": True, "rows": [row]}, "scheduler": {"ok": True, "rows": []}, "feeds": {"ok": True, "rows": []}}
    io = FakeBoardIO()
    w = PagesWatch(lambda m: None, run_json=lambda a: health if a[0] == "market:health-json" else {"stale": []},
                   run_text=lambda a: (True, ""), board=Board(io.post, io.edit), sync_running=lambda: True,
                   start_sync=lambda: None, link=lambda p: None)
    t0 = datetime(2026, 11, 24, 3, 31, tzinfo=UTC)
    w.tick(t0)
    assert io.messages[1].startswith("🔴 Bars not arriving — MCX SILVER futures")
    row.update(status="idle", open=False, holiday="Guru Nanak Jayanti (Prakash Gurpurb)")
    w.tick(t0 + timedelta(minutes=2))
    text = io.messages[1]
    assert text.startswith("⚪ Bars not arriving") and "Status: CLOSED at 09:03 IST — not a fault: exchange holiday today — Guru Nanak Jayanti" in text
    assert "What you can do" not in text and "FIXED" not in text


def test_a_closed_run_on_a_holiday_gets_no_minutes():
    plan = chains.Plan.parse({"runs": {"nse": {"provider": "kotak", "open": "09:15", "close": "15:30", "closed": True,
                                               "holiday": "Guru Nanak Jayanti"}}, "items": []})
    assert chains.session_minutes(plan.runs["nse"], MON + timedelta(days=1)) == []


def test_an_open_incident_survives_a_guard_restart_and_is_closed_in_the_same_message(tmp_path):
    from bots.tradegenome_sentinel.feedguard.incident import Board, Incident
    io = FakeBoardIO()
    t0 = datetime(2026, 11, 24, 3, 31, tzinfo=UTC)
    b = Board(io.post, io.edit, path=tmp_path / "inc.json")
    inc = b.start(Incident("bars:x", "Bars not arriving — X", "detail", t0, cause="bars_stale", kind="bars"), t0)
    inc.act(t0, "started a catch-up sync")
    b.show(inc, t0 + timedelta(minutes=2))
    b2 = Board(io.post, io.edit, path=tmp_path / "inc.json")     # the guard restarted (a deploy)
    assert "bars:x" in b2.open and b2.open["bars:x"].msg_id == 1 and b2.open["bars:x"].actions
    b2.dismiss("bars:x", t0 + timedelta(minutes=5), "exchange holiday today")
    assert io.posts == 1 and io.messages[1].startswith("⚪") and b2.open == {}
    assert Board(io.post, io.edit, path=tmp_path / "inc.json").open == {}



def test_the_guard_writes_the_calendar_from_fyers_and_tells_the_owner_once():
    from bots.tradegenome_sentinel.feedguard.incident import Board
    from bots.tradegenome_sentinel.feedguard.pages import PagesWatch
    health = {"candles": {"ok": True, "rows": []}, "scheduler": {"ok": True, "rows": []}, "feeds": {"ok": True, "rows": []}}
    answers = [{"filled": [], "today": ["NSE_IDX 2026-11-24 closed (Fyers: CLOSED)", "MCX_FUT 2026-11-24 evening (Fyers: CLOSED)"],
                "gaps": [], "errors": []}]

    def run_json(args):
        if args[0] == "market:calendar-keep":
            return answers.pop(0) if answers else {"filled": [], "today": [], "gaps": [], "errors": []}
        return health if args[0] == "market:health-json" else {"stale": []}
    alerts = []
    w = PagesWatch(alerts.append, run_json=run_json, run_text=lambda a: (True, ""), board=Board(FakeBoardIO().post, FakeBoardIO().edit),
                   sync_running=lambda: False, start_sync=lambda: None, link=lambda p: None)
    t0 = datetime(2026, 11, 24, 4, 0, tzinfo=UTC)   # 09:30 IST
    for k in range(0, 15, 2):
        w.tick(t0 + timedelta(minutes=k))
    assert len(alerts) == 2 and alerts[0].startswith("📅 Trading calendar updated by the Feed Guard\nNSE / BSE: closed today")
    assert "MCX: morning session closed — evening session from 17:00" in alerts[1]


def _quotes_guard(health, texts):
    from bots.tradegenome_sentinel.feedguard.incident import Board
    from bots.tradegenome_sentinel.feedguard.pages import PagesWatch
    io, ran = FakeBoardIO(), []

    def run_text(args):
        ran.append(args)
        return True, texts.get(args[0], "")
    w = PagesWatch(lambda m: None, run_json=lambda a: health if a[0] == "market:health-json" else {"stale": []},
                   run_text=run_text, board=Board(io.post, io.edit), sync_running=lambda: True, start_sync=lambda: None,
                   link=lambda p: None)
    return w, io, ran


def test_futures_quotes_stale_the_guard_polls_itself_and_says_what_the_broker_said():
    """24–27 Nov 2026: SmartAPI refused every futures-quote poll for four days and nobody was told."""
    row = {"session": "mcx", "open": True, "status": "stale", "age": 9, "have": 0, "expected": 23}
    health = {"candles": {"ok": True, "rows": []}, "scheduler": {"ok": True, "rows": []}, "feeds": {"ok": True, "rows": []},
              "futures_quotes": {"ok": True, "rows": [row], "missing": [],
                                 "last_error": {"at": "2026-11-27T12:40:00Z", "error": "Tokens max limit exceeded [AB4029]"}}}
    w, io, ran = _quotes_guard(health, {"futures:poll-quotes": "quotes 23 failed 0"})
    t0 = datetime(2026, 11, 27, 12, 41, tzinfo=UTC)
    w.tick(t0)
    text = io.messages[1]
    assert text.startswith("🔴 Futures quotes not arriving — MCX")
    assert "newest quote 9 min old · 0 of 23 contracts" in text and "Tokens max limit exceeded" in text
    assert "ran the quote poll itself → ✔ quotes 23 failed 0" in text and "cannot be fetched later" in text
    assert ran.count(["futures:poll-quotes"]) == 1
    w.tick(t0 + timedelta(minutes=2))  # still stale, under 5 min: no second poll
    assert ran.count(["futures:poll-quotes"]) == 1
    row.update(status="ok", age=0, have=23)
    health["futures_quotes"]["last_error"] = None
    w.tick(t0 + timedelta(minutes=4))
    assert "FIXED" in io.messages[1] and "quotes arriving again" in io.messages[1] and io.posts == 1


def test_a_front_month_contract_not_collected_is_registered_by_the_guard():
    """27 Nov 2026: NIFTY Dec futures had no SmartAPI token — an expired option held it."""
    miss = {"contract": "NSE:NIFTY:FUT:20261229", "expiry": "2026-12-29", "why": "no SmartAPI token mapped"}
    health = {"candles": {"ok": True, "rows": []}, "scheduler": {"ok": True, "rows": []}, "feeds": {"ok": True, "rows": []},
              "futures_quotes": {"ok": True, "rows": [], "missing": [miss], "last_error": None}}
    w, io, ran = _quotes_guard(health, {"market:seed-futures-identity": "mappings 8 conflicts 0"})
    t0 = datetime(2026, 11, 27, 4, 0, tzinfo=UTC)
    w.tick(t0)
    assert io.messages[1].startswith("🔴 Front-month contract not collected — NSE:NIFTY:FUT:20261229")
    assert "no SmartAPI token mapped" in io.messages[1] and "ran the contract registration → ✔ mappings 8" in io.messages[1]
    assert ran == [["market:seed-futures-identity", "--no-policies"]]
    health["futures_quotes"]["missing"] = []
    w.tick(t0 + timedelta(minutes=2))
    assert "FIXED" in io.messages[1] and "the contract is collected now" in io.messages[1]


def test_futures_quotes_at_the_session_close_are_not_a_fault():
    row = {"session": "nse", "open": True, "status": "stale", "age": 5, "have": 0, "expected": 15}
    health = {"candles": {"ok": True, "rows": []}, "scheduler": {"ok": True, "rows": []}, "feeds": {"ok": True, "rows": []},
              "futures_quotes": {"ok": True, "rows": [row], "missing": [], "last_error": None}}
    w, io, _ = _quotes_guard(health, {})
    t0 = datetime(2026, 11, 27, 9, 58, tzinfo=UTC)
    w.tick(t0)
    row.update(open=False, status="closed")
    w.tick(t0 + timedelta(minutes=2))
    assert io.messages[1].startswith("⚪") and "the session is over" in io.messages[1] and "FIXED" not in io.messages[1]



def test_futures_quotes_on_a_backup_source_are_reported_and_fixed_when_smartapi_is_back():
    """27 Nov 2026 (owner): if SmartAPI fails the quote poll uses the backup; the guard says who carried what."""
    row = {"session": "nse", "open": True, "status": "ok", "age": 0, "have": 15, "expected": 15,
           "served_by": {"fyers": 3, "kotak": 12}, "backup": 15, "backup_no_oi": 3}
    health = {"candles": {"ok": True, "rows": []}, "scheduler": {"ok": True, "rows": []}, "feeds": {"ok": True, "rows": []},
              "futures_quotes": {"ok": True, "rows": [row], "missing": [],
                                 "last_error": {"at": "2026-11-27T05:00:00Z", "error": "HTTP 403"}}}
    w, io, ran = _quotes_guard(health, {})
    t0 = datetime(2026, 11, 27, 5, 1, tzinfo=UTC)
    w.tick(t0)
    text = io.messages[1]
    assert text.startswith("🔴 Futures quotes on backup — NSE / BSE")
    assert "15 of 15 contracts from a backup source · newest minute: fyers 3, kotak 12" in text
    assert "3 without open interest" in text and "SmartAPI said: HTTP 403" in text and "no minute lost" in text
    assert ran == []   # quotes are flowing: no poll forced
    row.update(served_by={"smartapi": 15}, backup=0, backup_no_oi=0)
    health["futures_quotes"]["last_error"] = None
    w.tick(t0 + timedelta(minutes=2))
    assert "FIXED" in io.messages[1] and "SmartAPI carries every contract again" in io.messages[1] and io.posts == 1


def _roll_health(futures):
    ok = {"ok": True, "rows": []}
    return {"candles": ok, "scheduler": ok, "feeds": ok, "futures_quotes": {**ok, "missing": [], "last_error": None},
            "contracts": {"ok": True, "registrar": {"missed": False}, "futures": futures, "options": []}}


ROLL_JOB = ["market:seed-futures-identity", "--no-policies"]
MARCH = {"market": "NSE NIFTY", "expiry": "2027-03-30", "why": "not registered"}


def test_a_routine_contract_roll_is_fixed_without_a_message():
    """30 Dec 2026: the day after each expiry the next contract appears in the broker's list before the 08:57 job."""
    health = _roll_health([MARCH])
    w, io, ran = _quotes_guard(health, {ROLL_JOB[0]: "instruments 4 mappings 4"})
    t0 = datetime(2026, 12, 30, 3, 0, tzinfo=UTC)
    w.tick(t0)
    assert ran.count(ROLL_JOB) == 1 and not io.messages
    health["contracts"]["futures"] = []
    w.tick(t0 + timedelta(minutes=2))
    w.tick(t0 + timedelta(minutes=4))
    assert ran.count(ROLL_JOB) == 1 and not io.messages
    assert w.board.playbook.data["roll:roll"]["fixed_by"] == {"ran the contract job": 1}   # still counted, once


def test_a_contract_still_missing_after_the_silent_run_is_reported():
    health = _roll_health([MARCH])
    w, io, ran = _quotes_guard(health, {ROLL_JOB[0]: "instruments 0 skipped 1"})
    t0 = datetime(2026, 12, 30, 3, 0, tzinfo=UTC)
    w.tick(t0)
    assert not io.messages
    w.tick(t0 + timedelta(minutes=2))
    text = io.messages[1]
    assert text.startswith("🔴 Futures contracts not ready for collection") and "NSE NIFTY 2027-03-30 (not registered)" in text
    assert "Since 08:30 IST" in text and "08:30 ran the contract job" in text and ran.count(ROLL_JOB) == 1
    w.tick(t0 + timedelta(minutes=30))
    assert ran.count(ROLL_JOB) == 2 and io.posts == 1   # tried again every 30 min, same message
    health["contracts"]["futures"] = []
    w.tick(t0 + timedelta(minutes=32))
    assert "FIXED" in io.messages[1]


def test_a_failed_contract_job_is_reported_at_once():
    w, io, ran = _quotes_guard(_roll_health([MARCH]), {})
    w.run_text = lambda args: (ran.append(args), (False, "SQLSTATE deadlock"))[1]
    w.tick(datetime(2026, 12, 30, 3, 0, tzinfo=UTC))
    assert "ran the contract job → FAILED SQLSTATE deadlock" in io.messages[1] and ran.count(ROLL_JOB) == 1


def test_the_contract_roll_is_watched_and_the_guard_runs_the_contract_job_itself():
    """27 Nov 2026 (owner): contracts roll by themselves from the control panel; the Feed Guard watches that job."""
    c = {"ok": True, "registrar": {"missed": True, "last_run": "2026-11-26T03:35:00Z"},
         "futures": [{"market": "MCX GOLD", "expiry": "2027-04-05", "why": "not registered"}],
         "options": [{"underlying": "NIFTY", "session": "nifty", "have": 2, "expected": 3}]}
    health = {"candles": {"ok": True, "rows": []}, "scheduler": {"ok": True, "rows": []}, "feeds": {"ok": True, "rows": []},
              "futures_quotes": {"ok": True, "rows": [], "missing": [], "last_error": None}, "contracts": c}
    w, io, ran = _quotes_guard(health, {"market:seed-futures-identity": "instruments 1 mappings 3"})
    t0 = datetime(2026, 11, 27, 3, 45, tzinfo=UTC)
    w.tick(t0)
    texts = "\n".join(io.messages.values())
    assert "Contract job did not run today" in texts and "MCX GOLD 2027-04-05 (not registered)" in texts
    assert "ran the contract job → ✔ instruments 1 mappings 3" in texts
    assert "Option expiries short — NIFTY" in texts and "2 of 3 expiries" in texts
    assert ran.count(["market:seed-futures-identity", "--no-policies"]) == 1   # one run serves both incidents
    c.update(registrar={"missed": False}, futures=[], options=[])
    w.tick(t0 + timedelta(minutes=2))
    fixed = [m for m in io.messages.values() if "FIXED" in m]
    assert len(fixed) == 3



def test_readiness_reports_nse_calendar_corrections_and_stops_on_an_unknown_session():
    """doc 103 (owner 4 Dec 2026): the Feed Guard owns the NSE calendar's health."""
    r, io, calls, _ = readiness(SyncDB(True), {}, history={"written": ["2026-11-25 trading (corrected: was a holiday from "
                                                                         "fyers-market-status, but bars exist)"], "unknown": []})
    r.tick(PRE)
    assert "NSE calendar corrected from the evidence: 2026-11-25 trading (corrected" in io.messages[1]
    assert io.messages[1].startswith("✅ Ready for the open")
    r2, io2, _, _ = readiness(SyncDB(True), {}, history={"written": [], "unknown": ["2027-03-06"]})
    r2.tick(PRE)
    text = io2.messages[1]
    assert "NSE traded on 2027-03-06 (bars stored) but the calendar has no such session" in text
    assert not text.startswith("✅")


def test_stale_contracts_counts_old_rows_of_re_issued_contracts():
    old, new = datetime(2026, 6, 7, 13, 14), datetime(2026, 12, 7, 3, 22)
    rows = [(84000, "CE", old, 1), (84000, "CE", new, 1), (84000, "PE", new, 1), (84100, "CE", new, 1), (84100, "CE", old, 0)]
    assert chains.stale_count(rows) == {"rows": 5, "contracts": 3, "stale": 2, "stale_active": 1}


def test_a_partial_chain_from_old_contracts_is_fixed_by_the_guard_itself():
    """Owner 7 Dec 2026: "the Feed Guard must fix it if that happens — that's why the bot" (SENSEX 31 Dec partial all
    morning because Kotak's list kept 18 June-load rows of re-issued contracts)."""
    db = FakeDB()
    m0 = OPEN_NSE + timedelta(minutes=30)
    healthy(db, m0 - timedelta(minutes=10), 10)

    def minute(k, partial):
        m = m0 + timedelta(minutes=k)
        db.add("BANKNIFTY", m)
        db.add("GOLD", m)
        db.rows.append(("NIFTY", m.replace(tzinfo=None), "2026-11-25", "ok", "kotak"))
        db.rows.append(("NIFTY", m.replace(tzinfo=None), "2026-12-31", "partial" if partial else "ok", "kotak"))
    resyncs, diag = [], []

    def resync(provider, segment, logs):
        resyncs.append((provider, segment))
        f = __import__("pathlib").Path("/tmp") / "fg_test_resync.out"
        f.write_text("Imported 91234 Kotak instruments.\n  Retired 18 nse_fo instruments no longer in Kotak's file\n", encoding="utf-8")
        return Proc(), f

    def diagnose(conn, provider, segment, name, expiry):
        diag.append((provider, segment, name, expiry))
        return {"rows": 60, "contracts": 42, "stale": 18, "stale_active": 18}
    for k in range(9):
        minute(k, True)
    g, alerts, _ = guard(db, resync=resync, diagnose=diagnose)
    g.tick(m0)
    for s in range(10, 9 * 60, 10):
        g.tick(m0 + timedelta(seconds=s))
    assert resyncs == [("kotak", "nse_fo")] and diag == [("kotak", "nse_fo", "NIFTY", "2026-12-31")]
    text = g.io.messages[1]
    assert text.startswith("🔴 NIFTY 31 Dec partial: 18 old contracts (option chain)"), text
    assert "NIFTY — run nse" in text and "BANKNIFTY" not in text.split("\n")[1]   # only the short underlying, not the run
    assert "resyncing the Kotak Neo instrument list (nse_fo)" in text and "✔ 18 old contracts retired" in text
    for k in range(9, 15):
        minute(k, False)
    for s in range(9 * 60, 15 * 60, 10):
        g.tick(m0 + timedelta(seconds=s))
    text = g.io.messages[1]
    assert text.startswith("✅") and "Status: FIXED at" in text and g.io.posts == 1
    assert "nothing lost" in text and "min partial" in text and "data kept" in text  # partial minutes are captured data
    rec = g.board.playbook.data.get("chains:stale_contracts") or {}
    assert (rec.get("last") or {}).get("fixed_by", "").startswith("guard: instrument list resync (nse_fo)"), rec
