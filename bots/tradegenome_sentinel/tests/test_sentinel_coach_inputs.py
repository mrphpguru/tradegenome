"""The coach's inputs (coach/inputs.py): the month brake's base from the account record (ACC-1)."""


def test_the_month_brake_measures_from_the_1st_plus_money_brought_in():
    """Owner 20 Nov 2026: the brake's base is the account record's balance on the 1st + money brought in this month."""
    from decimal import Decimal as D
    from datetime import UTC, datetime
    from bots.tradegenome_sentinel.coach import inputs as ci
    now = int(datetime(2026, 11, 20, 6, 0, tzinfo=UTC).timestamp() * 1000)
    rows = [("INR", "deposit", D("56000"), D("4000")), ("INR", "trading", D("-23568.68"), D("-8662.75")), ("INR", "withdrawal", D("0"), D("-1000")),
            ("USDT", "deposit", D("9.915"), D("0")), ("USDT", "trading", D("-0.05"), D("0"))]
    m = ci.month_ledger(now, D("100"), rows=rows)
    assert m["opening"] == D("56000") - D("23568.68") + D("986.50")  # INR on the 1st + 9.865 USDT x 100
    assert m["moved"] == D("3000") and m["result"] == D("-8662.75")
    assert round(m["pct"], 2) == round(D("-8662.75") / (m["opening"] + 3000) * 100, 2)
    assert ci.month_ledger(now, None, rows=[("INR", "trading", D("-5"), D("-1"))]) is None  # no capital: the old way
