"""Natural gas FVG after CHoCH, live signals (alerts/ngfvg.py, doc 58): the book's stages and the alert pass's messages."""
from __future__ import annotations

import sys
from datetime import UTC, datetime
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parents[3]))

from bots.tradegenome_sentinel.alerts import ngfvg  # noqa: E402

DAY0 = int(datetime(2026, 11, 9, tzinfo=UTC).timestamp() * 1000)  # a Monday, 05:30 IST
MIN = 60_000


def minutes_flat(count, price=3.0):
    return [(DAY0 + i * MIN, price, price + 0.001, price - 0.001, price) for i in range(count)]


def sig(fvg, s=1, level=2.95, at=None, end_i=None, count=None, cancel=None):
    at = at if at is not None else DAY0 + 40_000_000
    return {"s": s, "at": at, "t": at - 900_000, "price": 2.99, "level": level, "day": DAY0, "end_i": end_i if end_i is not None else count, "cancel_ms": cancel, "fvg": fvg}


def fvg(ready, low=2.99, high=3.01):
    return {"gap": round((high - low) / ngfvg.NATGAS.tick), "low": low, "high": high, "candle": ready - 2 * ngfvg.M3, "ready": ready, "rule_b": True}


def test_no_fvg_waits_then_ends():
    rows = minutes_flat(10)
    times = [m[0] for m in rows]
    assert ngfvg.book(rows, times, [sig(None, count=10)])[0]["stage"] == "waiting"
    assert ngfvg.book(rows, times, [sig(None, end_i=5, count=10)])[0]["stage"] == "none"


def test_touch_before_18_00_is_no_trade():
    rows = minutes_flat(800, 3.0)
    times = [m[0] for m in rows]
    x = ngfvg.book(rows, times, [sig(fvg(DAY0 + 5 * MIN), at=DAY0 + MIN, count=800)])[0]
    assert x["stage"] == "dead" and x["touch_ms"] == DAY0 + 5 * MIN


def test_setup_waits_for_the_session():
    rows = minutes_flat(600, 3.2)
    times = [m[0] for m in rows]
    x = ngfvg.book(rows, times, [sig(fvg(DAY0 + 5 * MIN), at=DAY0 + MIN, count=600)])[0]
    assert x["stage"] == "setup" and x["entry"] == 3.0 and x["stop"] == 2.949 and x["target"] == 3.051 and x["ticks"] == 51


def test_fill_in_session_then_target():
    n = int(ngfvg.OPEN_AFTER / MIN)
    rows = minutes_flat(n, 3.2) + [(DAY0 + n * MIN, 3.0, 3.0, 2.998, 3.0), (DAY0 + (n + 1) * MIN, 3.0, 3.06, 3.0, 3.05)]
    times = [m[0] for m in rows]
    x = ngfvg.book(rows, times, [sig(fvg(DAY0 + 5 * MIN), at=DAY0 + MIN, count=len(rows))])[0]
    assert x["stage"] == "closed" and x["exit_kind"] == "target" and x["fill_ms"] == DAY0 + n * MIN
    assert 0.9 < x["r"] < 1


def test_stop_and_target_in_one_minute_is_the_stop():
    n = int(ngfvg.OPEN_AFTER / MIN)
    rows = minutes_flat(n, 3.2) + [(DAY0 + n * MIN, 3.0, 3.0, 2.998, 3.0), (DAY0 + (n + 1) * MIN, 3.0, 3.06, 2.94, 3.0)]
    times = [m[0] for m in rows]
    x = ngfvg.book(rows, times, [sig(fvg(DAY0 + 5 * MIN), at=DAY0 + MIN, count=len(rows))])[0]
    assert x["exit_kind"] == "stop" and x["r"] < -1


