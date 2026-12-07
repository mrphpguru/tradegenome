"""Alert delivery (34_ALERTS.md): Telegram, and pop-ups on the trader's own devices (Web Push, push/webpush.py; owner
19 Nov 2026). The T40 runs Ubuntu: there is no desktop notification (owner 2 Dec 2026: no Windows).
The page shows alerts and plays the chime itself (it polls /api/alerts). Telegram needs SENTINEL_TELEGRAM_TOKEN and
SENTINEL_TELEGRAM_CHAT_ID in the gitignored bots/tradegenome_sentinel/.env, and only the primary machine
(SENTINEL_ARCHIVE_PRIMARY=1) sends it; without them Telegram is "off". A failed
channel is reported in the fired record, never retried in a loop and never blocks the other channel.
"""
from __future__ import annotations

import json
import os
import urllib.error
import urllib.parse
import urllib.request

from bots.tradegenome_sentinel.store.db import SENTINEL_ENV, _read_env

def telegram_config() -> tuple[str, str]:
    # Only the primary machine sends Telegram (owner 2026-10-26), so one event never reaches the phone twice.
    env = _read_env(SENTINEL_ENV)
    if (os.environ.get("SENTINEL_ARCHIVE_PRIMARY") or env.get("SENTINEL_ARCHIVE_PRIMARY")) != "1":
        return "", ""
    return env.get("SENTINEL_TELEGRAM_TOKEN", ""), env.get("SENTINEL_TELEGRAM_CHAT_ID", "")


def ops_config() -> tuple[str, str]:
    """The ops bot (owner 23 Nov 2026): system messages (feeds, bars, logins, backups, archive) go to their own bot,
    apart from the trade bot's setup cards and buttons. Same chat, same primary-machine rule; token
    SENTINEL_OPS_TELEGRAM_TOKEN. Empty when not set up — the caller then uses the trade bot."""
    token, chat = telegram_config()
    if not chat:
        return "", ""
    return _read_env(SENTINEL_ENV).get("SENTINEL_OPS_TELEGRAM_TOKEN", ""), chat


def _api(token: str, method: str, params: dict) -> dict:
    data = urllib.parse.urlencode(params).encode()
    req = urllib.request.Request(f"https://api.telegram.org/bot{token}/{method}", data=data)
    with urllib.request.urlopen(req, timeout=15) as r:
        return json.loads(r.read().decode("utf-8"))


# Calls that do no harm when Telegram gets them twice: only these are tried again on a dropped kept-open connection.
REPEAT_SAFE = frozenset({"getUpdates", "getMe", "answerCallbackQuery", "editMessageReplyMarkup", "editMessageText",
                         "deleteMessage", "setMyCommands"})


class KeepAlive:
    """`_api` over ONE kept-open HTTPS connection (owner 7 Dec 2026: "entering the PIN takes too long").

    `_api` opens a new connection for every call; tonight that cost 0.7-4.6 s per call from the T40 against
    0.2-0.8 s on an open one, and every PIN key is two calls (the key's answer + the next poll). The decisions
    listener (Place / Close / Place SL keypads) uses this. Same signature and errors as `_api`. One thread only.
    """
    HOST = "api.telegram.org"
    IDLE_S = 30  # Telegram may close an idle connection; open a fresh one rather than find out on a PIN key

    def __init__(self, timeout: float = 15, connect=None, clock=None) -> None:
        import http.client
        import time
        self.timeout, self.clock = timeout, clock or time.monotonic
        self.connect = connect or (lambda: http.client.HTTPSConnection(self.HOST, timeout=self.timeout))
        self.conn, self.used = None, 0.0

    def close(self) -> None:
        if self.conn is not None:
            try:
                self.conn.close()
            except Exception:  # noqa: BLE001
                pass
        self.conn = None

    def _once(self, token: str, method: str, body: bytes) -> tuple[int, bytes]:
        if self.conn is None or self.clock() - self.used > self.IDLE_S:
            self.close()
            self.conn = self.connect()
        self.conn.request("POST", f"/bot{token}/{method}", body=body,
                          headers={"Content-Type": "application/x-www-form-urlencoded", "Connection": "keep-alive"})
        r = self.conn.getresponse()
        raw = r.read()
        self.used = self.clock()
        if r.getheader("Connection", "").lower() == "close":
            self.close()
        return r.status, raw

    def __call__(self, token: str, method: str, params: dict) -> dict:
        import http.client
        body = urllib.parse.urlencode(params).encode()
        reused = self.conn is not None
        try:
            status, raw = self._once(token, method, body)
        except (http.client.HTTPException, OSError) as e:
            self.close()
            if not (reused and method in REPEAT_SAFE):
                raise urllib.error.URLError(e) from e
            try:  # the kept-open connection had gone: once more on a fresh one
                status, raw = self._once(token, method, body)
            except (http.client.HTTPException, OSError) as e2:
                self.close()
                raise urllib.error.URLError(e2) from e2
        if status >= 400:  # the same error `_api` raises (urlopen raises HTTPError on 4xx/5xx)
            import io
            raise urllib.error.HTTPError(f"https://{self.HOST}/bot…/{method}", status,
                                         raw[:300].decode("utf-8", "replace"), None, io.BytesIO(raw))
        return json.loads(raw.decode("utf-8"))


