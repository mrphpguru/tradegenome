"""TradeGenome Lens (docs/AiBot/TradeGenomeSentinel/97_ASK_BOT.md): questions → topics, fact sheets → sentences, the
owner's chat only, read-only by construction, descriptive words."""
from __future__ import annotations

import json
import re
import subprocess
import sys
from datetime import UTC, datetime
from pathlib import Path

import pytest

from bots.tradegenome_sentinel.lens import understand, words
from bots.tradegenome_sentinel.lens.__main__ import KEYBOARD, Lens, backoff

NOW = datetime(2026, 11, 24, 13, 30, tzinfo=UTC)  # 19:00 IST, Tuesday

ACCOUNT = {
    "timezone": "Asia/Kolkata", "total_inr": "184300.75", "unconverted": [],
    "open": {"ok": True, "rate": "106", "positions": []},
    "accounts": [{"name": "CoinDCX INR", "currency": "INR", "manual": False, "since": "2026-08-31", "balance": "184300.75",
                  "brought_in": "175000", "taken_out": "2000", "result_total": "11300.75", "result_today": "1100.00",
                  "result_week": "6200.50", "month": {"label": "Nov 2026", "opening": "174500", "brought_in": "0",
                                                       "taken_out": "0", "result": "9800.90", "result_pct": "5.61",
                                                       "pnl": "10940.90", "fees": "-850.00", "funding": "-290.00", "fills": 61},
                  "from_peak": {"amount": "0.00", "peak_date": "2026-11-24"}, "month_deepest_drop": "-4100.40"}],
}
SETUPS = {"rows": [{"key": "ema5", "label": "EMA5", "trades": 12, "wins": 8, "losses": 4, "win_rate": "0.6666", "avg_r": "0.30",
                    "r_sample": 12, "total_pnl": "9.5000", "enough_data": True},
                   {"key": "own", "label": "Own", "trades": 6, "wins": 3, "losses": 3, "win_rate": "0.5000", "avg_r": "0.10",
                    "r_sample": 5, "total_pnl": "-2.2500", "enough_data": True}],
          "total_trades": 18, "untagged": 0, "min_sample": 5}
CARD = {"id": "ema5-snapback", "name": "EMA5 snap-back", "version": "0.6", "status": "live", "since": "2026-11-01", "timeframe": "3M",
        "market": {"key": "xau", "label": "Gold"},
        "backtest": {"trades": 494, "win_pct": 54.45}, "paper": {"trades": 85, "win_pct": 63.53, "net_usd": 81.22},
        "real": {"linked": 8},
        "health": {"level": "watch", "checks": [{"level": "ok", "text": "fine"},
                                               {"level": "watch", "text": "Trades per week 9.1; the backtest averaged 14.8.",
                                                "short": "📅 Fewer trades a week than the backtest"}]}}
BIAS = {"status": "ready", "session_open": True, "price": 3626.14,
        "rows": [{"tf": "1D", "status": "closed", "dir": "down"}], "summary": {"intraday": "down"},
        "location": {"price": 3626.14, "todayOpen": 3645.52}}


def _decision(at: str, action, r):
    return {"setup": True, "at": at, "action": action, "result": {"status": "win" if r > 0 else "loss", "r": r, "usd": r}}


class Fake:
    def __init__(self, **down):
        self.down = down

    def _or(self, name, data):
        return (None, "timeout") if self.down.get(name) else (data, None)

    def account(self):
        return self._or("account", json.loads(json.dumps(ACCOUNT)))

    def recent(self, limit=20):
        return self._or("recent", {"trades": [
            {"symbol": "XAUUSDT", "direction": "short", "status": "closed", "setup": "ema5", "realized_r": "1.20",
             "realized_pnl": "3.10", "opened_at": "2026-11-24T05:00:00+00:00", "closed_at": "2026-11-24T06:00:00+00:00"},
            {"symbol": "XAGUSDT", "direction": "long", "status": "closed", "setup": None, "realized_r": "-0.40",
             "realized_pnl": "-1.05", "opened_at": "2026-11-23T16:10:00+00:00", "closed_at": "2026-11-23T16:40:00+00:00"},
        ][:limit]})

    def setups(self, start, end, by="setup"):
        if by == "symbol":
            return self._or("setups", {"rows": [{"key": "XAUUSDT", "label": "XAUUSDT", "trades": 14, "wins": 9, "avg_r": "0.25",
                                                 "r_sample": 14, "total_pnl": "8.00", "enough_data": True}]})
        return self._or("setups", SETUPS)

    def strategies(self):
        return self._or("strategies", {"strategies": [{"id": "ema5-snapback", "name": "EMA5 snap-back", "version": "0.6", "history": []}], "cards": [CARD, {**CARD, "status": "not tested", "market": {"key": "eth", "label": "Ether"}}]})

    def strategy_detail(self, sid, market):
        return self._or("detail", {"by_condition": {
            "ema200_15m": {"label": "15M EMA200", "paper": {"above": {"trades": 40, "win_pct": 55.0, "net_usd": -12.4},
                                                             "below": {"trades": 49, "win_pct": 67.3, "net_usd": 91.8}}, "backtest": None}}})

    def decisions(self):
        return self._or("decisions", [_decision("2026-11-20T10:00:00Z", "took", 1.0), _decision("2026-11-21T10:00:00Z", "left", 2.0),
                                      _decision("2026-11-22T10:00:00Z", "left", -1.0), _decision("2026-11-23T10:00:00Z", None, 0.5),
                                      _decision("2026-10-01T10:00:00Z", "left", 5.0)])

    def bias(self, markets):
        return {m: BIAS for m in markets}, None


