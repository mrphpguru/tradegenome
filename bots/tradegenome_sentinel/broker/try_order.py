"""The first real order at a broker (doc 115 §9; each broker's one order needs the owner's own yes): one lot of a cheap NIFTY call, a buy
limit at half the best bid so it rests, read back, cancelled, read back. No strategy, no page switch and no gate is
touched. Without --send it only shows the order it would send.

    python -m bots.tradegenome_sentinel.broker.try_order [--broker fyers] [--send 2026-12-28]

What it can cost is fixed here: the whole premium at the ASK is at most MAX_INR. One record file per broker, written
before the order leaves, means there is never a second one. It never sells: if the order fills he is told and decides.
"""
from __future__ import annotations

import argparse
import json
import os
import sys
import time
from datetime import date, timedelta
from pathlib import Path

from bots.tradegenome_sentinel.auto import kill
from bots.tradegenome_sentinel.auto.legs import to_tick
from bots.tradegenome_sentinel.auto.legs_checks import session_open
from bots.tradegenome_sentinel.broker import Refused, Unknown, rules, sidecar
from bots.tradegenome_sentinel.data import native

ROOT = native.STORAGE / "legs" / "try_order"
MAX_INR = 500.0
MIN_BID = 2.0
BATCH = 40  # Kotak refuses a quote call of exactly 50 symbols
OVER = ("filled", "cancelled", "rejected")


def calls(broker, conn, after: date) -> list[dict]:
    """Every NIFTY call of the broker's own list for the first expiry from `after`, as its contracts."""
    with conn.cursor() as c:
        c.execute("SELECT DISTINCT expiry_date, strike_price FROM instrument_master WHERE source=%s AND exchange=%s AND name='NIFTY' AND option_type='CE' "
                  "AND is_active=1 AND expiry_date >= %s ORDER BY expiry_date, strike_price", (broker.name, broker.rules()["list_exchange"]["nse"], after))
        rows = [(str(e)[:10], float(k)) for e, k in c.fetchall()]
    return [broker.contract({"kind": "CE", "strike": k, "expiry": e}, "nifty") for e, k in rows if e == rows[0][0]]


def pick(broker, contracts: list[dict]) -> dict:
    """The dearest call whose full price for one lot is inside MAX_INR, and the limit to buy it at: half the bid."""
    qs: dict[str, dict] = {}
    for i in range(0, len(contracts), BATCH):
        qs.update(broker.quotes(contracts[i:i + BATCH]))
    fits = [(q["ask"], q["bid"], c) for c in contracts if (q := qs.get(c["token"]) or {}).get("ask") and (q.get("bid") or 0) >= MIN_BID
            and c["counts"] == "units" and q["ask"] * c["lot"] <= MAX_INR]
    if not fits:
        priced = sum(1 for q in qs.values() if q.get("bid"))
        raise Refused(f"no NIFTY call with a bid of at least {MIN_BID} costs ₹{MAX_INR:.0f} or less for one lot ({len(contracts)} calls in the list, {priced} with a bid)")
    ask, bid, c = max(fits, key=lambda x: x[0])
    return {"contract": c, "bid": bid, "ask": ask, "price": to_tick(bid / 2, c["tick"], False)}


def order(p: dict, tag: str) -> dict:
    c = p["contract"]
    return {"segment": c["segment"], "product": c["product"], "token": c["token"], "symbol": c["symbol"], "side": "buy", "type": "L",
            "quantity": c["lot"], "max_quantity": c["lot"], "price": p["price"], "trigger": None, "tag": tag}


def _save(path: Path, rec: dict, new: bool = False) -> None:
    path.parent.mkdir(parents=True, exist_ok=True)
    with open(path, "x" if new else "w", encoding="utf-8") as f:
        f.write(json.dumps(rec, indent=1))
        f.flush()
        os.fsync(f.fileno())


