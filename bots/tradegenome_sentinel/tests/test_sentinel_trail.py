"""Trailing SL (trail/, 64_TRAILING_SL.md): the styles only tighten and never pass the price, the replay reproduces a
rule's own record, and the live job moves the SL only by the armed style, follows the switch, and hands over to the owner."""
import json

import pytest

from bots.tradegenome_sentinel.protect import core
from bots.tradegenome_sentinel.trail import live, replay, styles

MIN = 60_000
T0 = 1793955000000 // (15 * MIN) * (15 * MIN)  # a 15M boundary
PIN = "482916"


# ---- the styles ----------------------------------------------------------------------------------------------------------


def test_rsteps_moves_at_each_full_r():
    f = lambda best: styles.candidate("rsteps", "xau", "long", 100.0, 10.0, best)  # noqa: E731
    assert f(109.9) is None and f(110.0) == 100.0 and f(125) == 110.0 and f(130) == 120.0
    assert styles.candidate("rsteps", "xau", "short", 100.0, 10.0, 80.0) == 90.0


def test_candle_waits_for_1r_and_never_goes_below_entry():
    bar = (111.0, 112.0, 99.0, 111.5)
    assert styles.candidate("candle", "xau", "long", 100.0, 10.0, 105.0, bar) is None
    assert styles.candidate("candle", "xau", "long", 100.0, 10.0, 112.0, bar) == 100.0  # 99 - 1 is below entry
    assert styles.candidate("candle", "xau", "long", 100.0, 10.0, 115.0, (114, 115, 108, 114)) == 107.0
    assert styles.candidate("candle", "xau", "short", 100.0, 10.0, 88.0, (89, 92, 88, 89)) == 93.0


def test_distance_and_rule():
    assert styles.candidate("distance", "xau", "long", 100.0, 10.0, 125.0) == 115.0
    assert styles.candidate("rule", "xau", "long", 100.0, 10.0, 125.0, rule_stop=104.5) == 104.5


@pytest.mark.parametrize("sl, close, expect", [
    (90.0, 125.0, 115.0),   # tighter and below the price: moves
    (116.0, 125.0, None),   # would be wider: stays
    (90.0, 114.0, None),    # at or past the price: stays
])
def test_next_stop_only_tightens_and_never_passes_the_price(sl, close, expect):
    assert styles.next_stop("distance", "xau", "long", 100.0, 10.0, sl, 125.0, close) == expect


# ---- the replay ------------------------------------------------------------------------------------------------------------


def test_fixed_replay_matches_the_rule_record():
    keys = [T0 + i * MIN for i in range(5)]
    mins = {keys[0]: (100, 101, 99.5, 100.5), keys[1]: (100.5, 104, 100, 103), keys[2]: (103, 110.5, 102, 110)}
    keys = sorted(mins)
    row = {"side": "long", "entry": "100", "stop": "95", "target": "110", "entry_ms": keys[0], "exit": "110", "net_pts": "9.5"}
    sim = replay.simulate(keys, mins, "xau", row, None, True)
    assert sim["kind"] == "target" and sim["net"] == pytest.approx(9.5)


def test_replay_takes_the_stop_when_both_are_inside_one_minute():
    mins = {T0: (100, 111, 94, 100)}
    row = {"side": "long", "entry": "100", "stop": "95", "target": "110", "entry_ms": T0, "exit": "95", "net_pts": "-5.5"}
    assert replay.simulate([T0], mins, "xau", row, None, True)["kind"] == "stop"


def test_replay_trail_locks_entry_after_1r():
    mins = {T0: (100, 106, 100, 105), T0 + MIN: (105, 106, 99, 99.5)}
    row = {"side": "long", "entry": "100", "stop": "95", "target": "", "entry_ms": T0, "exit": "95", "net_pts": "-5.5"}
    sim = replay.simulate(sorted(mins), mins, "xau", row, "rsteps", False)
    assert sim["kind"] == "stop" and sim["net"] == pytest.approx(-0.5) and sim["moves"] == 1  # out at entry, minus costs


# ---- the live job ---------------------------------------------------------------------------------------------------------


