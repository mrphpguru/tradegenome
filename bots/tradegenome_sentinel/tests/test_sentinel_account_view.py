"""CoinDCX account view (36_COINDCX_ACCOUNT_SYNC.md P1): position, orders, fills merged per order, the cache. Rows
shaped like the real P0 responses (2026-10-24); no network."""
from bots.tradegenome_sentinel.account import client, live, view

NG = "B-NATGAS_USDT"
POS = [{"pair": "B-XAU_USDT", "active_pos": 0.0, "avg_price": 0.0},
       {"pair": NG, "active_pos": -100.0, "avg_price": 3.052, "liquidation_price": 3.311, "mark_price": 3.05254784,
        "take_profit_trigger": 3.029, "stop_loss_trigger": 3.083, "leverage": 10.0, "margin_currency_short_name": "INR",
        "updated_at": 1}]
ORDERS = [{"pair": NG, "side": "buy", "order_type": "stop_market", "status": "untriggered", "price": 3.054, "stop_price": 3.083,
           "total_quantity": 0.0, "remaining_quantity": 0.0, "order_category": "complete_tpsl", "id": "a", "created_at": 1},
          {"pair": NG, "side": "sell", "order_type": "limit_order", "status": "open", "price": 3.1, "stop_price": 0.0,
           "total_quantity": 50.0, "remaining_quantity": 50.0, "order_category": None, "id": "b", "created_at": 2},
          {"pair": "B-XAU_USDT", "side": "buy", "order_type": "limit_order", "status": "open", "price": 3990, "id": "c"}]


def fill(i, order, side, qty, price, fee, ts):
    return {"fill_id": f"f{i}", "order_id": order, "pair": NG, "side": side, "quantity": qty, "price": price,
            "fee_amount": fee, "timestamp": ts, "is_maker": False, "margin_currency_short_name": "INR"}


def test_position_side_from_the_sign_and_its_levels():
    p = view.position(POS, NG)
    assert p == {"side": "short", "qty": "100", "entry": "3.052", "liquidation": "3.311", "mark": "3.05254784",
                 "take_profit": "3.029", "stop_loss": "3.083", "leverage": 10.0, "margin": "INR", "updated_ms": 1}
    assert view.position(POS, "B-XAU_USDT") is None  # flat


def test_orders_use_the_trigger_for_stops_and_mark_position_tpsl():
    o = view.orders(ORDERS, NG)
    assert [(x["name"], x["level"], x["qty"], x["whole_position"]) for x in o] == [
        ("Stop loss", "3.083", None, True), ("Limit", "3.1", "50", False)]


def test_fills_are_merged_per_order():
    rows = [fill(1, "o1", "buy", 10.2, 3.052, 0.0036733872, 1000), fill(2, "o1", "buy", 5.2, 3.052, 0.0018727072, 1000),
            fill(3, "o2", "sell", 100.0, 3.052, 0.0360136, 2000), fill(4, "o3", "sell", 0.3, 3.0, 0.1, 500)]
    rows[3]["pair"] = "B-XAU_USDT"
    f = view.fills(rows, NG)
    assert f == [{"order_id": "o1", "side": "buy", "qty": "15.4", "price": "3.052", "fee": "0.0055460944", "at_ms": 1000,
                  "pieces": 2, "maker": False},
                 {"order_id": "o2", "side": "sell", "qty": "100", "price": "3.052", "fee": "0.0360136", "at_ms": 2000,
                  "pieces": 1, "maker": False}]


