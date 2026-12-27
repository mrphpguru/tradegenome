"""The position evaluator (multi-leg plan M3): legs opened on the stored chain at a chart trade's entry, closed at its
exit or at a position exit, money in rupees with charges. A fake chain source stands in for options/history.Chain."""
from __future__ import annotations

from datetime import date, datetime

import pytest

from bots.tradegenome_sentinel.options import catalog, history, position, pricing

MIN = 60_000
IST = history.IST
EXP = [date(2026, 12, 15), date(2026, 12, 22), date(2026, 12, 29), date(2027, 1, 26)]


def ms(h, m, d=14):
    return int(datetime(2026, 12, d, h, m, tzinfo=IST).timestamp() * 1000)


class Fake:
    """Prices from Black-76 on a spot path; bid / ask 0.5 either side; captures every 5 minutes, 09:15–15:30."""

    def __init__(self, spot, iv=0.14, gap=None):
        self.spot, self.iv, self.gap = spot, iv, gap or set()

    def latest_ms(self, before):
        t = min(before, ms(15, 30))
        return t - t % (5 * MIN) if t >= ms(9, 15) else None

    def expiries(self, day):
        return [e for e in EXP if e >= day]

    def times(self, expiry, lo, hi):
        t = lo - lo % (5 * MIN) + (5 * MIN if lo % (5 * MIN) else 0)
        out = []
        while t <= hi:
            if ms(9, 15) <= t <= ms(15, 30) and t not in self.gap:
                out.append(t)
            t += 5 * MIN
        return out

    def snapshot(self, at, expiry):
        t = at - at % (5 * MIN)
        if t < ms(9, 15) or t > ms(15, 30) or t in self.gap:
            return None
        s = self.spot(t)
        yrs = max(history.expiry_ms(expiry) - t, MIN) / (365 * 86_400_000)
        chain = {}
        for k in range(24000, 28050, 50):
            q = {}
            for kind in ("CE", "PE"):
                px = pricing.b76(s, k, yrs, self.iv, kind == "CE")
                q[kind] = {"ltp": px, "bid": max(0.05, px - 0.5), "ask": px + 0.5} if px >= 0.05 else {"ltp": None, "bid": None, "ask": None}
            chain[float(k)] = q
        return history.Snap(ms=t, chain=chain, future=s, source="fake")


def straddle(exits=None):
    p = {"instrument": "options", "underlying": "nifty", "legs": catalog.template("short_straddle")["legs"]}
    if exits:
        p["exits"] = exits
    return p


def chart_trade(entry, exit_=None, side="long"):
    return {"side": side, "entry_ms": entry, "exit_ms": exit_, "exit_kind": "time" if exit_ else None, "status": "win"}


def test_a_short_straddle_opens_at_the_bid_and_closes_at_the_ask_with_charges():
    src = Fake(lambda t: 26010.0)
    r = position.run(straddle(), chart_trade(ms(9, 20), ms(15, 15)), src)
    assert r["opened"] and r["exit_kind"] == "time" and r["exit_ms"] == ms(15, 15)
    ce, pe = r["legs"]
    assert (ce["kind"], pe["kind"]) == ("CE", "PE") and ce["strike"] == pe["strike"] == 26000.0  # ATM of the future
    assert ce["expiry"] == "2026-12-15" and ce["qty"] == 65 and ce["entry_fill"] == "bid" and ce["exit_fill"] == "ask"
    snap = src.snapshot(ms(9, 20), date(2026, 12, 15))
    assert ce["entry"] == round(snap.chain[26000.0]["CE"]["bid"], 2)
    gross = sum((lg["entry"] - lg["exit"]) * lg["qty"] for lg in r["legs"])
    assert r["gross_inr"] == pytest.approx(gross, abs=0.01) and gross > 0  # a day of time decay on a flat market
    assert r["charges_inr"] > 0 and r["net_inr"] == pytest.approx(r["gross_inr"] - r["charges_inr"], abs=0.01)
    assert r["max_profit_inr"] == pytest.approx(r["premium_inr"], abs=0.01) and r["max_loss_inr"] is None
    assert r["status"] == ("win" if r["net_inr"] > 0 else "loss")


def test_a_position_exit_closes_before_the_chart_exit():
    src = Fake(lambda t: 26000.0 + max(0, t - ms(10, 0)) / MIN * 2.0)  # rallies 2 points a minute from 10:00
    r = position.run(straddle([{"kind": "loss_inr", "value": 3000}]), chart_trade(ms(9, 20), ms(15, 15)), src)
    assert r["exit_kind"] == "loss_inr" and r["exit_ms"] < ms(15, 15)
    assert r["gross_inr"] <= -3000 and r["status"] == "loss"
    pct = position.run(straddle([{"kind": "profit_pct_of_premium", "value": 30}]), chart_trade(ms(9, 20), ms(15, 15)), Fake(lambda t: 26000.0))
    assert pct["exit_kind"] in ("profit_pct_of_premium", "time")