class World:
    def __init__(self, tmp_path, mode="live", style="rsteps", side="short"):
        self.tmp = tmp_path
        pst = core.load(tmp_path / "p.json")
        pst["close_mode"] = mode
        core.set_pin(pst, PIN)
        core.save(pst, tmp_path / "p.json", T0)
        self.now = T0 + MIN
        self.bars = {}
        self.sl = 4100.0
        self.size = -0.002 if side == "short" else 0.002
        self.last = "4075.00"
        self.calls, self.placed, self.rule = [], [], None
        live.request("arm", tmp_path / "req.jsonl", id="t1", market="xau", pair="B-XAU_USDT", label="GOLD", side=side, qty="0.002",
                     entry="4079.74", sl="4100.0" if side == "short" else "4060.0", style=style, rule_key="k1")
        reads = {"positions": lambda pair: [{"id": "pos1", "pair": pair, "active_pos": self.size, "stop_loss_trigger": self.sl}] if self.size else [],
                 "prices": lambda: {"B-XAU_USDT": {"last": self.last}}}
        self.tr = live.Trailer(self.api, "t", "42", tmp_path / "trail.json", tmp_path / "req.jsonl", tmp_path / "p.json",
                               tmp_path / "a.jsonl", reads, self.place, lambda m, a, b: {t: v for t, v in self.bars.items() if a <= t < b},
                               lambda tr: self.rule, lambda m, now: None, lambda: self.now)
        self.tr.cycle()  # the job picks the arm up; the trail starts with the next closed minute
        self.now += MIN

    def api(self, token, method, params):
        self.calls.append((method, params))
        return {"ok": True, "result": {"message_id": 77}}

    def place(self, pid, stop):
        self.placed.append((pid, stop))
        self.sl = float(stop)
        return {"ok": 1}

    def minute(self, o, h, lo, c):
        self.bars[self.now - MIN] = (o, h, lo, c)  # the minute that just closed
        self.tr.cycle()
        self.now += MIN

    def trail(self):
        return live.load(self.tmp / "trail.json")["trails"]["t1"]

    def said(self):
        return [p["text"] for m, p in self.calls if m == "sendMessage"]


def test_armed_trail_sends_its_card_and_moves_to_entry_at_1r(tmp_path):
    w = World(tmp_path)
    w.minute(4079, 4080, 4070, 4072)
    assert w.trail()["state"] == "active" and not w.placed and "📈 TRAIL ON" in w.said()[0]
    w.last = "4058.00"
    w.minute(4072, 4073, 4059.0, 4060)  # best 4059.0 is past 1R (R 20.26: 4059.48)
    assert w.placed == [("pos1", "4079.74")] and w.trail()["sl_real"] == "4079.74"
    assert any("at entry" in s for s in w.said())
    w.minute(4060, 4062, 4058, 4061)  # no new step: nothing sent
    assert len(w.placed) == 1


def test_dry_run_moves_nothing_on_coindcx(tmp_path):
    w = World(tmp_path, mode="dry")
    w.last = "4058.00"
    w.minute(4079, 4080, 4059.0, 4060)
    tr = w.trail()
    assert not w.placed and tr["sl_plan"] == "4079.74" and tr["sl_real"] == "4100.0" and tr["moves"][0]["dry"]
    w.minute(4060, 4061, 4058, 4059)  # the real SL is unchanged, so no "taken over"
    assert w.trail()["state"] == "active"


def test_no_move_when_the_price_is_already_at_the_new_sl(tmp_path):
    w = World(tmp_path)
    w.last = "4080.00"  # a spike back above entry before the move
    w.minute(4079, 4080, 4059.0, 4078)
    assert not w.placed


@pytest.mark.parametrize("change, why", [
    ("closed", "position is closed"),
    ("size", "position changed"),
    ("sl", "changed outside the trail"),
])
def test_the_trail_ends_and_hands_over(tmp_path, change, why):
    w = World(tmp_path)
    if change == "closed":
        w.size = 0
    elif change == "size":
        w.size = -0.004
    else:
        w.sl = 4090.0
    w.minute(4079, 4080, 4070, 4072)
    assert w.trail()["state"] == "ended" and why in w.trail()["why"] and not w.placed and why in w.said()[-1]


