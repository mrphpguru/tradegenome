"""The leg trader (job "legs", doc 115): trades with several legs on NSE and MCX, its own process (R16) beside the crypto
auto job, with the same STOP file, lease, log format and PIN.

Every pass, for every rule the paper runner reports (auto/legs_feed.py):
  · DRY, for every rule on paper: its new trade is checked, sized and driven through the real order code (auto/legs.py)
    against a pretend broker at the broker's real prices. Nothing can be sent. The result says what orders, waits and
    prices would have made of the paper trade.
  · One-click, only for a rule the owner switched on at the Auto trade page: the trade is offered on Telegram with ▶ Place; his PIN is the
    approval, every check runs again, then the same code drives the real broker.
The page's master switch at OFF, or the page not readable = no new trade of either kind.
Then every open trade follows its paper trade: a leg the rule closed is closed here.

  python -m bots.tradegenome_sentinel.auto.legs_run         run (every 5 s)
  python -m bots.tradegenome_sentinel.auto.legs_run show    the trades so far and why others were not taken
"""
from __future__ import annotations

import hashlib
import json
import os
import sys
import time
from datetime import UTC, datetime
from pathlib import Path

from bots.tradegenome_sentinel.auto import kill, legs_checks, legs_feed
from bots.tradegenome_sentinel.auto import offers as O
from bots.tradegenome_sentinel.auto.legs import OPEN_STATES, Legs, held, whole
from bots.tradegenome_sentinel.auto.log import Log
from bots.tradegenome_sentinel.broker import Refused, rules
from bots.tradegenome_sentinel.broker.pretend import Pretend
from bots.tradegenome_sentinel.options import catalog, charges

ROOT = legs_feed.ROOT
EVERY_S = 5
REST_S = 15  # an open trade that rests is looked at this often
OFFER_MS = 5 * 60_000
LOOK_BACK_MS = 10 * 60_000  # an older trade is never logged: no flood after a start


def plan(feed: dict, sig: dict, broker, only: set[str] | None = None) -> list[dict]:
    """The paper trade's legs as orders: the broker's own contract, qty (what one ₹1 move is worth, as the paper money
    counts it) and quantity (what the broker counts). Refused when the two do not agree: never a guessed size."""
    und = catalog.underlying(feed["underlying"])
    if und is None:
        raise Refused(f"unknown underlying {feed['underlying']}")
    per, out = catalog.per_point(und, feed.get("size")), []
    for lg in sig["legs"]:
        if only is not None and lg["slot"] not in only:
            continue
        if not lg["want"]:  # half of a trade is another trade
            raise Refused("the rule has already closed a leg of this trade")
        c = broker.contract(lg, feed["underlying"], feed.get("size"))
        if c["counts"] == "units" and c["lot"] != whole(per):
            raise Refused(f"{c['symbol']}: the broker's lot is {c['lot']}, ours {per:g}")
        out.append({**lg, "qty": lg["lots"] * per, "quantity": lg["lots"] * (1 if c["counts"] == "lots" else c["lot"]), "contract": c})
    return out


def money(t: dict, broker: str) -> dict:
    """Rupees after charges of what was really filled (an open leg counts at nothing: only closed quantity)."""
    und, gross, cost = catalog.underlying(t["underlying"]) or {}, 0.0, 0.0
    for lg in t["legs"]:
        scale = lg["qty"] / lg["quantity"]
        seg = und.get("futures_charges_segment") if lg["kind"] == "FUT" else und.get("charges_segment")
        for o in lg["orders"]:
            if o["filled"]:
                gross += o["avg"] * o["filled"] * scale * (1 if o["side"] == "sell" else -1)
                cost += charges.segment_order_inr(seg, o["avg"], round(o["filled"] * scale), o["side"] == "sell", broker, o["day"])["total"]
    return {"gross_inr": round(gross, 2), "charges_inr": round(cost, 2), "net_inr": round(gross - cost, 2)}


def _venue(underlying: str) -> str:
    return (catalog.underlying(underlying) or {}).get("venue", "")


