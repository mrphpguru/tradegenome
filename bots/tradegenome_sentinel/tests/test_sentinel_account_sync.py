"""CoinDCX fills → journal trades grouping (36_COINDCX_ACCOUNT_SYNC.md P2): pieces merged per order, flat → flat, a
flipping order split with its fee, unsettled orders wait, the last flat moment. No network."""
from datetime import UTC, datetime
from decimal import Decimal

from bots.tradegenome_sentinel.account import sync

P = "B-XAU_USDT"
T = 1_792_600_000_000


def row(fid, order, side, qty, price, fee, ts, pair=P):
    return {"fill_id": fid, "order_id": order, "pair": pair, "side": side, "quantity": qty, "price": price,
            "fee_amount": fee, "timestamp": ts}


def test_pieces_merge_per_order_and_repeats_are_dropped():
    rows = [row("a", "o1", "sell", 0.103, 4140.09, 0.05031865386, T), row("b", "o1", "sell", 0.197, 4140.09, 0.09624053214, T),
            row("b", "o1", "sell", 0.197, 4140.09, 0.09624053214, T), row("c", "o9", "buy", 1, 1, 0, T, pair="B-NATGAS_USDT")]
    [o] = sync.merge(rows, P)
    assert (o.qty, o.price, o.fee) == (Decimal("0.300"), Decimal("4140.09"), Decimal("0.14655918600"))


def test_flat_to_flat_trades_with_scale_in_and_partial_exit():
    rows = [row("1", "e", "sell", 0.3, 4140.09, 0.1, T), row("2", "s", "sell", 0.3, 4143.01, 0.1, T + 1000),
            row("3", "p", "buy", 0.2, 4138, 0.05, T + 2000), row("4", "x", "buy", 0.4, 4136.12, 0.2, T + 3000),
            row("5", "n", "buy", 0.4, 4120, 0.2, T + 9000)]
    trades, pos, flat_ms, waiting = sync.group(sync.merge(rows, P), P, set(), T + 60_000)
    assert [t.direction for t in trades] == ["short", "long"] and trades[0].closed and not trades[1].closed
    assert trades[0].key == "dcx:B-XAU_USDT:e" and [f["kind"] for f in trades[0].fills] == ["entry", "scale_in", "partial_exit", "exit"]
    assert trades[0].fills[0]["executed_at"] == "2026-10-21T16:26:40.000Z"
    assert (pos, flat_ms, waiting) == (Decimal("0.4"), T + 3000, None)


def test_a_flipping_order_is_split_with_its_fee_and_is_not_a_flat_moment():
    rows = [row("1", "l", "buy", 0.3, 4100, 0.1, T), row("2", "f", "sell", 0.6, 4110, 0.3, T + 1000)]
    trades, pos, flat_ms, _ = sync.group(sync.merge(rows, P), P, set(), T + 60_000)
    assert [(t.direction, [(f["kind"], f["quantity"], f["fee"]) for f in t.fills]) for t in trades] == [
        ("long", [("entry", "0.3", "0.1"), ("exit", "0.3", "0.15")]), ("short", [("entry", "0.3", "0.15")])]
    assert trades[1].key == "dcx:B-XAU_USDT:f" and pos == Decimal("-0.3") and flat_ms is None


def test_an_order_still_open_or_too_fresh_waits_and_so_does_everything_after_it():
    rows = [row("1", "a", "buy", 0.3, 4100, 0.1, T), row("2", "b", "sell", 0.3, 4110, 0.1, T + 1000),
            row("3", "c", "buy", 0.3, 4120, 0.1, T + 2000)]
    trades, _, flat_ms, waiting = sync.group(sync.merge(rows, P), P, {"b"}, T + 60_000)
    assert waiting.order_id == "b" and len(trades) == 1 and not trades[0].closed and flat_ms is None
    trades, _, _, waiting = sync.group(sync.merge(rows, P), P, set(), T + 2000 + sync.SETTLE_MS - 1)
    assert waiting.order_id == "c" and trades[0].closed


def test_live_position_tpsl_and_date_chunks_overlap():
    pos = [{"pair": "B-NATGAS_USDT", "active_pos": -100.0, "stop_loss_trigger": 3.083, "take_profit_trigger": 3.029},
           {"pair": P, "active_pos": 0.0}]
    assert sync.live_position(pos, "B-NATGAS_USDT") == Decimal("-100") and sync.live_position(pos, P) == 0
    assert sync.tpsl(pos, "B-NATGAS_USDT") == ("3.083", "3.029") and sync.tpsl(pos, P) == (None, None)
    ch = sync.date_chunks(datetime(2026, 4, 1, tzinfo=UTC), datetime(2026, 4, 20, tzinfo=UTC))
    assert ch == [("2026-04-01", "2026-04-08"), ("2026-04-08", "2026-04-15"), ("2026-04-15", "2026-04-20")]
    # a 7-day step landing on the last day, earlier in that day: no chunk may start there (CoinDCX: "From Date not in range")
    ch = sync.date_chunks(datetime(2026, 10, 27, 8, 25, tzinfo=UTC), datetime(2026, 11, 3, 15, 55, tzinfo=UTC))
    assert ch == [("2026-10-27", "2026-11-03")]