def test_the_cache_reads_coindcx_at_most_once_per_ttl_and_keeps_the_last_good_view(monkeypatch):
    monkeypatch.setattr(client, "credentials", lambda: ("k", "s"))
    calls, t = [], [0.0]

    def fetch():
        calls.append(1)
        if len(calls) == 2:
            raise client.AccountError("CoinDCX not reachable for /x: URLError")
        return {"positions": POS, "orders": ORDERS, "trades": [fill(1, "o1", "buy", 1, 3, 0.1, 5)]}
    c = live.AccountCache(NG, fetch=fetch, clock=lambda: t[0])
    first = c.get()
    assert first["position"]["side"] == "short" and first["error"] is None
    t[0] = 5.0
    assert c.get() is first and len(calls) == 1  # inside the TTL: no CoinDCX read
    t[0] = 9.0
    stale = c.get()
    assert stale["error"].startswith("CoinDCX not reachable") and stale["position"] == first["position"]
    monkeypatch.setattr(client, "credentials", lambda: ("", ""))
    t[0] = 20.0
    assert c.get() == {"enabled": False, "reason": "no CoinDCX API key in bots/tradegenome_sentinel/.env"}


def test_the_page_wires_the_account_panel():
    from pathlib import Path
    static = Path(__file__).resolve().parents[1] / "viewer" / "static"
    app, html = (static / "app.js").read_text(encoding="utf-8"), (static / "index.html").read_text(encoding="utf-8")
    assert 'id="acctpanel"' in html and 'id="acctout"' in html
    for hook in ("acctLines();", "marks.push(...acctMarkers(barAt));", "drawAccountChip(fg);", "initAccount();", '"/api/account"'):
        assert hook in app, hook
    server = (static.parent / "server.py").read_text(encoding="utf-8")
    assert '"/api/account"' in server


# ---- every open position, all instruments, P&L in USDT and INR (positions everywhere, 2026-10-25) ----------------

def test_portfolio_lists_every_open_position_with_pnl_in_usdt_and_inr():
    rows = POS + [{"pair": "B-XAU_USDT", "active_pos": 0.5, "avg_price": 4000.0, "mark_price": 4010.25, "margin_currency_short_name": "INR"}]
    p = view.portfolio(rows, "102.0")
    assert [(x["market"], x["side"], x["qty"], x["pnl_usdt"], x["pnl_inr"]) for x in p["positions"]] == [
        ("NATGAS", "short", "100", "-0.0547", "-5.5879"),  # (3.05254784 − 3.052) × −100 = −0.054784; × 102, truncated
        ("XAU", "long", "0.5", "5.125", "522.75")]
    assert p["total_usdt"] == "5.0702" and p["total_inr"] == "517.162" and p["rate"] == "102" and p["complete"]
    assert view.portfolio(POS[:1], "102.0")["positions"] == []  # flat: nothing listed
    assert view.portfolio(rows, None)["total_inr"] is None  # no rate: USDT only


def test_inr_rate_reads_the_public_usdtinr_conversion():
    class R:
        def __init__(self, body): self.body = body
        def __enter__(self): return self
        def __exit__(self, *a): return False
        def read(self): return self.body
    body = b'[{"symbol":"USDTINR","margin_currency_short_name":"INR","target_currency_short_name":"USDT","conversion_price":102.0}]'
    seen = []
    assert client.inr_rate(opener=lambda req, timeout: (seen.append(req), R(body))[1]) == "102.0"
    assert "X-auth-apikey" not in dict(seen[0].header_items())  # public: the key is never sent


def test_the_portfolio_cache_reads_once_per_ttl_and_keeps_the_last_good_view(monkeypatch):
    monkeypatch.setattr(client, "credentials", lambda: ("k", "s"))
    calls, t = [], [0.0]

    def positions():
        calls.append(1)
        if len(calls) == 2:
            raise client.AccountError("CoinDCX not reachable")
        return POS
    c = live.PortfolioCache(positions=positions, rate=lambda: "102.0", clock=lambda: t[0])
    first = c.get()
    assert first["total_usdt"] == "-0.0547" and first["error"] is None
    t[0] = 5.0
    assert c.get() is first and len(calls) == 1
    t[0] = 9.0
    stale = c.get()
    assert stale["positions"] == first["positions"] and stale["error"] == "CoinDCX not reachable"