def say(text: str, src=None) -> str:
    return words.answer(understand.understand(text), src or Fake(), NOW)


@pytest.mark.parametrize("text, topic", [
    ("how are things going?", "overview"), ("What is my account saying?", "account"), ("and my trading?", "pnl"),
    ("what did gold do today?", "day"), ("how was yesterday", "day"), ("how is EMA5 doing?", "strategies"),
    ("what should I work on?", "learning"), ("what did I miss this month", "missed"), ("show my last trades", "trades"),
    ("how is gold", "market"), ("03 Missed chances", "missed"), ("07 Account & risk", "account"),
    ("what is the weather", "help"), ("/start", "help"), ("by market this month", "instruments"),
])
def test_questions_land_on_their_topic(text, topic):
    assert understand.understand(text).topic == topic


def test_details_market_strategy_period():
    a = understand.understand("how did EMA5 do on silver last month")
    assert (a.topic, a.strategy, a.markets, a.period) == ("strategies", "ema5", ["xag"], "last_month")


def test_money_is_indian_grouped_and_truncated():
    assert words.money("184300.99") == "₹1,84,300"
    assert words.money("-4100.4", "INR") == "−₹4,100"
    assert words.money("6200.5", "INR", sign=True) == "+₹6,200"
    assert words.money("12345678") == "₹1,23,45,678"
    assert words.money("12.409", "USDT", sign=True) == "+$12.40"
    assert words.r_word("1.29") == "+1.2R" and words.r_word("-0.41") == "−0.4R"
    assert words.money("0.004", "USDT", sign=True) == "$0.00" and words.money("-0.004", "USDT") == "$0.00"


def test_best_so_far_only_when_every_traded_account_is_at_its_best():
    """Live 24 Nov: a near-empty USDT account sitting at 0 must not make the INR account (−₹7,984 this month) 'at its best'."""
    acct = json.loads(json.dumps(ACCOUNT))
    acct["accounts"][0]["from_peak"] = {"amount": "-9427.00", "peak_date": "2026-11-02"}
    acct["accounts"].append({"name": "CoinDCX USDT", "currency": "USDT", "manual": False, "balance": "9.86", "result_week": "0.00",
                             "month": {"result": "-0.04", "fees": "-0.004", "funding": "0", "fills": 0},
                             "from_peak": {"amount": "0.00", "peak_date": "2026-11-01"}, "month_deepest_drop": "0.00"})
    src = Fake()
    src.account = lambda: (acct, None)
    assert "at its best" not in words.answer(understand.understand("how are things going?"), src, NOW)
    out = words.answer(understand.understand("what is my account saying?"), src, NOW)
    assert "CoinDCX USDT: $9.86\n🔴 This month −$0.04\n   never below its best this month" in out


def test_account_answer_reads_the_fact_sheet():
    out = say("what is my account saying?")
    assert out == ("💰 ACCOUNT · ₹1,84,300 total\n\nCoinDCX INR: ₹1,84,300\n🟢 This month +₹9,800\n"
                   "   incl. fees −₹850 · funding −₹290\n   deepest dip this month −₹4,100\n\n📭 Nothing open")


def test_overview_is_short_and_calm():
    assert say("how are things going?") == (
        "🔎 HOW THINGS ARE · Tue 24 Nov\n💰 ₹1,84,300 · this week +₹6,200\n🟢 Trading result at its best so far\n"
        "📭 Nothing open\n📊 This week: 18 trades · 11 won · +4.1R · +$7.25\n🔴 Gold −0.53% · trend ▼ · intraday ▼")


def test_an_open_position_near_its_stop_is_said_first():
    src = Fake()
    acct = json.loads(json.dumps(ACCOUNT))
    acct["open"]["positions"] = [{"market": "CL", "side": "long", "entry": "60.00", "last": "59.25", "stop_loss": "59.00", "pnl_inr": "-800"},
                                 {"market": "XAU", "side": "short", "entry": "3600", "last": "3590", "stop_loss": None}]
    src.account = lambda: (acct, None)
    out = words.answer(understand.understand("how are things?"), src, NOW)
    assert out.startswith("⚠️ Crude long: 0.2R from its stop\n⚠️ Gold short: no stop\n\n🔎 HOW THINGS ARE")


