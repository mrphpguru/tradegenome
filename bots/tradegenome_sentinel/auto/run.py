"""One pass of the auto job (99_AUTO_TRADE_EXECUTION.md §2–3, build step 1: DRY only).

For each live strategy's fresh ready signal (protect.core.setups: the same reader Place SL uses) and each wallet whose
cell is One-click on the panel, it runs every gate, sizes the trade and builds the exact order, then writes ONE log line
(auto/log.py) with all of it. Nothing is ever sent from this step: master DRY logs "would send"; master LIVE logs
"LIVE not built yet: nothing sent" (fail closed until build steps 3–4). Master OFF or no valid settings: nothing.
"""
from __future__ import annotations

import json
import os
import time
from datetime import UTC, datetime, timedelta
from decimal import Decimal
from pathlib import Path

from bots.tradegenome_sentinel.auto import gates as G
from bots.tradegenome_sentinel.auto import kill
from bots.tradegenome_sentinel.auto import settings as S
from bots.tradegenome_sentinel.auto.log import Log
from bots.tradegenome_sentinel.data import native

STATUS = native.STORAGE / "auto" / "status.json"
HEARTBEAT_S = 30
LOOK_BACK_MS = 30 * 60_000  # a signal older than this is never logged (start-up after a gap: no flood of old setups)
WALLETS = ("INR", "USDT")
LATE_RISK_SLACK = Decimal("1.1")  # at the PIN, risk per lot may be at most 10 % above what the late offer was sized at
LATE = "|late"  # doc 109: a missed setup taken late is its own decision key (one late chance per setup and wallet)
DONE_STATES = ("offered", "expired", "refused", "failed", "cancelled")  # an offer in any other state traded
ACTS_ON = {"one_click"}  # Auto + veto / Auto are locked on the panel (doc 98 §8)
CARD_RETRIES = 60  # a failed card edit is tried again each pass (5 s) for about 5 minutes
SLOW_PASS_MS = 3000  # a pass slower than this is logged with where its time went


def day_start_ms(now_ms: int) -> int:
    """The trading day starts 06:00 IST = 00:30 UTC (the panel's change wait and daily stop use the same hour)."""
    t = datetime.fromtimestamp(now_ms / 1000, UTC)
    start = t.replace(hour=0, minute=30, second=0, microsecond=0)
    return int((start if t >= start else start - timedelta(days=1)).timestamp() * 1000)


ENTRIES = ("market", "limit")  # owner 30 Nov: FVG (a resting limit) too, "make this strategy functional"


def engines(registry: dict) -> dict[str, tuple[str, str]]:
    """engine → (strategy id, entry): live strategies whose entry is declared in the registry — `market` (at once) or
    `limit` (a resting order at the strategy's price, cancelled when the strategy says). One without a declared entry is
    never acted on, whatever the panel says."""
    return {s["engine"]: (s["id"], s["entry"]) for s in registry.get("strategies") or []
            if s.get("engine") and s.get("status") != "retired" and s.get("entry") in ENTRIES}


def windows(registry: dict) -> dict[str, str]:
    """engine → its tested trading window (session catalog strategy_windows), when the strategy declares one: part of
    its frozen rule (owner 13 Nov), and automation trades only inside it (owner 30 Nov: as tested)."""
    return {s["engine"]: s["window"] for s in registry.get("strategies") or [] if s.get("engine") and s.get("window")}


def oid(row: dict) -> str:
    """A decision's One-click offer id: the start of its log line's hash (unique, and short enough for a button)."""
    return str(row.get("hash", ""))[:12]