def test_one_trade_at_a_time():
    n = int(ngfvg.OPEN_AFTER / MIN)
    rows = minutes_flat(n, 3.2) + [(DAY0 + (n + i) * MIN, 3.0, 3.0, 2.998, 3.0) for i in range(4)]
    times = [m[0] for m in rows]
    one = sig(fvg(DAY0 + 5 * MIN), at=DAY0 + MIN, count=len(rows))
    two = sig(fvg(DAY0 + 6 * MIN), at=DAY0 + 2 * MIN, count=len(rows))
    got = ngfvg.book(rows, times, [one, two])
    assert [x["stage"] for x in got] == ["open", "skipped"]


def test_first_limit_to_fill_takes_the_slot_not_the_oldest_signal():
    n = int(ngfvg.OPEN_AFTER / MIN)
    rows = minutes_flat(n, 3.2)
    rows += [(DAY0 + n * MIN, 3.0, 3.0, 2.998, 3.0)]  # reaches the newer signal's limit at 3.000
    rows += [(DAY0 + (n + 1) * MIN, 3.0, 3.0, 2.99, 2.99)]  # later reaches the older signal's limit at 2.992
    rows += [(DAY0 + (n + 2) * MIN, 2.99, 2.995, 2.985, 2.99)]
    times = [m[0] for m in rows]
    older = sig(fvg(DAY0 + 5 * MIN, low=2.985, high=2.999), at=DAY0 + MIN, count=len(rows), level=2.90)
    newer = sig(fvg(DAY0 + 6 * MIN), at=DAY0 + 2 * MIN, count=len(rows))
    got = ngfvg.book(rows, times, [older, newer])
    assert got[0]["entry"] == 2.992 and got[1]["entry"] == 3.0
    assert [got[0]["stage"], got[1]["stage"]] == ["skipped", "open"]


def test_past_has_the_tracker_shape(monkeypatch):
    n = int(ngfvg.OPEN_AFTER / MIN)
    rows = minutes_flat(n, 3.2) + [(DAY0 + n * MIN, 3.0, 3.0, 2.998, 3.0), (DAY0 + (n + 1) * MIN, 3.0, 3.06, 3.0, 3.05)]
    times = [m[0] for m in rows]
    monkeypatch.setattr(ngfvg.NATGAS, "structure", lambda minutes: (rows, [], {}, {}))
    monkeypatch.setattr(ngfvg.NATGAS, "signals", lambda *a: ([sig(fvg(DAY0 + 5 * MIN), at=DAY0 + MIN, count=len(rows))], times))
    x = ngfvg.past({})["setups"][0]
    assert x["side"] == "long" and x["status"] == "win" and x["entry"] == "3.000" and x["stop"] == "2.949" and x["exit"] == "3.051" and not x["skipped"]
    assert x["entry_ms"] == DAY0 + n * MIN and float(x["net_usd"]) > 0 and abs(float(x["net_usd"]) - float(x["net_pts"]) * 100) < 0.01


def test_thursday_report_window():
    thursday = int(datetime(2026, 11, 12, 15, 20, tzinfo=UTC).timestamp() * 1000)  # 10:20 New York
    assert ngfvg.blackout(thursday)
    assert not ngfvg.blackout(thursday + 3_600_000)
    assert not ngfvg.blackout(thursday - 3 * 86_400_000)


def test_report_window_warning_in_messages():
    thursday = int(datetime(2026, 11, 12, tzinfo=UTC).timestamp() * 1000)
    x = {"side": "buy", "at": thursday, "broke": 2.99, "low": 2.99, "high": 3.01, "gap": 20, "entry": 3.0, "stop": 2.949, "target": 3.051, "ticks": 51, "open_ms": thursday + ngfvg.OPEN_AFTER, "rule_b": False}
    a, z = ngfvg.report_window(thursday)
    assert ngfvg.ist(a) == "20:45" and ngfvg.ist(z) == "21:15"
    assert "pull the limit from 20:45 to 21:15 IST" in ngfvg.setup_text("NATGAS", x, thursday)
    assert "do not place the limit until 21:15 IST" in ngfvg.setup_text("NATGAS", x, a + MIN)
    assert "GAS REPORT" not in ngfvg.setup_text("NATGAS", x, z + MIN) and "THURSDAY" not in ngfvg.setup_text("NATGAS", x, z + MIN)
    assert "THURSDAY GAS REPORT" in ngfvg.place_text("NATGAS", x)
    assert "PULL your limit at 3.000" in ngfvg.report_pull_text("NATGAS", x) and "PLACE the limit back" in ngfvg.report_back_text("NATGAS", x)
    monday = {**x, "open_ms": DAY0 + ngfvg.OPEN_AFTER}
    assert "GAS REPORT" not in ngfvg.setup_text("NATGAS", monday, DAY0)


