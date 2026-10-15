"""P6 sim-0.1 acceptance on hand-built data (15_P6_SIMULATION_SPEC_SIM_0_1.md §14). Deterministic 1M worlds, the
real lq-0.5 calendar, no network, no MySQL. Real-data checks (SIM-OR-1, repeatability, frozen artefacts) are in
test_sentinel_sim_p6_real.py.
"""
from __future__ import annotations

import ast
import hashlib
import json
from datetime import datetime, timedelta
from decimal import Decimal as D
from pathlib import Path

import pytest

from bots.tradegenome_sentinel import definition
from bots.tradegenome_sentinel.data.bars import UTC, Bar, Timeframe
from bots.tradegenome_sentinel.data.session_series import build
from bots.tradegenome_sentinel.instrument import coindcx_xau as cx
from bots.tradegenome_sentinel.research import metrics as mx
from bots.tradegenome_sentinel.research import p6
from bots.tradegenome_sentinel.research import plan as pl
from bots.tradegenome_sentinel.research.simulate import (LedgerDefect, Minutes, SealedPeriod, Setup, Simulator,
                                                         Variant)

MIN = timedelta(minutes=1)
CAL = cx.CoinDcxCalendar(definition.LQ05)
T = datetime(2026, 3, 3, 10, 0, tzinfo=UTC)  # Tuesday 05:00 New York (EST); the daily break starts 22:00 UTC
BASE = Variant("base")
FAR = datetime(2026, 6, 23, 18, 30, tzinfo=UTC)


def bar(t, o, h=None, lo=None, c=None):
    o = D(str(o))
    return Bar(Timeframe.M1, t, o, D(str(h)) if h is not None else o, D(str(lo)) if lo is not None else o,
               D(str(c)) if c is not None else o, None)


def world(start=T - 30 * MIN, minutes=420, base="1000", over=None, skip=()):
    over = over or {}
    out = {}
    for i in range(minutes):
        t = start + i * MIN
        if CAL.closed(t) is None and t not in skip:
            out[t] = over.get(t, bar(t, base))
    return out, start, start + minutes * MIN


def sim(w, atr="4", period_end=FAR, data_end=None, delay=20):
    m1, start, end = w
    data_end = data_end or end
    with definition.active(definition.LQ05):
        series = build(Timeframe.M1, m1, None, min(period_end, data_end), start=start)
    return Simulator(Minutes(series, period_end, data_end), CAL, cx.RISK_POLICY, lambda C: D(atr),
                     cx.SPEC.tick_size, p6.FEE_MODELS, pl.SLIPPAGE_ROWS, timedelta(seconds=delay),
                     pl.PRIMARY_SLIPPAGE)


def setup(cid="c1", C=T, long=True, entry="1000", stop="990", target="1020", module="sweep_reclaim", rank=0):
    return Setup(candidate=cid, module=f"{module}@fx", module_id=module, params_hash="p", direction="long" if long
                 else "short", C=C, ledger_seq=1, entry_ref=D(entry), stop=D(stop), stop_basis="fx", target=D(target),
                 target_basis="fact", levels={"fixture": True}, risk_at_c={}, rank_position=rank, same_instant=(),
                 decision_fact_ids=(), labels={"subperiod": "SP1", "setup_class": "WITH_TREND"})


def one(w, s=None, variant=BASE, **kw):
    return sim(w, **kw).run_book("book:fx", [s or setup()], variant)[0]


# ---- entry §5 -----------------------------------------------------------------------------------------------------

def test_sim_en_1_eligible_open_is_the_first_open_minute_after_the_delay():
    s = sim(world())
    assert s.eligible_open(datetime(2026, 3, 3, 10, 45, tzinfo=UTC)) == datetime(2026, 3, 3, 10, 46, tzinfo=UTC)
    assert sim(world(), delay=60).eligible_open(T) == T + MIN  # D = 60 s: the same bar (lq-0.1 §3.1 item 3)
    assert sim(world(), delay=0).eligible_open(T) == T  # D = 0: labelled sensitivity only, never the primary row
    r = one(world())
    assert r["eligible_open_at"] == T + MIN and r["entry"]["at"] == T + MIN  # the bar opening at C is never the entry


