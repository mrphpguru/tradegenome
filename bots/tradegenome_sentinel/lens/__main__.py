"""TradeGenome Lens on Telegram (doc 97): `python -m bots.tradegenome_sentinel.lens`.

Its own bot (SENTINEL_LENS_TELEGRAM_TOKEN in bots/tradegenome_sentinel/.env), so it never reads the trade bot's
messages (Telegram lets one process read a bot). Answers only the owner's chat (SENTINEL_TELEGRAM_CHAT_ID); every
other chat gets nothing. Pull only: it sends nothing unless asked, except the weekly review and the daily grade watch
(lens/grade_watch.py). Read-only.
"""
from __future__ import annotations

import json
import sys
import time
import urllib.error
import urllib.parse
import urllib.request
from datetime import UTC, datetime

from bots.tradegenome_sentinel.alerts import notify
from bots.tradegenome_sentinel.data import native
from bots.tradegenome_sentinel.lens import understand, words
from bots.tradegenome_sentinel.lens.facts import Sources
from bots.tradegenome_sentinel.store import db

STATE = native.STORAGE / "lens" / "state.json"
SLEEP_ERROR = 5
POLL_S = 10
MAX_BACKOFF_S = 600
KEYBOARD = {"keyboard": [[{"text": a}, {"text": b}] for (a, _), (b, _) in
                         zip(understand.CATEGORIES[0::2], understand.CATEGORIES[1::2])],
            "resize_keyboard": True, "is_persistent": True, "input_field_placeholder": "Ask in your own words…"}
COMMANDS = [{"command": "start", "description": "What you can ask"}]


def log(*a) -> None:
    print(datetime.now(UTC).strftime("%Y-%m-%d %H:%M:%S"), "[lens]", *a, flush=True)


def backoff(failures: int, asked: int | None = None) -> int:
    """Seconds to wait after the n-th refusal in a row: Telegram's own retry_after at least, doubling from 30 s up to
    10 min, so a flood limit is not kept alive by our own retries (seen on the new bot, 24 Nov 2026)."""
    return max(asked or 0, min(MAX_BACKOFF_S, 30 * 2 ** max(0, failures - 1)))


def poll(token: str, offset: int) -> dict:
    """getUpdates as a long poll, with a socket timeout well beyond the poll's own."""
    data = urllib.parse.urlencode({"timeout": str(POLL_S), "offset": str(offset), "allowed_updates": '["message","callback_query"]'}).encode()
    req = urllib.request.Request(f"https://api.telegram.org/bot{token}/getUpdates", data=data)
    with urllib.request.urlopen(req, timeout=POLL_S + 30) as r:
        return json.loads(r.read().decode("utf-8"))


def config() -> tuple[str, str]:
    env = db._read_env(db.SENTINEL_ENV)
    return env.get("SENTINEL_LENS_TELEGRAM_TOKEN", ""), env.get("SENTINEL_TELEGRAM_CHAT_ID", "")


class Lens:
    def __init__(self, token: str, chat: str, api, src: Sources | None = None, clock=lambda: datetime.now(UTC)):
        self.token, self.chat, self.api, self.src, self.clock = token, chat, api, src or Sources(), clock

    def say(self, text: str, markup: dict | None = None) -> None:
        self.api(self.token, "sendMessage", {"chat_id": self.chat, "text": text[:4000], "disable_web_page_preview": "true",
                                             "reply_markup": json.dumps(markup or KEYBOARD)})

    def reply_to(self, text: str) -> str:
        return self.reply_with_keys(text)[0]

    def reply_with_keys(self, text: str) -> tuple[str, dict | None]:
        ask = understand.understand(text)
        try:
            return words.answer(ask, self.src, self.clock()), words.markup(ask, self.src)
        except Exception as e:  # noqa: BLE001 - a broken answer is said plainly, never silence
            log("answer failed:", ask.topic, type(e).__name__, str(e)[:200])
            return "Something went wrong reading that. Try again in a minute, or ask another way.", None

    def tapped(self, cb: dict) -> None:
        if str(((cb.get("message") or {}).get("chat") or {}).get("id")) != self.chat:
            return
        try:
            self.api(self.token, "answerCallbackQuery", {"callback_query_id": cb.get("id", "")})
        except (urllib.error.URLError, TimeoutError, OSError, ValueError):
            pass
        try:
            got = words.detail(str(cb.get("data") or ""), self.src)
        except Exception as e:  # noqa: BLE001
            log("detail failed:", type(e).__name__, str(e)[:200])
            got = ("Something went wrong reading that. Try again in a minute.", None)
        if got:
            self.say(*got)

    def handle(self, update: dict) -> None:
        if update.get("callback_query"):
            return self.tapped(update["callback_query"])
        msg = update.get("message") or {}
        if str((msg.get("chat") or {}).get("id")) != self.chat:
            return
        text = (msg.get("text") or "").strip()
        if not text:
            return
        try:
            self.api(self.token, "sendChatAction", {"chat_id": self.chat, "action": "typing"})
        except (urllib.error.URLError, TimeoutError, OSError, ValueError):
            pass
        self.say(*self.reply_with_keys(text))