def test_pass_sends_pull_and_back_once(monkeypatch):
    from bots.tradegenome_sentinel.alerts import __main__ as A
    from bots.tradegenome_sentinel.alerts import store

    thursday = int(datetime(2026, 11, 12, tzinfo=UTC).timestamp() * 1000)
    a, z = ngfvg.report_window(thursday)
    sent = []
    monkeypatch.setattr(A, "fire", lambda m, kind, title, text, url, root, push=True, settings=None, now=None, where=None, **ids: sent.append(ids["event"]))
    monkeypatch.setattr(A, "mark", lambda *x, **y: {"url": "", "at_ms": 0, "tf": "3M", "levels": []})
    m = store.MARKETS["natgas"]
    state = {"ngfvg": {"sent": [], "started_ms": thursday}}

    def walk(minute):
        count = (minute - thursday) // MIN + 1
        rows = [(thursday + i * MIN, 3.2, 3.201, 3.199, 3.2) for i in range(count)]
        monkeypatch.setattr(ngfvg.NATGAS, "structure", lambda minutes: (rows, [], {}, {}))
        monkeypatch.setattr(ngfvg.NATGAS, "signals", lambda *x: ([{**sig(fvg(thursday + 5 * MIN), at=thursday + MIN, count=count), "day": thursday}], [r[0] for r in rows]))
        A._ngfvg_seen.clear()
        A._ngfvg_newest.clear()
        A.pass_ngfvg(m, state, {}, datetime.fromtimestamp((minute + MIN) / 1000, UTC), store.ROOT, {minute: ()})

    walk(thursday + 10 * MIN)
    assert sent == ["setup"]
    walk(thursday + ngfvg.OPEN_AFTER)
    assert sent == ["setup", "place"]
    walk(a - ngfvg.REPORT_WARN_MS)
    assert sent == ["setup", "place", "gas report"]
    walk(a + 2 * MIN)
    assert sent == ["setup", "place", "gas report"]
    walk(z)
    assert sent == ["setup", "place", "gas report", "limit back"]
    walk(z + 3 * MIN)
    assert sent == ["setup", "place", "gas report", "limit back"]


def test_crude_has_its_own_numbers():
    e = ngfvg.CRUDE
    wednesday = int(datetime(2026, 11, 11, tzinfo=UTC).timestamp() * 1000)
    a, z = e.report_window(wednesday)
    assert ngfvg.ist(a) == "20:45" and ngfvg.ist(z) == "21:15" and e.blackout(a) and not ngfvg.NATGAS.blackout(a)
    assert e.report_window(wednesday + 86_400_000) is None
    rows = [(DAY0 + i * MIN, 88.5, 88.51, 88.49, 88.5) for i in range(800)]
    times = [m[0] for m in rows]
    g = {"s": 1, "at": DAY0 + MIN, "t": DAY0 - 899_000, "price": 88.0, "level": 87.0, "day": DAY0, "end_i": 800, "cancel_ms": None, "fvg": {"gap": 10, "low": 87.9, "high": 88.0, "candle": DAY0, "ready": DAY0 + 5 * MIN, "rule_b": True}}
    x = e.book(rows, times, [g])[0]
    assert x["entry"] == 87.95 and x["stop"] == 86.99 and x["target"] == 88.91 and x["ticks"] == 96 and x["stage"] == "setup"
    text = e.setup_text("CRUDE", x, DAY0)
    assert "87.95" in text and "86.99" in text and "at 3 qty" in text and "GAS" not in text


