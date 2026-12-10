"""One-click Place: what happens after your PIN (99_AUTO_TRADE_EXECUTION.md §3–5; owner 30 Nov 2026: "there must be a
button, one click and the trade is executed"; the PIN is the approval, also while master is DRY).

Market entry (EMA5, EMA buy, Trendline):
  checks → intent `sending` (fsynced, before anything is sent) → entry → the position read back (≤ 10 s) → the SL on
  CoinDCX (create_tpsl) and read back → refused or not shown → the position is EXITED at once → the target.
Limit entry (FVG): the same checks → intent → a resting limit at the strategy's price (`resting`, its order id). Every
  pass (reconcile): filled → SL + target as above; cancelled when 05:30 IST comes (end of the CoinDCX day), when the
  price reaches the SL side first, or when you STOP.
Time exit (Asia box breakout, doc 105 §4; owner 8 Dec 2026 "yes do"): a placed trade whose signal carries `exit_at_ms`
  is closed by the reconciler at that time (the same full exit as ✖ Close), as tested; while STOPPED it is left to you.
Never twice: an offer id with any intent line is never sent again (also after a restart). One book (pair + wallet) is
locked from the fresh read to the SL. Every read failure means nothing is sent.
"""
from __future__ import annotations

import fcntl
import time
from datetime import UTC, datetime, timedelta
from decimal import Decimal
from pathlib import Path

from bots.tradegenome_sentinel.auto import gates as G
from bots.tradegenome_sentinel.auto import kill
from bots.tradegenome_sentinel.auto import settings as S
from bots.tradegenome_sentinel.auto.log import Log
from bots.tradegenome_sentinel.data import native

INTENTS = native.STORAGE / "auto" / "intents.jsonl"
LOCKS = native.STORAGE / "auto" / "locks"
FILL_WAIT_S = 10
CANCEL_HOUR_UTC = (0, 0)  # 05:30 IST = 00:00 UTC: the end of the CoinDCX day (FVG's own cancel time)
SKIP_ON_PLACE = {"signal fresh"}  # the offer's own expiry replaces it; every other gate runs again at the live price


def d(v) -> Decimal | None:
    try:
        return None if v in (None, "") else Decimal(str(v))
    except Exception:  # noqa: BLE001
        return None


def arm_rule_trail(o: dict, pos: dict, sl: str, requests=None) -> None:
    """Hand a trailing strategy's trade to the trail job (64_TRAILING_SL.md) with style A · rule: it follows the
    strategy's own trail stop for this setup key — the exit as tested (owner 30 Nov 2026)."""
    from bots.tradegenome_sentinel.trail import live as trail_live  # noqa: PLC0415
    from bots.tradegenome_sentinel.alerts import store  # noqa: PLC0415
    sig = o["signal"]
    kw = {"path": requests} if requests else {}
    trail_live.request("arm", **kw, id=trail_live.new_id(), market=o["market"], pair=o["order"]["pair"], wallet=o["wallet"],
                       label=store.MARKETS[o["market"]].label, side=sig["side"], qty=str(abs(Decimal(str(pos.get("active_pos") or 0)))),
                       entry=str(pos.get("avg_price")), sl=sl, style="rule", rule_key=str(sig.get("key")), position=str(pos.get("id")))


def late_resize(o: dict, price, exchange: dict) -> tuple[dict, str | None]:
    """A late offer (doc 109) at your PIN: same SL and TP, never refused for price (owner 10 Dec 2026: the trader's call),
    but when price ran further from the SL since the size was set, the quantity is cut so a hit SL still loses what
    the card showed. Never raised."""
    sized = (o.get("late") or {}).get("price")
    if price is None or not sized:
        return o, None
    stop = Decimal(str(o["signal"]["stop"]))
    then, now = abs(Decimal(str(sized)) - stop), abs(Decimal(str(price)) - stop)
    if not then or now <= then:
        return o, None
    q = Decimal(str(o["order"]["total_quantity"])) * then / now
    step = Decimal(str(exchange.get("quantity_increment") or "0")) or None
    if step:
        q = (q / step).to_integral_value(rounding="ROUND_DOWN") * step
    if q <= 0 or q < Decimal(str(exchange.get("min_quantity") or "0")):
        return o, f"price {price} ran so far from the SL that the size for the card's risk is below the minimum lot"
    q = q.normalize()
    return {**o, "order": {**o["order"], "total_quantity": format(q, "f")},
            "resized": f"size cut {o['order']['total_quantity']} → {format(q, 'f')}: price {price} is further from the SL"}, None


