"""The Telegram line for a waiting riskier auto-trade change, with Undo (98_AUTO_TRADE_CONTROL_PANEL.md §6.2).

A riskier change saved on the panel (/admin/auto-trade) waits before it takes effect. For each save that waits, the
trade bot sends ONE short message: what changes, when it takes effect, and an ↩ Undo button. The same message is edited
when the change takes effect, is undone (here or on the panel), is replaced by a newer save, or is refused at its time.

Undo only cancels changes that are still waiting, which keeps the safer setting in force; nothing here can raise a
setting (lowering is allowed from anywhere, no PIN). The settings and their history stay Laravel's; this module keeps
only which message belongs to which save. Owner chat only. It places no order.
"""
from __future__ import annotations

import json
import os
import time
from datetime import UTC, datetime, timedelta
from pathlib import Path

from bots.tradegenome_sentinel.decisions import core

STATE = core.ROOT / "auto_trade_changes.json"
EVERY_S = 30
IST = timedelta(hours=5, minutes=30)
PREFIX = "atc|"
PANEL = "/admin/auto-trade"


def load(path: Path = STATE) -> dict:
    try:
        return json.loads(path.read_text(encoding="utf-8"))
    except (OSError, ValueError):
        return {"batches": {}}


def save(st: dict, path: Path = STATE) -> None:
    path.parent.mkdir(parents=True, exist_ok=True)
    tmp = path.with_suffix(".tmp")
    with open(tmp, "w", encoding="utf-8") as f:
        f.write(json.dumps(st, indent=1))
        f.flush()
        os.fsync(f.fileno())
    tmp.replace(path)


def _ist(iso: str | None) -> str:
    if not iso:
        return "—"
    t = datetime.fromisoformat(iso.replace("Z", "+00:00")).astimezone(UTC) + IST
    return t.strftime("%d %b %H:%M").lstrip("0") + " IST"


def batches(rows: list[dict]) -> dict[str, list[dict]]:
    """One save = one batch (same scope, same request instant), in the order Laravel sent them."""
    out: dict[str, list[dict]] = {}
    for r in rows:
        out.setdefault(str(r["batch"]), []).append(r)
    return out


SUFFIX = {"applied": "in force", "cancelled": "undone", "replaced": "replaced by a newer change", "refused": "not applied"}


def text(rows: list[dict]) -> str:
    statuses = {r["status"] for r in rows}
    first = rows[0]
    if "pending" in statuses:
        head = f"⏳ Auto trade: a riskier change waits until {_ist(first['effective_at'])}"
        tail = "↩ Undo keeps what is in force now."
    elif statuses == {"applied"}:
        head, tail = f"✅ Auto trade: in force since {_ist(first.get('applied_at') or first['effective_at'])}", ""
    elif statuses == {"cancelled"}:
        head, tail = "↩ Auto trade: undone. What was in force stays.", ""
    elif statuses == {"replaced"}:
        head, tail = "↪ Auto trade: replaced by a newer change.", ""
    elif statuses == {"refused"}:
        head, tail = f"⛔ Auto trade: not applied at {_ist(first['effective_at'])}: {first.get('note') or 'no longer allowed'}", ""
    else:
        head, tail = "Auto trade: this change is settled.", ""
    mixed = len(statuses) > 1
    lines = [f"• {r['text']}" + (f" ({SUFFIX[r['status']]})" if mixed and r["status"] in SUFFIX else "") for r in rows]
    return "\n".join([head, *lines, *([tail] if tail else [])])


def keys(rows: list[dict], key: str) -> dict:
    if any(r["status"] == "pending" for r in rows):
        return {"inline_keyboard": [[{"text": "↩ Undo", "callback_data": PREFIX + key}]]}
    return {"inline_keyboard": []}


class ChangeWatch:
    def __init__(self, api, token: str, chat: str, path: Path = STATE, ticket=None, clock=time.monotonic, log=print) -> None:
        self.api, self.token, self.chat, self.path, self.ticket = api, token, chat, path, ticket
        self.clock, self.log, self.last = clock, log, None

    def _ticket(self, method: str, path: str, body: dict | None = None) -> tuple[int, dict]:
        if self.ticket is None:
            from bots.tradegenome_sentinel.viewer.journal import ticket  # noqa: PLC0415
            self.ticket = ticket
        return self.ticket(method, path, body)

    def owns(self, data: str) -> bool:
        return data.startswith(PREFIX)

    def _rows(self) -> list[dict] | None:
        code, out = self._ticket("GET", "auto-trade/changes")
        if code != 200 or not isinstance(out.get("changes"), list):
            self.log("auto-trade changes not read:", code, str(out.get("message"))[:120])
            return None
        return out["changes"]

    def tick(self, force: bool = False) -> None:
        """Every 30 s: a new waiting save gets its message; a known one is edited when its status changes."""
        now = self.clock()
        if not force and self.last is not None and now - self.last < EVERY_S:
            return
        self.last = now
        rows = self._rows()
        if rows is None:
            return
        st, changed = load(self.path), False
        known = st["batches"]
        for b, rs in batches(rows).items():
            body, mine = text(rs), known.get(b)
            if mine is None:
                key = str(min(int(r["id"]) for r in rs))
                if not any(r["status"] == "pending" for r in rs):
                    known[b] = {"key": key, "message_id": None, "text": body}  # settled before we saw it: not sent
                else:
                    out = self.api(self.token, "sendMessage", {"chat_id": self.chat, "text": body,
                                                                "reply_markup": json.dumps(keys(rs, key))})
                    known[b] = {"key": key, "message_id": ((out or {}).get("result") or {}).get("message_id"), "text": body}
                changed = True
            elif mine["text"] != body:
                if mine.get("message_id"):
                    self.api(self.token, "editMessageText", {"chat_id": self.chat, "message_id": str(mine["message_id"]),
                                                              "text": body, "reply_markup": json.dumps(keys(rs, mine["key"]))})
                mine["text"], changed = body, True
        for b in [b for b in known if b not in batches(rows)]:  # older than Laravel's window: forget
            del known[b]
            changed = True
        if changed:
            save(st, self.path)

    def press(self, cb: dict) -> None:
        msg = cb.get("message") or {}
        if str((msg.get("chat") or {}).get("id")) != self.chat:
            return
        key = str(cb.get("data"))[len(PREFIX):]
        rows = self._rows()
        if rows is None:
            self.api(self.token, "answerCallbackQuery", {"callback_query_id": cb["id"],
                                                          "text": f"The panel did not answer. Cancel it on {PANEL}."})
            return
        found = next((rs for rs in batches(rows).values() if str(min(int(r["id"]) for r in rs)) == key), None)
        waiting = [int(r["id"]) for r in (found or []) if r["status"] == "pending"]
        if not waiting:
            self.api(self.token, "answerCallbackQuery", {"callback_query_id": cb["id"], "text": "Nothing is waiting any more."})
        else:
            code, out = self._ticket("POST", "auto-trade/changes/cancel", {"ids": waiting})
            ok = code == 200 and out.get("cancelled")
            self.api(self.token, "answerCallbackQuery", {"callback_query_id": cb["id"],
                                                          "text": "Undone: what was in force stays." if ok else
                                                          f"Not undone ({str(out.get('message'))[:60]}). Cancel it on {PANEL}."})
        self.tick(force=True)