@pytest.mark.parametrize("p_bar,codes", [
    (dict(o=1000, h=1000, lo=990), ["STOP_HIT_BEFORE_ENTRY"]),  # equality reaches the stop
    (dict(o=1000, h=1020, lo=1000), ["TARGET_TAKEN_BEFORE_ENTRY"]),
    (dict(o=1000, h=1020, lo=990), ["STOP_HIT_BEFORE_ENTRY", "TARGET_TAKEN_BEFORE_ENTRY"]),  # G-7: stop first
])
def test_sim_en_2_pre_entry_bar(p_bar, codes):
    r = one(world(over={T: bar(T, p_bar["o"], p_bar["h"], p_bar["lo"])}))
    assert (r["kind"], r["codes"], r["bar"]) == ("cancelled", codes, "pre_entry")


def test_sim_en_2_untouched_pre_entry_bar_continues():
    assert one(world(over={T: bar(T, 1000, 1019.99, 990.01)}))["kind"] == "trade"


@pytest.mark.parametrize("o,code", [(990, "STOP_HIT_BEFORE_ENTRY"), (985, "STOP_HIT_BEFORE_ENTRY"),
                                    (1020, "TARGET_TAKEN_BEFORE_ENTRY")])
def test_sim_en_3_gap_at_the_eligible_open(o, code):
    r = one(world(over={T + MIN: bar(T + MIN, o)}))
    assert (r["kind"], r["codes"], r["bar"]) == ("cancelled", [code], "eligible")


def test_sim_en_4_missing_bars():
    assert one(world(skip=(T,)))["codes"] == ["ENTRY_BAR_MISSING"] and one(world(skip=(T,)))["bar"] == "pre_entry"
    r = one(world(skip=(T + MIN,)))
    assert (r["codes"], r["bar"]) == (["ENTRY_BAR_MISSING"], "eligible")


def test_sim_en_5_recheck_boundary_and_order():
    s = setup(entry="1008", stop="1004", target="1020")
    w = lambda o: world(base="1008", over={T + MIN: bar(T + MIN, o)})
    r = one(w(1010), s)  # room' exactly 10.00, sd' 6, 10 >= 9
    assert r["kind"] == "trade" and r["room_at_fill"] == D("10") and r["one_r"] == D("6")
    r = one(w(1011), s)  # room 9 < 10 and 9 < 10.5
    assert r["codes"] == ["ENTRY_ROOM_LOST", "ENTRY_RR_LOST"]
    r = one(w(1011), s, atr="40")  # sd' 7 < 0.25 × 40 as well: order room, stop sanity, rr
    assert r["codes"] == ["ENTRY_ROOM_LOST", "ENTRY_STOP_TOO_TIGHT", "ENTRY_RR_LOST"]
    assert [c["name"] for c in r["recheck"]["checks"]] == ["min_room", "stop_sanity", "min_rr"]


def test_sim_en_6_one_r_from_the_eligible_open_and_fixed_levels():
    r = one(world(over={T + MIN: bar(T + MIN, 1001), T + 5 * MIN: bar(T + 5 * MIN, 1001, 1020, 1001)}))
    assert r["one_r"] == D("11") and r["room_at_fill"] == D("19")
    assert (r["exit"]["reason"], r["exit"]["price"]) == ("target", D("1020"))


# ---- golden fixtures (SIM-OR-2): sr §13 E1 / E5 / E9 and bo §13 B0 / B10 ----------------------------------------

E1_C = datetime(2026, 3, 3, 5, 15, tzinfo=UTC)  # 10:45 IST


def e1(e_open="4166.30", p_low="4165.40"):
    over = {E1_C: bar(E1_C, "4166.00", "4166.90", p_low, "4166.50"), E1_C + MIN: bar(E1_C + MIN, e_open)}
    return world(start=E1_C - 30 * MIN, base="4166.30", over=over)


E1 = setup("e1", E1_C, entry="4166.00", stop="4155.35", target="4184.60")


def test_sim_or_2_sr_e1_triggered():
    r = one(e1(), E1, atr="6.40")
    assert r["kind"] == "trade" and r["entry"] == {"at": E1_C + MIN, "price": D("4166.30")}
    assert r["one_r"] == D("10.95") and r["room_at_fill"] == D("18.30")


def test_sim_or_2_sr_e5_entry_rr_lost():
    assert one(e1(e_open="4170.00"), E1, atr="6.40")["codes"] == ["ENTRY_RR_LOST"]


