"""/price, /trades and /price gold on Telegram (status/now.py): light, read-only, facts only."""
from __future__ import annotations

import re

from bots.tradegenome_sentinel.status import now

MIN = 60_000
T = 1_794_045_000_000  # a Saturday afternoon
NO_ADVICE = re.compile(r"\b(should|hold|close it|tighten|widen|skip|avoid|reduce|exit now|buy now|sell now)\b", re.I)


def _mk(price, open_=None, age=0):
    return {"t": T - MIN - age, "price": price, "age_ms": age, "open": open_ if open_ is not None else price,
            "high": price + 5, "low": price - 5, "minutes": {T - MIN: (price, price + 1, price - 1, price, 1.0)}}


VIEWS = {"B-XAU_USDT": {"lots": [{"key": "k", "name": "A", "side": "short", "qty": "0.4", "entry": "4054.84",
                                  "sl": {"level": "4066.32"}, "tp": None, "manual": None}], "position_tpsl": [None, "4041.88"]},
         "B-NATGAS_USDT": {"lots": [{"key": "n", "name": "A", "side": "short", "qty": "100", "entry": "3.012",
                                     "sl": None, "tp": None, "manual": None}], "position_tpsl": ["3.067", None]}}
MK = {"xau": _mk(4057.84, 4054.64), "xag": _mk(52.31), "natgas": _mk(3.051), "cl": _mk(90.92, age=10 * MIN)}


def test_price_shows_four_markets_your_trades_and_distances():
    out = now.text("/price", T, VIEWS, None, [], MK)
    assert "GOLD    4057.84 (+3.20 today)" in out and "NATGAS  3.051" in out
    assert "CRUDE   90.92 (+0.00 today) · ⚠ 10 min old" in out
    assert "GOLD SHORT 0.4 @ 4054.84 · now 4057.84 · 🔴 -3.00 pts (-1.20 USDT before fees)" in out
    assert "SL 4066.32: 8.48 away · target 4041.88: 15.96 away · -0.26R of 1.13R" in out
    assert "NATGAS SHORT 100 @ 3.012" in out and "SL 3.067: 0.016 away · no target set" in out
    assert not NO_ADVICE.search(out) and len(out.encode()) < 1500


def test_one_market_in_detail_and_trades_only():
    one = now.text("/price gold", T, VIEWS, None, [], MK)
    assert "today (from 05:30 IST): high 4062.84 · low 4052.84" in one and "NATGAS  3.051" not in one
    tr = now.text("/trades", T, VIEWS, None, [], MK)
    assert "SILVER  52.31" not in tr and "GOLD SHORT 0.4" in tr


def test_missing_sl_and_stale_lots_are_said_plainly():
    v = {"B-XAU_USDT": {"lots": [{"key": "k", "side": "long", "qty": "0.4", "entry": "4050", "sl": None, "tp": None, "manual": None}]}}
    out = now.text("/trades", T, v, None, [], MK)
    assert "⚠ NO SL found" in out
    assert "⚠ lots last updated" in now.text("/trades", T, {}, "lots last updated 300 s ago: is the account-sync job running?", [], MK)


def test_rule_trades_waiting_and_trailing():
    rules = [{"market": "xau", "rule": "emabuy", "side": "long", "entry": 4040.0, "sl": 4045.0, "tp": None,
              "status": "open", "trail": True, "armed": True},
             {"market": "natgas", "rule": "ngfvg", "side": "short", "entry": 3.06, "sl": 3.09, "tp": 3.03,
              "status": "waiting", "trail": False, "armed": False}]
    out = now.text("/price", T, {}, None, rules, MK)
    assert "EMA buy 15M · GOLD LONG @ 4040.00 · now 4057.84 · 🟢 +17.84 pts" in out
    assert "trailing (no fixed target), SL at or above entry" in out
    assert "FVG after CHoCH · NATGAS SHORT @ 3.060 · limit waiting · now 3.051 (0.009 away)" in out


def test_refresh_button_fits_telegram_limit():
    kb = now.keyboard("/price gold")
    data = kb["inline_keyboard"][0][0]["callback_data"]
    assert data == "now|/price gold" and len(data.encode()) <= 64


def test_listener_answers_and_refresh_edits_the_same_message(tmp_path, monkeypatch):
    from bots.tradegenome_sentinel.decisions.__main__ import Listener
    calls = []
    me = Listener("t", "42", lambda tok, method, params: calls.append((method, params)) or {"ok": True}, tmp_path / "d", tmp_path / "a")
    monkeypatch.setattr(now, "text", lambda q, t, *a, **k: f"STATUS {q}")
    me.message({"chat": {"id": "42"}, "message_id": 1, "text": "/price gold"})
    me.handle({"callback_query": {"id": "c", "data": "now|/price gold", "message": {"chat": {"id": "42"}, "message_id": 9}}})
    assert calls[0][0] == "sendMessage" and calls[0][1]["text"] == "STATUS /price gold"
    assert calls[1][0] == "editMessageText" and calls[1][1]["message_id"] == "9" and calls[1][1]["text"] == "STATUS /price gold"
    assert calls[2][0] == "answerCallbackQuery"


def test_price_adds_bitcoin_and_ether_from_coindcx_public_candles(monkeypatch):
    from bots.tradegenome_sentinel.live import feed
    asked = []

    def get(start, end, pair):
        asked.append(pair)
        day0 = T - T % 86_400_000
        return feed.Fetch(200, {"data": [{"time": day0, "open": 70000, "high": 70100, "low": 69900, "close": 70050},
                                         {"time": T - MIN, "open": 70050, "high": 72000, "low": 70000, "close": 71500.5}]})
    monkeypatch.setattr(feed, "http_get", get)
    monkeypatch.setattr(now.candles, "minutes", lambda m, a, b: {})  # nothing recorded: /price fetches itself
    out = now.text("/price", T, VIEWS, None, [], {**MK, "btc": now.market_now("btc", T)})
    assert "BTC     71500.5 (+1500.5 today)" in out and "ETH     " in out
    assert "\n\nBTC" in out  # a blank line between the four markets and the crypto pair
    one = now.text("/price bitcoin", T, VIEWS, None, [])
    assert "BTC     71500.5" in one and "high 72000.0 · low 69900.0" in one and "GOLD" not in one.split("📍")[0]
    assert set(asked) == {"B-BTC_USDT"}  # markets passed in are not fetched again
    assert "BTC" not in now.text("/trades", T, VIEWS, None, [], MK)