def telegram(text: str, buttons: dict | None = None, bot: str = "trade") -> str:
    """bot="ops": a system message through the ops bot; if that bot is not set up or cannot deliver, the trade bot
    carries it (marked "via trade bot") so a system message is never lost."""
    if bot == "ops":
        token, chat = ops_config()
        if token and chat:
            first = _send(token, chat, text, buttons)
            if first == "sent":
                return "sent (ops bot)"
            return f"ops bot {first}; " + telegram(text, buttons) + " via trade bot"
    token, chat = telegram_config()
    if not token or not chat:
        return "off"
    return _send(token, chat, text, buttons)


def _send(token: str, chat: str, text: str, buttons: dict | None) -> str:
    params = {"chat_id": chat, "text": text, "disable_web_page_preview": "true"}
    if buttons:
        params["reply_markup"] = json.dumps(buttons)
    try:
        out = _api(token, "sendMessage", params)
        return "sent" if out.get("ok") else f"error: {str(out.get('description'))[:160]}"
    except (urllib.error.URLError, TimeoutError, OSError, ValueError) as e:
        # never echo the URL: it holds the token
        return f"error: {type(e).__name__}"


def bot_config(bot: str = "trade") -> tuple[str, str, str]:
    """(token, chat, which bot) — the ops bot when asked for and set up, else the trade bot."""
    if bot == "ops":
        token, chat = ops_config()
        if token and chat:
            return token, chat, "ops"
    token, chat = telegram_config()
    return token, chat, "trade"


def telegram_post(text: str, buttons: dict | None = None, reply_to: int | None = None, silent: bool = False,
                  bot: str = "trade") -> tuple[str, int | None]:
    """sendMessage for a setup card or a step under it (the card rule, 86_ALERT_CARDS.md): (status, message id).
    `reply_to` quotes the card above the step; `silent` = no sound or vibration on the phone.
    bot="ops": a system incident message (the Feed Guard edits it as the incident moves)."""
    token, chat, _ = bot_config(bot)
    if not token or not chat:
        return "off", None
    params = {"chat_id": chat, "text": text, "disable_web_page_preview": "true"}
    if buttons:
        params["reply_markup"] = json.dumps(buttons)
    if reply_to:
        params["reply_parameters"] = json.dumps({"message_id": int(reply_to), "allow_sending_without_reply": True})
    if silent:
        params["disable_notification"] = "true"
    try:
        out = _api(token, "sendMessage", params)
        if not out.get("ok"):
            return f"error: {str(out.get('description'))[:160]}", None
        return "sent", int(((out.get("result") or {}).get("message_id")) or 0) or None
    except (urllib.error.URLError, TimeoutError, OSError, ValueError) as e:
        return f"error: {type(e).__name__}", None