def test_sim_or_2_sr_e9_stop_hit_before_entry():
    assert one(e1(p_low="4155.30"), E1, atr="6.40")["codes"] == ["STOP_HIT_BEFORE_ENTRY"]


B0_C = datetime(2026, 3, 10, 15, 24, tzinfo=UTC)  # an EDT weekday


def b0(p_low="4232.90"):
    over = {B0_C: bar(B0_C, "4233.60", "4234.10", p_low, "4233.80"), B0_C + MIN: bar(B0_C + MIN, "4234.00")}
    return world(start=B0_C - 30 * MIN, base="4234.00", over=over)


B0 = setup("b0", B0_C, entry="4233.60", stop="4229.90", target="4247.00", module="breakout_retest")


def test_sim_or_2_bo_b0_triggered():
    r = one(b0(), B0, atr="6.40")
    assert r["kind"] == "trade" and r["entry"]["price"] == D("4234.00")
    assert r["one_r"] == D("4.10") and r["room_at_fill"] == D("13.00")


def test_sim_or_2_bo_b10_stop_hit_before_entry():
    assert one(b0(p_low="4229.90"), B0, atr="6.40")["codes"] == ["STOP_HIT_BEFORE_ENTRY"]


# ---- path §6 ------------------------------------------------------------------------------------------------------

def at(k):
    return T + k * MIN


def test_sim_px_1_adverse_first():
    r = one(world(over={at(3): bar(at(3), 1000, 1021, 989)}))
    assert (r["exit"]["reason"], r["exit"]["ambiguous"], r["exit"]["price"]) == ("stop", True, D("990"))


@pytest.mark.parametrize("o", [985, 990])
def test_sim_px_2_stop_gap(o):
    r = one(world(over={at(3): bar(at(3), o, 1000, o)}))
    assert (r["exit"]["reason"], r["exit"]["gap_fill"], r["exit"]["price"]) == ("stop", True, D(str(o)))


def test_sim_px_3_target_fills():
    r = one(world(over={at(3): bar(at(3), 1000, 1020, 1000)}))
    assert (r["exit"]["reason"], r["exit"]["price"]) == ("target", D("1020"))
    assert one(world(over={at(3): bar(at(3), 1000, "1019.99", 1000)}))["exit"]["reason"] == "time"
    r = one(world(over={at(3): bar(at(3), 1025, 1026, 1024)}))
    assert (r["exit"]["price"], r["exit"]["gap_through_target"]) == (D("1020"), True)
    tt = Variant("S", trade_through=D("0.10"))
    assert one(world(over={at(3): bar(at(3), 1000, "1020.09", 1000)}), variant=tt)["exit"]["reason"] == "time"
    assert one(world(over={at(3): bar(at(3), 1000, "1020.10", 1000)}), variant=tt)["exit"]["reason"] == "target"
    assert one(world(over={at(3): bar(at(3), "1020.05")}), variant=tt)["exit"]["reason"] == "time"  # C-1


def test_sim_px_4_stop_fill_rounds_against_the_trade():
    assert one(world(over={at(3): bar(at(3), 1000, 1000, 989)}),
               setup(stop="990.004"))["exit"]["price"] == D("990.00")
    short = setup(long=False, entry="1000", stop="1010.004", target="980")
    assert one(world(over={at(3): bar(at(3), 1000, 1011, 1000)}), short)["exit"]["price"] == D("1010.01")
    assert one(world(over={at(3): bar(at(3), 1000, 1000, 989)}))["exit"]["price"] == D("990")


def test_sim_px_5_max_hold():
    r = one(world())
    assert (r["exit"]["reason"], r["bars_held"], r["exit"]["at_bar_open"]) == ("time", 180, at(180))
    assert r["exit"]["known_at"] == at(181) and r["exit"]["price"] == D("1000")
    assert one(world(), variant=Variant("S", max_hold_bars=90))["bars_held"] == 90


def test_sim_px_6_session_close_beats_max_hold_and_b_1_boundary():
    C = datetime(2026, 3, 3, 18, 59, tzinfo=UTC)  # eligible open 19:00 = 22:00 − 3 h: allowed
    last = datetime(2026, 3, 3, 21, 59, tzinfo=UTC)
    w = world(start=C - 30 * MIN, minutes=300, over={last: bar(last, 1000, 1015, 991)})
    r = one(w, setup(C=C))
    assert (r["exit"]["reason"], r["exit"]["price"], r["bars_held"]) == ("session_close", D("1000"), 180)
    assert (r["mfe"]["points"], r["mae"]["points"]) == (D(0), D(0))  # SIM-PX-9: the exit bar's range is excluded
    r = one(w, setup(C=C + MIN))
    assert (r["kind"], r["codes"]) == ("blocked", ["SESSION_END_NEAR"])