def test_a_market_without_a_journal_strategy_does_not_stop_the_other_markets(monkeypatch, tmp_path):
    from types import SimpleNamespace as NS

    from bots.tradegenome_sentinel.account import __main__ as am
    from bots.tradegenome_sentinel.account import client as cl
    from bots.tradegenome_sentinel.account import lots as lo
    from bots.tradegenome_sentinel.viewer import journal as jn

    posted = []

    def ticket(method, path, body=None):
        if method == "GET":
            return 200, {"strategies": [{"name": "CoinDCX Gold — Discretionary", "version_id": 15}]}
        posted.append(body["symbol"])
        return 200, {"trade": {"id": 1, "added": 0, "status": "closed"}}

    monkeypatch.setattr(jn, "ticket", ticket)
    monkeypatch.setattr(am, "PAIRS", {"xau": "B-XAU_USDT", "xag": "B-XAG_USDT"})
    monkeypatch.setattr(am, "STRATEGY_NAMES", {"xau": "CoinDCX Gold", "xag": "CoinDCX Silver"})
    monkeypatch.setattr(am, "LOTS_VIEW", tmp_path / "lots.json")
    monkeypatch.setattr(am, "LOT_LEVELS", tmp_path / "levels.json")
    monkeypatch.setattr(cl, "positions", lambda pairs: [])
    monkeypatch.setattr(cl, "orders", lambda: [])
    monkeypatch.setattr(cl, "trades", lambda pair, a, b: [])
    monkeypatch.setattr(lo, "link", lambda *a, **k: {})
    monkeypatch.setattr(lo, "view", lambda *a, **k: {"lots": []})
    trade = NS(key="k", fills=[], closed=True, split=False, direction="long")
    monkeypatch.setattr(lo, "build", lambda *a, **k: ([trade], 0, None, None))
    assert set(am._strategies()) == {"xau"}
    lines, state = [], {}
    assert am.sync_once(state, False, lines.append) is False
    assert posted == ["XAUUSDT"]  # gold still written, silver is not
    assert sum("no active journal strategy named 'CoinDCX Silver" in x for x in lines) == 1
    am.sync_once(state, False, lines.append)
    assert sum("no active journal strategy" in x for x in lines) == 1  # logged once, not every 15 s


def test_coindcx_failing_for_one_market_keeps_its_last_view_and_the_others_carry_on(monkeypatch, tmp_path):
    """3 Dec 2026: HTTP 500 on futures/trades stopped the whole pass for 36 min; nothing was written for any market."""
    import json
    from types import SimpleNamespace as NS

    from bots.tradegenome_sentinel.account import __main__ as am
    from bots.tradegenome_sentinel.account import client as cl
    from bots.tradegenome_sentinel.account import lots as lo
    from bots.tradegenome_sentinel.viewer import journal as jn

    monkeypatch.setattr(jn, "ticket", lambda method, path, body=None: (200, {"strategies": [
        {"name": "CoinDCX Gold — Discretionary", "version_id": 15}, {"name": "CoinDCX Silver — Discretionary", "version_id": 16}]})
        if method == "GET" else (200, {"trade": {"id": 1, "added": 0, "status": "closed"}}))
    monkeypatch.setattr(am, "PAIRS", {"xau": "B-XAU_USDT", "xag": "B-XAG_USDT"})
    monkeypatch.setattr(am, "STRATEGY_NAMES", {"xau": "CoinDCX Gold", "xag": "CoinDCX Silver"})
    monkeypatch.setattr(am, "LOTS_VIEW", tmp_path / "lots.json")
    monkeypatch.setattr(am, "LOT_LEVELS", tmp_path / "levels.json")
    monkeypatch.setattr(cl, "positions", lambda pairs: [])
    monkeypatch.setattr(cl, "orders", lambda: [])
    down = {"xag": False}

    def trades(pair, a, b):
        if pair == "B-XAG_USDT" and down["xag"]:
            raise cl.AccountError('CoinDCX refused /exchange/v1/derivatives/futures/trades: HTTP 500 {"message":"We are on it"}')
        return []
    monkeypatch.setattr(cl, "trades", trades)
    monkeypatch.setattr(lo, "link", lambda *a, **k: {})
    monkeypatch.setattr(lo, "view", lambda *a, **k: {"lots": [{"key": "L1"}]})
    monkeypatch.setattr(lo, "build", lambda *a, **k: ([NS(key="k", fills=[], closed=True, split=False, direction="long")], 0, None, None))
    lines, state = [], {}
    am.sync_once(state, False, lines.append)
    down["xag"] = True
    assert am.sync_once(state, False, lines.append) is False
    view = json.loads((tmp_path / "lots.json").read_text())
    assert set(view["markets"]) == {"xau", "xag"}                       # gold updated, silver kept
    assert "HTTP 500" in view["markets"]["xag"]["stale"]["error"] and "stale" not in view["markets"]["xau"]
    assert "HTTP 500" in view["failing"]["xag"]["error"]
    assert sum("xag: fills not read" in x for x in lines) == 1
    since = view["failing"]["xag"]["since_ms"]
    am.sync_once(state, False, lines.append)
    assert json.loads((tmp_path / "lots.json").read_text())["failing"]["xag"]["since_ms"] == since   # since the first failure
    down["xag"] = False
    am.sync_once(state, False, lines.append)
    view = json.loads((tmp_path / "lots.json").read_text())
    assert view["failing"] == {} and "stale" not in view["markets"]["xag"] and any("xag: fills read again" in x for x in lines)
