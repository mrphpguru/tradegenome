"""Alert delivery (34_ALERTS.md): a Windows notification (clicking it opens the chart at that moment) and Telegram.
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


def _api(token: str, method: str, params: dict) -> dict:
    data = urllib.parse.urlencode(params).encode()
    req = urllib.request.Request(f"https://api.telegram.org/bot{token}/{method}", data=data)
    with urllib.request.urlopen(req, timeout=15) as r:
        return json.loads(r.read().decode("utf-8"))


def telegram(text: str, buttons: dict | None = None) -> str:
    token, chat = telegram_config()
    if not token or not chat:
        return "off"
    params = {"chat_id": chat, "text": text, "disable_web_page_preview": "true"}
    if buttons:
        params["reply_markup"] = json.dumps(buttons)
    try:
        out = _api(token, "sendMessage", params)
        return "sent" if out.get("ok") else f"error: {str(out.get('description'))[:160]}"
    except (urllib.error.URLError, TimeoutError, OSError, ValueError) as e:
        # never echo the URL: it holds the token
        return f"error: {type(e).__name__}"


_PHONE = {"host": None, "at": 0.0}


def phone_host() -> str | None:
    """This machine's tailnet name (tailscale serve proxies each viewer port there over https), cached an hour; None
    when Tailscale is not running. SENTINEL_PHONE_HOST in the environment overrides it."""
    import shutil
    import subprocess
    import time as _t
    if os.environ.get("SENTINEL_PHONE_HOST"):
        return os.environ["SENTINEL_PHONE_HOST"]
    if _PHONE["host"] is None and _t.time() - _PHONE["at"] > 3600:
        _PHONE["at"] = _t.time()
        exe = shutil.which("tailscale")
        if exe:
            try:
                out = subprocess.run([exe, "status", "--json"], capture_output=True, text=True, timeout=5).stdout
                _PHONE["host"] = (json.loads(out).get("Self") or {}).get("DNSName", "").rstrip(".") or None
            except (OSError, ValueError, subprocess.SubprocessError):
                pass
    return _PHONE["host"]


def phone_url(url: str | None, host: str | None = None) -> str | None:
    """A viewer link (http://127.0.0.1:<port>/...) as the phone opens it: https://<tailnet name>:<port>/... ."""
    if not url or not url.startswith("http://127.0.0.1:"):
        return None
    host = host or phone_host()
    return f"https://{host}:{url[len('http://127.0.0.1:'):]}" if host else None


def with_show(buttons: dict | None, url: str | None) -> dict | None:
    """Adds a "📈 Show on chart" row under the message (owner 18 Nov): the chart opens on the alert's candle. A Telegram
    web-app button (owner 19 Nov): the chart opens in a panel inside Telegram and closes with a swipe, so taps never
    pile up Chrome tabs. Works on the tailnet https address (tested live on the owner's phone 19 Nov)."""
    if not url:
        return buttons
    rows = list((buttons or {}).get("inline_keyboard") or [])
    return {"inline_keyboard": [*rows, [{"text": "📈 Show on chart", "web_app": {"url": url}}]]}


def send(title: str, text: str, url: str, channels: tuple[str, ...] = ("toast", "telegram"), buttons: dict | None = None) -> dict:
    out = {}
    if "toast" in channels:
        out["toast"] = toast(title, text, url)
    if "telegram" in channels:
        out["telegram"] = telegram(f"{title}\n{text}", buttons)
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