@pytest.mark.parametrize("C,ok", [
    (datetime(2026, 3, 10, 17, 59, tzinfo=UTC), True), (datetime(2026, 3, 10, 18, 0, tzinfo=UTC), False),  # EDT
    (datetime(2026, 4, 2, 17, 59, tzinfo=UTC), True), (datetime(2026, 4, 2, 18, 0, tzinfo=UTC), False),  # Good Friday eve
    (datetime(2026, 3, 6, 18, 59, tzinfo=UTC), True), (datetime(2026, 3, 6, 19, 0, tzinfo=UTC), False),  # Friday
])
def test_sim_bk_4_session_end_near_across_calendars(C, ok):
    r = one(world(start=C - 30 * MIN, minutes=300), setup(C=C))
    assert (r["kind"] != "blocked") is ok


def test_sim_px_7_data_gap_is_unresolved():
    r = one(world(skip=(at(5),)))
    assert (r["kind"], r["reason"]) == ("unresolved", "DATA_GAP")
    assert r["mark"] == {"at": at(5), "price": D("1000")} and "rows" not in r


def test_sim_px_8_period_end_and_end_of_data():
    r = one(world(), period_end=at(30))
    assert (r["kind"], r["reason"], r["mark"]["at"]) == ("unresolved", "PERIOD_END", at(30))
    r = one(world(), data_end=at(30))
    assert (r["kind"], r["reason"]) == ("unresolved", "END_OF_DATA")
    s = sim(world(), period_end=at(30))
    with pytest.raises(SealedPeriod):
        s.m.index_of(at(30))


def test_sim_px_9_mfe_mae():
    r = one(world(over={at(2): bar(at(2), 1000, 1005, 995), at(3): bar(at(3), 1000, 1020, 1000)}))
    assert r["mfe"] == {"points": D("20"), "r": D("2")} and r["mae"] == {"points": D("5"), "r": D("0.5")}


# ---- books and gates §4, §7 --------------------------------------------------------------------------------------

def test_sim_bk_1_and_6_books_are_independent_but_combined_holds_one_position():
    a, b = setup("a"), setup("b", C=at(30), module="breakout_retest")
    s = sim(world())
    assert s.run_book("book:sweep_reclaim", [a], BASE)[0]["kind"] == "trade"
    assert s.run_book("book:breakout_retest", [b], BASE)[0]["kind"] == "trade"
    rb = s.run_book("book:combined", [a, b], BASE)[1]
    assert (rb["kind"], rb["codes"], rb["blocking_trade"]) == ("blocked", ["POSITION_OPEN"], "a")


@pytest.mark.parametrize("stop_bar,blocked", [(9, False), (10, True)])
def test_sim_bk_2_position_open_is_causal(stop_bar, blocked):
    w = world(over={at(stop_bar): bar(at(stop_bar), 1000, 1000, 989)})
    recs = sim(w).run_book("book:fx", [setup("a"), setup("b", C=at(10))], BASE)
    assert recs[0]["exit"]["known_at"] == at(stop_bar + 1)
    assert (recs[1]["kind"] == "blocked") is blocked


def test_sim_bk_3_same_instant_follows_the_recorded_rank():
    recs = sim(world()).run_book("book:fx", [setup("a", rank=1), setup("b", rank=0)], BASE)
    assert [r["candidate"] for r in recs] == ["b", "a"]
    assert recs[1]["codes"] == ["POSITION_OPEN"]


def stops_at(ks):
    return {at(k): bar(at(k), 1000, 1000, 989) for k in ks}


def test_sim_bk_5_daily_stop_minus_3r_inclusive_gross():
    w = world(over=stops_at([2, 12, 22]))
    recs = sim(w).run_book("book:fx", [setup(f"s{i}", C=at(10 * i)) for i in range(4)], BASE)
    assert [r["gross"]["r"] for r in recs[:3]] == [D(-1)] * 3
    assert (recs[3]["codes"], recs[3]["day_realised_r"]) == (["DAILY_LIMIT"], D(-3))
    assert sim(w).run_book("book:fx", [setup(f"s{i}", C=at(10 * i)) for i in range(4)],
                           Variant("S", limits=False))[3]["kind"] == "trade"


