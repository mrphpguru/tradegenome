"""The live trail job (64_TRAILING_SL.md): moves a position's own SL on CoinDCX, only ever tighter, by the style the owner
armed with the PIN (🛡 SL → 📈 Trail on Telegram). Run by the supervisor as the `trail` job.

- The SL always lives ON CoinDCX. If this job, the machine or the internet stops, the SL simply stays where it last was.
- Each move is the same create_tpsl call as Place SL / Move SL (CoinDCX moves the SL in place), tighter only, never at
  or past the price, at most once per closed minute, and only by at least MIN_STEP.
- It follows close_mode: dry = says what it would do, live = moves. Off or locked (/lock, 3 wrong PINs) ends every trail.
- It ends a trail when the position closes, changes size or side, or its SL was changed outside the trail (the app):
  the owner has taken over. ⏹ Stop trailing ends it too.

This job is the only writer of trail.json. The listener only appends arm / stop requests to trail_requests.jsonl.
"""
from __future__ import annotations

import json
import secrets
import time
from datetime import UTC, datetime
from decimal import ROUND_DOWN, ROUND_HALF_UP, Decimal
from pathlib import Path

from bots.tradegenome_sentinel.alerts import store
from bots.tradegenome_sentinel.news import candles
from bots.tradegenome_sentinel.protect import core
from bots.tradegenome_sentinel.trail import styles

STATE = core.LOGS / "trail.json"
REQUESTS = core.LOGS / "trail_requests.jsonl"
MIN = 60_000
Q = 15 * MIN
POLL_S = 10
MIN_STEP = {"xau": Decimal("1"), "xag": Decimal("0.05"), "natgas": Decimal("0.005"), "cl": Decimal("0.05"), "btc": Decimal("28"),
            "eth": Decimal("1.1")}
CARD_EVERY_MS = 5 * MIN
MAX_FAILS = 3
MIN_ORDER_INR = Decimal("612")  # CoinDCX's minimum order value (07-11-2026)
NEWS_MS = 60 * MIN


def new_id() -> str:
    return "t" + secrets.token_hex(4)


def request(kind: str, path: Path = REQUESTS, **facts) -> None:
    """Called by the listener: an arm or stop request for this job to apply."""
    path.parent.mkdir(parents=True, exist_ok=True)
    with open(path, "a", encoding="utf-8", newline="\n") as f:
        f.write(json.dumps({"kind": kind, "at_ms": core._now_ms(), **facts}) + "\n")


def load(path: Path = STATE) -> dict:
    try:
        st = json.loads(path.read_text(encoding="utf-8"))
    except (OSError, ValueError):
        st = {}
    st.setdefault("trails", {})
    st.setdefault("req_offset", 0)
    return st


def save(st: dict, path: Path = STATE, now_ms: int | None = None) -> None:
    cut = (now_ms or core._now_ms()) - 7 * 86_400_000
    st["trails"] = {k: v for k, v in st["trails"].items() if v.get("state") == "active" or v.get("armed_ms", 0) >= cut}
    store._write(path, st)


def active(path: Path = STATE) -> dict:
    """pair → the active trail (for /trades and the 🛡 SL menu)."""
    """book (pair, or pair@WALLET: account/wallets.py) → its active trail."""
    from bots.tradegenome_sentinel.account import wallets
    return {wallets.book(t["pair"], t.get("wallet")): t for t in load(path)["trails"].values() if t.get("state") == "active"}


TRAIL_RULES = ("emabuy", "trend200")  # rules with their own trailing stop (trail_stop in the alerts state); keys never collide


def _rule_trades(m, alerts_root: Path) -> list[dict]:
    st = store.load_state(m, alerts_root) or {}
    return [t for eng in TRAIL_RULES for t in (st.get(eng) or {}).get("trades") or []]


