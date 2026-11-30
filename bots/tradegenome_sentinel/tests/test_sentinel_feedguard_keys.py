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
