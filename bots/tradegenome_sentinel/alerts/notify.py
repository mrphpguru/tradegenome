"""Alert delivery (34_ALERTS.md): Telegram, and pop-ups on the trader's own devices (Web Push, push/webpush.py; owner
19 Nov 2026, replacing the Windows-only notification, kept only when the loop itself runs on Windows).
The page shows alerts and plays the chime itself (it polls /api/alerts). Telegram needs SENTINEL_TELEGRAM_TOKEN and
SENTINEL_TELEGRAM_CHAT_ID in the gitignored bots/tradegenome_sentinel/.env, and only the primary machine
(SENTINEL_ARCHIVE_PRIMARY=1) sends it; without them Telegram is "off". A failed
channel is reported in the fired record, never retried in a loop and never blocks the other channel.
"""
from __future__ import annotations

import json
import os
import subprocess
import urllib.error
import urllib.parse
import urllib.request

from bots.tradegenome_sentinel.store.db import SENTINEL_ENV, _read_env

TOAST = r"""
$ErrorActionPreference = 'Stop'
[Windows.UI.Notifications.ToastNotificationManager, Windows.UI.Notifications, ContentType = WindowsRuntime] | Out-Null
[Windows.Data.Xml.Dom.XmlDocument, Windows.Data.Xml.Dom.XmlDocument, ContentType = WindowsRuntime] | Out-Null
$esc = { param($s) [System.Security.SecurityElement]::Escape($s) }
$xml = New-Object Windows.Data.Xml.Dom.XmlDocument
$xml.LoadXml("<toast activationType='protocol' launch='$(& $esc $env:TG_URL)'><visual><binding template='ToastGeneric'><text>$(& $esc $env:TG_TITLE)</text><text>$(& $esc $env:TG_TEXT)</text></binding></visual><audio src='ms-winsoundevent:Notification.Default'/></toast>")
$app = '{1AC14E77-02E7-4E5D-B744-2EB1AE5198B7}\WindowsPowerShell\v1.0\powershell.exe'
[Windows.UI.Notifications.ToastNotificationManager]::CreateToastNotifier($app).Show([Windows.UI.Notifications.ToastNotification]::new($xml))
"""


def toast(title: str, text: str, url: str) -> str:
    try:
        r = subprocess.run(["powershell.exe", "-NoProfile", "-NonInteractive", "-ExecutionPolicy", "Bypass", "-Command", TOAST],
                           env={**os.environ, "TG_TITLE": title, "TG_TEXT": text, "TG_URL": url}, capture_output=True,
                           text=True, timeout=30, creationflags=getattr(subprocess, "CREATE_NO_WINDOW", 0))
    except (OSError, subprocess.TimeoutExpired) as e:
        return f"error: {type(e).__name__}"
    return "shown" if r.returncode == 0 else f"error: {(r.stderr or r.stdout).strip()[:160]}"


def telegram_config() -> tuple[str, str]:
    # Only the primary machine sends Telegram (owner 2026-10-26): the office runs the same alerts as Windows
    # notifications, so one event never reaches the phone twice.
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
    pile up Chrome tabs. Works on the tailnet https address (tested live on the owner's phone 19 Nov)."""
    if not url:
        return buttons
    rows = list((buttons or {}).get("inline_keyboard") or [])
    return {"inline_keyboard": [*rows, [{"text": "📈 Show on chart", "web_app": {"url": url}}]]}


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
    if "toast" in channels:
        out["toast"] = toast(title, text, url)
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