class Book:
    """The trades on disk: one file per trade, rewritten whole and flushed before anything is sent."""

    def __init__(self, root: Path) -> None:
        self.root = root
        root.mkdir(parents=True, exist_ok=True)
        self.trades = {t["id"]: t for p in sorted(root.glob("*.json")) if (t := json.loads(p.read_text(encoding="utf-8")))}

    def save(self, t: dict) -> None:
        p = self.root / f"{t['id']}.json"
        tmp = p.with_suffix(".tmp")
        with open(tmp, "w", encoding="utf-8") as f:
            f.write(json.dumps(t, indent=1))
            f.flush()
            os.fsync(f.fileno())
        os.replace(tmp, p)
        self.trades[t["id"]] = t

    def open(self, real: bool | None = None) -> list[dict]:
        return [t for t in self.trades.values() if t["state"] in OPEN_STATES and (real is None or t["real"] is real)]


class Runner:
    def __init__(self, broker, root: Path = ROOT, cfg=rules.load, lease=lambda: (True, None), tell=None, gate=None, kill_path=kill.PATH,
                 clock=lambda: int(time.time() * 1000), sleep=time.sleep, named=None) -> None:
        """broker: the real one. A dry trade only ever gets it wrapped in Pretend (contracts and prices)."""
        self.broker, self.root, self.cfg, self.lease, self.kill_path, self.now, self.sleep = broker, root, cfg, lease, kill_path, clock, sleep
        self.tell = tell or (lambda text, buttons=None, reply_to=None: None)
        self.named = named
        self.gate = gate or (lambda feed: (None, "the paper gate is not worked out yet"))
        self.book, self.log, self.orders = Book(root / "trades"), Log(root / "decisions.jsonl"), Log(root / "orders.jsonl")
        self.offers_path, self.approvals = root / "offers.json", root / "approvals"

    # ---- helpers ------------------------------------------------------------------------------------------------------
    def _broker_of(self, t: dict):
        """A trade stays with the broker it was opened at, whatever the settings say later."""
        return self.broker if t["broker"] == self.broker.name else self.named(t["broker"])

    def _engine(self, t: dict) -> Legs:
        own = self._broker_of(t)
        broker = own if t["real"] else Pretend(own, t["dry_book"])
        return Legs(broker, self.cfg(), self.book.save, clock=self.now, sleep=self.sleep, may_send=self.lease if t["real"] else (lambda: (True, None)),
                    note=lambda t, state, **kw: self.orders.write({"id": t["id"], "real": t["real"], "state": state, "at_ms": self.now(), **kw}))

    def _try(self, fn):
        try:
            return fn()
        except Exception:  # noqa: BLE001 - not known; the check that needs it says so
            return None

    def _checks(self, feed: dict, sig: dict, legs: list[dict], real: bool, pin: bool = False) -> dict:
        now, cfg = self.now(), self.cfg()
        mine, venue = self.book.open(real), _venue(feed["underlying"])
        here = [t for t in mine if _venue(t["underlying"]) == venue]  # his limits are per exchange (27 Dec 2026)
        day = rules.day_of(now)
        done = [t for t in self.book.trades.values() if t["real"] is real and _venue(t["underlying"]) == venue and t["state"] not in OPEN_STATES and rules.day_of(t.get("done_ms") or 0) == day]
        return legs_checks.check(feed, sig, legs, self._try(lambda: self.broker.quotes([lg["contract"] for lg in legs])) or {}, now, real=real, cfg=cfg, broker=self.broker.name, pin=pin,
                                 open_risk=sum(t.get("risk_inr") or 0 for t in here), open_trades=len(here), day_net=sum((t.get("money") or {}).get("net_inr", 0) for t in done),
                                 positions=self._try(self.broker.positions) if real else {}, others={lg["contract"]["token"] for t in mine for lg in t["legs"] if held(lg)},
                                 funds=self._try(lambda: self.broker.funds(venue)) if real else None, gate=self._try(lambda: self.gate(feed)) or (None, "could not be worked out"),
                                 orders_on=self._try(self.broker.orders_on) if real else None)

    def _trade(self, oid: str, key: str, feed: dict, sig: dict, legs: list[dict], checked: dict, real: bool) -> dict:
        return {"id": oid, "key": key, "real": real, "broker": self.broker.name, "version_id": feed["version_id"], "name": feed["name"], "market": feed["market"], "underlying": feed["underlying"],
                "size": feed.get("size"), "state": "opening", "opened_ms": self.now(), "risk_inr": checked["risk_inr"],
                "safety_stop_pct": rules.limit(self.cfg(), "safety_stop_pct", real, _venue(feed["underlying"])), "dry_book": {}, "legs": [self._leg(lg) for lg in legs]}

    @staticmethod
    def _leg(lg: dict) -> dict:
        return {k: lg[k] for k in ("slot", "side", "kind", "strike", "expiry", "lots", "qty", "quantity", "contract")} | {"want": lg["quantity"], "signal_price": lg["entry"], "orders": []}

    # ---- new trades ---------------------------------------------------------------------------------------------------
    def decide(self, feed: dict, key: str, sig: dict, real: bool) -> dict | None:
        """One line in the log per trade and way (dry / One-click), whatever comes of it."""
        lkey = f"{key}|{feed['market']}|{'one_click' if real else 'dry'}"
        if sig["status"] != "open" or self.log.seen(lkey) or self.now() - sig["at_ms"] > LOOK_BACK_MS:
            return None
        row = {"key": lkey, "at_ms": self.now(), "at": datetime.fromtimestamp(self.now() / 1000, UTC).isoformat(), "rule": feed["name"], "version_id": feed["version_id"],
               "market": feed["market"], "real": real, "late_s": round((self.now() - sig["at_ms"]) / 1000)}
        try:
            legs = plan(feed, sig, self.broker)
        except Exception as e:  # noqa: BLE001 - no contract, no size, no database: no trade, and the log says why
            return self.log.write({**row, "outcome": "skip", "why": str(e)[:200]})
        got = self._checks(feed, sig, legs, real)
        row |= {"checks": got["checks"], "risk_inr": got["risk_inr"], "margin_inr": got["margin_inr"], "legs": [{k: lg[k] for k in ("slot", "side", "quantity", "entry")} | {"symbol": lg["contract"]["symbol"]} for lg in legs]}
        if not got["pass"]:
            row = self.log.write({**row, "outcome": "skip", "why": got["why"], "missing_for_real": got["for_real"]})
            if real:
                self.tell(f"{feed['name']}: not offered. {got['why']}")
            return row
        oid = "L" + hashlib.sha256(lkey.encode()).hexdigest()[:11]
        row = self.log.write({**row, "outcome": "offered" if real else "dry", "why": "", "id": oid, "missing_for_real": got["for_real"]})
        if real:
            self._offer(oid, key, feed, sig, legs, got)
        else:
            t = self._trade(oid, key, feed, sig, legs, got, False)
            self.book.save(t)
            self._drive(t)
        return row

    def _offer(self, oid: str, key: str, feed: dict, sig: dict, legs: list[dict], got: dict) -> None:
        lots = max(lg["lots"] for lg in legs)
        o = {"id": oid, "kind": "legs", "key": key, "market": feed["market"], "label": f"{len(legs)} legs · {lots} lot", "state": "offered", "created_ms": self.now(), "expires_ms": self.now() + OFFER_MS}
        kb = {"inline_keyboard": [[{"text": f"▶ Place {o['label']} (PIN)", "callback_data": f"ap|{oid}"}]]}
        text = "\n".join([f"{feed['name']} · {feed['market'].upper()}", *(f"{lg['side'].upper()} {lg['lots']} lot {lg['contract']['symbol']} near {lg['entry']}" for lg in legs),
                          f"Plans to lose at most ₹{got['risk_inr']:,.0f} ({got['risk_from']}).", "Real orders after your PIN. Open for 5 minutes."])
        o["message_id"], o["markup"] = self.tell(text, kb), kb
        O.save({**O.load(self.offers_path), oid: o}, self.offers_path)

    def approvals_pass(self, feeds: list[dict]) -> None:
        """Your PIN: everything is checked again at the live prices, then the first order leaves."""
        book = O.load(self.offers_path)
        for a in O.approvals(self.approvals):
            O.done(a)  # taken first: a crash here means no trade, never two
            o = book.get(str(a.get("id")))
            if o and o["state"] == "offered":
                o["state"], o["note"] = self._place(o, feeds)
                O.save(book, self.offers_path)
                self.tell(o["note"], None, o.get("message_id"))
        late = [o for o in book.values() if o["state"] == "offered" and self.now() > o["expires_ms"]]
        for o in late:
            o["state"] = "expired"
        if late:
            O.save(book, self.offers_path)

    def _place(self, o: dict, feeds: list[dict]) -> tuple[str, str]:
        if o["id"] in self.book.trades:
            return "refused", "Already sent once."
        if self.now() > o["expires_ms"]:
            return "expired", "Too late: the offer was over. Nothing was sent."
        if self.cfg().get("master", "off") == "off":
            return "refused", "Auto trading is OFF on the Auto trade page. Nothing was sent."
        if s := kill.stopped(self.kill_path):
            return "refused", f"Trading is stopped (by {s.get('by')}). Nothing was sent."
        ok, why = self.lease()
        if not ok:
            return "refused", f"{why}. Nothing was sent."
        feed, sig = next(((f, f["trades"][o["key"]]) for f in feeds if o["key"] in f["trades"]), (None, None))
        if not sig or sig["status"] != "open":
            return "refused", "The rule has already left this trade. Nothing was sent."
        try:
            legs = plan(feed, sig, self.broker)
        except Exception as e:  # noqa: BLE001
            return "refused", f"{str(e)[:200]}. Nothing was sent."
        got = self._checks(feed, sig, legs, True, pin=True)
        if not got["pass"]:
            return "refused", f"Not placed: {got['why']}. Nothing was sent."
        t = self._trade(o["id"], o["key"], feed, sig, legs, got, True)
        self.book.save(t)
        self._drive(t)
        return ("placed" if t["state"] == "open" else "failed" if t["state"] == "undone" else "placing"), words(t)

    # ---- open trades --------------------------------------------------------------------------------------------------
    def follow(self, t: dict, feeds: list[dict]) -> None:
        cfg, now = self.cfg(), self.now()
        und = catalog.underlying(t["underlying"]) or {}
        day = legs_checks.hours(und.get("venue", ""), now)
        if day is None or not day[0] <= now < day[1] or (t["state"] == "open" and not self._due(t, feeds, now)):
            return
        stopped = kill.stopped(self.kill_path) if t["real"] else None
        feed = next((f for f in feeds if f["version_id"] == t["version_id"] and f["market"] == t["market"]), None)
        sig = (feed or {}).get("trades", {}).get(t["key"])
        fresh = feed is not None and now - feed["at_ms"] <= cfg["entry"]["file_fresh_s"] * 1000
        waking = feed is not None and feed["at_ms"] < day[0] and now - day[0] < cfg["entry"]["wake_s"] * 1000  # its first look of the day is still to come
        silent = None if (fresh and sig) or (waking and sig) else "the rule no longer reports this trade: it is yours to close" if fresh else "the rule is silent, so its exits wait; the stops at the exchange stay"
        if sig and not stopped:  # its last word counts, also an old one: what it closed stays closed
            if fresh and t["state"] == "open":  # before the exits: when a rule changes all its legs at once, the trade goes on
                self._again(t, feed, sig, {lg["slot"]: lg for lg in t["legs"]}, now, cfg)
            slots = {lg["slot"]: lg for lg in t["legs"]}
            self._engine(t).follow(t, {s["slot"]: s["want"] * (slots[s["slot"]]["quantity"] // slots[s["slot"]]["lots"]) for s in sig["legs"] if s["slot"] in slots})
        if not stopped and t["state"] == "open" and any(legs_checks.last_call(lg["expiry"], und["venue"], now, cfg) for lg in t["legs"] if held(lg)):
            self._engine(t).close_all(t, "the expiry is here and the rule had not closed it")
        if stopped and t["state"] in ("open", "closing"):  # as on crypto: /stop never closes a trade, and nothing is sent
            t["stuck"] = "trading is stopped: the rule's exits wait, the stops at the exchange stay, close it yourself if you want out"
            self._say(t)
            return
        self._drive(t, silent)

    def _due(self, t: dict, feeds: list[dict], now: int) -> bool:
        at = max((f["at_ms"] for f in feeds if f["version_id"] == t["version_id"] and f["market"] == t["market"]), default=0)
        return at != t.get("feed_ms") or now - t.get("looked_ms", 0) >= REST_S * 1000

    def _again(self, t: dict, feed: dict, sig: dict, slots: dict, now: int, cfg: dict) -> None:
        """A leg the rule entered again: the same trade, one more leg, while the signal is fresh."""
        new = {s["slot"] for s in sig["legs"] if s["slot"] not in slots and s["want"] and now - s["at_ms"] <= cfg["entry"]["signal_fresh_s"] * 1000}
        if new:
            try:
                t["legs"] += [self._leg(lg) for lg in plan(feed, sig, self._broker_of(t), new)]
            except Exception as e:  # noqa: BLE001 - tried again next pass while it is fresh
                t["stuck"] = f"a leg could not be entered again: {str(e)[:120]}"

    def _drive(self, t: dict, silent: str | None = None) -> None:
        self._engine(t).drive(t)
        t["looked_ms"] = self.now()
        t["feed_ms"] = max((f["at_ms"] for f in legs_feed.read(self.root / "feed") if f["version_id"] == t["version_id"] and f["market"] == t["market"]), default=None)
        t["stuck"] = t.get("stuck") or (silent if t["state"] == "open" else None)
        t["money"] = money(t, t["broker"])
        self.book.save(t)
        self._say(t)

    def _say(self, t: dict) -> None:
        """A real trade speaks once per change; a dry one only writes its record."""
        said = [t["state"], t.get("stuck")]
        if t["real"] and t.get("said") != said:
            t["said"] = said
            self.book.save(t)
            self.tell(words(t))

    # ---- a pass -------------------------------------------------------------------------------------------------------
    def step(self) -> list[dict]:
        feeds, use = legs_feed.read(self.root / "feed"), self.cfg()["broker"].get("use")
        if self.named and use and use != self.broker.name:
            self.broker = self.named(use)
        for t in self.book.open():  # what is open comes before anything new
            self.follow(t, feeds)
        self.approvals_pass(feeds)
        cfg, out = self.cfg(), []
        if cfg.get("master", "off") == "off":
            return out
        for f in feeds:
            for key, sig in f["trades"].items():
                out.append(self.decide(f, key, sig, False))
                if rules.one_click(cfg, f["version_id"], f["market"]) and not kill.stopped(self.kill_path):
                    out.append(self.decide(f, key, sig, True))
        return [r for r in out if r]


def words(t: dict) -> str:
    m, legs = t.get("money") or {}, "\n".join(f"{lg['side'].upper()} {lg['contract']['symbol']}: holds {held(lg)}" for lg in t["legs"])
    head = {"opening": "is being opened", "open": "is open", "closing": "is being closed", "closed": "is closed", "undoing": "is being taken back",
            "undone": "was not taken: what had filled was closed again"}[t["state"]]
    tail = f"\nResult ₹{m.get('net_inr', 0):,.0f} after ₹{m.get('charges_inr', 0):,.0f} charges" + (" (a closing price is our guess: check it in the broker's app)" if any(o.get("guess") for lg in t["legs"] for o in lg["orders"]) else "") if t["state"] in ("closed", "undone") else f"\n{legs}"
    return f"{t['name']} {head}." + (f" {t['why']}." if t.get("why") else "") + (f"\n⚠️ {t['stuck']}" if t.get("stuck") else "") + tail


def show() -> int:
    book, log = Book(ROOT / "trades"), Log(ROOT / "decisions.jsonl")
    for t in sorted(book.trades.values(), key=lambda t: t["opened_ms"]):
        print(datetime.fromtimestamp(t["opened_ms"] / 1000).strftime("%d %b %H:%M"), "REAL" if t["real"] else "dry ", words(t).replace("\n", " · "))
    for r in [r for r in log.rows if r["outcome"] == "skip"][-20:]:
        print(r["at"][:16], "not taken", r["rule"], r["why"])
    return 0


def main() -> int:
    if sys.argv[1:2] == ["show"]:
        return show()
    from bots.tradegenome_sentinel.alerts import notify
    from bots.tradegenome_sentinel.auto.lease import Lease
    from bots.tradegenome_sentinel.broker import sidecar
    from bots.tradegenome_sentinel.auto.settings import Settings
    lease, page = Lease(), Settings()
    cfg = lambda: rules.owned(rules.load(), page.get()[0])  # noqa: E731
    r = Runner(sidecar.chosen(cfg()), named=sidecar.named, cfg=cfg, lease=lambda: (lease.beat(), lease.held())[1], tell=lambda text, buttons=None, reply_to=None: notify.telegram_post(text, buttons, reply_to)[1])
    print("legs: every rule on paper gets a dry run; a real order needs One-click, every check and your PIN", flush=True)
    while True:
        try:
            for x in r.step():
                print(datetime.now(UTC).isoformat(timespec="seconds"), x["rule"], x["market"], x["outcome"], x["why"], flush=True)
        except Exception as e:  # noqa: BLE001 - one bad pass never stops the next
            print("legs: pass failed", type(e).__name__, str(e)[:200], flush=True)
        time.sleep(EVERY_S)


if __name__ == "__main__":
    sys.exit(main())
