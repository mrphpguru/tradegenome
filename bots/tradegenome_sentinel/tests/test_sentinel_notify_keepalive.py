"""notify.KeepAlive: one kept-open Telegram connection for the decisions listener (PIN keys, 7 Dec 2026)."""
import json
import urllib.error

import pytest

from bots.tradegenome_sentinel.alerts import notify


class Resp:
    def __init__(self, status=200, body=b'{"ok": true}', conn_hdr=""):
        self.status, self.body, self.conn_hdr = status, body, conn_hdr

    def read(self):
        return self.body

    def getheader(self, name, default=""):
        return self.conn_hdr or default


class Conn:
    def __init__(self, log, fail_first=False):
        self.log, self.fail, self.closed = log, fail_first, False

    def request(self, method, path, body=None, headers=None):
        self.log.append(path)
        if self.fail:
            self.fail = False
            raise ConnectionResetError("reset")

    def getresponse(self):
        return Resp()

    def close(self):
        self.closed = True


def test_one_connection_serves_many_calls():
    made, paths = [], []
    t = notify.KeepAlive(connect=lambda: made.append(Conn(paths)) or made[-1], clock=lambda: 0.0)
    for _ in range(5):
        assert t("TOK", "answerCallbackQuery", {"callback_query_id": "1"}) == {"ok": True}
    assert len(made) == 1 and paths == ["/botTOK/answerCallbackQuery"] * 5


def test_a_dropped_kept_connection_is_retried_once_for_safe_calls_only():
    made, paths = [], []
    t = notify.KeepAlive(connect=lambda: made.append(Conn(paths)) or made[-1], clock=lambda: 0.0)
    t("TOK", "getUpdates", {})
    made[0].fail = True
    assert t("TOK", "answerCallbackQuery", {}) == {"ok": True} and len(made) == 2
    made[1].fail = True
    with pytest.raises(urllib.error.URLError):  # a message is never sent twice
        t("TOK", "sendMessage", {"text": "x"})


def test_an_idle_connection_is_replaced_and_errors_match_api():
    now = [0.0]
    made = []

    class Bad(Conn):
        def getresponse(self):
            return Resp(400, json.dumps({"ok": False, "description": "query is too old"}).encode())
    t = notify.KeepAlive(connect=lambda: made.append(Conn([])) or made[-1], clock=lambda: now[0])
    t("TOK", "getMe", {})
    now[0] = 100.0
    t("TOK", "getMe", {})
    assert len(made) == 2 and made[0].closed
    t2 = notify.KeepAlive(connect=lambda: Bad([]), clock=lambda: 0.0)
    with pytest.raises(urllib.error.HTTPError) as e:
        t2("TOK", "answerCallbackQuery", {})
    assert e.value.code == 400 and "too old" in str(e.value.msg) and "TOK" not in str(e.value)
