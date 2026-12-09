"""The auto job's answer on the strategy's own "↪ Setup ready" message (owner 30 Nov 2026: "I want it this card only"):
edited in place with the Left / Took buttons kept; a reply under the card when the ready step is the card itself."""
import json

from bots.tradegenome_sentinel.alerts import cards, notify, store
from bots.tradegenome_sentinel.auto import card

TEXT = "🔴 SELL GOLD: EMA5 setup ready\nEntry ≈ 3669.12 at the 11:54 candle open\nSL ≈ 3681.89"
READY = {"id": "ema5-1-ab", "kind": "ema5", "event": "ready", "ema5_key": "short|1", "text": TEXT, "card": "ema5|short|1",
         "url": "http://127.0.0.1:8766/?mode=live", "tf": "3M", "step": {"name": "Setup ready"},
         "notified": {"message_id": 2223}, "ask": True}
SENT = {"master": "dry", "market": "xau", "wallet": "INR", "outcome": "would_send", "why": "DRY: logged, nothing sent",
        "signal": {"engine": "ema5", "key": "short|1", "side": "short"},
        "size": {"risk_wallet": "412.50", "risk_pct_used": "0.50"},
        "order": {"order": {"order_type": "market_order", "total_quantity": "0.01"}},
        "not_wired": ["spread", "daily loss stop"], "warnings": []}
SKIP = {**SENT, "wallet": "USDT", "outcome": "skip", "why": "failed: session", "size": None, "order": None}


def setup(tmp_path, monkeypatch, card_msg=999):
    (tmp_path / "xau").mkdir()
    store.record(store.MARKETS["xau"], READY, tmp_path)
    cards.save("xau", tmp_path, {"ema5|short|1": {"id": "ema5|short|1", "msg": card_msg, "head": "🔴 GOLD · EMA5 SELL",
                                                  "steps": [{"ms": None, "step": "Setup ready"}], "state": "open",
                                                  "text": TEXT, "ask_row": "ema5-1-ab"}})
    monkeypatch.setattr(cards, "AUTO_DIR", tmp_path / "auto")
    from bots.tradegenome_sentinel.decisions import core as decisions
    monkeypatch.setattr(decisions, "chosen", lambda row_id, root=None: "took")
    calls = []
    monkeypatch.setattr(notify, "telegram_edit", lambda mid, text, b=None: calls.append(("edit", mid, text, b)) or "edited")
    monkeypatch.setattr(notify, "telegram_post", lambda text, b=None, reply_to=None, silent=False: calls.append(("post", reply_to, text, b)) or ("sent", 5))
    monkeypatch.setattr(notify, "phone_url", lambda u, base=None: "https://phone/s/gold/")
    return calls


def test_lines_say_what_each_wallet_would_do():
    assert card.line(SENT) == ("💰 INR · SELL 0.01 lot · at market\n   🔻 SL hit → −₹412.50 (0.5 % of the wallet)\n"
                               "   🔺 TP: none, the strategy's own exit decides")  # owner 9 Dec: the money if taken
    assert card.line(SKIP) == "⛔ USDT: skipped, session"
    b = card.block([SENT, SKIP])
    assert "🧪 Auto · DRY RUN: nothing sent" in b and "Not checked yet (2): daily loss stop, spread" in b


def test_the_ready_message_is_edited_in_place_and_keeps_its_buttons(tmp_path, monkeypatch):
    calls = setup(tmp_path, monkeypatch)
    assert card.post("xau", [SENT], tmp_path)[0] == "edit edited"
    kind, mid, text, buttons = calls[0]
    assert (kind, mid) == ("edit", 2223)
    assert text.startswith("↪ Setup ready\n" + TEXT + "\n" + cards.RULE + "\n🧪 Auto")
    flat = json.dumps(buttons, ensure_ascii=False)
    assert "left|ema5-1-ab" in flat and "took|ema5-1-ab" in flat, "Left / Took it kept"
    assert "✓ Took it" in flat, "a decision already tapped keeps its ✓"


def test_when_the_ready_step_is_the_card_itself_the_block_joins_the_card_and_stays(tmp_path, monkeypatch):
    calls = setup(tmp_path, monkeypatch, card_msg=2223)
    assert card.post("xau", [SENT], tmp_path)[0] == "card edited"
    kind, mid, text, buttons = calls[0]
    assert (kind, mid) == ("edit", 2223) and text.endswith(card.block([SENT]))
    assert "✓ Took it" in json.dumps(buttons, ensure_ascii=False), "a decision already tapped keeps its ✓"
    later = {**cards.load("xau", tmp_path)["ema5|short|1"], "text": "IN THE TRADE"}
    assert cards.render(later).endswith(card.block([SENT])), "the alert loop's next edit keeps the block"


def test_no_ready_message_no_telegram(tmp_path, monkeypatch):
    calls = setup(tmp_path, monkeypatch)
    other = {**SENT, "signal": {**SENT["signal"], "key": "short|2"}}
    assert card.post("xau", [other], tmp_path)[0] == "no ready message to add to" and calls == []


def test_a_limit_entry_line_says_it_rests_and_when_it_is_cancelled():
    lim = {**SENT, "order": {"order": {"order_type": "limit_order", "price": "83.98", "time_in_force": "good_till_cancel",
                                       "total_quantity": "1"}}}
    assert card.line(lim).startswith("💰 INR · SELL 1 lot · LIMIT @ 83.98, cancelled 05:30 IST if not filled\n   🔻 SL hit → −₹412.50")