def test_a_session_book_uses_its_own_hours():
    n = 2 * 60
    rows = minutes_flat(n, 3.2) + [(DAY0 + n * MIN, 3.0, 3.0, 2.998, 3.0)] + [(DAY0 + (n + 1 + i) * MIN, 3.0, 3.001, 2.999, 3.0) for i in range(3)]
    times = [m[0] for m in rows]
    g = sig(fvg(DAY0 + 5 * MIN), at=DAY0 + MIN, count=len(rows))
    assert ngfvg.NATGAS.book(rows, times, [g])[0]["stage"] == "dead"
    assert ngfvg.NATGAS.book(rows, times, [g], session="05:30-13:30")[0]["stage"] == "open"
    assert ngfvg.NATGAS.book(rows, times, [g], rule="B")[0]["stage"] == "waiting"  # no rule B FVG yet, and the day is not over


def test_messages_name_the_levels():
    x = {"side": "buy", "at": DAY0, "broke": 2.99, "low": 2.99, "high": 3.01, "gap": 20, "entry": 3.0, "stop": 2.949, "target": 3.051, "ticks": 51, "open_ms": DAY0 + ngfvg.OPEN_AFTER, "rule_b": False}
    text = ngfvg.setup_text("NATGAS", x, DAY0)
    assert "WAIT" in text and "3.000" in text and "2.949" in text and "3.051" in text and "no orders" in text
    assert "PLACE NOW" in ngfvg.setup_text("NATGAS", x, DAY0 + ngfvg.OPEN_AFTER + MIN)


def test_every_message_opens_with_the_direction():
    x = {"side": "sell", "at": DAY0, "broke": 3.01, "low": 2.99, "high": 3.01, "gap": 20, "entry": 3.0, "stop": 3.051, "target": 2.949, "ticks": 51, "open_ms": DAY0 + ngfvg.OPEN_AFTER, "rule_b": False,
         "fill_ms": DAY0, "touch_ms": DAY0, "cancel_ms": DAY0, "exit_ms": DAY0, "exit_kind": "stop", "px": 3.051, "r": -1.0, "usdt": -5.1}
    e = ngfvg.NATGAS
    score = {"trades": 1, "won": 0, "net_r": -1.0}
    texts = [e.setup_text("NATGAS", x, DAY0), e.place_text("NATGAS", x), e.filled_text("NATGAS", x), e.result_text("NATGAS", x, score), e.cancelled_text("NATGAS", x),
             e.dead_text("NATGAS", x), e.skipped_text("NATGAS", x)]
    assert all(t.startswith("\U0001F534 SELL NATGAS: ") for t in texts)
    assert e.setup_text("NATGAS", {**x, "side": "buy"}, DAY0).startswith("\U0001F7E2 BUY NATGAS: ")
    assert "\nEntry limit 3.000\nSL 3.051 (51 ticks)\nTarget 2.949 (1R)\n" in texts[1]


def test_past_all_trades_every_signal_at_any_hour(monkeypatch):
    """Doc 76: the all-session book fills a touch before 18:00 IST and lets a second signal trade beside the first."""
    rows = minutes_flat(10, 3.2) + [(DAY0 + (10 + i) * MIN, 3.0, 3.0, 2.998, 3.0) for i in range(4)]
    times = [m[0] for m in rows]
    one = sig(fvg(DAY0 + 5 * MIN), at=DAY0 + MIN, count=len(rows))
    two = sig(fvg(DAY0 + 6 * MIN), at=DAY0 + 2 * MIN, count=len(rows))
    assert [x["stage"] for x in ngfvg.book(rows, times, [one, two])] == ["dead", "dead"]
    got = ngfvg.book(rows, times, [one, two], session="All day", exclusive=False)
    assert [x["stage"] for x in got] == ["open", "open"] and got[0]["fill_ms"] == DAY0 + 10 * MIN
    monkeypatch.setattr(ngfvg.NATGAS, "structure", lambda minutes: (rows, [], {}, {}))
    monkeypatch.setattr(ngfvg.NATGAS, "signals", lambda *a: ([one, two], times))
    assert len(ngfvg.NATGAS.past_all({})["setups"]) == 2 and ngfvg.NATGAS.past({})["setups"] == []