class Runner:
    def __init__(self, settings: S.Settings, log: Log, sources, registry: dict, status_path: Path = STATUS,
                 kill_path: Path = kill.PATH, executor=None, offers_path: Path | None = None,
                 approvals_path: Path | None = None, lease=None) -> None:
        from bots.tradegenome_sentinel.auto import offers as O  # noqa: PLC0415
        self.settings, self.log, self.src, self.status_path, self.kill_path = settings, log, sources, status_path, kill_path
        self.executor = executor  # One-click Place after your PIN (auto/execute.py); None = no Place button
        self.lease = lease  # auto/lease.Lease: beat every pass; only the holder sends
        self.reconciled = False  # doc 99 §5: no approval is acted on until a first reconcile pass read CoinDCX cleanly
        self.reconciled_at: int | None = None
        self.card_retry: dict[tuple, int] = {}  # cards whose edit failed: told again each pass, at most CARD_RETRIES
        self.cards_q = None  # the card worker's queue (start_card_worker); None = cards told in the pass (tests)
        self.last_pass: dict = {}
        self.offers_path, self.approvals_path = offers_path or O.OFFERS, approvals_path or O.APPROVALS
        self.late_path = (offers_path.parent / "late") if offers_path else O.LATE_ASKS
        self.map = engines(registry)
        self.windows = windows(registry)
        self.status: dict = {}
        self.status_at = -1e9

    def _status(self, **kw) -> None:
        """status.json: what the job sees; rewritten on a change and at least every HEARTBEAT_S, so its age tells the
        panel whether the job is alive."""
        now = time.monotonic()
        if kw != self.status or now - self.status_at >= HEARTBEAT_S:
            self.status, self.status_at = kw, now
            self.status_path.parent.mkdir(parents=True, exist_ok=True)
            tmp = self.status_path.with_suffix(".tmp")
            tmp.write_text(json.dumps({**kw, "at": datetime.now(UTC).isoformat(timespec="seconds")}, indent=1), encoding="utf-8")
            os.replace(tmp, self.status_path)

    def _counts(self, sid: str, now_ms: int) -> tuple[int, int]:
        """Trades today = entries really sent to CoinDCX (intent "sent"), not dry-run decisions (owner 3 Dec 2026: the
        daily limit was counting "would send" lines and blocked later setups)."""
        if self.executor is None:
            return 0, 0
        d0 = day_start_ms(now_ms)
        sent = {r["id"]: r for r in self.executor.intents.rows if r.get("state") == "sent" and int(r.get("at_ms", 0)) >= d0}
        return sum(1 for r in sent.values() if r.get("strategy") == sid), len(sent)

    def step(self, now_ms: int) -> list[dict]:
        """Approvals and resting limits first (also while OFF or STOPPED: a STOP must still cancel a resting limit),
        then new signals."""
        t, ms = time.monotonic(), {}

        def lap(name):
            nonlocal t
            now = time.monotonic()
            ms[name], t = int((now - t) * 1000), now
        if self.lease is not None:
            self.lease.beat()
        lap("lease")
        changed = self.repair_all(now_ms)
        lap("reconcile")
        changed += self.act(now_ms)
        lap("approvals")
        late = self.late_all(now_ms) if self.reconciled else []
        out = self._decide_all(now_ms)
        lap("signals")
        self.offer(out + late, now_ms)
        self.tell(out + changed + late)
        lap("cards")
        self.last_pass = ms
        if sum(ms.values()) > SLOW_PASS_MS:  # owner 3 Dec: a setup decided 54 s after its card — find where the time goes
            print("AUTO slow pass", ms, flush=True)
        return out

    def _decide_all(self, now_ms: int) -> list[dict]:
        stop = kill.stopped(self.kill_path)
        if stop:  # checked first, every pass: nothing is planned or sent while the STOP file exists
            self._status(master="STOPPED", why=f"STOP by {stop.get('by')} at {stop.get('at')}", version=None)
            return []
        doc, why = self.settings.get()
        master = S.master(doc)
        if doc is None or master == "off":
            self._status(master="off" if doc else "no settings", why=why, version=(doc or {}).get("version"))
            return []
        self._status(master=master, why=None, version=doc.get("version"))
        out = []
        for market in self.src.markets():
            for sig in self.src.setups(market):
                sid, entry = self.map.get(sig["engine"], (None, None))
                if sid is None or now_ms - int(sig["at_ms"]) > LOOK_BACK_MS:
                    continue
                sig = {**sig, "entry_type": entry, "window": self.windows.get(sig["engine"])}
                for wallet in WALLETS:
                    mode = S.mode(doc, sid, market, wallet)
                    key = f"{sid}|{market}|{wallet}|{sig['key']}"
                    if mode not in ACTS_ON or self.log.seen(key):
                        continue
                    out.append(self.decide(doc, master, sid, market, wallet, mode, sig, key, now_ms))
        return out

    def offer(self, new: list[dict], now_ms: int) -> list[dict]:
        """A decision that would send, in a One-click cell, becomes an offer: ▶ Place … (PIN) on the card."""
        from bots.tradegenome_sentinel.auto import card  # noqa: PLC0415
        from bots.tradegenome_sentinel.auto import offers as O  # noqa: PLC0415
        if self.executor is None:
            return []
        book = O.load(self.offers_path)
        for r in new:
            if r["outcome"] not in ("would_send", "not_sent") or r["mode"] != "one_click" or not r.get("order"):
                continue
            limit = r["order"]["order"].get("time_in_force") == "good_till_cancel"
            book[oid(r)] = {"id": oid(r), "key": r["key"], "market": r["market"], "wallet": r["wallet"], "mode": r["mode"],
                            "strategy": r["strategy"], "signal": r["signal"], "order": r["order"]["order"],
                            "max_qty": (r.get("size") or {}).get("max_qty") or r["order"]["order"]["total_quantity"],
                            "label": card.label(r), "created_ms": now_ms, "state": "offered", "size": "full",
                            **({"late": r["late"]} if r.get("late") else {}),
                            "expires_ms": now_ms + (O.LIMIT_EXPIRE_MS if limit else O.MARKET_EXPIRE_MS)}
            half = (r.get("size") or {}).get("half_qty")
            if half:  # owner 9 Dec 2026: ▶ Half beside ▶ Full; taking one withdraws the other (act())
                o = book[oid(r)]
                book[oid(r) + "h"] = {**o, "id": oid(r) + "h", "size": "half", "order": {**o["order"], "total_quantity": half},
                                      "max_qty": half, "label": f"{r['wallet']} {half}", "pair_id": oid(r)}
                o["pair_id"] = oid(r) + "h"
        O.save(book, self.offers_path)
        return []

    RECONCILE_EVERY_MS = 15_000

    def repair_all(self, now_ms: int) -> list[dict]:
        """The reconciler (doc 99 §5): first at start, then every 15 s. Returns the decision rows whose card changed."""
        from bots.tradegenome_sentinel.auto import offers as O  # noqa: PLC0415
        if self.executor is None or (self.reconciled_at is not None and now_ms - self.reconciled_at < self.RECONCILE_EVERY_MS):
            return []
        self.reconciled_at = now_ms
        book, moved = O.load(self.offers_path), set()
        try:
            for k, o in list(book.items()):
                if o.get("state") == "resting" or not self.executor.states(k):
                    continue  # resting limits are followed by act(); no intent = nothing was ever sent
                new = self.executor.repair(o, now_ms)
                if new != o:
                    book[k] = new
                    moved.add(k)
                    print("AUTO reconcile", k, new["state"], new.get("note"), flush=True)
            self.reconciled = True
        except Exception as e:  # noqa: BLE001 - not clean: approvals wait for the next pass
            print("AUTO reconcile failed", repr(e)[:200], flush=True)
        if moved:
            O.save(book, self.offers_path)
        return [r for r in self.log.rows if oid(r) in moved]

    def act(self, now_ms: int) -> list[dict]:
        """Approvals (your PIN) → Place; resting limits → filled / cancelled; open offers past their time → expired.
        Returns the decision rows whose card must say something new."""
        from bots.tradegenome_sentinel.auto import offers as O  # noqa: PLC0415
        if self.executor is None:
            return []
        book, moved = O.load(self.offers_path), set()
        for a in (O.approvals(self.approvals_path) if self.reconciled else []):  # none before a clean reconcile
            o = book.get(str(a.get("id")))
            if o is not None:
                gone = self.late_gone(o, now_ms) if o.get("state") == "offered" else None
                book[o["id"]] = {**o, "state": "refused", "note": gone, "done_ms": now_ms} if gone else self.executor.place(o, now_ms)
                O.save(book, self.offers_path)  # at once: the next pass must see it was acted on
                moved.add(o["id"])
                print("AUTO place", o["id"], o["label"], book[o["id"]]["state"], book[o["id"]].get("note"), flush=True)
                if book[o["id"]]["state"] in ("placed", "resting"):
                    self._took(o)
                twin = book.get(o.get("pair_id") or "")
                if twin and twin.get("state") == "offered":  # Full or Half: one trade per setup, never both
                    book[twin["id"]] = {**twin, "state": "cancelled", "note": f"{o.get('size', 'full')} chosen", "done_ms": now_ms}
                    moved.add(twin["id"])
            O.done(a)
        for k, o in list(book.items()):
            if o["state"] == "offered" and now_ms > int(o["expires_ms"]):
                book[k] = {**o, "state": "expired", "done_ms": now_ms}
                moved.add(k)
            elif o["state"] == "resting":
                new = self.executor.reconcile(o, now_ms, self.src.price(o["order"]["pair"]))
                if new != o:
                    book[k] = new
                    moved.add(k)
                    print("AUTO resting", k, new["state"], new.get("note"), flush=True)
        if moved:
            O.save(book, self.offers_path)
        return [r for r in self.log.rows if oid(r) in moved]

    @staticmethod
    def _took(o: dict) -> None:
        """▶ Take it placed the trade: the card's decision is Took (owner 9 Dec 2026: one question per card)."""
        try:
            from bots.tradegenome_sentinel.auto import card  # noqa: PLC0415
            from bots.tradegenome_sentinel.decisions import core as decisions  # noqa: PLC0415
            row = card.ready_row(o["market"], o["signal"]["engine"], str(o["signal"]["key"]))
            if row and decisions.chosen(row["id"]) != "took":
                late = str(o.get("key", "")).endswith(LATE)
                decisions.record(o["market"], row, "took", text="↻ Take it late (One-click)" if late else "▶ Take it (One-click)",
                                 source="one_click_late" if late else "one_click")
        except Exception as e:  # noqa: BLE001 - the trade is placed either way; only the record is missing
            print("AUTO took record failed", repr(e)[:200], flush=True)

    def _setup(self, market: str, engine: str, key: str) -> dict | None:
        return next((x for x in self.src.setups(market) if x.get("engine") == engine and str(x.get("key")) == str(key)), None)

    def late_gone(self, o: dict, now_ms: int) -> str | None:
        """At your PIN, a late offer (doc 109) is checked against the strategy again: still open, the same SL, price
        short of the SL and target. None = go on to Place, which runs every other gate at the live price."""
        if not str(o.get("key", "")).endswith(LATE):
            return None
        sig = o["signal"]
        cur = self._setup(o["market"], sig["engine"], str(sig["key"]))
        if cur is None:
            return "the strategy no longer holds this setup"
        stop = cur.get("stop_now") or cur.get("stop")
        if str(stop) != str(sig["stop"]):
            return f"the strategy moved its SL to {stop}: tap ↻ Take it late again"
        price = self.src.price(o["order"]["pair"])
        g = G.still_live({**cur, "stop": stop}, price, now_ms)
        if not g.ok:
            return g.detail
        sized = (o.get("late") or {}).get("price")
        if not sized:
            return "the price the late offer was sized at is not known: tap ↻ Take it late again"
        then, now = abs(Decimal(str(sized)) - Decimal(str(stop))), abs(price - Decimal(str(stop)))
        if now > then * LATE_RISK_SLACK:  # the quantity was sized at `then`: never more risk than approved (codex P1, PR 2)
            return f"price {price} is further from the SL than when the size was set ({sized}): tap ↻ Take it late again"
        return None

    def late_all(self, now_ms: int) -> list[dict]:
        """↻ Take it late / a reply "take" on the card (doc 109, owner 10 Dec 2026): each ask is decided once at the
        live price. A passing decision becomes an offer (▶ Place, PIN) like any other; the rest are told on the card."""
        from bots.tradegenome_sentinel.auto import offers as O  # noqa: PLC0415
        out = []
        for a in O.late_asks(self.late_path):
            try:
                rows, why = self.late_one(a, now_ms)
            except Exception as e:  # noqa: BLE001 - one bad ask never stops the job
                rows, why = [], f"not checked ({repr(e)[:120]})"
            out += rows
            if why:
                say = getattr(self.src, "say", None)
                if say:
                    say(a.get("market"), a.get("engine"), str(a.get("key")), f"↻ Take it late: {why}")
                print("AUTO late", a.get("market"), a.get("engine"), a.get("key"), why, flush=True)
            O.done(a)
        return out

    def late_one(self, a: dict, now_ms: int) -> tuple[list[dict], str | None]:
        from bots.tradegenome_sentinel.auto import offers as O  # noqa: PLC0415
        market, engine, key = a.get("market"), a.get("engine"), str(a.get("key"))
        stop = kill.stopped(self.kill_path)
        if stop:
            return [], f"auto trading is STOPPED (by {stop.get('by')})"
        doc, why = self.settings.get()
        master = S.master(doc)
        if doc is None or master == "off":
            return [], "auto trading is OFF" if doc else f"no valid settings from the panel ({why})"
        sid, entry = self.map.get(engine, (None, None))
        if sid is None:
            return [], "this strategy is not automated"
        if entry != "market":
            return [], "only market-entry strategies can be taken late (a limit setup waits at its own price)"
        sig = self._setup(market, engine, key)
        if sig is None:
            return [], "the strategy no longer holds this setup"
        sig = {**sig, "stop": sig.get("stop_now") or sig["stop"], "entry_type": entry, "window": self.windows.get(engine)}
        book, rows, notes = O.load(self.offers_path), [], []
        for wallet in WALLETS:
            if S.mode(doc, sid, market, wallet) not in ACTS_ON:
                continue
            base = f"{sid}|{market}|{wallet}|{sig['key']}"
            mine = [o for o in book.values() if o.get("key") in (base, base + LATE)]
            if any(o.get("state") == "offered" for o in mine):
                notes.append(f"{wallet}: its ▶ Place is still open on the card")
            elif any(o.get("state") not in DONE_STATES for o in mine):
                notes.append(f"{wallet}: already taken")
            elif self.log.seen(base + LATE):
                notes.append(f"{wallet}: already had its late chance")
            else:
                rows.append(self.decide(doc, master, sid, market, wallet, "one_click", sig, base + LATE, now_ms, late=True))
        if not rows:
            return [], "; ".join(notes) or "no One-click wallet for this strategy on the panel"
        return rows, None

    def tell(self, new: list[dict]) -> None:
        """Hand the card updates to the card worker (never blocks a decision or a ▶ Place: Telegram can take 15 s or
        fail; owner 3 Dec 2026), or do them here when no worker runs (tests)."""
        sigs = [(r["market"], r["signal"]["engine"], str(r["signal"]["key"])) for r in new]
        if self.cards_q is None:
            self._tell(sigs)
            return
        for sig in sigs:
            self.cards_q.put(sig)

    def start_card_worker(self) -> None:
        import queue  # noqa: PLC0415
        import threading  # noqa: PLC0415
        self.cards_q = queue.Queue()

        def work():
            while True:
                try:
                    first = self.cards_q.get(timeout=5)
                    sigs = [first]
                except queue.Empty:
                    sigs = []
                while not self.cards_q.empty():
                    sigs.append(self.cards_q.get_nowait())
                try:
                    self._tell(sigs)  # also tries the failed ones again (card_retry), at most every 5 s
                except Exception as e:  # noqa: BLE001
                    print("AUTO card worker", repr(e)[:200], flush=True)
        threading.Thread(target=work, name="auto-cards", daemon=True).start()

    def _tell(self, new_sigs: list[tuple]) -> None:
        """Each signal decided in this pass gets its block on the strategy's own ready message (owner 30 Nov: "this
        card only"), with every wallet's decision for that signal so far. A Telegram failure never stops the job."""
        done = set()
        todo = list(new_sigs) + list(self.card_retry)
        for sig in todo:
            if sig in done:
                continue
            done.add(sig)
            rows = [x for x in self.log.rows if (x.get("market"), (x.get("signal") or {}).get("engine"),
                                                 str((x.get("signal") or {}).get("key"))) == sig]
            try:
                from bots.tradegenome_sentinel.auto import offers as O  # noqa: PLC0415
                book = O.load(self.offers_path)
                status, _, kb = self.src.tell(sig[0], rows, book)
                print("AUTO card", sig, status, flush=True)
                if "error" in str(status):  # Telegram did not answer: the card is told again next pass (owner 1 Dec)
                    self.card_retry[sig] = self.card_retry.get(sig, 0) + 1
                    if self.card_retry[sig] > CARD_RETRIES:
                        self.card_retry.pop(sig, None)
                else:
                    self.card_retry.pop(sig, None)
                mine = [oid(x) for x in rows if oid(x) in book]
                if mine and kb is not None:  # the card's buttons, to put back after the PIN keypad (own file: the
                    O.save_markup({k: kb for k in mine}, self.offers_path.parent / "markup.json")  # offers stay the job's)
            except Exception as e:  # noqa: BLE001
                print("AUTO card failed", sig, repr(e)[:200], flush=True)
                self.card_retry[sig] = self.card_retry.get(sig, 0) + 1
                if self.card_retry[sig] > CARD_RETRIES:
                    self.card_retry.pop(sig, None)

    def decide(self, doc, master, sid, market, wallet, mode, sig, key, now_ms, late: bool = False) -> dict:
        rules, account = S.rules(doc, sid, market, wallet) or {}, doc["account"]
        pair = self.src.pair(market)
        cell_n, all_n = self._counts(sid, now_ms)
        t0 = time.monotonic()
        facts = self.src.facts(market, pair, wallet, now_ms, strategy=sid)
        facts_ms = int((time.monotonic() - t0) * 1000)
        facts.trades_today_cell, facts.trades_today_all = cell_n, all_n
        gl = G.evaluate(sig, market, rules, account, facts)
        sized = sig
        if late:  # doc 109: the strategy's trade still open replaces "signal fresh"; size from the live price to the SL
            gl = [G.still_live(sig, facts.price, now_ms), *(g for g in gl if g.name != "signal fresh")]
            if facts.price is not None:
                sized = {**sig, "entry": str(facts.price)}
        v = G.verdict(gl, mode)
        size = G.plan(sized, market, wallet, rules, account, doc.get("qty_ceiling") or {}, facts) if v["pass"] else None
        if size and size.get("qty"):  # margin / liquidation needs the quantity (doc 98 §3.5)
            gl.append(G.margin(sized, size, wallet, facts))
            v = G.verdict(gl, mode)
        order = None
        if v["pass"] and size and size.get("qty"):
            order = G.body(str(rules.get("entry_order", "market")), sized, pair, wallet, size["qty"], rules, facts.exchange)
        if not rules:
            v = {**v, "pass": False, "failed": ["no rules for this cell on the panel"], "failed_why": "no rules for this cell on the panel"}
        if not v["pass"]:
            outcome, why = "skip", "failed: " + (v.get("failed_why") or ", ".join(v["failed"]))
        elif order is None:
            outcome, why = "skip", (size or {}).get("blocked") or "no quantity"
        elif master == "dry":
            outcome, why = "would_send", "DRY: logged, nothing sent"
        else:
            outcome, why = "not_sent", "LIVE not built yet: nothing sent"
        return self.log.write({
            "key": key, "at_ms": now_ms, "at": datetime.fromtimestamp(now_ms / 1000, UTC).isoformat(),
            "strategy": sid, "market": market, "wallet": wallet, "mode": mode, "master": master,
            "settings_version": doc.get("version"), "settings_hash": doc.get("hash"),
            "signal": {k: sig.get(k) for k in ("engine", "key", "at_ms", "side", "entry", "stop", "target", "trail", "entry_type", "window", "exit_at_ms")},
            "price": None if facts.price is None else str(facts.price),
            **({"late": G.late_facts(sig, facts.price, now_ms)} if late else {}),
            "outcome": outcome, "why": why, "warnings": v["warnings"], "not_wired": v["not_wired"],
            "gates": v["gates"], "size": size, "order": order,
            # how late the decision is after the card, and where the time went (owner 1 Dec: the offer came 63 s late)
            "latency_ms": now_ms - int(sig["at_ms"]), "facts_ms": facts_ms, "timings": dict(getattr(facts, "timings", {}) or {})})


