"""Which setup a real trade came from (66_TRADE_SETUP_TAG.md).

When a new CoinDCX lot opens, in either wallet, the listener asks once on Telegram which setup it came from:
- a recent Sentinel setup that matches the lot's side and price, shown first with ✓ (the same match Place SL uses)
- the other rules
- "Own idea"

The trader can change the answer by tapping another button. The account-sync job sends the answer, with the lot's
wallet, to the journal (setup + the alert's key). An unanswered lot stays untagged: nothing is guessed. This module
writes only its own file. It places no order and changes no rule.
"""
from __future__ import annotations

import json
import os
import secrets
from datetime import UTC, datetime, timedelta
from pathlib import Path

from bots.tradegenome_sentinel.alerts import store
from bots.tradegenome_sentinel.decisions import core

STATE = core.ROOT / "trade_setups.json"
FRESH_MS = 30 * 60_000  # only a lot opened in the last 30 minutes is asked; an older one is recorded as not asked
CHOICES = (("ema5", "EMA5"), ("emabuy", "EMA buy 15M"), ("ngfvg", "FVG after CHoCH"), ("trend200", "EMA200 trendline F1"),
           ("asiabo", "Asia box breakout"), ("newsbr", "News bracket"), ("asiafvg", "Asia sweep FVG 5M"), ("own", "Own idea"))
LABEL = dict(CHOICES)
IST = timedelta(hours=5, minutes=30)


def load(path: Path = STATE) -> dict:
    try:
        return json.loads(path.read_text(encoding="utf-8"))
    except (OSError, ValueError):
        return {"lots": {}}


def save(st: dict, path: Path = STATE) -> None:
    path.parent.mkdir(parents=True, exist_ok=True)
    tmp = path.with_suffix(".tmp")
    with open(tmp, "w", encoding="utf-8") as f:
        f.write(json.dumps(st, indent=1))
        f.flush()
        os.fsync(f.fileno())
    tmp.replace(path)


def tags(path: Path = STATE) -> dict[str, tuple[str, str | None, str | None]]:
    """lot key → (setup, alert key or None, opened_by or None) for every tagged lot: read by the account-sync job."""
    return {k: (r["setup"], r.get("setup_key"), r.get("opened_by")) for k, r in load(path)["lots"].items() if r.get("setup")}


AUTO_MATCH_MS = 10 * 60_000  # a lot opened within 10 min of a Sentinel fill on the same book is that fill


def placed_by_sentinel(market: str, wallet: str, side: str | None, opened_ms: int, intents=None, offers=None) -> dict | None:
    """The One-click ▶ Place (auto/execute.py) that opened this lot, if any: same market, wallet and side, filled
    within AUTO_MATCH_MS. Read-only: the auto job's own files."""
    from bots.tradegenome_sentinel.auto import offers as O  # noqa: PLC0415
    from bots.tradegenome_sentinel.auto.execute import INTENTS  # noqa: PLC0415
    from bots.tradegenome_sentinel.auto.log import read  # noqa: PLC0415
    rows = intents if intents is not None else read(INTENTS)
    book = offers if offers is not None else O.load()
    best = None
    for r in rows:
        if r.get("state") != "filled" or r.get("market") != market or r.get("wallet") != wallet:
            continue
        o = book.get(r.get("id")) or {}
        sig = o.get("signal") or {}
        if side and sig.get("side") and sig["side"] != side:
            continue
        gap = abs(int(r.get("at_ms") or 0) - opened_ms)
        if gap <= AUTO_MATCH_MS and (best is None or gap < best[0]):
            best = (gap, {"engine": sig.get("engine"), "key": sig.get("key"), "offer": r.get("id"),
                          "opened_by": "auto" if o.get("mode") == "auto" else "one_click"})  # doc 101 §3: Auto is locked today
    return best[1] if best else None


def _hhmm(ms: int) -> str:
    return (datetime.fromtimestamp(ms / 1000, UTC) + IST).strftime("%H:%M")


def _when(ms: int) -> str:
    return (datetime.fromtimestamp(ms / 1000, UTC) + IST).strftime("%d %b %H:%M")