def test_switch_off_or_lock_ends_every_trail(tmp_path):
    w = World(tmp_path)
    pst = core.load(tmp_path / "p.json")
    pst["close_mode"] = "off"
    core.save(pst, tmp_path / "p.json", T0)
    w.minute(4079, 4080, 4059, 4060)
    assert w.trail()["state"] == "ended" and not w.placed


def test_stop_request_ends_it(tmp_path):
    w = World(tmp_path)
    w.minute(4079, 4080, 4070, 4072)
    live.request("stop", tmp_path / "req.jsonl", id="t1")
    w.minute(4072, 4073, 4059, 4060)
    assert w.trail()["state"] == "ended" and "Stop trailing" in w.trail()["why"] and not w.placed


def test_a_refused_move_is_retried_then_ended(tmp_path):
    w = World(tmp_path)

    def refuse(pid, stop):
        raise RuntimeError("CoinDCX refused: HTTP 400")
    w.tr.place = refuse
    w.last = "4058.00"
    for _ in range(3):
        w.minute(4079, 4080, 4059.0, 4060)
    assert w.trail()["state"] == "ended" and "refused 3 moves" in w.trail()["why"] and w.sl == 4100.0


def test_rule_style_follows_the_ema_buy_trail_and_ends_with_it(tmp_path):
    w = World(tmp_path, style="rule", side="long")
    w.sl, w.size, w.last = 4060.0, 0.002, "4090.00"
    w.rule = 4070.5
    w.minute(4080, 4091, 4079, 4089)
    assert w.placed == [("pos1", "4070.50")]
    w.rule = None
    w.minute(4089, 4092, 4088, 4090)
    assert w.trail()["state"] == "ended" and "rule trade" in w.trail()["why"]


def test_a_new_arm_replaces_the_old_trail(tmp_path):
    w = World(tmp_path)
    w.minute(4079, 4080, 4070, 4072)
    live.request("arm", tmp_path / "req.jsonl", id="t2", market="xau", pair="B-XAU_USDT", label="GOLD", side="short", qty="0.002",
                 entry="4079.74", sl="4100.0", style="candle", rule_key=None)
    w.minute(4072, 4073, 4071, 4072)
    st = live.load(tmp_path / "trail.json")["trails"]
    assert st["t1"]["state"] == "ended" and st["t2"]["state"] == "active"


def test_card_text():
    tr = {"id": "t1", "state": "active", "side": "short", "label": "GOLD", "qty": "0.002", "entry": "4079.74", "risk": "20.26",
          "style": "rsteps", "sl_first": "4100.0", "sl_plan": "4079.74", "sl_real": "4079.74", "best": "4058.00", "mode": "live",
          "moves": [{"at_ms": T0, "sl": "4079.74"}]}
    text = live.card(tr, T0, "⚠ US CPI in 14 min")
    assert "📈 TRAIL ON · SHORT GOLD 0.002 @ 4079.74 · B · R-steps" in text and "SL 4100.0 → 4079.74 · 1 move" in text
    assert "+1.07R at best · locked +0.00R" in text and "US CPI" in text
    assert json.dumps(live.stop_keys("t1")) == '{"inline_keyboard": [[{"text": "\\u23f9 Stop trailing", "callback_data": "trs|t1"}]]}'


def test_candle_trail_can_start_at_the_old_target():
    bar = (114, 115, 108, 114)
    assert styles.candidate("candle", "xau", "long", 100.0, 10.0, 115.0, bar, start_r=2.0) is None
    assert styles.candidate("candle", "xau", "long", 100.0, 10.0, 120.0, bar, start_r=2.0) == 107.0



# ---- 💰 the booking at the target ------------------------------------------------------------------------------------------


