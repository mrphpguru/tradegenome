"""Liquidity around a setup (context/liquidity_context.py, owner 9 Dec 2026): nearest untaken levels, the last side
taken and what followed, the flow, and the picture read against a trade — all as known at t."""
from bots.tradegenome_sentinel.context import liquidity_context as lq

H = 3_600_000
FACTS = [
    {"kind": "liq.pdl", "tf": "1D", "side": "sell_side", "price": "3742.10", "confirmed_at_ms": 0, "events": []},
    {"kind": "liq.level", "tf": "1H", "side": "sell_side", "price": "3760.00", "confirmed_at_ms": 0, "events": []},
    {"kind": "liq.pool", "tf": "4H", "side": "buy_side", "price": "3789.10", "confirmed_at_ms": 0,
     "events": [{"kind": "taken", "at_ms": 10 * H}, {"kind": "sweep", "at_ms": 11 * H}]},
    {"kind": "liq.level", "tf": "4H", "side": "buy_side", "price": "3792.00", "confirmed_at_ms": 0, "events": []},
    {"kind": "liq.level", "tf": "1H", "side": "buy_side", "price": "3800.00", "confirmed_at_ms": 20 * H, "events": []},
]


def test_picture_at_t_never_uses_later_facts():
    p = lq.at(FACTS, 12 * H, 3775.0)
    assert p["below"]["price"] == 3760.0 and p["above"]["price"] == 3792.0, "3800 not confirmed yet; 3789.10 taken"
    assert p["last_taken"]["side"] == "buy" and p["last_taken"]["after"] == "sweep" and p["flow"] == "down"
    before = lq.at(FACTS, 10 * H + 1, 3775.0)
    assert before["last_taken"]["after"] == "open" and before["flow"] is None, "the sweep was not known yet"
    assert lq.at(FACTS, 9 * H, 3775.0)["above"]["price"] == 3789.10, "before the take it is the nearest level above"


def test_against_a_sell_and_the_card_lines():
    p = lq.at(FACTS, 12 * H, 3775.0)
    tr = lq.for_trade(p, "short", 3775.0, 3790.0, 3762.0)
    assert tr["flow"] == "with" and tr["tp"] == "beyond" and tr["sl"] == "near", "1H low 3760 sits beyond the TP 3762; 4H 3792 is 2 pts beyond the SL"
    assert lq.for_trade(p, "short", 3775.0, 3790.0, 3755.0)["tp"] == "before", "a TP at 3755 must pass the 1H low 3760 first"
    assert lq.for_trade(p, "long", 3775.0, 3765.0, None)["flow"] == "against"
    ls = lq.lines(p, tr, "short", 3775.0)
    assert ls[0].startswith("✅ Last taken: buy-side 4H EQ highs 3,789.10") and "swept back → heading down · with the sell" in ls[0]
    assert ls[1] == "✅ Next liquidity ↓: 1H low 3,760.00 · 15.00 pts · beyond the TP"
    assert ls[2] == "❌ Liquidity ↑ near SL: 4H high 3,792.00 · 2.00 pts beyond the SL"


def test_the_card_carries_liquidity_lines_and_the_page_reads_them(monkeypatch, tmp_path):
    from bots.tradegenome_sentinel.alerts import __main__ as A
    from bots.tradegenome_sentinel.alerts import store
    from bots.tradegenome_sentinel.strategies import tracker
    p = lq.at(FACTS, 12 * H, 3775.0)
    tr = lq.for_trade(p, "short", 3775.0, 3790.0, 3762.0)
    monkeypatch.setattr(A, "setup_liquidity", lambda m, side, at, brief: {"trade": {"flow": "with", "tp": "beyond", "sl": "near", "last": "buy-sweep"},
                                                                       "lines": lq.lines(p, tr, "short", 3775.0)})
    monkeypatch.setattr(A.cards, "post", lambda *a, **k: {"card": "ema5|short|1", "telegram": "sent"})
    row = A.fire(store.MARKETS["xau"], "ema5", "TradeGenome · GOLD SELL · EMA5 setup", "ready", None, tmp_path,
                 card={"id": "ema5|short|1", "head": "h", "step": "Setup ready", "ready": True}, ema5_key="short|1",
                 brief={"side": "short", "name": "EMA5", "entry": 3775.0, "stop": 3790.0, "target": 3762.0, "dp": 2})
    assert "✅ Last taken: buy-side 4H EQ highs" in row["text"] and "❌ Liquidity ↑ near SL" in row["text"]
    assert "📊 Market · 2 ✅ with · 1 ❌ against" in row["text"]
    monkeypatch.setattr("bots.tradegenome_sentinel.strategies.tracker.trade_values", lambda market, trades, settings=None: [{"flow": "with", "tp": "beyond", "sl": "clear", "last": "buy-sweep"}] * len(trades))
    tracker._LIQ_CACHE.clear()
    assert tracker.condition_values("liq_flow", [{"entry_ms": 1, "side": "short"}], {"market": "xau"}) == ["with"]
    assert tracker.condition_values("liq_last", [{"entry_ms": 1, "side": "short"}], {"market": "xau"}) == ["buy-sweep"]