def test_no_chain_means_no_trade_never_a_made_up_premium():
    src = Fake(lambda t: 26000.0, gap={ms(9, 20), ms(9, 15)})
    r = position.run(straddle(), chart_trade(ms(9, 20), ms(15, 15)), src)
    assert r == {"opened": False, "why": "leg 1: no stored chain for the 2026-12-15 expiry at that moment"}


def test_signal_legs_follow_the_side_and_from_leg_hedges_further_out():
    src = Fake(lambda t: 26000.0)
    pos = {"instrument": "options", "underlying": "nifty", "legs": catalog.template("sell_with_hedge")["legs"]}
    r = position.run(pos, chart_trade(ms(10, 0), ms(14, 0), side="short"), src)
    sell, hedge = r["legs"]
    assert sell["kind"] == hedge["kind"] == "CE"  # a down signal sells a call (signal_opposite)
    assert sell["expiry"] == "2026-12-29" and hedge["strike"] == sell["strike"] + 500
    assert sell["strike"] > 26000  # out of the money for a 0.3 delta call
    up = position.run(pos, chart_trade(ms(10, 0), ms(14, 0), side="long"), src)
    assert up["legs"][0]["kind"] == "PE" and up["legs"][1]["strike"] == up["legs"][0]["strike"] - 500


def test_an_open_paper_trade_is_valued_now_and_rows_sum_up():
    src = Fake(lambda t: 26000.0)
    rows = [chart_trade(ms(9, 20), ms(15, 15)), {**chart_trade(ms(9, 30)), "status": "open"},
            {"side": "long", "status": "pending", "entry_ms": None}]
    priced = position.price_rows({"position": straddle(), "exit": [{"block": "time_exit", "params": {"at": "15:15"}}]}, rows, src)
    assert len(priced) == 2 and priced[1]["position"]["status"] == "open" and priced[1]["position"]["exit_ms"] is None
    s = position.summary(priced)
    assert s["trades"] == 1 and s["net_inr"] == priced[0]["position"]["net_inr"] and s["not_opened"] == 0


class _Cur:
    def __init__(self, db):
        self.db, self.rows = db, []

    def __enter__(self):
        return self

    def __exit__(self, *a):
        return False

    def execute(self, sql, args):
        self.db.sql.append(sql)
        if sql.startswith("SELECT DISTINCT expiry_date"):
            self.rows = [(e,) for e in EXP]
        elif sql.startswith("SELECT id, captured_at, source"):
            src, lo, hi = args[2], args[3], args[4]
            self.rows = [r for r in self.db.caps if r[2] in src and lo <= r[1].strftime("%Y-%m-%d %H:%M:%S") <= hi]
        elif sql.startswith("SELECT future_ref"):
            self.rows = [(26005.0,)]
        else:
            self.rows = [(26000.0, 101.0, 100.5, 101.5, 99.0, None, None, 125_000, 98_000)]

    def fetchall(self):
        return self.rows

    def fetchone(self):
        return self.rows[0] if self.rows else None


class _Conn:
    def __init__(self, caps):
        self.caps, self.sql = caps, []

    def cursor(self):
        return _Cur(self)


def test_the_stored_chain_prefers_kotak_takes_fresh_captures_only_and_daily_close_waits_for_the_close():
    utc = lambda h, m: datetime(2026, 12, 14, h, m)  # noqa: E731 - captured_at is stored in UTC (09:20 IST = 03:50)
    caps = [(1, utc(3, 50), "smartapi"), (2, utc(3, 50), "kotak"), (3, utc(10, 0), "bhavcopy")]
    ch = history.Chain(_Conn(caps), "NIFTY")
    s = ch.snapshot(ms(9, 22), date(2026, 12, 15))
    assert s.ms == ms(9, 20) and s.future == 26005.0 and s.chain[26000.0]["CE"] == {"ltp": 101.0, "bid": 100.5, "ask": 101.5, "oi": 125_000}
    assert s.chain[26000.0]["PE"] == {"ltp": 99.0, "bid": None, "ask": None, "oi": 98_000}
    assert ch._captures(date(2026, 12, 15), ms(9, 12), ms(9, 22)) == [(2, ms(9, 20))]  # Kotak's capture of the minute
    assert ch.snapshot(ms(9, 35), date(2026, 12, 15)) is None  # 15 minutes old: no price
    eod = history.Chain(_Conn(caps), "NIFTY", "daily_close")
    assert eod.snapshot(ms(14, 0), date(2026, 12, 15)) is None and eod.snapshot(ms(15, 30), date(2026, 12, 15)).source == "bhavcopy"
    assert eod.times(date(2026, 12, 15), ms(9, 0), ms(15, 30, 16)) == [ms(15, 30), ms(15, 30, 15), ms(15, 30, 16)]
    assert ch.expiries(date(2026, 12, 14)) == EXP


def _minutes(lo, hi):
    return {t: (26000.0, 26001.0, 25999.0, 26000.0) for t in range(lo - lo % MIN, hi, MIN)
            if ms(9, 15) <= t < ms(15, 30)}