def test_missed_counts_the_period_only():
    assert say("what did I miss this month?") == (
        "🎯 MISSED CHANCES · this month\n4 asked · took 1 · left 2 · no answer 1\n"
        "Left ones, rule: +2.0R on 1 won · −1.0R on 1 lost\n🔴 Leaving cost 1.0R\n⚪ 4 closed: too few to read much")


def test_strategies_list_is_three_lines_each_with_buttons():
    out = say("strategies")
    assert out == ("🧪 STRATEGIES · paper since live\n\n🟡 EMA5 · Gold\n   📄 85 · 63% won · +$81\n"
                   "   📅 Fewer trades a week than the backtest\n\n🟢 as backtest · 🟡 differs · ⚪ too early")
    keys = words.markup(understand.understand("strategies"), Fake())
    assert keys == {"inline_keyboard": [[{"text": "EMA5 Gold", "callback_data": "st|ema5-snapback|xau"}]]}
    assert words.markup(understand.understand("how are things?"), Fake()) is None


def test_your_gap_with_the_rule_comes_first_and_money_has_no_colour():
    src = Fake()
    card = json.loads(json.dumps(CARD))
    card["paper"]["net_usd"] = -26.36
    card["health"]["checks"].append({"key": "result_gap", "level": "watch", "text": "long", "short": "👤 You -2.87 pts a trade vs the rule"})
    src.strategies = lambda: ({"cards": [card]}, None)
    out = words.answer(understand.understand("how is EMA5 doing?"), src, NOW)
    assert "   📄 85 · 63% won · −$26\n   👤 You −2.87 pts a trade vs the rule" in out


def test_tapping_a_strategy_gives_its_detail():
    out, keys = words.detail("st|ema5-snapback|xau", Fake())
    assert out.startswith("🟡 EMA5 · GOLD · 0.6\n3M · live since 01 Nov\n\n📄 Paper 85 · 63% won · +$81\n📊 Backtest 494 · 54% won")
    assert "👤 You took 8 of its trades" in out
    assert "🟡 DIFFERS\n📅 Fewer trades a week than the backtest" in out and "🟢 AS BACKTEST\nfine" in out
    assert out.endswith("By condition or versions: tap below") and keys["inline_keyboard"][0][0]["text"] == "📐 By 15M EMA200"
    assert keys["inline_keyboard"][-1] == [{"text": "📜 Versions", "callback_data": "sv|ema5-snapback"}]
    assert words.detail("sv|ema5-snapback", Fake())[0].startswith("📜 EMA5 · VERSIONS")
    cond, _ = words.detail("sc|ema5-snapback|xau|ema200_15m", Fake())
    assert cond.startswith("📐 EMA5 · GOLD · BY 15M EMA200\n\n▼ BELOW\n📄 Paper 49 · 67% won · +$91")
    plain, none = words.detail("st|ema5-snapback|xau", Fake(detail=True))  # tracker detail down: the rest still shows
    assert plain.endswith("Versions: tap below") and none["inline_keyboard"] == [[{"text": "📜 Versions", "callback_data": "sv|ema5-snapback"}]]
    assert words.detail("st|nope|xau", Fake())[0].endswith("Not live on that market any more.")
    assert words.detail("rubbish", Fake()) is None


def test_a_tap_is_answered_in_the_owners_chat_only():
    sent = []
    lens = Lens("t", "42", lambda token, method, params: sent.append((method, params)) or {"ok": True}, Fake(), lambda: NOW)
    lens.handle({"callback_query": {"id": "c1", "data": "st|ema5-snapback|xau", "message": {"chat": {"id": 7}}}})
    assert sent == []
    lens.handle({"callback_query": {"id": "c1", "data": "st|ema5-snapback|xau", "message": {"chat": {"id": 42}}}})
    assert [m for m, _ in sent] == ["answerCallbackQuery", "sendMessage"] and "EMA5 · GOLD" in sent[1][1]["text"]
    assert "parse_mode" not in sent[1][1] and "sc|ema5-snapback|xau|ema200_15m" in sent[1][1]["reply_markup"]
    lens.handle({"message": {"chat": {"id": 42}, "text": "strategies"}})
    assert json.loads(sent[-1][1]["reply_markup"])["inline_keyboard"][0][0]["callback_data"] == "st|ema5-snapback|xau"


def test_today_puts_the_market_beside_your_trades():
    assert say("how was today?") == ("📅 TODAY · Tue 24 Nov\n\n🌍 MARKET\n🔴 Gold −0.53% · trend ▼ · intraday ▼\n\n"
                                     "💼 YOU\n🟢 1 trade · 1 won · +1.2R · +$3.10")