def test_sim_bk_5_four_entries_per_trading_day_and_reset():
    wins = {at(k): bar(at(k), 1000, 1020, 1000) for k in (2, 12, 22, 32)}
    nxt = datetime(2026, 3, 4, 10, 0, tzinfo=UTC)
    m1, start, _ = world(over={**wins, at(41): bar(at(41), 1000, 1000, 989)})
    m2, _, end = world(start=nxt - 30 * MIN, minutes=300)
    w = ({**m1, **m2}, start, end)
    ss = [setup(f"s{i}", C=at(10 * i)) for i in range(5)] + [setup("next", C=nxt)]
    recs = sim(w).run_book("book:fx", [setup("cx", C=at(40))] + ss, BASE)
    by = {r["candidate"]: r for r in recs}
    assert by["cx"]["kind"] == "cancelled" or by["cx"]["kind"] == "blocked"
    assert [by[f"s{i}"]["kind"] for i in range(4)] == ["trade"] * 4
    assert by["s4"]["codes"] == ["DAILY_LIMIT"] and by["s4"]["day_entries"] == 4
    assert by["next"]["kind"] == "trade"  # 18:00 New York starts a new trading day


def test_sim_bk_5_cancelled_entries_do_not_count():
    w = world(over={at(0): bar(at(0), 1000, 1000, 989), **{at(k): bar(at(k), 1000, 1020, 1000)
                                                          for k in (12, 22, 32, 42)}})
    recs = sim(w).run_book("book:fx", [setup(f"s{i}", C=at(10 * i)) for i in range(5)], BASE)
    assert recs[0]["kind"] == "cancelled" and [r["kind"] for r in recs[1:]] == ["trade"] * 4


# ---- costs §9 -----------------------------------------------------------------------------------------------------

def test_sim_co_1_to_3_fees_slippage_and_the_net_identity():
    r = one(world(over={at(3): bar(at(3), 1000, 1020, 1000)}))
    assert r["fees"] == {"coindcx-fee-1": {"entry": D("0.1000"), "exit": D("0.1020")},
                         "coindcx-fee-gst-1": {"entry": D("0.118000"), "exit": D("0.120360")}}
    assert r["unknown_costs"] == {"spread": None, "funding": None}
    for x in r["rows"]:
        fees = r["fees"][x["fee_model"]]
        assert x["market_fills"] == 1 and x["slippage_points"] == x["slippage_per_fill"]
        assert r["gross"]["points"] - fees["entry"] - fees["exit"] - x["slippage_points"] == x["net_points"]
        assert x["net_r"] == x["net_points"] / r["one_r"]
    assert len(r["rows"]) == 8
    s = one(world(over={at(3): bar(at(3), 985, 1000, 985)}))
    assert {x["market_fills"] for x in s["rows"]} == {2}  # a gap stop carries slippage on top of the gap


def test_sim_co_4_no_currency_fields():
    r = one(world(over={at(3): bar(at(3), 1000, 1020, 1000)}))
    text = p6.dumps(r).lower()
    for word in ("usd", "inr", "currency", "leverage", "multiplier", "lot"):
        assert f'"{word}' not in text


def test_sim_co_5_truncated_display():
    assert (mx.trunc2(D("1.746")), mx.trunc2(D("-1.746")), mx.trunc2(None)) == ("1.74", "-1.74", "n/a")


# ---- metrics §10 --------------------------------------------------------------------------------------------------

FEES = [n for n, _ in p6.FEE_MODELS]


def book(over, n=3):
    return sim(world(over=over, minutes=900)).run_book("book:fx", [setup(f"s{i}", C=at(200 * i)) for i in range(n)],
                                                      BASE)


WIN, LOSS = (lambda k: {at(k): bar(at(k), 1000, 1020, 1000)}), (lambda k: {at(k): bar(at(k), 1000, 1000, 989)})


