"""Feed Guard: CoinDCX keys and the account view (owner 30 Nov 2026: "alert me on interval till fixed")."""
from datetime import datetime, timedelta, timezone

from bots.tradegenome_sentinel.feedguard.incident import Board
from bots.tradegenome_sentinel.feedguard.keys import KeyWatch

T0 = datetime(2026, 11, 30, 10, 0, tzinfo=timezone.utc)


class Phone:
    def __init__(self):
        self.posts, self.edits, self.reminders = [], [], []

    def board(self):
        return Board(lambda text, bot: self.posts.append(text) or ("sent", len(self.posts)),
                     lambda mid, text, bot: self.edits.append(text))

    def remind(self, inc, text):
        self.reminders.append((inc.msg_id, text))


def watch(phone, state, lots=30.0, restarts=None):
    def read(which):
        if state[which] != "ok":
            raise RuntimeError(state[which])
    return KeyWatch(phone.board(), read=read, ip=lambda: "49.37.3.187", lots_age=lambda: lots,
                    restart=lambda unit: (restarts.append(unit) if restarts is not None else None) or (True, "done"),
                    remind=phone.remind)


def test_refused_keys_alert_with_the_ip_remind_every_30_min_and_fix():
    phone = Phone()
    bad = 'CoinDCX refused /exchange/v1/derivatives/futures/wallets: HTTP 401 {"message":"Invalid credentials"}'
    state = {"read": bad, "trade": bad}
    w = watch(phone, state)
    w.tick(T0)
    assert phone.posts == [], "one refusal can be a blip"
    w.tick(T0 + timedelta(seconds=60))
    assert len(phone.posts) == 1 and "CoinDCX refuses Sentinel's keys" in phone.posts[0]
    assert "49.37.3.187" in phone.posts[0] and "allowed IP" in phone.posts[0] and "Both keys" in phone.posts[0]
    w.tick(T0 + timedelta(minutes=20))
    assert phone.reminders == []
    w.tick(T0 + timedelta(minutes=31, seconds=1))
    assert len(phone.reminders) == 1 and phone.reminders[0][0] == 1 and "Still not fixed" in phone.reminders[0][1]
    w.tick(T0 + timedelta(minutes=45))
    assert len(phone.reminders) == 1, "not before another 30 min"
    w.tick(T0 + timedelta(minutes=62))
    assert len(phone.reminders) == 2
    state.update(read="ok", trade="ok")
    w.tick(T0 + timedelta(minutes=63))
    assert "FIXED" in phone.edits[-1] and w.board.get("coindcx:keys") is None
    w.tick(T0 + timedelta(minutes=100))
    assert len(phone.reminders) == 2, "no reminder once fixed"


def test_one_key_refused_names_that_key():
    phone = Phone()
    w = watch(phone, {"read": "ok", "trade": "HTTP 401 Invalid credentials"})
    w.tick(T0)
    w.tick(T0 + timedelta(seconds=61))
    assert "Trade key" in phone.posts[0] and "Read key" not in phone.posts[0]


def test_unreachable_waits_5_min_and_an_old_account_view_restarts_the_account_job():
    phone, restarts = Phone(), []
    state = {"read": "CoinDCX not reachable: TimeoutError", "trade": "ok"}
    w = watch(phone, state, restarts=restarts)
    for s in range(0, 300, 60):
        w.tick(T0 + timedelta(seconds=s))
    assert phone.posts == []
    w.tick(T0 + timedelta(minutes=5))
    assert "not reachable" in phone.posts[0]
    phone2, restarts2 = Phone(), []
    w2 = watch(phone2, {"read": "ok", "trade": "ok"}, lots=3600.0, restarts=restarts2)
    w2.tick(T0)
    assert "positions is old" in phone2.posts[0] and restarts2 == ["sentinel@account"]
    w2.tick(T0 + timedelta(minutes=5))
    assert restarts2 == ["sentinel@account"], "again only after 10 min"


# ---- 3 Dec 2026: CoinDCX answered HTTP 500 on futures/trades for 36 min; the guard restarted our job 3 times for nothing

ERR500 = 'AccountError: CoinDCX refused /exchange/v1/derivatives/futures/trades: HTTP 500 {"message":"Something went wrong. We are on it"}'


def test_coindcx_failing_is_named_as_their_side_and_nothing_is_restarted():
    phone, restarts = Phone(), []
    clock = {"t": T0}
    w = KeyWatch(phone.board(), read=lambda which: None, ip=lambda: None, lots_age=lambda: 3600.0,
                 restart=lambda unit: restarts.append(unit) or (True, "done"), remind=phone.remind,
                 account=lambda: {"last_error": {"error": ERR500, "utc": clock["t"].isoformat()}})
    for m in range(0, 31):
        clock["t"] = T0 + timedelta(minutes=m)
        w.tick(clock["t"])
    assert restarts == []
    text = (phone.edits or phone.posts)[-1]
    assert "CoinDCX's own server is failing" in text and "HTTP 500" in text and "restart the account job" not in text
    assert phone.reminders and "their side" in phone.reminders[0][1]


def test_one_market_failing_while_the_view_is_written_is_reported_with_its_last_good_view():
    phone, restarts = Phone(), []
    since_ms = int(T0.timestamp() * 1000)
    w = KeyWatch(phone.board(), read=lambda which: None, ip=lambda: None, lots_age=lambda: 15.0,
                 restart=lambda unit: restarts.append(unit) or (True, "done"), remind=phone.remind,
                 account=lambda: {"failing": {"natgas": {"error": "CoinDCX refused /x: HTTP 500 boom", "since_ms": since_ms}}})
    w.tick(T0 + timedelta(minutes=5))
    assert phone.posts == []   # a blip under 10 min is no message
    w.tick(T0 + timedelta(minutes=11))
    assert restarts == [] and "natgas: last good view 11 min old" in phone.posts[0] and "CoinDCX's own server" in phone.posts[0]


def test_a_job_that_stopped_writing_with_no_error_is_still_restarted():
    phone, restarts = Phone(), []
    w = KeyWatch(phone.board(), read=lambda which: None, ip=lambda: None, lots_age=lambda: 3600.0,
                 restart=lambda unit: restarts.append(unit) or (True, "done"), remind=phone.remind,
                 account=lambda: {"last_error": {"error": ERR500, "utc": (T0 - timedelta(hours=2)).isoformat()}})
    w.tick(T0)
    assert restarts == ["sentinel@account"]


def test_a_transient_coindcx_failure_is_retried_but_a_refused_key_is_not():
    import io as _io
    import urllib.error
    from bots.tradegenome_sentinel.account import client
    old = client.RETRY_PAUSES
    client.RETRY_PAUSES = (0, 0)
    try:
        calls = []

        def opener(code):
            def f(req, timeout=20):
                calls.append(code)
                if len(calls) < 3 or code != 500:
                    raise urllib.error.HTTPError(req.full_url, code, "x", req.headers, _io.BytesIO(b'{"message":"m"}'))

                class R:
                    def __enter__(self): return self
                    def __exit__(self, *a): return False
                    def read(self): return b"[]"
                return R()
            return f
        assert client.call("/exchange/v1/derivatives/futures/trades", {}, opener=opener(500), creds=("k", "s")) == []
        assert calls == [500, 500, 500]
        calls.clear()
        try:
            client.call("/exchange/v1/derivatives/futures/trades", {}, opener=opener(401), creds=("k", "s"))
        except client.AccountError:
            pass
        assert calls == [401]
    finally:
        client.RETRY_PAUSES = old