def run(broker, o: dict, path: Path, sleep=time.sleep, say=print) -> dict:
    """Place, read, cancel, read. The record keeps every status word the broker used."""
    before = {x["order_id"] for x in broker.orders()}
    rec = {"order": o, "order_id": None, "words": [], "state": "sending"}
    try:
        _save(path, rec, new=True)
    except FileExistsError:
        raise Refused(f"the test order was already used: {path}") from None
    try:
        rec["order_id"] = broker.place(o)
    except Refused as e:
        rec.update(state="refused", why=str(e))
        _save(path, rec)
        return rec
    except Unknown as e:
        say(f"no clear answer ({e}); looking for it in the order book, never sending again")
    _save(path, rec)

    def look() -> dict | None:
        try:
            rows = broker.orders()
        except Exception as e:  # noqa: BLE001 - read again on the next pass
            say(f"the order book could not be read: {e}")
            return None
        x = next((x for x in rows if x["order_id"] == rec["order_id"]), None) if rec["order_id"] else next(
            (x for x in rows if x["order_id"] not in before and (x["token"], x["side"], x["quantity"], x["price"]) == (o["token"], "buy", o["quantity"], o["price"])), None)
        if x:
            rec.update(order_id=x["order_id"], state=x["state"], filled=x["filled"], avg=x["avg"], why=x["why"])
            word = x.get("state_words") or x["state"]
            if word not in rec["words"]:
                rec["words"].append(word)
                say(f"{broker.name}: order {x['order_id']} is '{word}' = {x['state']}")
            _save(path, rec)
        return x

    asked = 0
    for i in range(60):
        x = look()
        if x and x["state"] in OVER:
            return rec
        if rec["order_id"] and i >= 2 and i % 5 == 2:
            asked += 1
            try:
                broker.cancel(rec["order_id"])
                say(f"cancel {asked} accepted")
            except (Refused, Unknown) as e:
                say(f"cancel {asked}: {e}")
        sleep(1)
    rec["state"] = "not_clear"
    _save(path, rec)
    return rec


def words(rec: dict) -> str:
    s = rec["state"]
    if s == "cancelled" and not rec.get("filled"):
        return "PASSED: placed, seen in the order book, cancelled. Nothing was bought."
    if rec.get("filled"):
        return f"BOUGHT {rec['filled']} at {rec['avg']}: tell the owner now, he decides when to sell."
    if s in ("refused", "rejected"):
        return f"REFUSED: {rec.get('why')}. Nothing was bought."
    return "NOT CLEAR: open the broker's app now and cancel the order there."


def main(argv: list[str] | None = None) -> int:
    from bots.tradegenome_sentinel.store import db
    a = argparse.ArgumentParser()
    a.add_argument("--send", metavar="YYYY-MM-DD", help="really send it; must be today's date")
    a.add_argument("--broker", choices=rules.load()["broker"]["built"], default="kotak")
    args = a.parse_args(argv)
    send, now, broker = args.send, int(time.time() * 1000), sidecar.named(args.broker)
    today, path = date.fromisoformat(rules.day_of(now)), ROOT / f"{broker.name}.json"
    if send:
        stop = [why for bad, why in ((send != today.isoformat(), f"--send is for {send}, today is {today}"), (path.exists(), f"the test order was already used: {path}"),
                                     (kill.stopped(), "/stop is on"), (not session_open("nse", now), "NSE is closed")) if bad]
        if stop:
            print("nothing sent:", "; ".join(stop))
            return 1
    try:
        p = pick(broker, calls(broker, db.connect(), today + timedelta(days=1)))
        o = order(p, f"try{now // 1000}")
        print(f"{broker.label} {o['symbol']}: bid {p['bid']} ask {p['ask']}; buy {o['quantity']} at limit {o['price']} = ₹{o['price'] * o['quantity']:.0f}, never more than ₹{MAX_INR:.0f}")
        if not send:
            print("shown only, nothing sent")
            return 0
        if not broker.orders_on():
            raise Refused("orders are switched off on the sidecar")
        rec = run(broker, o, path)
    except (Refused, RuntimeError) as e:
        print("nothing sent:", e)
        return 1
    print(words(rec))
    return 0 if words(rec).startswith("PASSED") else 1


if __name__ == "__main__":
    sys.exit(main())