def test_sim_me_1_to_4_funnel_outcomes_expectancy_profit_factor():
    recs = book({**WIN(3), **LOSS(203)})  # win, loss, time exit at 1000 (gross 0)
    m = mx.book_metrics(recs, FEES, pl.SLIPPAGE_ROWS, pl.SLICES, boot=None, book="fx")
    f = m["funnel"]
    assert (f["setups"], f["triggered"], f["closed"], f["exit_reasons"]) == (3, 3, 3, {"target": 1, "stop": 1,
                                                                                      "time": 1})
    assert mx.reconcile(recs, m, FEES, pl.SLIPPAGE_ROWS) == []
    g = m["gross"]
    assert (g["wins"], g["losses"], g["breakevens"]) == (1, 1, 1) and g["expectancy_r"] == (D(2) + D(-1)) / 3
    row = m["rows"][0]  # fee 0.01%, slippage 0
    nets = [x["net_r"] for r in recs for x in r["rows"] if x["fee_model"] == FEES[0] and x["slippage_per_fill"] == 0]
    assert row["expectancy_r"] == sum(nets, D(0)) / 3 and row["win_rate"] == D(1) / 3
    assert (row["wins"], row["losses"], row["breakevens"]) == (1, 2, 0)  # the time exit is a net loss (fees)
    only_win = mx.outcome_row([r for r in recs if r["exit"]["reason"] == "target"], FEES[0], D("0.00"))
    assert only_win["profit_factor_r"] == "undefined (no losing trade)"
    only_loss = mx.outcome_row([r for r in recs if r["exit"]["reason"] == "stop"], FEES[0], D("0.00"))
    assert only_loss["profit_factor_r"] == 0 and mx.outcome_row([], FEES[0], D(0))["expectancy_r"] is None


def test_sim_me_2_exact_zero_is_breakeven_and_ends_a_streak():
    assert mx._streak(["loss", "loss", "breakeven", "loss"]) == 2


def test_sim_me_5_drawdown_counts_an_opening_loss_and_orders_ties():
    recs = book({**LOSS(3), **WIN(203)}, n=2)
    row = mx.outcome_row([r for r in recs if r["kind"] == "trade"], FEES[0], D(0))
    first = next(x["net_r"] for x in recs[0]["rows"] if x["fee_model"] == FEES[0] and x["slippage_per_fill"] == 0)
    assert row["max_drawdown_r"]["value"] == -first and row["max_drawdown_r"]["trough_at"] == "s0"
    a = {"exit": {"known_at": T}, "entry": {"at": at(-5)}, "candidate": "z"}
    b = {"exit": {"known_at": T}, "entry": {"at": at(-9)}, "candidate": "y"}
    c = {"exit": {"known_at": T}, "entry": {"at": at(-9)}, "candidate": "x"}
    assert [r["candidate"] for r in mx.ordered([a, b, c])] == ["x", "y", "z"]


def test_sim_me_6_breakeven_slippage_is_exact():
    recs = [r for r in book({**WIN(3), **LOSS(203)}) if r["kind"] == "trade"]
    cs = mx.cost_sensitivity(recs, FEES)[FEES[0]]
    s = cs["breakeven_slippage_points_basis"]
    total = sum((r["gross"]["points"] - r["fees"][FEES[0]]["entry"] - r["fees"][FEES[0]]["exit"]
                 - s * r["rows"][0]["market_fills"] for r in recs), D(0))
    assert abs(total) < D("1e-20")
    assert mx.cost_sensitivity([], FEES)[FEES[0]]["breakeven_slippage_points_basis"] is None


def test_sim_me_7_bootstrap_is_seeded():
    v = [D(i * i) / 7 for i in range(-9, 13)]
    a, b = mx.bootstrap(v, 1, "b", "f", D(0), 500), mx.bootstrap(v, 1, "b", "f", D(0), 500)
    assert a == b and a != mx.bootstrap(v, 2, "b", "f", D(0), 500)
    one_ = mx.bootstrap([D("0.3")], 1, "b", "f", D(0), 50)
    assert one_["lower"] == one_["upper"] == D("0.3") and one_["n"] == 1 and mx.bootstrap([], 1, "b", "f", 0, 9) is None


def test_sim_me_8_and_9_breakdowns_sum_and_reconciliation_catches_a_mutation():
    recs = book({**WIN(3), **LOSS(203)})
    m = mx.book_metrics(recs, FEES, pl.SLIPPAGE_ROWS, pl.SLICES, boot=None, book="fx")
    for sl, groups in m["breakdowns"].items():
        assert sum(g["funnel"]["setups"] for g in groups.values()) == 3, sl
    bad = json.loads(json.dumps(recs, default=str))
    recs[0]["rows"][0]["net_points"] += D("0.01")
    assert any("gross - fees - slippage != net" in x for x in mx.reconcile(recs, m, FEES, pl.SLIPPAGE_ROWS))
    assert bad  # the serialised copy is untouched