def test_pass_alerts_every_session_after_all_from(monkeypatch):
    """Doc 76: a new signal touching at 05:40 IST is PLACE NOW + filled, tagged outside the tested window; one older than
    all_from_ms keeps rule A (touched before 18:00, never sent)."""
    from bots.tradegenome_sentinel.alerts import __main__ as A
    from bots.tradegenome_sentinel.alerts import store

    texts = []
    monkeypatch.setattr(A, "fire", lambda m, kind, title, text, url, root, push=True, settings=None, now=None, where=None, **ids: texts.append((ids["event"], text)))
    monkeypatch.setattr(A, "mark", lambda *x, **y: {"url": "", "at_ms": 0, "tf": "3M", "levels": []})
    m = store.MARKETS["natgas"]
    rows = minutes_flat(10, 3.2) + [(DAY0 + (10 + i) * MIN, 3.0, 3.0, 2.998, 3.0) for i in range(3)]
    old, new = sig(fvg(DAY0 + 5 * MIN), at=DAY0 + MIN, count=len(rows)), sig(fvg(DAY0 + 6 * MIN), at=DAY0 + 3 * MIN, count=len(rows))
    monkeypatch.setattr(ngfvg.NATGAS, "structure", lambda minutes: (rows, [], {}, {}))
    monkeypatch.setattr(ngfvg.NATGAS, "signals", lambda *x: ([old, new], [r[0] for r in rows]))
    state = {"ngfvg": {"sent": [], "started_ms": DAY0, "all_from_ms": DAY0 + 2 * MIN}}
    A._ngfvg_seen.clear()
    A._ngfvg_newest.clear()
    A.pass_ngfvg(m, state, {}, datetime.fromtimestamp((DAY0 + 13 * MIN) / 1000, UTC), store.ROOT, {rows[-1][0]: ()})
    events = [e for e, _ in texts]
    assert events == ["setup", "filled"] and all(new["at"] == int(k.split("|")[0]) for k in state["ngfvg"]["sent"])
    place = texts[0][1]
    assert "PLACE NOW" in place and "Cancel at 05:30 IST" in place and "outside the tested 18:00-23:00 IST window" in place
    assert "🕘 Session" in texts[1][1] and state["ngfvg"]["score_all"]["trades"] == 0


def test_show_names_each_line_and_draws_the_choch_and_the_fvg():
    """Owner 18 Nov: from the Telegram button the chart says what each line is and draws the setup."""
    from bots.tradegenome_sentinel.alerts import __main__ as loop
    from bots.tradegenome_sentinel.alerts import store
    w = loop.mark(store.MARKETS["cl"], 1794997980000, "3M", [83.4, 82.48, 84.32], ["Entry", "SL", "Target"])
    assert w["level_names"] == ["Entry", "SL", "Target"] and w["url"].endswith("&levels=83.4,82.48,84.32&names=Entry%2CSL%2CTarget")
    assert "view=trading" in w["url"]
    x = {"key": "1794996900000", "side": "buy", "s": 1, "at": 1794996900000, "t": 1794996000000, "broke": 83.42, "level": 82.49,
         "ref": 1794988800000, "origin": 1794990600000,
         "low": 83.39, "high": 83.42, "gap": 3, "candle": 1794997620000, "ready": 1794997980000, "entry": 83.4, "stop": 82.48, "target": 84.32}
    st = loop.ngfvg_story(ngfvg.for_market("cl"), x)
    # the swing broken (13:30 IST lower high), the swing low (14:00), the CHoCH on the last 3M candle of the 15M 15:30
    # candle (15:42) whose close broke 83.42, the FVG
    assert [mk["text"] for mk in st["marks"]] == ["LH 83.42", "low 82.49", "CHoCH ↑", "FVG"]
    assert st["marks"][2]["ms"] == 1794996000000 + 12 * 60_000 and "15:30–15:45 IST closed above 83.42" in st["marks"][2]["tip"]
    assert st["segments"] == [{"from_ms": 1794988800000, "to_ms": 1794996900000, "price": "83.42", "name": "CHoCH level 83.42"}]
    assert st["boxes"] == [{"from_ms": 1794997440000, "to_ms": 1794997980000, "low": "83.39", "high": "83.42", "name": "3M FVG 83.39–83.42"}]