def rule_key(market: str, side: str, alerts_root: Path = store.ROOT) -> str | None:
    """The newest open rule trade on this side with its own trail (EMA buy, EMA200 trendline F1), which style A follows (gold only)."""
    m = store.MARKETS.get(market)
    if m is None:
        return None
    open_ = sorted((t for t in _rule_trades(m, alerts_root) if t.get("status") == "open" and t.get("side") == side),
                   key=lambda t: int(t.get("entry_ms") or 0))
    return str(open_[-1]["key"]) if open_ else None


def rule_stop(tr: dict, alerts_root: Path = store.ROOT) -> float | None:
    m = store.MARKETS[tr["market"]]
    for t in _rule_trades(m, alerts_root):
        if str(t.get("key")) == tr.get("rule_key") and t.get("status") == "open":
            v = t.get("trail_stop") or t.get("stop")
            return float(v) if v not in (None, "") else None
    return None


def _q(market: str, v: float) -> Decimal:
    return Decimal(str(v)).quantize(Decimal(1).scaleb(-store.MARKETS[market].dp), rounding=ROUND_HALF_UP)


def _ist(ms: int) -> str:
    return core.ist(ms)


def news_line(market: str, now_ms: int, state: dict | None = None) -> str | None:
    """The next tier-1 release for this market within the hour, from the news job's calendar."""
    try:
        from bots.tradegenome_sentinel.news import board, calendar, catalog
        state = state if state is not None else json.loads(Path(board.STATE).read_text(encoding="utf-8"))
        for _, e in calendar.upcoming(state, now_ms, NEWS_MS):
            if catalog.tier(e["type"], market) == 1:
                return f"⚠ {e['name']} in {(e['scheduled_ms'] - now_ms) // MIN} min"
    except Exception:  # noqa: BLE001 - the card never fails for the news line
        return None
    return None


def card(tr: dict, now_ms: int, news: str | None = None) -> str:
    s = 1 if tr["side"] == "long" else -1
    entry, risk = float(tr["entry"]), float(tr["risk"])
    head = (f"📈 TRAIL {'ON' if tr['state'] == 'active' else 'ENDED'} · {tr['side'].upper()} {tr['label']} {tr['qty']} @ "
            f"{tr['entry']} · {styles.NAMES[tr['style']]}")
    lines = [("DRY RUN · " if tr.get("mode") == "dry" else "") + head]
    moves = tr.get("moves") or []
    sl = tr["sl_plan"]
    lines.append(f"SL {tr['sl_first']} → {sl}" + (f" · {len(moves)} move{'s' if len(moves) != 1 else ''}, last {_ist(moves[-1]['at_ms'])} IST"
                                                  if moves else " · no move yet"))
    best = tr.get("best")
    if best is not None and risk:
        at_best, locked = round(s * (float(best) - entry) / risk, 2) + 0.0, round(s * (float(sl) - entry) / risk, 2) + 0.0
        lines.append(f"Best {best} · {at_best:+.2f}R at best · locked {locked:+.2f}R")
    b = tr.get("book")
    if b and b.get("state") == "waiting":
        lines.append(f"💰 Books {int(float(b['frac']) * 100)}% at {b['at']}"
                     + (f" · backstop target {b['backstop']} on CoinDCX" if b.get("backstop") else ""))
    elif b and b.get("state") == "done":
        lines.append(f"💰 Booked {b['qty']} at ≈ {b['price']} ({_ist(b['at_ms'])} IST)")
    elif b and b.get("state") in ("skipped", "failed", "unconfirmed", "dry"):
        lines.append(f"💰 Not booked: {b.get('why', b['state'])}")
    if tr.get("start_at") and not moves:
        lines.append(f"Starts when price reaches {tr['start_at']} (the old target): SL to entry, then the 15M candle trail")
    if tr.get("mode") == "dry" and moves:
        lines.append(f"(dry run: the SL on CoinDCX is still {tr['sl_real']})")
    if news and tr["state"] == "active":
        lines.append(news)
    if tr["state"] != "active":
        lines.append(f"Ended: {tr.get('why')}. The SL on CoinDCX stays {tr['sl_real']}.")
    lines.append(f"Updated {_ist(now_ms)} IST")
    return "\n".join(lines)