def text(r: dict) -> str:
    from bots.tradegenome_sentinel.account import wallets
    icon, when = ("🏷", f" · opened {_when(r['opened_ms'])} IST") if r.get("late") else ("🆕", "")
    state = f" · {r['status']}" if r.get("status") else ""
    head = f"{icon} {r['label']} {r['side'].upper()} {r['qty']} @ {r['entry']} · {wallets.tag(r.get('wallet') or wallets.DEFAULT)}{when}{state}"
    if r.get("setup"):
        j = r.get("journal")
        saved = ("Saved in the journal." if j == "saved" else "Saved here; the journal gets it with the next sync." if j == "later"
                 else f"Saved here, not yet in the journal ({j}): the next sync sends it." if j else "Saved to the journal within a minute.")
        return f"{head}\n✅ Setup: {LABEL[r['setup']]}" + (f" (alert {_hhmm(r['match']['at_ms'])})" if r.get("setup_key") else "") + \
            f"\n{saved} Tap another to change it."
    m = r.get("match")
    why = f"\n✓ Matches the {LABEL.get(m['engine'], m['engine'])} setup sent at {_hhmm(m['at_ms'])} IST." if m else ""
    return f"{head}\nWhich setup is this trade?{why}\nNo answer = it stays untagged in the journal."


def keys(r: dict) -> dict:
    rid, m, chosen = r["id"], r.get("match"), r.get("setup")

    def b(code: str, label: str) -> dict:
        return {"text": ("✅ " if chosen == code else "") + label, "callback_data": f"stg|{rid}|{code}"}
    rows = []
    if m:
        rows.append([b(m["engine"], f"{LABEL.get(m['engine'], m['engine'])} · {_hhmm(m['at_ms'])} ✓ matches")])
    rest = [b(code, label) for code, label in CHOICES if not (m and code == m["engine"])]
    rows += [rest[i:i + 2] for i in range(0, len(rest), 2)]
    return {"inline_keyboard": rows}