def test_last_trades_and_by_market():
    assert say("show my last trades") == ("🧾 LAST TRADES\n🟢 Gold short · 24 Nov 11:30 · +1.2R · +$3.10 · ema5\n"
                                          "🔴 Silver long · 23 Nov 22:10 · −0.4R · −$1.05")
    assert say("by market this month") == "🗺 BY MARKET · this month\n🟢 Gold · 14 · +3.5R · +$8.00"


def test_not_built_yet_is_said_plainly():
    assert "Not counted for your own trades yet" in say("which session do I do well in?")
    assert "Not ready yet" in say("what should I work on?")


def test_an_owner_that_does_not_answer_is_named_not_hidden():
    assert say("what is my account saying?", Fake(account=True)) == "💰 ACCOUNT\n⚪ Not answering (timeout). Try again in a minute."
    assert say("how is EMA5 doing?", Fake(strategies=True)) == "🧪 STRATEGIES\n⚪ Tracker not answering (timeout)."


FORBIDDEN = ("should", "because", "bad", "good", "aggressive", "disciplined", "tend", "habit", "causes", "mistake", "revenge",
             "great", "poor", "worse", "better", "!")


def test_no_judging_words_in_any_answer():
    questions = ["how are things going?", "what is my account saying?", "and my trading?", "how was today?", "how was yesterday?",
                 "show my last trades", "what did I miss this month?", "behaviour", "how is EMA5 doing?", "strategies",
                 "by market this month", "which session", "what should I work on?", "how is gold", "hello"]
    for q in questions:
        text = say(q).lower()
        for w in FORBIDDEN:
            assert not re.search(rf"(?<![a-z]){re.escape(w)}", text), (q, w, text)


def test_only_the_owners_chat_gets_an_answer():
    sent = []
    lens = Lens("t", "42", lambda token, method, params: sent.append((method, params)) or {"ok": True}, Fake(), lambda: NOW)
    lens.handle({"message": {"chat": {"id": 7}, "text": "what is my account saying?"}})
    assert sent == []
    lens.handle({"message": {"chat": {"id": 42}, "text": "what is my account saying?"}})
    msgs = [p for m, p in sent if m == "sendMessage"]
    assert len(msgs) == 1 and "₹1,84,300" in msgs[0]["text"]
    assert json.loads(msgs[0]["reply_markup"]) == KEYBOARD
    assert [b["text"] for row in KEYBOARD["keyboard"] for b in row][:2] == ["01 Daily review", "02 Trade analysis"]


def test_a_broken_answer_is_said_not_silent():
    class Broken(Fake):
        def account(self):
            raise RuntimeError("boom")
    lens = Lens("t", "42", lambda *a: {"ok": True}, Broken(), lambda: NOW)
    assert lens.reply_to("what is my account saying?").startswith("Something went wrong reading that.")


def test_lens_is_read_only_by_construction():
    """Importing everything Lens runs must not load order, PIN, close, trail, SL or broker-write code."""
    repo = Path(__file__).resolve().parents[3]
    code = ("import sys, json; sys.path.insert(0, r'%s');"
            "import bots.tradegenome_sentinel.lens.__main__, bots.tradegenome_sentinel.lens.words;"
            "from bots.tradegenome_sentinel.lens import facts;"
            "import bots.tradegenome_sentinel.decisions.core, bots.tradegenome_sentinel.status.bias, bots.tradegenome_sentinel.viewer.journal;"
            "print(json.dumps(sorted(m for m in sys.modules if m.startswith('bots.'))))") % repo
    mods = json.loads(subprocess.run([sys.executable, "-c", code], capture_output=True, text=True, check=True).stdout)
    bad = [m for m in mods if any(x in m for x in (".protect", ".trail", ".account.orders", "place_sl", ".close", ".lots"))]
    assert bad == [], bad


def test_refusals_back_off_to_ten_minutes():
    assert [backoff(n) for n in (1, 2, 3, 5, 9)] == [30, 60, 120, 480, 600]
    assert backoff(1, 33) == 33 and backoff(4, 33) == 240


def test_every_answer_is_glanceable():
    """Owner 24 Nov 2026: readable without going word by word: an icon header line, short lines, no paragraphs."""
    for q in ["how are things going?", "what is my account saying?", "and my trading?", "how was today?", "show my last trades",
              "what did I miss this month?", "behaviour", "how is EMA5 doing?", "by market this month", "how is gold",
              "which session", "what should I work on?", "hello"]:
        lines = say(q).split("\n")
        assert lines[0][:1] in "🔎💰📊📅🧾🎯🧭🧪🗺🌍🕒📚", (q, lines[0])
        assert max(len(x) for x in lines) <= 90, (q, max(lines, key=len))