def stop_keys(tid: str) -> dict:
    return {"inline_keyboard": [[{"text": "⏹ Stop trailing", "callback_data": f"trs|{tid}"}]]}


def _reads():
    from bots.tradegenome_sentinel.account import client
    return {"positions": lambda pair: client.positions([pair]), "prices": client.prices, "orders": client.orders,
            "inr": client.inr_rate}


def _ops() -> dict:
    from bots.tradegenome_sentinel.protect import orders
    return {"stop": orders.place_stop, "book": orders.book_part, "cancel": orders.cancel_target, "exit": orders.exit_position}


def _place(position_id: str, stop: str) -> dict:
    from bots.tradegenome_sentinel.protect import orders
    return orders.place_stop(position_id, stop)


def _position(rows: list[dict], pair: str, wallet: str | None = None) -> dict | None:
    """The position the trail follows: its wallet's (a trail armed before 09-11-2026 has none: INR)."""
    from bots.tradegenome_sentinel.account import wallets
    return wallets.find(rows, pair, wallet or wallets.DEFAULT)


def _sl(row: dict) -> Decimal | None:
    v = core._d(row.get("stop_loss_trigger"))
    return v if v else None


class Trailer:
    def __init__(self, api, token: str, chat: str, path: Path = STATE, requests: Path = REQUESTS, protect_path: Path = core.STATE,
                 audit_path: Path = core.AUDIT, reads=None, place=None, minutes=candles.minutes, rule=rule_stop,
                 news=news_line, now_ms=core._now_ms, ops=None, settle_s: float = 2.0):
        self.api, self.token, self.chat, self.path, self.requests = api, token, chat, path, requests
        self.protect_path, self.audit_path, self.reads, self.place = protect_path, audit_path, reads, place
        self.minutes, self.rule, self.news, self.now_ms = minutes, rule, news, now_ms
        self.ops, self.settle_s = ops, settle_s  # the book / SL / cancel / exit calls; the wait before the read-back

    # ---- Telegram ------------------------------------------------------------------------------------------------------

    def _send(self, text: str, markup: dict | None = None) -> int | None:
        params = {"chat_id": self.chat, "text": text, "disable_web_page_preview": "true"}
        if markup:
            params["reply_markup"] = json.dumps(markup)
        try:
            out = self.api(self.token, "sendMessage", params)
            return ((out or {}).get("result") or {}).get("message_id")
        except Exception:  # noqa: BLE001 - a lost message must not stop the trail
            return None

    def _card(self, tr: dict, force: bool = False) -> None:
        now = self.now_ms()
        if not force and now - tr.get("card_ms", 0) < CARD_EVERY_MS:
            return
        text = card(tr, now, self.news(tr["market"], now) if tr["state"] == "active" else None)
        markup = stop_keys(tr["id"]) if tr["state"] == "active" else None
        tr["card_ms"] = now
        if not tr.get("message_id"):
            tr["message_id"] = self._send(text, markup)
            return
        params = {"chat_id": self.chat, "message_id": str(tr["message_id"]), "text": text}
        params["reply_markup"] = json.dumps(markup or {"inline_keyboard": []})
        try:
            self.api(self.token, "editMessageText", params)
        except Exception:  # noqa: BLE001 - "message is not modified" and the like
            pass

    def _audit(self, event: str, tr: dict, **facts) -> None:
        core.audit("trail " + event, self.audit_path, id=tr["id"], market=tr["market"], side=tr["side"], qty=tr["qty"],
                   style=tr["style"], mode=tr.get("mode"), **facts)

    # ---- requests ------------------------------------------------------------------------------------------------------

    def apply_requests(self, st: dict) -> None:
        try:
            with open(self.requests, "rb") as f:
                f.seek(st["req_offset"])
                data = f.read()
        except OSError:
            return
        if not data.endswith(b"\n"):
            data = data[:data.rfind(b"\n") + 1]
        st["req_offset"] += len(data)
        for line in data.decode("utf-8").splitlines():
            try:
                r = json.loads(line)
            except ValueError:
                continue
            if r.get("kind") == "arm":
                from bots.tradegenome_sentinel.account import wallets
                w = (r.get("wallet") or wallets.DEFAULT).upper()
                for old in st["trails"].values():  # one trail per position (pair + wallet): a new one replaces the old
                    if old["pair"] == r["pair"] and (old.get("wallet") or wallets.DEFAULT) == w and old["state"] == "active":
                        self.end(old, "a new trail was armed")
                tr = {k: r[k] for k in ("id", "market", "pair", "label", "side", "qty", "entry", "style", "rule_key", "start_r",
                                        "start_at", "position") if k in r}
                tr["wallet"] = w
                tr.update({"risk": str(abs(Decimal(r["entry"]) - Decimal(r["sl"]))), "sl_first": r["sl"], "sl_plan": r["sl"],
                           "sl_real": r["sl"], "best": None, "armed_ms": self.now_ms(), "last_bar_ms": 0, "moves": [], "fails": 0,
                           "state": "active", "mode": None})
                if r.get("book"):
                    tr["book"] = {**r["book"], "state": "waiting"}
                st["trails"][tr["id"]] = tr
                self._audit("armed", tr, sl=r["sl"], rule_key=r.get("rule_key"))
            elif r.get("kind") == "stop" and r.get("id") in st["trails"]:
                st["trails"][r["id"]]["stop_requested"] = True

    def end(self, tr: dict, why: str, tell: bool = True) -> None:
        tr["state"], tr["why"] = "ended", why
        self._audit("ended", tr, why=why, sl=tr["sl_real"])
        self._card(tr, force=True)
        if tell:
            self._send(f"📈 Trail ended on {tr['side'].upper()} {tr['label']} {tr['qty']}: {why}. "
                       f"The SL on CoinDCX stays {tr['sl_real']}.")

    # ---- the cycle -----------------------------------------------------------------------------------------------------

    def cycle(self) -> None:
        st = load(self.path)
        self.apply_requests(st)
        pst = core.load(self.protect_path)
        for tr in [t for t in st["trails"].values() if t["state"] == "active"]:
            tr["mode"] = pst.get("close_mode")
            if tr.get("stop_requested"):
                self.end(tr, "you pressed Stop trailing")
            elif not core.close_active(pst):
                self.end(tr, "Close / Move SL from Telegram is off or locked")
            else:
                try:
                    if (tr.get("book") or {}).get("state") == "waiting":
                        self.book_step(st, tr)
                    if tr["state"] == "active":
                        self.step(tr)
                except Exception as e:  # noqa: BLE001 - one trail's error never stops the others
                    self._audit("error", tr, error=f"{type(e).__name__}: {str(e)[:200]}")
                if tr["state"] == "active":
                    self._card(tr, force=not tr.get("message_id"))
        save(st, self.path, self.now_ms())

    # ---- book part at the target (64: "book 50% at target, trail the rest") ---------------------------------------------

    def book_step(self, st: dict, tr: dict) -> None:
        """Every 10 s while waiting: when the live price reaches the target, book the part, SL of the rest to entry, remove
        the backstop target. One try only: anything odd is told and the trail goes on with the position as it is."""
        b = tr["book"]
        s = 1 if tr["side"] == "long" else -1
        reads = self.reads or _reads()
        try:
            last = core._d((reads["prices"]().get(tr["pair"]) or {}).get("last"))
        except Exception:  # noqa: BLE001 - try again in 10 s
            return
        if last is None or s * (last - Decimal(b["at"])) < 0:
            return
        what = f"{tr['side'].upper()} {tr['label']}"
        if tr.get("mode") != "live":
            b.update(state="dry", why="dry run")
            self._audit("would book", tr, at=b["at"], price=str(last))
            self._send(f"DRY RUN 💰 {what} reached the target {b['at']} (now {last}): would book {int(float(b['frac']) * 100)}%, "
                       "move the SL of the rest to entry and remove the backstop. Nothing was sent to CoinDCX.")
            self._card(tr, force=True)
            return
        ops = self.ops or _ops()
        try:
            row = _position(reads["positions"](tr["pair"]), tr["pair"], tr.get("wallet"))
        except Exception:  # noqa: BLE001 - try again in 10 s
            return
        if row is None:
            return self.end(tr, "the position is closed")
        size = core._d(row["active_pos"])
        if (size > 0) != (s == 1) or abs(size) != core._d(tr["qty"]):
            b.update(state="skipped", why=f"the position changed (now {size}) before the target")
            return self.end(tr, b["why"])
        step = Decimal(1).scaleb(min(0, Decimal(tr["qty"]).normalize().as_tuple().exponent))  # 0.004 → 0.001, 100 → 1
        part = (abs(size) * Decimal(str(b["frac"]))).quantize(step, rounding=ROUND_DOWN)
        try:
            inr = part * last * Decimal(str(reads["inr"]()))
        except Exception:  # noqa: BLE001
            inr = None
        if part <= 0 or inr is None or inr < MIN_ORDER_INR:
            b.update(state="skipped", why=f"{part} is below CoinDCX's {MIN_ORDER_INR} INR minimum order" if inr is not None
                     else "the INR rate could not be read")
            self._audit("book skipped", tr, why=b["why"])
            self._send(f"💰 {what} reached the target {b['at']}, but NOT booked: {b['why']}. The trail goes on with the whole position.")
            self._card(tr, force=True)
            return
        b["state"] = "sending"
        save(st, self.path, self.now_ms())  # before the order: it can never be sent twice
        try:
            reply = ops["book"](tr["pair"], tr["side"], part, size, row.get("leverage"), row.get("margin_currency_short_name") or "INR")
        except Exception as e:  # noqa: BLE001 - told, never retried by itself
            b.update(state="failed", why=str(e)[:160])
            self._audit("book failed", tr, part=str(part), error=str(e)[:300])
            self._send(f"⚠ {what}: booking {part} at the target FAILED ({str(e)[:120]}). Nothing booked; the trail goes on with "
                       "the whole position.")
            self._card(tr, force=True)
            return
        self._audit("book sent", tr, part=str(part), price=str(last), reply=str(reply)[:400])
        if self.settle_s:
            time.sleep(self.settle_s)
        try:
            after = _position(reads["positions"](tr["pair"]), tr["pair"], tr.get("wallet"))
        except Exception:  # noqa: BLE001
            after = "unread"
        if after == "unread":
            b.update(state="unconfirmed", why="the position could not be read back")
            self._send(f"⚠ {what}: booking {part} was sent but I could not read the position back. Check the CoinDCX app.")
            return self.end(tr, "the booking could not be confirmed", tell=False)
        if after is None:
            b.update(state="done", qty=str(part), price=str(last), at_ms=self.now_ms())
            return self.end(tr, "the position shows closed after the booking: check the fills")
        size2 = core._d(after["active_pos"])
        if (size2 > 0) != (size > 0):  # flipped: the SL must have filled in the same second. Out at once.
            b.update(state="failed", why="the booking flipped the position")
            try:
                ops["exit"](str(after["id"]))
                gone = "it was exited at once"
            except Exception as e:  # noqa: BLE001
                gone = f"the exit FAILED ({str(e)[:100]}): CLOSE IT IN THE APP NOW"
            self._audit("book flipped", tr, now=str(size2), exit=gone)
            self._send(f"🔴🔴 {what}: the booking turned the position into {size2} (the other side); {gone}.")
            return self.end(tr, "the booking flipped the position", tell=False)
        if abs(size2) == abs(size):
            b.update(state="unconfirmed", why="the position size did not change")
            self._send(f"⚠ {what}: booking {part} was sent but the position is still {size2}. Check the CoinDCX app.")
            return self.end(tr, "the booking could not be confirmed", tell=False)
        done = abs(size) - abs(size2)
        tr["qty"] = str(abs(size2))
        b.update(state="done", qty=str(done), price=str(last), at_ms=self.now_ms())
        notes = []
        entry = _q(tr["market"], float(tr["entry"]))
        if s * (entry - Decimal(tr["sl_real"])) > 0:
            try:
                ops["stop"](str(after["id"]), str(entry))
                tr["sl_real"] = tr["sl_plan"] = str(entry)
                tr["moves"].append({"at_ms": self.now_ms(), "sl": str(entry)})
                notes.append(f"SL of the rest → {entry} (entry)")
            except Exception as e:  # noqa: BLE001
                notes.append(f"⚠ the SL could NOT be moved to entry ({str(e)[:80]}): it stays {tr['sl_real']}")
        try:
            from bots.tradegenome_sentinel.protect import orders as order_kinds
            from bots.tradegenome_sentinel.account import wallets
            tp = next((o for o in wallets.orders_of(reads["orders"](), tr["pair"], tr.get("wallet") or wallets.DEFAULT)
                       if o.get("status") == "untriggered"
                       and o.get("order_type") in order_kinds.TP_TYPES), None)
            if tp is not None:
                ops["cancel"](tp, tr["pair"])
                notes.append("backstop target removed")
        except Exception as e:  # noqa: BLE001
            notes.append(f"⚠ the backstop target could NOT be removed ({str(e)[:80]})")
        self._audit("booked", tr, part=str(done), price=str(last), left=tr["qty"], notes="; ".join(notes))
        self._send(f"💰 Booked {done} of {what} at ≈ {last}. " + ". ".join(notes)
                   + f". The {styles.NAMES[tr['style']]} now follows the remaining {tr['qty']}.")
        self._card(tr, force=True)

    def step(self, tr: dict) -> None:
        now = self.now_ms()
        cur = now // MIN * MIN
        if tr["last_bar_ms"] >= cur - MIN:
            return  # the last closed minute is done
        bars = self.minutes(tr["market"], tr["armed_ms"] // MIN * MIN, cur)
        new_bars = {t: b for t, b in bars.items() if t > tr["last_bar_ms"]}
        if not new_bars:
            return  # no new closed minute in the recording yet
        s = 1 if tr["side"] == "long" else -1
        best = float(tr["best"]) if tr["best"] is not None else float(tr["entry"])
        for b in new_bars.values():
            best = max(best, float(b[1])) if s == 1 else min(best, float(b[2]))
        tr["best"], tr["last_bar_ms"] = str(_q(tr["market"], best)), max(new_bars)
        reads = self.reads or _reads()
        try:
            row = _position(reads["positions"](tr["pair"]), tr["pair"], tr.get("wallet"))
        except Exception as e:  # noqa: BLE001 - try again next minute; the SL on CoinDCX is unchanged
            self._audit("read failed", tr, error=type(e).__name__)
            return
        if row is None:
            return self.end(tr, "the position is closed")
        size = core._d(row["active_pos"])
        if (size > 0) != (s == 1) or abs(size) != core._d(tr["qty"]):
            return self.end(tr, f"the position changed (now {size})")
        real = _sl(row)
        if real != core._d(tr["sl_real"]):
            tr["sl_real"] = str(real) if real is not None else "none"
            return self.end(tr, f"its SL was changed outside the trail (now {real or 'none'}): you have taken over")
        close = float(bars[max(bars)][3])
        end15 = cur // Q * Q
        part = [b for t, b in bars.items() if end15 - Q <= t < end15]
        bar15 = (float(part[0][0]), max(float(p[1]) for p in part), min(float(p[2]) for p in part), float(part[-1][3])) if part else None
        rule = self.rule(tr) if tr["style"] == "rule" else None
        if tr["style"] == "rule" and rule is None:
            return self.end(tr, "the EMA buy rule trade it follows has ended")
        new = styles.next_stop(tr["style"], tr["market"], tr["side"], float(tr["entry"]), float(tr["risk"]), float(tr["sl_plan"]),
                               best, close, bar15, rule, float(tr.get("start_r") or 1.0))
        if new is None:
            return
        newq = _q(tr["market"], new)
        plan = Decimal(tr["sl_plan"])
        if s * (newq - plan) < MIN_STEP[tr["market"]]:
            return
        try:
            last = core._d((reads["prices"]().get(tr["pair"]) or {}).get("last"))
        except Exception:  # noqa: BLE001
            last = None
        if last is None or s * (last - newq) <= 0:
            return  # no live price, or the price is already at the new SL: wait
        first_lock = s * (newq - Decimal(tr["entry"])) >= 0 > s * (plan - Decimal(tr["entry"]))
        if tr["mode"] != "live":
            tr["sl_plan"] = str(newq)
            tr["moves"].append({"at_ms": now, "sl": str(newq), "dry": True})
            self._audit("would move", tr, sl=str(newq), best=tr["best"])
            self._card(tr, force=True)
            return
        try:
            reply = (self.place or _place)(str(row["id"]), str(newq))
        except Exception as e:  # noqa: BLE001 - told, retried next minute, ended after MAX_FAILS
            tr["fails"] += 1
            self._audit("move failed", tr, sl=str(newq), error=str(e)[:300])
            if tr["fails"] >= MAX_FAILS:
                return self.end(tr, f"CoinDCX refused {MAX_FAILS} moves in a row ({str(e)[:120]})")
            self._send(f"⚠ Trail could not move the SL of {tr['label']} to {newq} ({str(e)[:120]}). It stays {tr['sl_real']}; "
                       "trying again next minute.")
            return
        tr["fails"] = 0
        try:
            seen = _sl(_position(reads["positions"](tr["pair"]), tr["pair"], tr.get("wallet")) or {})
        except Exception:  # noqa: BLE001
            seen = None
        if seen is not None and seen != newq:
            tr["sl_real"] = tr["sl_plan"] = str(seen)
            self._audit("moved, read back differs", tr, sl=str(newq), seen=str(seen), reply=str(reply)[:300])
            return self.end(tr, f"CoinDCX shows SL {seen} after moving it to {newq}: check the app")
        tr["sl_real"] = tr["sl_plan"] = str(newq)
        tr["moves"].append({"at_ms": now, "sl": str(newq)})
        self._audit("moved", tr, sl=str(newq), best=tr["best"], reply=str(reply)[:300])
        self._card(tr, force=True)
        if first_lock:
            locked = s * (newq - Decimal(tr["entry"]))
            self._send(f"🛡 Trail: {tr['side'].upper()} {tr['label']} SL now {newq} "
                       + ("(at entry: the trade can no longer lose, before fees)" if locked == 0 else f"(locks {locked:+} pts)"))


def main() -> int:
    from bots.tradegenome_sentinel.alerts import notify
    token, chat = notify.telegram_config()
    me = Trailer(notify._api, token, chat)
    print(f"{datetime.now(UTC).isoformat(timespec='seconds')} trail job running", flush=True)
    while True:
        try:
            me.cycle()
        except Exception as e:  # noqa: BLE001 - the job keeps going; the SLs on CoinDCX are unchanged
            print(f"{datetime.now(UTC).isoformat(timespec='seconds')} cycle failed: {type(e).__name__} {str(e)[:200]}", flush=True)
        time.sleep(POLL_S)