def entry_type(order: dict) -> str:
    """limit for a resting limit (FVG), else market: read from the order the decision built, never assumed."""
    return "limit" if order.get("order_type") == "limit_order" and order.get("time_in_force") == "good_till_cancel" else "market"


def next_cancel_ms(from_ms: int) -> int:
    t = datetime.fromtimestamp(from_ms / 1000, UTC)
    c = t.replace(hour=CANCEL_HOUR_UTC[0], minute=CANCEL_HOUR_UTC[1], second=0, microsecond=0)
    if c <= t:
        c += timedelta(days=1)
    return int(c.timestamp() * 1000)


class Book:
    """pair@wallet lock (doc 99 §4): held from the fresh read to the SL; a second Place on the same book waits for none."""

    def __init__(self, pair: str, wallet: str, root: Path = LOCKS) -> None:
        root.mkdir(parents=True, exist_ok=True)
        self.f = open(root / f"{pair}@{wallet}.lock", "w")  # noqa: SIM115

    def __enter__(self):
        try:
            fcntl.flock(self.f, fcntl.LOCK_EX | fcntl.LOCK_NB)
        except OSError:
            self.f.close()
            raise RuntimeError("another order on this book is in progress") from None
        return self

    def __exit__(self, *a):
        fcntl.flock(self.f, fcntl.LOCK_UN)
        self.f.close()


