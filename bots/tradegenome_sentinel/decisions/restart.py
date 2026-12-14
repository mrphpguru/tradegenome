"""Restart the chart viewers from Telegram with the PIN (owner 14 Dec 2026: "give telegram option to restart with pin").

/restart in Sentinel's private bot shows one button per chart plus All charts; the owner taps one and sends the 6-digit PIN
(the same PIN and lock as ▶ Place / ✖ Close, protect/core.py) as one message, which is deleted at once. A right PIN only
ASKS: it merges the market keys into storage/bot-sentinel/logs/viewer_restart_request.json, exactly as
`feedguard restart-viewers` and the admin panel's Sentinel charts card do (feedguard/viewers.py RestartRequests), and
writes viewer_restart_asked.json (by "Telegram"); the Feed Guard restarts the charts one at a time. /restart status shows
what the guard reports (feed_health.json).
"""
from __future__ import annotations

import json
import re
import time
from datetime import datetime, timezone
from pathlib import Path

from bots.tradegenome_sentinel.protect import core as protect_core

PIN_RE = re.compile(r"^\d{6}$")
ASK_MS = 2 * 60_000
LOGS = protect_core.LOGS


def charts() -> list[tuple[str, str]]:
    """(market key, label) of every chart that runs."""
    from bots.tradegenome_sentinel import markets
    return [(m.key, m.label) for m in markets.viewers()]


def status_text(logs: Path = LOGS) -> str:
    try:
        h = json.loads((logs / "feed_health.json").read_text(encoding="utf-8"))
    except (OSError, ValueError):
        return "The Feed Guard's report is not there yet."
    lines = ["Charts now:"]
    for name, m in (h.get("markets") or {}).items():
        g = m.get("guard")
        word = {"restarting": "🔄 restarting", "queued for restart": "⏳ waiting its turn", "fixing": "🛠 being fixed"}.get(g) or (
            "✅ live" if m.get("state") == "LIVE" else f"⚪ {str(m.get('state') or '?').lower()}")
        lines.append(f"{name}: {word}")
    try:
        waiting = json.loads((logs / "viewer_restart_request.json").read_text(encoding="utf-8"))
        lines.append(f"Asked, not picked up yet: {', '.join(waiting)}")
    except (OSError, ValueError):
        pass
    return "\n".join(lines)


class Restarter:
    def __init__(self, api, token: str, chat: str, logs: Path = LOGS, protect_path: Path = protect_core.STATE,
                 now_ms=lambda: int(time.time() * 1000), log=lambda *a: None) -> None:
        self.api, self.token, self.chat, self.logs, self.protect_path = api, token, chat, logs, protect_path
        self.now_ms, self.log = now_ms, log
        self.waiting: dict | None = None  # {"keys", "label", "until"} while a PIN is awaited (memory only)

    def owns(self, data: str) -> bool:
        return data.startswith("rs|")

    def _say(self, text: str, markup: dict | None = None) -> None:
        try:
            self.api(self.token, "sendMessage", {"chat_id": self.chat, "text": text, **({"reply_markup": json.dumps(markup)} if markup else {})})
        except Exception as e:  # noqa: BLE001
            self.log("restart: message not sent:", type(e).__name__, str(e)[:160])

    def start(self) -> None:
        rows = [[{"text": "🔄 All charts (one at a time)", "callback_data": "rs|ask|all"}]]
        cs = charts()
        rows += [[{"text": lbl, "callback_data": f"rs|ask|{k}"} for k, lbl in cs[i:i + 3]] for i in range(0, len(cs), 3)]
        rows.append([{"text": "✖ Cancel", "callback_data": "rs|cancel"}])
        self._say("Restart which chart? Replay pauses about a minute for each one.\nThen send your 6-digit PIN as one message.", {"inline_keyboard": rows})

    def press(self, cb: dict) -> None:
        if str(((cb.get("message") or {}).get("chat") or {}).get("id")) != self.chat:
            return
        parts = str(cb.get("data")).split("|")
        try:
            self.api(self.token, "answerCallbackQuery", {"callback_query_id": cb.get("id"), "text": ""})
        except Exception:  # noqa: BLE001
            pass
        if parts[1] == "cancel":
            self.waiting = None
            self._say("Restart cancelled.")
            return
        key = parts[2] if len(parts) > 2 else ""
        names = dict(charts())
        if key != "all" and key not in names:
            self._say("That chart is not running.")
            return
        label = "all charts" if key == "all" else names[key]
        self.waiting = {"keys": [key], "label": label, "until": self.now_ms() + ASK_MS}
        self._say(f"Restart {label}: send your 6-digit PIN as one message within 2 minutes.")

    def typed_pin(self, msg: dict) -> bool:
        """The PIN for an open restart ask: True when it was ours (the message is deleted at once)."""
        if str((msg.get("chat") or {}).get("id")) != self.chat or not PIN_RE.match((msg.get("text") or "").strip()):
            return False
        w = self.waiting
        if not w or self.now_ms() > w["until"]:
            self.waiting = None
            return False
        try:
            self.api(self.token, "deleteMessage", {"chat_id": self.chat, "message_id": str(msg["message_id"])})
        except Exception:  # noqa: BLE001
            self._say("I could not delete your PIN message. Delete it yourself.")
        st = protect_core.load(self.protect_path)
        if st.get("locked") or not st.get("pin"):
            self.waiting = None
            self._say("Locked (wrong PIN 3 times) or no PIN is set: unlock on the T40.")
            return True
        if not protect_core.pin_ok(st, msg["text"].strip()):
            locked = protect_core.wrong_pin(st)
            protect_core.save(st, self.protect_path)
            if locked:
                self.waiting = None
                self._say("Wrong PIN 3 times: locked. Unlock on the T40.")
            else:
                self._say(f"Wrong PIN ({st['wrong']} of {protect_core.MAX_WRONG}). Send it again.")
            return True
        st["wrong"] = 0
        protect_core.save(st, self.protect_path)
        self.waiting = None
        queued = self.ask(w["keys"])
        self.log("restart: asked", queued)
        self._say(f"✅ PIN right: asked the Feed Guard to restart {w['label']}, one at a time.\n/restart status shows where it is.")
        return True

    def ask(self, keys: list[str]) -> list[str]:
        """The same request as the admin card and `feedguard restart-viewers` (only an ask; the guard restarts)."""
        from bots.tradegenome_sentinel.feedguard.viewers import RestartRequests
        queued = RestartRequests(self.logs / "viewer_restart_request.json").add(keys)
        (self.logs / "viewer_restart_asked.json").write_text(json.dumps(
            {"by": "Telegram", "at": datetime.now(timezone.utc).isoformat(timespec="seconds"), "keys": keys}), encoding="utf-8")
        return queued