class Sources:
    """The real facts, each from its one owner. Every read failure gives None, which the gates then fail or flag."""

    def __init__(self) -> None:
        from bots.tradegenome_sentinel.account import live as account_live  # noqa: PLC0415
        self.portfolio = account_live.PortfolioCache()

    def markets(self) -> list[str]:
        from bots.tradegenome_sentinel.alerts import store  # noqa: PLC0415
        return list(store.MARKETS)

    def tell(self, market: str, rows: list[dict], offers: dict):
        from bots.tradegenome_sentinel.auto import card  # noqa: PLC0415
        return card.post(market, rows, offers=offers)

    def say(self, market: str, engine: str, key: str, text: str) -> None:
        """A short answer under the setup's card (↻ Take it late that could not be offered, doc 109)."""
        from bots.tradegenome_sentinel.alerts import notify  # noqa: PLC0415
        from bots.tradegenome_sentinel.auto import card  # noqa: PLC0415
        r = card.ready_row(market, engine, key)
        notify.telegram_post(text, reply_to=((r or {}).get("notified") or {}).get("message_id"))

    def price(self, pair: str):
        from bots.tradegenome_sentinel.account import client  # noqa: PLC0415
        try:
            last = (client.prices().get(pair) or {}).get("last")
            return Decimal(str(last)) if last is not None else None
        except Exception:  # noqa: BLE001
            return None

    def pair(self, market: str) -> str:
        from bots.tradegenome_sentinel.alerts import store  # noqa: PLC0415
        return store.MARKETS[market].pair

    def setups(self, market: str) -> list[dict]:
        from bots.tradegenome_sentinel.protect import core  # noqa: PLC0415
        try:
            return core.setups(market)
        except Exception:  # noqa: BLE001 - a market without alerts state has no signals
            return []

    def facts(self, market: str, pair: str, wallet: str, now_ms: int, strategy: str | None = None) -> G.Facts:
        from bots.tradegenome_sentinel import session_catalog  # noqa: PLC0415
        from bots.tradegenome_sentinel.account import balances, client  # noqa: PLC0415
        from bots.tradegenome_sentinel.alerts import store  # noqa: PLC0415
        from bots.tradegenome_sentinel.coach import inputs  # noqa: PLC0415
        from bots.tradegenome_sentinel.news import calendar  # noqa: PLC0415
        f = G.Facts(now_ms=now_ms)
        try:
            last = (client.prices().get(pair) or {}).get("last")
            f.price = Decimal(last) if last is not None else None
        except Exception:  # noqa: BLE001
            f.price = None
        try:
            f.session = session_catalog.session_of(now_ms, market)
        except Exception:  # noqa: BLE001
            f.session = None
        try:
            st = json.loads((native.STORAGE / "news" / "calendar.json").read_text(encoding="utf-8"))
            f.news = calendar.nearest_tier1(st, market, now_ms, 8 * 86_400_000, 60 * 60_000)
        except Exception:  # noqa: BLE001
            f.news = None
        bal = balances.load()
        f.wallets = None if bal.get("stale") else bal.get("wallets")
        self._bal = bal
        try:
            pf = self.portfolio.get()
            f.rate = Decimal(str(pf["rate"])) if pf.get("rate") else None
            f.positions = inputs.positions(pf, {m.pair: k for k, m in store.MARKETS.items()})
            rows = pf.get("positions")
            f.book_busy = None if rows is None else any(
                p.get("pair") == pair and (p.get("margin") or "INR") == wallet for p in rows)
        except Exception:  # noqa: BLE001
            f.book_busy = None
        f.exchange = client.instrument_rules(pair, wallet)
        self.step_1b(f, market, pair, wallet, now_ms, strategy, self._bal)
        return f

    # ---- step 1b (owner 30 Nov 2026): the facts the last gates need, each from its one owner -------------------------
    @staticmethod
    def _get(url: str, timeout: float = 20.0):
        import urllib.request  # noqa: PLC0415
        req = urllib.request.Request(url, headers={"User-Agent": "tradegenome-sentinel-auto/1", "Accept": "application/json"})
        with urllib.request.urlopen(req, timeout=timeout) as r:  # CoinDCX's public API refuses a request without a UA (403)
            return json.loads(r.read().decode() or "{}")

    def step_1b(self, f: G.Facts, market: str, pair: str, wallet: str, now_ms: int, strategy: str | None, bal: dict) -> None:
        from datetime import datetime as dt  # noqa: PLC0415

        from bots.tradegenome_sentinel import appmap  # noqa: PLC0415
        from bots.tradegenome_sentinel.account import client, wallets  # noqa: PLC0415
        from bots.tradegenome_sentinel.alerts import store  # noqa: PLC0415
        from bots.tradegenome_sentinel.coach import rules as coach_rules  # noqa: PLC0415
        from bots.tradegenome_sentinel.data import sessions  # noqa: PLC0415
        port = store.MARKETS[market].port
        t = dt.fromtimestamp(now_ms / 1000, UTC)
        try:  # market hours: data/sessions.py (the one calendar; weekend, daily break, closed days)
            if sessions.closed(t) is None:
                f.since_open_min = (t - sessions.last_open_start(t)).total_seconds() / 60
                f.to_close_min = next((m for m in range(0, 181) if sessions.closed(t + timedelta(minutes=m)) is not None), None)
        except Exception:  # noqa: BLE001
            f.since_open_min = None
        # the slow reads run in PARALLEL (owner 1 Dec: the ▶ Place offer came 63 s after the card); each one is timed
        def timed(name, fn):
            t0 = time.monotonic()
            try:
                return fn()
            except Exception as e:  # noqa: BLE001 - None = not read → its gate fails closed
                f.timings[name + "_error"] = type(e).__name__
                return None
            finally:
                f.timings[name] = int((time.monotonic() - t0) * 1000)

        def book_read():
            rows = client.positions([pair])
            return rows, client.orders()
        jobs = {"status": lambda: self._get(appmap.local_url(port, "/api/live/status"), 5),
                "coach": lambda: self._get(appmap.local_url(port, "/api/coach"), 20).get("facts"),
                "orderbook": lambda: self._get(client.ORDERBOOK.format(pair=pair, depth=10), 5),
                "book": book_read}
        if strategy:
            jobs["health"] = lambda: self._get(appmap.local_url(port, f"/api/strategies/detail?id={strategy}&market={market}"), 20)
        from concurrent.futures import ThreadPoolExecutor  # noqa: PLC0415
        with ThreadPoolExecutor(max_workers=len(jobs)) as pool:
            got = {k: fut.result() for k, fut in {k: pool.submit(timed, k, fn) for k, fn in jobs.items()}.items()}
        st = got.get("status")
        if st is None:
            f.feed = None
        else:  # the market's own chart page (Feed Guard watches it): a quiet market is fresh while its newest minute ≤ 150 s
            age = None
            if st.get("latest_completed_close"):
                age = (t - dt.fromisoformat(st["latest_completed_close"].replace("Z", "+00:00"))).total_seconds()
            fresh = bool(st.get("session_open") and not st.get("last_error") and age is not None and age <= 150)
            f.feed = {"fresh": fresh, "why": None if fresh else ("session closed" if not st.get("session_open") else
                      f"feed error: {st['last_error']}" if st.get("last_error") else f"newest minute {int(age or 0)} s old")}
        f.coach = got.get("coach")  # the coach's raw facts (bias, ATR, today's R, streak, week): one owner of that maths
        d_ = got.get("health")
        f.health = None if d_ is None else {"settings_ok": bool((d_.get("settings") or {}).get("ok")), "level": (d_.get("health") or {}).get("level")}
        ob = got.get("orderbook")  # CoinDCX's public order book: best ask − best bid
        try:
            f.spread = min(Decimal(a) for a in ob["asks"]) - max(Decimal(b) for b in ob["bids"]) if ob else None
        except (KeyError, ValueError, ArithmeticError):
            f.spread = None
        bk = got.get("book")  # this book, fresh: busy, its leverage; and its open entry orders
        if bk is None:
            f.book_busy, f.leverage, f.open_orders = None, None, None
        else:
            rows, orders = bk
            f.book_busy = wallets.find(rows, pair, wallet) is not None
            row = next((r for r in rows if r.get("pair") == pair and wallets.wallet(r) == wallet), None)
            f.leverage = Decimal(str(row["leverage"])) if row and row.get("leverage") else None
            f.open_orders = sum(1 for o in wallets.orders_of(orders, pair, wallet) if o.get("order_type") in ("market_order", "limit_order"))
        w = ((bal or {}).get("wallets") or {}).get(wallet) if not (bal or {}).get("stale") else None
        f.available = Decimal(str(w["available"])) if w and w.get("available") is not None else None
        try:  # every open trade (all pairs, both wallets) and a correlated one on the same side
            pf = self.portfolio.get()
            rows_all = pf.get("positions")
            f.open_positions = None if rows_all is None else sum(1 for p in rows_all if p.get("qty") or p.get("lots"))
            group = next((g for g, ms in coach_rules.GROUPS.items() if market in ms), None)
            mine = None
            for pos in f.positions or []:
                if pos.market != market and group and pos.market in coach_rules.GROUPS[group]:
                    mine = f"{pos.market} {pos.side} ({pos.wallet})"
            f.group_busy = mine
        except Exception:  # noqa: BLE001
            f.open_positions = None