def telegram_edit(message_id: int, text: str, buttons: dict | None = None, bot: str = "trade") -> str:
    """editMessageText of a card: no sound (Telegram never notifies an edit)."""
    token, chat, _ = bot_config(bot)
    if not token or not chat:
        return "off"
    params = {"chat_id": chat, "message_id": str(message_id), "text": text, "disable_web_page_preview": "true"}
    if buttons:
        params["reply_markup"] = json.dumps(buttons)
    try:
        out = _api(token, "editMessageText", params)
        return "edited" if out.get("ok") else f"error: {str(out.get('description'))[:160]}"
    except urllib.error.HTTPError as e:
        return "unchanged" if e.code == 400 else f"error: HTTP {e.code}"  # 400: the same text again, or too old to edit
    except (urllib.error.URLError, TimeoutError, OSError, ValueError) as e:
        return f"error: {type(e).__name__}"


def telegram_delete(message_id: int) -> str:
    token, chat = telegram_config()
    if not token or not chat:
        return "off"
    try:
        out = _api(token, "deleteMessage", {"chat_id": chat, "message_id": str(message_id)})
        return "deleted" if out.get("ok") else f"error: {str(out.get('description'))[:160]}"
    except urllib.error.HTTPError as e:
        return f"gone: HTTP {e.code}"  # already deleted, or older than Telegram's 48 h
    except (urllib.error.URLError, TimeoutError, OSError, ValueError) as e:
        return f"error: {type(e).__name__}"


def phone_url(url: str | None, base: str | None = None) -> str | None:
    """A viewer link as the phone opens it: inside the one app at its path (config/app_map.json), e.g.
    https://<public host>/s/gold/?mode=live; None when there is no public address."""
    from bots.tradegenome_sentinel import appmap
    return appmap.from_local(url, base)


def with_show(buttons: dict | None, url: str | None) -> dict | None:
    """Adds a "📈 Show on chart" row under the message (owner 18 Nov): the chart opens on the alert's candle. A Telegram
    web-app button (owner 19 Nov): the chart opens in a panel inside Telegram and closes with a swipe, so taps never
    pile up Chrome tabs. Works on the tailnet https address (tested live on the owner's phone 19 Nov). Beside it, a plain
    link to the same chart opens it in the TradeGenome app itself (owner 4 Dec 2026)."""
    if not url:
        return buttons
    rows = list((buttons or {}).get("inline_keyboard") or [])
    # owner 4 Dec 2026: "is it possible to open in Sentinel" — the same chart as a plain link beside the panel: it opens
    # the installed TradeGenome app (Android opens a link to its address in the app), else the browser
    return {"inline_keyboard": [*rows, [{"text": "📈 Show on chart", "web_app": {"url": url}},
                                        {"text": "↗ Open in TradeGenome", "url": url}]]}


def push(title: str, text: str, url: str | None, tag: str | None = None) -> str:
    """Pop-ups on every device that switched them on (push/webpush.py). Like Telegram, only the primary machine sends."""
    env = _read_env(SENTINEL_ENV)
    if (os.environ.get("SENTINEL_ARCHIVE_PRIMARY") or env.get("SENTINEL_ARCHIVE_PRIMARY")) != "1":
        return "off"
    from bots.tradegenome_sentinel.push import webpush
    try:
        return webpush.send_all(title.replace("TradeGenome · ", ""), text, phone_url(url) or url, env=env, tag=tag)
    except Exception as e:  # noqa: BLE001 - never blocks Telegram
        return f"error: {type(e).__name__}"


def send(title: str, text: str, url: str, channels: tuple[str, ...] = ("push", "telegram"), buttons: dict | None = None,
         bot: str = "trade") -> dict:
    out = {}
    if "push" in channels:
        out["push"] = push(title, text, url)
    if "telegram" in channels:
        out["telegram"] = telegram(f"{title}\n{text}", buttons, bot=bot)
    return out


def find_chat_id(token: str) -> list[dict]:
    """Chats that have messaged the bot (send it any message first), newest last: [{"id", "name"}]."""
    out = _api(token, "getUpdates", {"timeout": "0"})
    seen = {}
    for u in out.get("result") or []:
        msg = u.get("message") or u.get("channel_post") or {}
        c = msg.get("chat") or {}
        if c.get("id") is not None:
            seen[c["id"]] = {"id": str(c["id"]), "name": c.get("username") or c.get("title") or c.get("first_name") or ""}
    return list(seen.values())