# ---- rule A2 (owner 1 Dec 2026): a pending limit is VOID once price touches the target before it fills ---------------
DAYV = int(datetime(2026, 12, 7, tzinfo=UTC).timestamp() * 1000)  # a Monday after A2 starts, 05:30 IST


def _sig_on(day, ready, count):
    return {"s": 1, "at": day + MIN, "t": day + MIN - 900_000, "price": 2.99, "level": 2.95, "day": day, "end_i": count, "cancel_ms": None,
            "fvg": {"gap": 20, "low": 2.99, "high": 3.01, "candle": ready - 2 * ngfvg.M3, "ready": ready, "rule_b": True}}


def _target_then_fill(day):
    """Price above the limit 3.000, touches the target 3.051 first, then comes back to fill."""
    rows = [(day + i * MIN, 3.02, 3.021, 3.019, 3.02) for i in range(10)]
    rows += [(day + 10 * MIN, 3.02, 3.06, 3.02, 3.05), (day + 11 * MIN, 3.0, 3.0, 2.998, 3.0)]
    return rows


def test_a2_void_when_the_target_is_touched_before_the_fill():
    rows = _target_then_fill(DAYV)
    x = ngfvg.book(rows, [r[0] for r in rows], [_sig_on(DAYV, DAYV + 5 * MIN, len(rows))], session=ngfvg.ALL_DAY, exclusive=False)[0]
    assert x["stage"] == "void" and x["void_ms"] == DAYV + 10 * MIN and "fill_ms" not in x


def test_a2_does_not_touch_setups_before_1_dec():
    rows = _target_then_fill(DAY0)
    x = ngfvg.book(rows, [r[0] for r in rows], [_sig_on(DAY0, DAY0 + 5 * MIN, len(rows))], session=ngfvg.ALL_DAY, exclusive=False)[0]
    assert x["stage"] != "void" and x.get("fill_ms") == DAY0 + 11 * MIN


def test_a2_cards_tell_pending_entered_and_void():
    rows = _target_then_fill(DAYV)
    x = ngfvg.book(rows, [r[0] for r in rows], [_sig_on(DAYV, DAYV + 5 * MIN, len(rows))], session=ngfvg.ALL_DAY, exclusive=False)[0]
    x["all_day"] = True
    pending = ngfvg.setup_text("NATGAS", x, x["ready"])
    assert "PENDING" in pending and "NOT in the trade" in pending and "VOID" in pending and "PLACE NOW" in pending
    void = ngfvg.void_text("NATGAS", x)
    assert "VOID" in void and "CANCEL your limit at 3.000" in void and "target 3.051" in void
    assert "ENTERED" in ngfvg.filled_text("NATGAS", {**x, "fill_ms": DAYV + 11 * MIN})


