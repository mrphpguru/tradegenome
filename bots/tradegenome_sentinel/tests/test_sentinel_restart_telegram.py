"""/restart in Sentinel's private bot (owner 14 Dec 2026): a chart restart asked with the PIN, through the Feed Guard."""
from __future__ import annotations

import json

from bots.tradegenome_sentinel.decisions import restart
from bots.tradegenome_sentinel.protect import core as protect_core


def _setup(tmp_path, monkeypatch):
    calls = []
    api = lambda tok, method, params: calls.append((method, params)) or {"ok": True}  # noqa: E731
    monkeypatch.setattr(restart, "charts", lambda: [("xau", "Gold"), ("xag", "Silver")])
    st = protect_core.load(tmp_path / "protect.json")
    protect_core.set_pin(st, "482915")
    protect_core.save(st, tmp_path / "protect.json")
    now = [1_000_000]
    r = restart.Restarter(api, "t", "42", logs=tmp_path, protect_path=tmp_path / "protect.json", now_ms=lambda: now[0])
    return r, calls, now


def test_restart_asks_the_feed_guard_only_after_the_right_pin(tmp_path, monkeypatch):
    r, calls, _ = _setup(tmp_path, monkeypatch)
    r.start()
    kb = json.loads(calls[-1][1]["reply_markup"])["inline_keyboard"]
    assert kb[0][0]["callback_data"] == "rs|ask|all" and [b["callback_data"] for b in kb[1]] == ["rs|ask|xau", "rs|ask|xag"]
    r.press({"id": "c", "data": "rs|ask|xau", "message": {"chat": {"id": 42}}})
    assert r.typed_pin({"chat": {"id": 42}, "message_id": 7, "text": "111111"})  # wrong: counted, nothing asked
    assert not (tmp_path / "viewer_restart_request.json").exists()
    assert r.typed_pin({"chat": {"id": 42}, "message_id": 8, "text": "482915"})
    assert json.loads((tmp_path / "viewer_restart_request.json").read_text()) == ["xau"]
    asked = json.loads((tmp_path / "viewer_restart_asked.json").read_text())
    assert asked["by"] == "Telegram" and asked["keys"] == ["xau"]
    assert ("deleteMessage", {"chat_id": "42", "message_id": "8"}) in calls
    assert protect_core.load(tmp_path / "protect.json")["wrong"] == 0
    assert not r.typed_pin({"chat": {"id": 42}, "message_id": 9, "text": "482915"})  # no ask open: not ours


def test_an_ask_expires_and_a_strangers_tap_is_ignored(tmp_path, monkeypatch):
    r, calls, now = _setup(tmp_path, monkeypatch)
    r.press({"id": "c", "data": "rs|ask|all", "message": {"chat": {"id": 99}}})
    assert r.waiting is None
    r.press({"id": "c", "data": "rs|ask|all", "message": {"chat": {"id": 42}}})
    now[0] += restart.ASK_MS + 1
    assert not r.typed_pin({"chat": {"id": 42}, "message_id": 8, "text": "482915"})
    assert not (tmp_path / "viewer_restart_request.json").exists()


def test_status_reads_what_the_guard_reports(tmp_path):
    (tmp_path / "feed_health.json").write_text(json.dumps({"markets": {"gold": {"state": "LIVE", "guard": "restarting"},
                                                                       "silver": {"state": "LIVE", "guard": None}}}))
    (tmp_path / "viewer_restart_request.json").write_text('["xag"]')
    t = restart.status_text(tmp_path)
    assert "gold: 🔄 restarting" in t and "silver: ✅ live" in t and "not picked up yet: xag" in t