def test_sim_me_10_vocabulary_guard():
    assert p6.forbidden_hits({"a": ["fine", {"x": "a clear edge here"}]}) == ["a clear edge here"]
    assert p6.forbidden_hits({"stop_basis": "retest_extreme"}, list(p6.DISCLOSURES)) == []


# ---- determinism and causality §11 ------------------------------------------------------------------------------

def scenario():
    over = {**stops_at([14]), at(73): bar(at(73), 1000, 1020, 1000), at(160): bar(at(160), 1000, 1000, 989)}
    ss = [setup("a"), setup("b", C=at(9)), setup("c", C=at(30)), setup("d", C=at(70)), setup("e", C=at(150))]
    return over, ss


def test_sim_dt_2_truncation_invariance():
    over, ss = scenario()
    full = {r["candidate"]: r for r in sim(world(over=over)).run_book("book:fx", ss, BASE)}
    compared = unresolved = 0
    for cut in (at(5), at(15), at(31), at(74), at(100), at(155)):
        part = sim(world(over=over), data_end=cut).run_book("book:fx", ss, BASE)
        open_at_cut = 0
        for r in part:
            f = full[r["candidate"]]
            if r["kind"] == "unresolved" and r["reason"] == "END_OF_DATA":
                assert f["kind"] == "trade" and f["exit"]["known_at"] > cut  # open at the cut: never closed early
                open_at_cut += 1
            elif r["reads_until"] <= cut:
                assert r == f, (cut, r["candidate"])
                compared += 1
        assert open_at_cut <= 1
        unresolved += open_at_cut
    assert compared >= 8 and unresolved >= 2


def test_sim_dt_3_perturbing_the_future():
    over, ss = scenario()
    full = {r["candidate"]: r for r in sim(world(over=over)).run_book("book:fx", ss, BASE)}
    m1, start, end = world(over=over)
    exit_a = full["a"]["exit"]["known_at"]
    crash = {t: bar(t, 1, 2, 0.5) if t >= exit_a else b for t, b in m1.items()}
    assert sim((crash, start, end)).run_book("book:fx", [ss[0]], BASE)[0] == full["a"]
    b_C = ss[1].C  # b is blocked by a, which is open at b's C; bars from C on cannot unblock it
    rising = {t: bar(t, 1000, 1000, 989) if t >= b_C else x for t, x in m1.items()}
    got = sim((rising, start, end)).run_book("book:fx", ss[:2], BASE)[1]
    assert (got["kind"], got["codes"]) == (full["b"]["kind"], full["b"]["codes"]) == ("blocked", ["POSITION_OPEN"])


def test_sim_dt_4_write_once(tmp_path):
    out = tmp_path / "p6_x"
    p6.publish(out, {"a.json": b"1"})
    assert sorted(p.name for p in out.iterdir()) == ["a.json"]
    with pytest.raises(FileExistsError):
        p6.publish(out, {"b.json": b"2"})


SIM_FILES = ("simulate.py", "metrics.py", "plan.py", "p6.py")
FORBIDDEN_IMPORTS = ("bots.tradegenome_sentinel.modules", "bots.tradegenome_sentinel.facts",
                     "bots.tradegenome_sentinel.live", "bots.tradegenome_sentinel.store",
                     "bots.tradegenome_sentinel.viewer", "bots.xau_screenshot")


@pytest.mark.parametrize("name", SIM_FILES)
def test_sim_dt_6_isolation(name):
    tree = ast.parse((Path(p6.__file__).parent / name).read_text(encoding="utf-8"))
    names = [a.name for n in ast.walk(tree) if isinstance(n, ast.Import) for a in n.names]
    names += [n.module for n in ast.walk(tree) if isinstance(n, ast.ImportFrom) and n.module]
    assert not [x for x in names if x.startswith(FORBIDDEN_IMPORTS)]
    assert "bots.tradegenome_sentinel.research.replay" not in names  # replay imports the modules


# ---- inputs, plan and eligibility §2, §3, §11.1 -----------------------------------------------------------------

