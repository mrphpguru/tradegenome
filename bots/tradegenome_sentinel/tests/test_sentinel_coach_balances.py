"""Wallet balances for the decision coach (82_DECISION_COACH_C1_PLAN.md §8.1): parsing CoinDCX's wallet rows, a read
once a minute from the account sync loop, a failed read keeping the last good figures with the error, the stale flag,
and the client still refusing anything outside its read-only list."""
import json

import pytest

from bots.tradegenome_sentinel.account import balances, client

ROWS = [{"currency_short_name": "INR", "balance": "50000.5", "locked_balance": "1200", "cross_order_margin": "0",
         "cross_user_margin": "300", "id": "a"},
        {"currency_short_name": "USDT", "balance": "600", "locked_balance": "0", "cross_order_margin": "0",
         "cross_user_margin": "0", "id": "b"}]


def test_rows_become_wallets_with_available():
    w = balances.rows_to_wallets(ROWS)
    assert w["INR"] == {"balance": "50000.5", "locked": "1200", "cross_order_margin": "0", "cross_user_margin": "300",
                        "available": "48500.5"}
    assert w["USDT"]["available"] == "600"


def test_read_once_a_minute_and_a_failure_keeps_the_last_good_figures(tmp_path):
    path, st, calls, logs = tmp_path / "w.json", {}, [], []

    def ok():
        calls.append(1)
        return ROWS
    balances.refresh(st, read=ok, path=path, now=1000.0, log=logs.append)
    balances.refresh(st, read=ok, path=path, now=1030.0, log=logs.append)  # within the minute: no read
    assert len(calls) == 1
    good = balances.load(path, now=1030.0)
    assert good["wallets"]["INR"]["balance"] == "50000.5" and not good["stale"] and good["error"] is None

    def bad():
        raise client.AccountError("CoinDCX not reachable for /wallets: URLError")
    balances.refresh(st, read=bad, path=path, now=1070.0, log=lambda *a: logs.append(a))
    after = balances.load(path, now=1070.0)
    assert after["wallets"] == good["wallets"] and after["read_at"] == 1000.0  # last good kept, with its time
    assert "not reachable" in after["error"] and after["error_at"] == 1070.0 and len(logs) == 1
    assert balances.load(path, now=1000.0 + balances.STALE_SECONDS + 1)["stale"]


def test_nothing_read_yet_is_stale_and_empty(tmp_path):
    b = balances.load(tmp_path / "none.json", now=5.0)
    assert b["wallets"] == {} and b["stale"] and b["read_at"] is None


def test_the_client_reads_wallets_as_get_and_still_refuses_any_other_path():
    seen = {}

    class R:
        def __enter__(self):
            return self

        def __exit__(self, *a):
            return False

        def read(self):
            return json.dumps(ROWS).encode()

    def opener(req, timeout):
        seen.update(method=req.get_method(), url=req.full_url)
        return R()
    assert client.wallets(opener=opener, creds=("k", "s"))[0]["currency_short_name"] == "INR"
    assert seen == {"method": "GET", "url": "https://api.coindcx.com/exchange/v1/derivatives/futures/wallets"}
    for path in ("/exchange/v1/derivatives/futures/orders/create", "/exchange/v1/derivatives/futures/orders/cancel",
                 "/exchange/v1/derivatives/futures/wallets/transfer"):
        with pytest.raises(client.AccountError, match="refused"):
            client.call(path, {}, creds=("k", "s"))