class BookWorld(World):
    def __init__(self, tmp_path, mode="live", size=-0.4, flip=False):
        self.tmp = tmp_path
        pst = core.load(tmp_path / "p.json")
        pst["close_mode"] = mode
        core.set_pin(pst, PIN)
        core.save(pst, tmp_path / "p.json", T0)
        self.now, self.bars, self.sl, self.tp, self.size, self.last = T0 + MIN, {}, 4100.0, 4019.0, size, "4060.00"
        self.calls, self.placed, self.booked, self.cancelled, self.exited, self.rule = [], [], [], [], [], None
        self.flip = flip
        live.request("arm", tmp_path / "req.jsonl", id="t1", market="xau", pair="B-XAU_USDT", label="GOLD", side="short",
                     qty=str(abs(size)), entry="4079.74", sl="4100.0", style="candle", rule_key=None, start_r=1.9615,
                     start_at="4040.0", book={"at": "4040.0", "frac": "0.5", "backstop": "4019.00"})
        reads = {"positions": lambda pair: [{"id": "pos1", "pair": pair, "active_pos": self.size, "stop_loss_trigger": self.sl,
                                             "take_profit_trigger": self.tp, "leverage": 24.0, "margin_currency_short_name": "INR"}]
                 if self.size else [],
                 "prices": lambda: {"B-XAU_USDT": {"last": self.last}},
                 "orders": lambda: [{"id": "tp1", "pair": "B-XAU_USDT", "order_type": "take_profit_market", "status": "untriggered"}],
                 "inr": lambda: "102.0"}
        ops = {"stop": self.place, "book": self.book, "cancel": self.cancel, "exit": self.exit}
        self.tr = live.Trailer(self.api, "t", "42", tmp_path / "trail.json", tmp_path / "req.jsonl", tmp_path / "p.json",
                               tmp_path / "a.jsonl", reads, self.place, lambda m, a, b: {t: v for t, v in self.bars.items() if a <= t < b},
                               lambda tr: None, lambda m, now: None, lambda: self.now, ops, 0)
        self.tr.cycle()
        self.now += MIN

    def book(self, pair, side, qty, size, lev, margin):
        self.booked.append((side, str(qty), str(size)))
        self.size = float(qty) if self.flip else -(abs(float(size)) - float(qty))
        return {"ok": 1}

    def cancel(self, order, pair):
        self.cancelled.append(order["id"])
        self.tp = 0.0

    def exit(self, pid):
        self.exited.append(pid)
        self.size = 0


def texts(w):
    return [p["text"] for m, p in w.calls if m in ("sendMessage", "editMessageText")]


def test_book_waits_for_the_target_then_books_half(tmp_path):
    w = BookWorld(tmp_path)
    w.tr.cycle()
    assert not w.booked and any("Books 50% at 4040.0" in t for t in texts(w))
    w.last = "4039.50"
    w.tr.cycle()
    tr = w.trail()
    assert w.booked == [("short", "0.2", "-0.4")] and w.size == -0.2 and tr["qty"] == "0.2" and tr["book"]["state"] == "done"
    assert w.placed == [("pos1", "4079.74")] and tr["sl_real"] == "4079.74" and w.cancelled == ["tp1"]
    assert any(s.startswith("💰 Booked 0.2 of SHORT GOLD") and "backstop target removed" in s for s in w.said())
    w.tr.cycle()
    assert len(w.booked) == 1 and w.trail()["state"] == "active"  # once only; the trail goes on with 0.2


def test_book_below_minimum_is_skipped_and_the_trail_goes_on(tmp_path):
    w = BookWorld(tmp_path, size=-0.002)
    w.last = "4039.50"
    w.tr.cycle()
    assert not w.booked and w.trail()["book"]["state"] == "skipped" and "612 INR" in w.said()[-1]
    assert w.trail()["state"] == "active"


def test_a_flip_is_exited_at_once(tmp_path):
    w = BookWorld(tmp_path, flip=True)
    w.last = "4039.50"
    w.tr.cycle()
    assert w.exited == ["pos1"] and w.trail()["state"] == "ended" and any("🔴🔴" in s and "exited at once" in s for s in w.said())


def test_book_dry_run_sends_nothing(tmp_path):
    w = BookWorld(tmp_path, mode="dry")
    w.last = "4039.50"
    w.tr.cycle()
    assert not w.booked and w.trail()["book"]["state"] == "dry" and "DRY RUN 💰" in w.said()[-1]


def test_book_failure_is_told_and_not_retried(tmp_path):
    w = BookWorld(tmp_path)

    def refuse(*a):
        raise RuntimeError("CoinDCX refused: HTTP 400 x")
    w.tr.ops["book"] = refuse
    w.last = "4039.50"
    w.tr.cycle()
    w.tr.cycle()
    assert w.trail()["book"]["state"] == "failed" and "FAILED" in w.said()[-1] and w.trail()["state"] == "active"