def test_sim_in_2_plan_hash():
    plan = {"a": 1, "b": {"x": D("0.10"), "y": [1, 2]}}
    assert pl.plan_hash(plan) == pl.plan_hash({"b": {"y": [1, 2], "x": D("0.10")}, "a": 1})
    assert pl.plan_hash(plan) != pl.plan_hash({**plan, "a": 2})


def mini_plan(ledger: Path, summary: dict, to="2026-06-24T00:00:00+05:30"):
    return {"inputs": {"ledger_sha256": pl.sha256_file(ledger), "summary_identity": pl.summary_identity(summary),
                       "engine": "eng-0.2", "modules": {"m": "h"}},
            "period": {"from": "2026-02-19T00:00:00+05:30", "to": to}}


def test_sim_in_1_and_3_refusals(tmp_path):
    ledger = tmp_path / "ledger.jsonl"
    ledger.write_bytes(b'{"seq":0}\n')
    summary = {"ledger_sha256": pl.sha256_file(ledger), "versions": {"engine": "eng-0.2", "modules": {"m": "h"}},
               "seconds": 900}
    validation = datetime(2026, 6, 24, tzinfo=UTC) - timedelta(hours=5, minutes=30)
    plan = mini_plan(ledger, summary)
    pl.verify(plan, ledger_path=ledger, summary={**summary, "seconds": 12}, validation_start=validation)
    ledger.write_bytes(b'{"seq":1}\n')
    with pytest.raises(pl.PlanRefused, match="LEDGER_SHA"):
        pl.verify(plan, ledger_path=ledger, summary=summary, validation_start=validation)
    ledger.write_bytes(b'{"seq":0}\n')
    with pytest.raises(pl.PlanRefused, match="SEALED"):
        pl.verify(mini_plan(ledger, summary, to="2026-06-24T00:01:00+05:30"), ledger_path=ledger, summary=summary,
                  validation_start=validation)


def ledger_bits(direction="long", levels=None, module=("sweep_reclaim", "sr-0.2", "e1d1ace3149f3a95")):
    lv = levels or {"entry_ref": "1000", "stop": "990", "targets": [{"price": "1020", "basis": "f"}], "stop_basis": "x"}
    cands = {"c": {"candidate": {"id": "c", "module_id": module[0], "module_version": module[1],
                                 "params_hash": module[2], "direction": direction, "anchors": ["a"], "phase": "take"}}}
    act = {"candidate": "c", "t": T.isoformat(), "seq": 7, "levels": lv, "evidence": [], "to": ["ACTIONABLE", "x"]}
    assess = {T.isoformat(): {"ranked": ["c"], "risk": {"c": {"room": "20"}}}}
    return cands, [act], assess


def test_sim_el_1_eligibility():
    cands, acts, assess = ledger_bits()
    setups, excluded = p6.setups_from(cands, acts, assess, {}, pl.MODULES)
    assert len(setups) == 1 and excluded == [] and setups[0].ledger_seq == 7
    cands, acts, assess = ledger_bits(module=("other", "x-0.1", "h"))
    setups, excluded = p6.setups_from(cands, acts, assess, {}, pl.MODULES)
    assert setups == [] and excluded[0]["codes"] == ["MODULE_NOT_IN_PLAN"]
    with pytest.raises(LedgerDefect, match="EL-2"):
        cands, acts, assess = ledger_bits()
        p6.setups_from(cands, acts * 2, assess, {}, pl.MODULES)
    with pytest.raises(LedgerDefect, match="EL-3"):
        p6.setups_from(*ledger_bits(direction="short"), {}, pl.MODULES)


def test_sim_el_2_risk_at_c_must_reproduce():
    s = setup()
    with pytest.raises(LedgerDefect, match="RISK_MISMATCH"):
        p6.check_risk_at_c([s], lambda C: D("4"), cx.RISK_POLICY)


def test_record_has_one_entry_per_setup_and_reads_nothing_past_its_exit():
    over, ss = scenario()
    recs = sim(world(over=over)).run_book("book:fx", ss, BASE)
    assert sorted(r["candidate"] for r in recs) == sorted(s.candidate for s in ss)
    for r in recs:
        if r["kind"] == "trade":
            assert r["reads_until"] == r["exit"]["known_at"]
    assert hashlib.sha256(p6.dumps(recs).encode()).hexdigest() == hashlib.sha256(
        p6.dumps(sim(world(over=over)).run_book("book:fx", ss, BASE)).encode()).hexdigest()  # SIM-DT-1 (fixture)
