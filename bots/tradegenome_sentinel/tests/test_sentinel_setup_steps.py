"""Every strategy step carries what the card rule saw (doc 96 W2b, contracts/setup_step.schema.json): Laravel copies
these rows into strategy_setup_steps; the strategy list is one list on both sides."""
import json

from bots.tradegenome_sentinel.alerts import cards, store
from bots.tradegenome_sentinel.store import db

GOLD = store.MARKETS["xau"]


def test_the_contract_lists_exactly_the_strategies_with_steps():
    contract = json.loads((db.REPO / "contracts" / "setup_step.schema.json").read_text(encoding="utf-8"))
    assert sorted(contract["strategies"]) == sorted(cards.STORY_KINDS)


def test_a_card_step_is_recorded_with_its_name_ready_and_end(tmp_path, monkeypatch):
    from bots.tradegenome_sentinel.alerts import __main__ as loop
    monkeypatch.setattr(loop.cards, "post", lambda *a, **k: {"card": "ema5|short|1", "telegram": "sent"})
    loop.fire(GOLD, "ema5", "t", "x", None, tmp_path, card={"id": "ema5|short|1", "head": "GOLD · EMA5 · SELL", "step": "Setup ready", "ready": True})
    loop.fire(GOLD, "ema5", "t", "x", None, tmp_path, card={"id": "ema5|short|1", "step": "Result", "after": True, "end": "done"})
    a, b = store.fired(GOLD, tmp_path)
    assert a["card"] == "ema5|short|1" and a["step"] == {"name": "Setup ready", "ready": True, "after": False, "end": None, "head": "GOLD · EMA5 · SELL"}
    assert b["step"]["end"] == "done" and b["step"]["after"] is True and b["step"]["ready"] is False