class Executor:
    def __init__(self, settings, ex: dict, facts, intents: Log | None = None, kill_path=kill.PATH, locks: Path = LOCKS,
                 sleep=time.sleep, lease=None) -> None:
        # ex: positions(pair), orders(), send(order, max_qty, leverage), cancel(order_id), stop(position_id, price),
        #     target(position_id, price), exit(position_id), trail(offer, position_row, sl)
        self.settings, self.ex, self.facts = settings, ex, facts
        self.intents = intents or Log(INTENTS)
        self.kill_path, self.locks, self.sleep = kill_path, locks, sleep
        self.lease = lease or (lambda: (True, None))  # auto/lease.Lease.held in the job: only the lease holder may send

    def _intent(self, o: dict, state: str, **kw) -> None:
        self.intents.write({"id": o["id"], "state": state, "market": o["market"], "wallet": o["wallet"],
                            "strategy": o["strategy"], "at_ms": int(time.time() * 1000), **kw})

    def sent_before(self, oid: str) -> bool:
        return any(r.get("id") == oid for r in self.intents.rows)

    @staticmethod
    def _row(rows: list[dict], pair: str, wallet: str) -> dict | None:
        from bots.tradegenome_sentinel.account import wallets  # noqa: PLC0415
        return next((r for r in rows if r.get("pair") == pair and wallets.wallet(r) == wallet), None)

    def _open(self, rows, pair, wallet):
        from bots.tradegenome_sentinel.account import wallets  # noqa: PLC0415
        return wallets.find(rows, pair, wallet)

    # ---- Place (after your PIN) --------------------------------------------------------------------------------------
    def place(self, o: dict, now_ms: int) -> dict:
        """Returns the offer with its new state and `note` (what the card says)."""
        def refuse(why: str, state: str = "refused") -> dict:
            return {**o, "state": state, "note": why, "done_ms": now_ms}

        if o.get("state") != "offered":
            return o
        if self.sent_before(o["id"]):
            return refuse("already sent once: an offer is never sent twice")
        if now_ms > int(o["expires_ms"]):
            return refuse("too late: the offer had expired", "expired")
        stop = kill.stopped(self.kill_path)
        if stop:
            return refuse(f"auto trading is STOPPED (by {stop.get('by')})")
        held, why_not = self.lease()
        if not held:
            return refuse(why_not or "this machine does not hold the auto trade lease")
        doc, why = self.settings.get()
        if doc is None or S.master(doc) == "off":
            return refuse("auto trading is OFF" if doc else f"no valid settings from the panel ({why})")
        if S.mode(doc, o["strategy"], o["market"], o["wallet"]) != "one_click":
            return refuse("this strategy · market · wallet is no longer One-click on the panel")
        pair, wallet = o["order"]["pair"], o["wallet"]
        sig = {**o["signal"], "entry_type": entry_type(o["order"])}  # from the order itself: a resting limit skips chasing
        try:
            with Book(pair, wallet, self.locks):
                try:
                    rows, open_orders = self.ex["positions"](pair), self.ex["orders"]()
                except Exception as e:  # noqa: BLE001 - nothing is sent without a fresh read
                    return refuse(f"CoinDCX could not be read ({str(e)[:80]})")
                if self._open(rows, pair, wallet):
                    return refuse("a position is already open on this pair in this wallet")
                from bots.tradegenome_sentinel.account import wallets  # noqa: PLC0415
                if wallets.orders_of(open_orders, pair, wallet):
                    return refuse("an order is already open on this pair in this wallet")
                facts = self.facts(o["market"], pair, wallet, now_ms, strategy=o["strategy"])
                lev = (self._row(rows, pair, wallet) or {}).get("leverage")
                if not d(lev):
                    return refuse("the pair's leverage is not known in this wallet (open the pair once in the CoinDCX app)")
                # the fresh read above is the truth for this book: flat, no order of ours, the pair's leverage
                facts.book_busy, facts.open_orders, facts.leverage = False, 0, d(lev)
                rules = S.rules(doc, o["strategy"], o["market"], wallet) or {}
                skip = SKIP_ON_PLACE | ({"chasing"} if str(o.get("key", "")).endswith("|late") else set())  # doc 109: the trader's call
                gl = [g for g in G.evaluate(sig, o["market"], rules, doc["account"], facts) if g.name not in skip]
                gl.append(G.margin(sig, {"qty": o["order"]["total_quantity"]}, wallet, facts))
                failed = [g.name for g in gl if g.ok is False and g.level == "hard"]
                if failed:  # with the numbers: what the price was and what the limit is (owner 9 Dec 2026)
                    return refuse("checks at the live price: " + G.explain(gl, failed))
                if str(o.get("key", "")).endswith("|late"):
                    o, why = late_resize(o, facts.price, facts.exchange or {})
                    if why:
                        return refuse(why)
                self._intent(o, "sending", order=o["order"], leverage=str(lev))
                try:
                    reply = self.ex["send"](o["order"], o["max_qty"], lev)
                except Exception as e:  # noqa: BLE001 - never resent by itself; the reconcile reads what happened
                    self._intent(o, "failed", why=str(e)[:300])
                    return refuse(f"CoinDCX refused the entry: {str(e)[:120]}", "failed")
                from bots.tradegenome_sentinel.auto.orders import order_id  # noqa: PLC0415
                oid = order_id(reply)
                self._intent(o, "sent", order_id=oid, reply=str(reply)[:500])
                if o["order"]["order_type"] == "limit_order":
                    return {**o, "state": "resting", "order_id": oid, "placed_ms": now_ms,
                            "cancel_ms": next_cancel_ms(now_ms), "note": "resting on CoinDCX"}
                return self._protect({**o, "order_id": oid, "placed_ms": now_ms}, pair, wallet, wait=True)
        except RuntimeError as e:
            return refuse(str(e))

    def _protect(self, o: dict, pair: str, wallet: str, wait: bool) -> dict:
        """The position read back → SL (read back) → target. A refused or unseen SL exits the position at once."""
        pos = None
        for _ in range(FILL_WAIT_S if wait else 1):
            try:
                pos = self._open(self.ex["positions"](pair), pair, wallet)
            except Exception:  # noqa: BLE001
                pos = None
            if pos:
                break
            if wait:
                self.sleep(1)
        if not pos:
            if wait:
                self._intent(o, "not_filled")
                return {**o, "state": "failed", "note": "sent, but no position appeared within 10 s; check the CoinDCX app"}
            return o
        pid, sig = str(pos.get("id")), o["signal"]
        filled = {"position_id": pid, "avg": str(pos.get("avg_price")), "qty": str(abs(Decimal(str(pos.get("active_pos") or 0))))}
        self._intent(o, "filled", **filled)
        o = {**o, **filled}
        try:
            self.ex["stop"](pid, sig["stop"])
            seen = d((self._open(self.ex["positions"](pair), pair, wallet) or {}).get("stop_loss_trigger"))
        except Exception as e:  # noqa: BLE001
            seen, err = None, str(e)[:120]
        else:
            err = "CoinDCX does not show it"
        if not seen:
            try:
                self.ex["exit"](pid)
                self._intent(o, "exited", why=f"SL not placed: {err}")
                return {**o, "state": "failed", "note": f"SL not placed ({err}): the position was EXITED at once"}
            except Exception as e:  # noqa: BLE001
                self._intent(o, "unprotected", why=f"SL not placed: {err}; exit failed: {str(e)[:120]}")
                return {**o, "state": "failed", "note": f"⚠️ SL NOT placed and the exit failed: close it in the CoinDCX app NOW ({str(e)[:80]})"}
        self._intent(o, "protected", sl=str(seen))
        o = {**o, "state": "placed", "sl_seen": str(seen), "note": f"SL {seen} on CoinDCX" + (f" · {o['resized']}" if o.get("resized") else "")}
        if sig.get("trail"):  # as tested (owner 30 Nov): the strategy's own trail follows the trade (trail job style A · rule)
            try:
                self.ex["trail"](o, pos, str(seen))
                self._intent(o, "trail", style="rule", rule_key=str(sig.get("key")))
                o["note"] += " · the strategy's own trail follows it"
            except Exception as e:  # noqa: BLE001 - the SL stays on CoinDCX; told
                o["note"] += f" · trail NOT armed ({str(e)[:60]}): move the SL yourself"
        if sig.get("target") and not sig.get("trail"):
            try:
                self.ex["target"](pid, sig["target"])
                self._intent(o, "target", tp=str(sig["target"]))
                o["note"] += f" · target {sig['target']}"
            except Exception as e:  # noqa: BLE001 - the SL stays; told, never retried by itself
                o["note"] += f" · target NOT placed ({str(e)[:60]})"
        return o

    # ---- the reconciler (doc 99 §5): at every start and every 15 s, before any new entry ------------------------------
    DONE = ("failed", "not_filled", "exited", "cancelled", "closed", "lost", "unprotected", "time_exit")
    TIME_EXIT_TELL_AFTER = 3  # failed time-exit tries (15 s apart) before the card says "close it yourself"
    WATCH = ("protected", "target", "trail", "sl_restored")
    LOST_AFTER_MS = 60_000

    def states(self, oid: str) -> list[dict]:
        return [r for r in self.intents.rows if r.get("id") == oid]

    def repair(self, o: dict, now_ms: int) -> dict:
        """Finishes what a crash (or a lost answer) left half done, from what CoinDCX shows now; watches a placed trade
        until it closes (its SL must stay on CoinDCX). Never sends a new entry. Read failure → unchanged, next pass."""
        rows = self.states(o["id"])
        if not rows or rows[-1]["state"] in self.DONE:
            return o
        held, _ = self.lease()
        if not held:
            return o
        last, pair, wallet, sig = rows[-1], o["order"]["pair"], o["wallet"], o["signal"]
        try:
            pos = self._open(self.ex["positions"](pair), pair, wallet)
            orders = self.ex["orders"]()
        except Exception:  # noqa: BLE001
            return o
        if pos is not None and sig.get("side") and (Decimal(str(pos.get("active_pos") or 0)) > 0) != (sig["side"] == "long"):
            pos = None  # the other side: not the trade Sentinel placed
        sent_id = next((r.get("order_id") for r in reversed(rows) if r.get("order_id")), None)
        state = last["state"]
        if state in ("sending", "sent"):
            if pos is not None:  # it filled: protect it now
                try:
                    with Book(pair, wallet, self.locks):
                        return self._protect({**o, "order_id": sent_id, "note": "recovered after a restart"}, pair, wallet, wait=False)
                except RuntimeError:
                    return o
            if o["order"]["order_type"] == "limit_order":
                from bots.tradegenome_sentinel.account import wallets  # noqa: PLC0415
                mine = [x for x in wallets.orders_of(orders, pair, wallet) if x.get("order_type") == "limit_order"
                        and x.get("side") == o["order"]["side"] and (sent_id is None or str(x.get("id")) == sent_id)]
                if mine:
                    oid = str(mine[0].get("id"))
                    if state == "sending":
                        self._intent(o, "sent", order_id=oid, why="recovered after a restart")
                    placed = int(last.get("at_ms") or now_ms)
                    return {**o, "state": "resting", "order_id": oid, "placed_ms": placed, "cancel_ms": next_cancel_ms(placed),
                            "note": "resting on CoinDCX (recovered after a restart)"}
            if now_ms - int(last.get("at_ms") or now_ms) >= self.LOST_AFTER_MS:
                self._intent(o, "lost", why="no position and no order on CoinDCX for it")
                return {**o, "state": "failed", "note": "sent, but CoinDCX shows no position or order for it: nothing is open", "done_ms": now_ms}
            return o
        if state == "filled":
            if pos is None:
                self._intent(o, "closed", why="the position closed before its SL was confirmed")
                return {**o, "state": "closed", "note": "closed", "done_ms": now_ms}
            try:
                with Book(pair, wallet, self.locks):
                    return self._protect({**o, "order_id": sent_id}, pair, wallet, wait=False)
            except RuntimeError:
                return o
        if state in self.WATCH:
            if pos is None:
                self._intent(o, "closed")
                return {**o, "state": "closed", "note": (o.get("note") or "") + " · closed", "done_ms": now_ms}
            if sig.get("exit_at_ms") and now_ms >= int(sig["exit_at_ms"]):
                return self._time_exit(o, pos, now_ms)
            if d(pos.get("stop_loss_trigger")):
                return o
            sl = next((r.get("sl") for r in reversed(rows) if r.get("sl")), None) or sig["stop"]
            pid = str(pos.get("id"))
            try:
                self.ex["stop"](pid, sl)
                seen = d((self._open(self.ex["positions"](pair), pair, wallet) or {}).get("stop_loss_trigger"))
            except Exception:  # noqa: BLE001
                seen = None
            if seen:
                self._intent(o, "sl_restored", sl=str(seen))
                return {**o, "note": (o.get("note") or "") + f" · SL {seen} put back"}
            try:
                self.ex["exit"](pid)
                self._intent(o, "exited", why="its SL was gone and could not be put back")
                return {**o, "state": "failed", "note": "its SL was gone and could not be put back: the position was EXITED", "done_ms": now_ms}
            except Exception as e:  # noqa: BLE001
                self._intent(o, "unprotected", why=f"SL gone, exit failed: {str(e)[:120]}")
                return {**o, "state": "failed", "note": "⚠️ SL gone and the exit failed: close it in the CoinDCX app NOW", "done_ms": now_ms}
        return o

    def _time_exit(self, o: dict, pos: dict, now_ms: int) -> dict:
        """The strategy's own clock exit: the whole position closed (positions/exit, as ✖ Close). STOP = left to you."""
        base = (o.get("note") or "").split(" · time exit")[0]
        if kill.stopped(self.kill_path):
            if "STOPPED" not in (o.get("note") or ""):
                return {**o, "note": base + " · time exit due, but auto trading is STOPPED: close it yourself (✖ Close)"}
            return o
        pid = str(pos.get("id"))
        try:
            self.ex["exit"](pid)
        except Exception as e:  # noqa: BLE001 - tried again next pass (15 s); told after a few tries
            tries = int(o.get("time_exit_tries") or 0) + 1
            why = str(e)[:80]
            note = base + (f" · time exit FAILED {tries}×: close it in the CoinDCX app or ✖ Close ({why})" if tries >= self.TIME_EXIT_TELL_AFTER
                           else f" · time exit: trying again ({why})")
            return {**o, "time_exit_tries": tries, "note": note}
        self._intent(o, "time_exit", position_id=pid)
        return {**o, "state": "closed", "note": base + " · time exit: the position was closed (the rule's clock)", "done_ms": now_ms}

    # ---- every pass: resting limits ----------------------------------------------------------------------------------
    def reconcile(self, o: dict, now_ms: int, price: Decimal | None) -> dict:
        if o.get("state") != "resting" or not self.lease()[0]:
            return o
        pair, wallet, sig = o["order"]["pair"], o["wallet"], o["signal"]
        try:
            pos = self._open(self.ex["positions"](pair), pair, wallet)
        except Exception:  # noqa: BLE001 - try again next pass
            return o
        if pos:
            try:
                with Book(pair, wallet, self.locks):
                    return self._protect(o, pair, wallet, wait=False)
            except RuntimeError:
                return o
        stop = d(sig["stop"])
        long = sig["side"] == "long"
        why = None
        if kill.stopped(self.kill_path):
            why = "auto trading was STOPPED"
        elif now_ms >= int(o["cancel_ms"]):
            why = "not filled by 05:30 IST (end of the CoinDCX day)"
        elif price is not None and stop is not None and ((long and price <= stop) or (not long and price >= stop)):
            why = f"price {price} reached the SL side before the fill"
        if not why:
            return o
        try:
            self.ex["cancel"](o["order_id"])
        except Exception as e:  # noqa: BLE001 - tried again next pass
            return {**o, "note": f"cancel failed, trying again ({str(e)[:60]})"}
        self._intent(o, "cancelled", why=why)
        return {**o, "state": "cancelled", "note": f"cancelled: {why}", "done_ms": now_ms}