class Tagger:
    def __init__(self, api, token: str, chat: str, path: Path = STATE, setups=None, now_ms=None, ticket=None) -> None:
        from bots.tradegenome_sentinel.protect import core as protect_core
        self.api, self.token, self.chat, self.path = api, token, chat, path
        self.setups = setups or protect_core.setups
        self.match = protect_core.match
        self.now_ms = now_ms or (lambda: int(datetime.now(UTC).timestamp() * 1000))
        self.ticket = ticket

    def _ticket(self, method: str, path: str, body: dict | None = None) -> tuple[int, dict]:
        if self.ticket is None:
            from bots.tradegenome_sentinel.viewer.journal import ticket  # noqa: PLC0415
            self.ticket = ticket
        return self.ticket(method, path, body)

    def ask_untagged(self, days: int = 14, limit: int = 8) -> str:
        """/tag: asks about recent journal trades that have no setup yet (older ones, or ones not answered)."""
        from bots.tradegenome_sentinel.viewer import journal
        code, out = self._ticket("GET", f"trades/untagged?days={days}")
        if code != 200:
            return f"The journal did not answer ({str(out.get('message'))[:120]}). Try again in a minute."
        markets = {v[0]: k for k, v in journal.SYMBOLS.items()}
        st, asked = load(self.path), 0
        rows = out.get("trades") or []
        for tr in rows[:limit]:
            market = markets.get(str(tr.get("symbol")))
            if market is None or not tr.get("key"):
                continue
            try:
                opened = int(datetime.fromisoformat(str(tr["opened_at"]).replace("Z", "+00:00")).timestamp() * 1000)
            except (KeyError, ValueError):
                opened = 0
            old = st["lots"].get(tr["key"]) or {}
            r = {**old, "id": old.get("id") or "s" + secrets.token_hex(4), "market": market, "label": store.MARKETS[market].label,
                 "wallet": tr.get("wallet") or old.get("wallet"), "side": tr.get("direction"), "qty": tr.get("quantity"),
                 "entry": tr.get("entry"), "opened_ms": opened, "setup": None, "setup_key": None, "late": True, "status": tr.get("status")}
            try:
                r["match"] = self.match({"side": r["side"], "entry": r["entry"], "opened_ms": opened}, self.setups(market))
            except Exception:  # noqa: BLE001
                r["match"] = None
            out_msg = self.api(self.token, "sendMessage", {"chat_id": self.chat, "text": text(r), "reply_markup": json.dumps(keys(r))})
            r["asked"], r["message_id"] = True, ((out_msg or {}).get("result") or {}).get("message_id")
            st["lots"][tr["key"]] = r
            asked += 1
        save(st, self.path)
        if not rows:
            return f"Every CoinDCX trade of the last {days} days has a setup. ✅"
        more = f" {len(rows) - limit} more after these: send /tag again once these are answered." if len(rows) > limit else ""
        return f"{asked} trade{'s' if asked != 1 else ''} without a setup (last {days} days), asked above.{more}"

    def owns(self, data: str) -> bool:
        return data.startswith("stg|")

    def tick(self, views: dict) -> None:
        """Asks once about every new lot in either wallet. A lot first seen when it is already old is only recorded."""
        from bots.tradegenome_sentinel.account import wallets
        st, now, changed = load(self.path), self.now_ms(), False
        for market, m in store.MARKETS.items():
            for w in wallets.WALLETS:
                for lot in (views.get(wallets.book(m.pair, w)) or {}).get("lots") or []:
                    key = lot.get("key")
                    if not key or key in st["lots"]:
                        continue
                    changed = True
                    opened = int(lot.get("opened_ms") or 0)
                    r = {"id": "s" + secrets.token_hex(4), "market": market, "label": m.label, "wallet": w, "side": lot.get("side"),
                         "qty": lot.get("qty"), "entry": lot.get("entry"), "opened_ms": opened, "setup": None, "setup_key": None}
                    st["lots"][key] = r
                    auto = None
                    try:
                        auto = placed_by_sentinel(market, w, lot.get("side"), opened)
                    except Exception:  # noqa: BLE001 - no match: asked as usual
                        auto = None
                    if auto and auto.get("engine") in LABEL:  # Sentinel placed it (▶ Place + PIN): tagged, not asked
                        r.update({"setup": auto["engine"], "setup_key": str(auto["key"]) if auto.get("key") else None,
                                  "opened_by": auto["opened_by"], "asked": False, "tagged_ms": now, "offer": auto["offer"]})
                        try:
                            code, out = self._ticket("POST", "trades/tag", {"key": key, "setup": r["setup"], "opened_by": r["opened_by"],
                                                                            **({"setup_key": r["setup_key"]} if r["setup_key"] else {})})
                            r["journal"] = "saved" if code == 200 else "later" if code == 404 else str(out.get("message"))[:80]
                        except Exception as e:  # noqa: BLE001 - the account sync sends it with the trade anyway
                            r["journal"] = type(e).__name__
                        continue
                    if now - opened > FRESH_MS:
                        r["asked"] = False  # it was open before this existed, or Sentinel was down: not asked late
                        continue
                    try:
                        r["match"] = self.match(lot, self.setups(market))
                    except Exception:  # noqa: BLE001 - no match is shown; the question is still asked
                        r["match"] = None
                    out = self.api(self.token, "sendMessage", {"chat_id": self.chat, "text": text(r), "reply_markup": json.dumps(keys(r))})
                    r["asked"], r["message_id"] = True, ((out or {}).get("result") or {}).get("message_id")
        if changed:
            save(st, self.path)

    def press(self, cb: dict) -> None:
        msg = cb.get("message") or {}
        if str((msg.get("chat") or {}).get("id")) != self.chat:
            return
        parts = str(cb.get("data")).split("|")
        st = load(self.path)
        found = next(((k, r) for k, r in st["lots"].items() if len(parts) == 3 and r.get("id") == parts[1]), None)
        if found is None or parts[2] not in LABEL:
            self.api(self.token, "answerCallbackQuery", {"callback_query_id": cb["id"], "text": "Not saved: that trade is not known."})
            return
        _, r = found
        m = r.get("match")
        r["setup"] = parts[2]
        r["setup_key"] = str(m["key"]) if m and m.get("engine") == parts[2] else None
        r["tagged_ms"] = self.now_ms()
        try:  # straight into the journal as well; the account-sync job also sends it while the trade is open
            code, out = self._ticket("POST", "trades/tag", {"key": found[0], "setup": r["setup"],
                                                            **({"setup_key": r["setup_key"]} if r["setup_key"] else {})})
            r["journal"] = "saved" if code == 200 else "later" if code == 404 else str(out.get("message"))[:80]
        except Exception as e:  # noqa: BLE001
            r["journal"] = type(e).__name__
        save(st, self.path)
        self.api(self.token, "answerCallbackQuery", {"callback_query_id": cb["id"], "text": f"Saved: {LABEL[parts[2]]}"})
        self.api(self.token, "editMessageText", {"chat_id": self.chat, "message_id": str(msg.get("message_id")), "text": text(r),
                                                  "reply_markup": json.dumps(keys(r))})