def test_a2_pass_sends_void_and_the_lines_start_at_the_setup(monkeypatch):
    from bots.tradegenome_sentinel.alerts import __main__ as A
    from bots.tradegenome_sentinel.alerts import store

    sent = []
    monkeypatch.setattr(A, "fire", lambda m, kind, title, text, url, root, push=True, settings=None, now=None, where=None, **ids: sent.append((ids["event"], text, where)))
    m = store.MARKETS["natgas"]
    rows = _target_then_fill(DAYV)
    s = _sig_on(DAYV, DAYV + 5 * MIN, len(rows))
    monkeypatch.setattr(ngfvg.NATGAS, "structure", lambda minutes: (rows, [], {}, {}))
    monkeypatch.setattr(ngfvg.NATGAS, "signals", lambda *x: ([s], [r[0] for r in rows]))
    state = {"ngfvg": {"sent": [], "started_ms": DAYV, "all_from_ms": DAYV}}
    A._ngfvg_seen.clear()
    A._ngfvg_newest.clear()
    A.pass_ngfvg(m, state, {}, datetime.fromtimestamp((DAYV + 12 * MIN) / 1000, UTC), store.ROOT, {rows[-1][0]: ()})
    assert [e for e, _, _ in sent] == ["setup", "void"]
    where = sent[0][2]
    assert where["levels_from_ms"] == DAYV + 5 * MIN and "&from=" in where["url"] and where["level_names"][0] == "Pending limit"
    void_where = sent[1][2]
    assert void_where["levels_to_ms"] == DAYV + 10 * MIN and "&to=" in void_where["url"] and "levels_to_ms" not in where


# ---- doc 102 (owner 1 Dec 2026): the story contract — phases, numbered steps on candles, only actions ring ----------
def _void_story():
    rows = _target_then_fill(DAYV)
    x = ngfvg.book(rows, [r[0] for r in rows], [_sig_on(DAYV, DAYV + 5 * MIN, len(rows))], session=ngfvg.ALL_DAY, exclusive=False)[0]
    return ngfvg.NATGAS.story(x, {}, {}, rows[-1][0], rows)


def test_doc102_story_contract():
    st = _void_story()
    steps = [s for s in st["steps"] if s.get("n")]
    assert st["numbered"] and st["phases"] == ["forming", "setup", "pending", "entered", "ended"]
    assert [s["n"] for s in steps] == list(range(1, len(steps) + 1))
    assert all(s["phase"] in st["phases"] and (s.get("at") or s["ms"]) and s.get("now") for s in steps)
    assert all((s.get("at") or s["ms"]) <= (t.get("at") or t["ms"]) for s, t in zip(steps, steps[1:]))  # story order
    assert steps[0]["phase"] == "forming" and steps[-1]["phase"] == "ended" and st["phase"] == "ended"
    assert all(lv.get("from_ms") for lv in st["levels"])  # every level starts at a candle


def test_doc102_only_actions_ring():
    steps = [s for s in _void_story()["steps"] if s.get("n")]
    assert {s["phase"] for s in steps if s["ring"]} <= {"pending", "entered", "ended"}
    assert not any(s["ring"] for s in steps if s["phase"] in ("forming", "setup"))
    pend = next(s for s in steps if s["phase"] == "pending" and s["ring"])
    assert pend["now"].startswith("ACTION: place a BUY LIMIT") and "not in the trade" in pend["now"]
    assert steps[-1]["now"].startswith("ACTION: cancel your limit")


def test_doc102_trading_chip_phase_now_story():
    """Doc 102 stage 2: the coach setup's chip — phase, one NOW sentence, the story it opens."""
    from bots.tradegenome_sentinel.coach import setups as cs
    st = {"last": [{"key": "1796091300000", "s": 1, "stage": "setup", "at": 1796091300000, "close_ms": 1796169600000, "ready": 1796091480000,
                    "entry": 82.86, "stop": 82.45, "target": 83.27, "low": 82.83, "high": 82.9, "gap": 7, "broke": 82.8, "open_ms": 1796083200000, "all_day": True}]}
    j = cs.ngfvg_setups(st, "cl", 1796092000000)[0].to_json()
    assert j["phase"] == "pending" and j["story"] == "ngfvg|1796091300000"
    assert j["now"] == "ACTION: place a BUY LIMIT at 82.86 · SL 82.45 · target 83.27. Not in the trade until it fills."
    st["last"][0]["stage"] = "waiting"
    j = cs.ngfvg_setups(st, "cl", 1796092000000)[0].to_json()
    assert j["phase"] == "setup" and "Waiting for a gap" in j["now"]
