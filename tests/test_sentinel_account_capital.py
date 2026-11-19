"""The trading-account ledger feed (docs/ACC-1_ACCOUNT_LEDGER.md): wallet entries + balances → TradeGenome."""
from bots.tradegenome_sentinel.account import capital


def _rows(n, start_ms=1_000_000):
    # newest first, like CoinDCX
    return [{"currency_short_name": "INR", "transaction_type": "debit" if i % 2 else "credit", "amount": 1.5 + i,
             "reason": "by_futures_order", "created_at": start_ms + i * 1000} for i in reversed(range(n))]


def _reader(rows):
    calls = []

    def read(page, size):
        calls.append(page)
        return rows[(page - 1) * size: page * size]
    return read, calls


NONE = lambda page, size: []  # noqa: E731

WALLETS = [{"currency_short_name": "INR", "balance": "23768.568", "locked_balance": "100", "cross_order_margin": "0",
            "cross_user_margin": "0", "id": "w1"}]


def test_entries_since_reads_every_page_oldest_first():
    read, calls = _reader(_rows(250))
    out = capital.entries_since(None, read)
    assert len(out) == 250 and calls == [1, 2, 3]
    assert out[0]["created_at"] < out[-1]["created_at"]


def test_entries_since_stops_at_the_cutoff():
    rows = _rows(250)
    read, calls = _reader(rows)
    cutoff = rows[50]["created_at"]  # the 51st newest
    out = capital.entries_since(cutoff, read)
    assert len(out) == 51 and calls == [1]


def test_body_has_strings_for_amounts_and_the_wallet_id():
    b = capital.body(WALLETS, [{"currency_short_name": "inr", "transaction_type": "credit", "amount": 1e-05,
                                "reason": "by_universal_wallet", "created_at": 5}], 7)
    assert b["wallets"] == [{"currency": "INR", "balance": "23768.568", "locked": "100", "available": "23668.568", "wallet_id": "w1"}]
    assert b["transactions"][0]["amount"] == "0.00001" and b["transactions"][0]["currency"] == "INR"
    assert b["read_at"] == 7 and b["broker"] == "coindcx"


def test_send_is_hourly_and_then_sends_only_recent_entries():
    rows = _rows(5, start_ms=10 * 86_400_000)
    read, _ = _reader(rows)
    posted = []
    post = lambda b: (posted.append(b), (200, {"account": {"added": len(b["transactions"])}}))[1]
    state = {}
    assert capital.send(state, now=1000, read_wallets=lambda: WALLETS, read_entries=read, post=post, log=lambda *a: None, read_trades=NONE) is True
    assert len(posted[0]["transactions"]) == 5 and state["capital_sent_ms"] == rows[0]["created_at"]
    assert capital.send(state, now=1500, read_wallets=lambda: WALLETS, read_entries=read, post=post, read_trades=NONE) is None  # not due
    newer = [{**rows[0], "created_at": rows[0]["created_at"] + 3 * 86_400_000}] + rows
    read2, _ = _reader(newer)
    assert capital.send(state, now=1000 + 3600, read_wallets=lambda: WALLETS, read_entries=read2, post=post, log=lambda *a: None, read_trades=NONE)
    # the new one, plus the overlap window (2 days) — all 5 old rows are within 2 days of the newest sent
    assert len(posted[1]["transactions"]) == 6


def test_a_refusal_keeps_the_mark_so_the_next_hour_resends():
    read, _ = _reader(_rows(3))
    state = {}
    out = capital.send(state, now=1, read_wallets=lambda: WALLETS, read_entries=read, post=lambda b: (502, {"message": "down"}),
                       log=lambda *a: None, read_trades=NONE)
    assert out is False and "capital_sent_ms" not in state


def test_coindcx_unreachable_never_raises():
    def boom():
        raise OSError("no route")
    assert capital.send({}, now=1, read_wallets=boom, read_entries=lambda p, s: [], post=lambda b: (200, {}), log=lambda *a: None,
                        read_trades=NONE) is False


def test_fills_and_funding_are_sent_with_their_own_mark():
    fills = [{"fill_id": f"f{i}", "margin_currency_short_name": "INR", "pair": "B-XAU_USDT", "stage": "funding" if i == 0 else "exit",
              "amount": -1.25 * i, "fee_amount": 0.5, "position_id": "p1", "created_at": 5_000_000 + i} for i in reversed(range(3))]
    read_t, _ = _reader(fills)
    posted = []
    state = {}
    assert capital.send(state, now=1, read_wallets=lambda: WALLETS, read_entries=NONE, read_trades=read_t,
                        post=lambda b: (posted.append(b), (200, {"account": {"trade_entries_added": 3}}))[1], log=lambda *a: None)
    te = posted[0]["trade_entries"]
    assert [t["fill_id"] for t in te] == ["f0", "f1", "f2"] and te[2]["amount"] == "-2.5" and te[0]["stage"] == "funding"
    assert state["capital_trades_sent_ms"] == 5_000_002 and "capital_sent_ms" not in state