def weekly_review(me, st: dict) -> None:
    """The one message Lens sends without being asked (owner 30 Nov 2026, doc 101 §6): the weekly strategy review,
    from Monday 07:30 IST. The week is marked sent only when the send worked; a failure is tried again next pass."""
    from bots.tradegenome_sentinel.lens import review  # noqa: PLC0415
    from bots.tradegenome_sentinel.lens.facts import today_ist  # noqa: PLC0415
    now = me.clock()
    before = st.get("review_week")
    if not review.due(st, now):
        if before != st.get("review_week"):
            STATE.write_text(json.dumps(st), encoding="utf-8")
        return
    try:
        me.say(review.text(me.src, today_ist(now)))
        log("weekly review sent", st["review_week"])
        try:  # owner 9 Dec 2026: the week's bookkeeping snapshot of every strategy (strategies/journal.py)
            from bots.tradegenome_sentinel.strategies import journal  # noqa: PLC0415
            log("strategy journal stored", len(journal.snapshot_all(me.src)))
        except Exception as e:  # noqa: BLE001 - the review is sent either way; the snapshot can be taken by hand
            log("strategy journal not stored:", type(e).__name__, str(e)[:200])
    except Exception as e:  # noqa: BLE001 - try again next pass
        st["review_week"] = before
        log("weekly review not sent:", type(e).__name__, str(e)[:200])
    STATE.write_text(json.dumps(st), encoding="utf-8")


def grade_watch(me, st: dict) -> None:
    """Owner 10 Dec 2026: a grade off its benchmark is pushed once a day (lens/grade_watch.py). A failure is tried again
    the next day; it never stops the poll loop."""
    from bots.tradegenome_sentinel.lens import grade_watch as gw  # noqa: PLC0415
    before = st.get("grade_day")
    try:
        got = gw.run(me.say, me.src, st, me.clock())
        if got:
            log("grade watch sent", len(got))
    except Exception as e:  # noqa: BLE001
        st["grade_day"] = before
        log("grade watch failed:", type(e).__name__, str(e)[:200])
    if st.get("grade_day") != before:
        STATE.write_text(json.dumps(st), encoding="utf-8")


def main() -> int:
    token, chat = config()
    if not token or not chat:
        log("no SENTINEL_LENS_TELEGRAM_TOKEN or chat id in bots/tradegenome_sentinel/.env: nothing to listen to")
        while True:
            time.sleep(3600)
    STATE.parent.mkdir(parents=True, exist_ok=True)
    st = json.loads(STATE.read_text(encoding="utf-8")) if STATE.exists() else {}
    me = Lens(token, chat, notify._api)
    try:
        notify._api(token, "setMyCommands", {"commands": json.dumps(COMMANDS)})
    except (urllib.error.URLError, TimeoutError, OSError, ValueError) as e:
        log("command menu not set:", type(e).__name__)
    log("listening")
    failures = 0
    while True:
        try:
            out = poll(token, st.get("offset", 0))
            if failures:
                log("telegram answering again after", failures, "refusals")
            failures = 0
            for u in out.get("result") or []:
                st["offset"] = u["update_id"] + 1
                STATE.write_text(json.dumps(st), encoding="utf-8")
                try:
                    me.handle(u)
                except Exception as e:  # noqa: BLE001 - one bad update must not stop the next
                    log("update failed:", type(e).__name__, str(e)[:200])
            weekly_review(me, st)
            grade_watch(me, st)
        except urllib.error.HTTPError as e:
            failures += 1
            asked = None
            if e.code == 429:
                try:
                    asked = int(json.loads(e.read().decode() or "{}").get("parameters", {}).get("retry_after", 30)) + 1
                except (ValueError, AttributeError):
                    asked = 30
            wait = backoff(failures, asked)
            log("telegram refused:", e.code, f"waiting {wait}s")
            time.sleep(wait)
        except (urllib.error.URLError, TimeoutError, OSError, ValueError) as e:
            failures += 1
            wait = backoff(failures)
            log("telegram not reachable:", type(e).__name__, f"waiting {wait}s")
            time.sleep(wait)

if __name__ == "__main__":
    sys.exit(main())