def test_the_builder_preview_and_test_now_price_the_straddle_in_rupees(tmp_path):
    import json
    from bots.tradegenome_sentinel.publiclab import builder, testruns
    from pathlib import Path
    ir = json.loads((Path(__file__).resolve().parents[3] / "contracts" / "samples" / "strategy_ir_v2_straddle_920.json").read_text())
    src = Fake(lambda t: 26000.0)
    out = builder.preview(ir, now_ms=ms(16, 0), minutes_of=lambda mk, lo, hi: _minutes(lo, hi), chain=src)
    assert out["ok"] and out["setups"] == 1 and out["net_r"] is None and out["money"]["trades"] == 1
    ex = out["examples"][0]
    assert [lg["kind"] for lg in ex["legs"]] == ["CE", "PE"] and ex["net_inr"] == out["money"]["net_inr"]

    f = tmp_path / "v.json"
    f.write_text(json.dumps({"version_id": 9, "ir": ir}))
    res = testruns.result_of({"ir_file": str(f), "market": "nifty", "kind": "explore", "from": "2026-12-14", "to": "2026-12-14"},
                             minutes_of=lambda mk, lo, hi: _minutes(lo, hi), now_ms=ms(16, 0, 20), chain=src)
    assert res["verdict"] is None and res["money"]["trades"] == 1 and res["trade_list"][0]["legs"][0]["side"] == "sell"
    assert list(res["day_moves"]) == ["2026-12-14"]  # the tested days only, not the warm-up before them


def test_a_days_move_is_its_first_open_to_its_last_close():
    m = {ms(9, 16): (105, 109, 90, 107), ms(9, 15): (100, 106, 99, 105), ms(15, 29): (110, 130, 108, 112.5), ms(9, 15, 15): (200, 201, 190, 192)}
    assert position.day_moves(m, ms(0, 0), ms(0, 0, 16)) == {"2026-12-14": 12.5, "2026-12-15": -8.0}
    assert position.day_moves(m, ms(0, 0, 15), ms(0, 0, 16)) == {"2026-12-15": -8.0}


def test_the_builder_shows_the_legs_on_the_newest_chain_for_both_signal_sides():
    from bots.tradegenome_sentinel.publiclab import builder
    ir = {"market": "nifty", "position": {"instrument": "options", "underlying": "nifty", "legs": catalog.template("sell_with_hedge")["legs"]}}
    out = builder.legs(ir, now_ms=ms(18, 0), chain=Fake(lambda t: 26012.0))
    assert out["ok"] and out["at_ms"] == ms(15, 30) and out["atm"] == 26000 and out["step"] == 50
    assert [lg["kind"] for lg in out["up"]] == ["PE", "PE"] and [lg["kind"] for lg in out["down"]] == ["CE", "CE"]
    assert all(lg["charges_inr"] > 0 and lg["days"] > 0 and lg["iv"] for lg in out["up"])
    row = next(r for r in out["chain"] if r["n"] == 0)
    assert row["k"] == 26000 and row["CE"]["bid"] < row["CE"]["ask"] and len(out["chain"]) == 25
    # the chain pop-up shows each price's estimated volatility and delta (owner 20 Dec 2026), from the one calculator
    assert abs(row["CE"]["iv"] - 0.14) < 0.01 and 0.45 < row["CE"]["delta"] < 0.6 and -0.55 < row["PE"]["delta"] < -0.4
    far = max(out["chain"], key=lambda r: r["n"])
    assert far["CE"]["delta"] < row["CE"]["delta"]
    # one tab per expiry a rule can pick (owner 21 Dec 2026): sorted by date, each labelled by its rule, no date twice
    assert out["margin"]["up"]["kind"] == "estimate" and out["margin"]["up"]["margin_inr"] > 0
    tabs = out["chains"]
    assert [c["expiry"] for c in tabs] == sorted({c["expiry"] for c in tabs}) and len(tabs) >= 2
    assert tabs[0]["rule"] == {"rule": "week", "n": 0} and tabs[0]["words"] == "this week's expiry"
    assert all(c["rows"] and any(r["n"] == 0 for r in c["rows"]) for c in tabs)
    assert builder.legs({"market": "nifty", "position": {"instrument": "options", "underlying": "nifty", "legs": []}})["ok"] is False


def test_a_capture_without_a_future_takes_the_newest_stored_future_of_the_underlying():
    class Cur(_Cur):
        def execute(self, sql, args):
            super().execute(sql, args)
            if sql.startswith("SELECT future_ref FROM option_chain_captures WHERE id"):
                self.rows = [(None,)]
            elif sql.startswith("SELECT future_ref FROM option_chain_captures WHERE underlying"):
                self.rows = [(26010.5,)] if args[0] == "NIFTY" else []

    class Conn(_Conn):
        def cursor(self):
            return Cur(self)

    src = history.Chain(Conn([]), "NIFTY")
    snap = src._load(7, ms(10, 0), "kotak")
    assert snap.future == 26010.5
    assert snap.chain[26000.0]["CE"]["oi"] == 125_000 and snap.chain[26000.0]["PE"]["oi"] == 98_000  # the chain's OI bars
    assert any("future_ref IS NOT NULL" in q for q in src.conn.sql)
