"""System messages go to the ops bot (owner 23 Nov 2026); trade alerts stay on the trade bot; nothing is lost."""
from bots.tradegenome_sentinel.alerts import notify


def setup(monkeypatch, ops_token="OPS", ops_ok=True):
    sent = []
    monkeypatch.setattr(notify, "telegram_config", lambda: ("TRADE", "42"))
    monkeypatch.setattr(notify, "_read_env", lambda _p: {"SENTINEL_OPS_TELEGRAM_TOKEN": ops_token} if ops_token else {})

    def api(token, method, params):
        sent.append((token, params["text"]))
        if token == "OPS" and not ops_ok:
            return {"ok": False, "description": "Bad Request: chat not found"}
        return {"ok": True}

    monkeypatch.setattr(notify, "_api", api)
    return sent


def test_a_system_message_goes_to_the_ops_bot(monkeypatch):
    sent = setup(monkeypatch)
    assert notify.telegram("bars stale", bot="ops") == "sent (ops bot)"
    assert sent == [("OPS", "bars stale")]


def test_a_trade_alert_stays_on_the_trade_bot(monkeypatch):
    sent = setup(monkeypatch)
    assert notify.telegram("gold setup ready") == "sent"
    assert sent == [("TRADE", "gold setup ready")]


def test_when_the_ops_bot_cannot_deliver_the_trade_bot_carries_it(monkeypatch):
    sent = setup(monkeypatch, ops_ok=False)
    out = notify.telegram("bars stale", bot="ops")
    assert [t for t, _ in sent] == ["OPS", "TRADE"] and "via trade bot" in out


def test_without_an_ops_bot_the_trade_bot_is_used(monkeypatch):
    sent = setup(monkeypatch, ops_token="")
    assert notify.telegram("bars stale", bot="ops") == "sent"
    assert sent == [("TRADE", "bars stale")]
