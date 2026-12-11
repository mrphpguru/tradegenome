"""Place SL with the owner's PIN (61_PLACE_SL.md). The home machine is the master, the phone only approves:

- the switch (off / dry / live), the PIN and the unlock are set only on the home machine (python -m ...protect);
- from Telegram the owner can only approve the one SL Sentinel proposed (its price, its position, its size) with the PIN,
  or turn placing off (/lock); 3 wrong PINs turn it off and lock it until unlocked on the machine;
- every check is re-run on a fresh CoinDCX read at the moment of the PIN; anything changed = nothing placed.

State and audit are account data: storage/bot-sentinel/logs/ (gitignored). The PIN is kept only as a salted scrypt hash.
"""
from __future__ import annotations

import hashlib
import hmac
import json
import secrets
from datetime import UTC, datetime, timedelta
from decimal import Decimal, InvalidOperation
from pathlib import Path

from bots.tradegenome_sentinel.alerts import store
from bots.tradegenome_sentinel.data import native

LOGS = native.STORAGE / "logs"
STATE = LOGS / "protect.json"
AUDIT = LOGS / "protect_audit.jsonl"
IST = timedelta(hours=5, minutes=30)

MODES = ("off", "dry", "live")
PIN_LEN = 6
MAX_WRONG = 3
EXPIRE_MS = 10 * 60_000  # a proposal can be approved for 10 minutes
FRESH_LOT_MS = 15 * 60_000  # only a lot opened in the last 15 minutes gets a proposal
SETUP_BEFORE_MS = 4 * 3600_000  # the setup message went out at most 4 hours before the fill
DAILY_CAP = 10  # SLs placed per IST day
MAX_MOVE = Decimal("0.05")  # an SL more than 5% from the price is refused as a likely mistake
STOP_TYPES = ("stop_market", "stop_limit")


# ---- state -------------------------------------------------------------------------------------------------------------


def load(path: Path = STATE) -> dict:
    try:
        st = json.loads(path.read_text(encoding="utf-8"))
    except (OSError, ValueError):
        st = {}
    st.setdefault("mode", "off")
    st.setdefault("close_mode", "off")  # Close from Telegram (63_CLOSE_FROM_TELEGRAM.md) has its own switch
    st.setdefault("closes", {})
    st.setdefault("locked", False)
    st.setdefault("wrong", 0)
    st.setdefault("proposals", {})
    st.setdefault("day", {})
    return st


def save(st: dict, path: Path = STATE, now_ms: int | None = None) -> None:
    cut = (now_ms or _now_ms()) - 2 * 86_400_000
    st["proposals"] = {k: v for k, v in st["proposals"].items() if v.get("at_ms", 0) >= cut}
    st["closes"] = {k: v for k, v in st["closes"].items() if v.get("at_ms", 0) >= cut}
    store._write(path, st)


def audit(event: str, path: Path = AUDIT, **facts) -> None:
    path.parent.mkdir(parents=True, exist_ok=True)
    with open(path, "a", encoding="utf-8", newline="\n") as f:
        f.write(json.dumps({"at": datetime.now(UTC).isoformat(timespec="seconds"), "event": event, **facts}, default=str) + "\n")


def _now_ms() -> int:
    return int(datetime.now(UTC).timestamp() * 1000)


def active(st: dict) -> bool:
    return st["mode"] in ("dry", "live") and not st["locked"]


def close_active(st: dict) -> bool:
    return st.get("close_mode") in ("dry", "live") and not st["locked"]


# ---- the PIN -----------------------------------------------------------------------------------------------------------


def _hash(pin: str, salt: bytes) -> str:
    return hashlib.scrypt(pin.encode(), salt=salt, n=2 ** 14, r=8, p=1, dklen=32).hex()


def set_pin(st: dict, pin: str) -> None:
    if len(pin) != PIN_LEN or not pin.isdigit():
        raise ValueError(f"the PIN must be {PIN_LEN} digits")
    if len(set(pin)) == 1 or pin in "0123456789" or pin in "9876543210":
        raise ValueError("too easy to guess: no repeated or running digits")
    salt = secrets.token_bytes(16)
    st["pin"] = {"salt": salt.hex(), "hash": _hash(pin, salt)}
    st["wrong"] = 0


def pin_ok(st: dict, pin: str) -> bool:
    p = st.get("pin")
    if not p:
        return False
    return hmac.compare_digest(_hash(pin, bytes.fromhex(p["salt"])), p["hash"])


def wrong_pin(st: dict) -> bool:
    """Counts a wrong PIN; True when that locks placing."""
    st["wrong"] = st.get("wrong", 0) + 1
    if st["wrong"] >= MAX_WRONG:
        st["locked"], st["mode"], st["close_mode"] = True, "off", "off"
        return True
    return False


# ---- proposals: a fresh lot, matched to the setup Sentinel sent ----------------------------------------------------------


def _d(v) -> Decimal | None:
    try:
        return None if v is None or v == "" else Decimal(str(v))
    except InvalidOperation:
        return None


def _side(v: str) -> str:
    return "long" if str(v).lower() in ("long", "buy") else "short"


def setups(market: str, alerts_root: Path = store.ROOT) -> list[dict]:
    """Setups Sentinel sent to Telegram for this market, with the rule's entry and SL from the alert loop's state."""
    m = store.MARKETS[market]
    st = store.load_state(m, alerts_root) or {}
    levels: dict[tuple, dict] = {}
    for eng in ("ema5", "emabuy", "trend200", "asiabo", "newsbr", "asiafvg"):
        for tr in (st.get(eng) or {}).get("trades") or []:
            trails = bool(tr.get("trail"))
            levels[(eng, str(tr.get("key")))] = {"side": _side(tr.get("side", "")), "entry": tr.get("entry"), "stop": tr.get("stop"),
                                                 "target": None if trails else tr.get("target"), "trail": trails, "_tr": tr,
                                                 "status": tr.get("status"), "stop_now": tr.get("trail_stop") or tr.get("stop"),
                                                 **({"exit_at_ms": tr["exit_at"]} if tr.get("exit_at") else {})}  # a clock exit (asiabo, newsbr)
    for x in (st.get("ngfvg") or {}).get("last") or []:
        if "stop" in x:
            levels[("ngfvg", str(x["key"]))] = {"side": _side(x.get("side", "")), "entry": x.get("entry"), "stop": x.get("stop"),
                                                "target": x.get("target"), "trail": False}
    out = []
    for r in store.fired(m, alerts_root):
        kind, ev = r.get("kind"), r.get("event")
        key = r.get({"ema5": "ema5_key", "emabuy": "emabuy_key", "ngfvg": "ngfvg_key", "trend200": "trend200_key", "asiabo": "asiabo_key", "newsbr": "newsbr_key", "asiafvg": "asiafvg_key"}.get(kind, ""), None)
        if key is None or ev not in ("ready", "setup", "place") or (r.get("notified") or {}).get("skipped"):
            continue
        lv = levels.get((kind, str(key)))
        if lv and _d(lv["entry"]) is None and ev == "ready":
            lv = card_levels(kind, lv, r)  # the trade is still "waiting" for its entry minute: the card's own numbers
        if lv and _d(lv["stop"]) is not None and _d(lv["entry"]) is not None:
            at = int(datetime.fromisoformat(r["at_utc"]).timestamp() * 1000)
            out.append({"engine": kind, "key": str(key), "at_ms": at, **{k: v for k, v in lv.items() if k != "_tr"}, "url": r.get("url")})
    return out


def card_levels(kind: str, lv: dict, fired: dict) -> dict | None:
    """The levels the Setup-ready card itself shows (Entry ≈ the confirm close, the strategy's own SL and target from
    it), for a trade the alert loop still holds as "waiting" — it fills the real entry only after the entry minute
    settles, about 70 s after the card (owner 4 Dec 2026: the ▶ Place "did not appear at the time the message came").
    EMA5: ema5.levels; EMA buy: its setup SL, skipped when the SL is not below the price or wider than its ATR limit
    (the strategy would skip it at the entry). None = not offered."""
    tr, p = lv.get("_tr") or {}, _d((fired.get("levels") or [None])[0])
    if p is None or tr.get("status") != "waiting":
        return None
    if kind == "ema5":
        from bots.tradegenome_sentinel.alerts import ema5  # noqa: PLC0415
        got = ema5.levels(tr, p)
        if got is None:
            return None
        stop, target = got
        return {**lv, "entry": str(p), "stop": str(stop), "target": None if lv["trail"] else str(target), "approx": True}
    if kind == "emabuy":
        stop = _d(tr.get("stop_level"))
        if stop is None or stop >= p:
            return None
        if tr.get("atr") and tr.get("atr_skip") and p - stop > _d(tr["atr"]) * _d(tr["atr_skip"]):
            return None
        return {**lv, "entry": str(p), "stop": str(stop), "target": None, "approx": True}
    return None


HAND_CHASE_R = Decimal("0.3")  # the panel's chase default (doc 98 §3.4); protect has no panel read


def match(lot: dict, cands: list[dict]) -> dict | None:
    """The newest setup on the lot's side, sent before the fill, whose SL is on the right side of the real entry and whose
    entry is within 1R of it — and no more than HAND_CHASE_R past it in the trade's direction (owner 10 Dec 2026, doc 109
    D4: a late hand entry follows the same chase limit as ↻ Take it late)."""
    entry, opened = _d(lot.get("entry")), int(lot.get("opened_ms") or 0)
    if entry is None:
        return None
    best = None
    for c in cands:
        stop, c_entry = _d(c["stop"]), _d(c["entry"])
        risk = abs(c_entry - stop)
        if c["side"] != lot.get("side") or not risk or not (opened - SETUP_BEFORE_MS <= c["at_ms"] <= opened + 120_000):
            continue
        worse = (entry - c_entry) if lot["side"] == "long" else (c_entry - entry)
        if (lot["side"] == "long" and stop >= entry) or (lot["side"] == "short" and stop <= entry) or abs(entry - c_entry) > risk \
                or worse > HAND_CHASE_R * risk:
            continue
        if best is None or c["at_ms"] > best["at_ms"]:
            best = c
    return best


def placed_by_sentinel(market: str, wallet: str, lot: dict) -> bool:
    """A lot the auto job opened (One-click / Auto): it placed and confirmed the SL itself (auto/execute.py), so Place SL
    never offers on it — the account view can be a few seconds behind that SL (owner 1 Dec 2026: "why that message
    again, to confuse"). One matcher: decisions/setup_tag.placed_by_sentinel."""
    try:
        from bots.tradegenome_sentinel.decisions import setup_tag  # noqa: PLC0415
        return setup_tag.placed_by_sentinel(market, wallet, lot.get("side"), int(lot.get("opened_ms") or 0)) is not None
    except Exception:  # noqa: BLE001 - no match known: the usual offer
        return False


def propose(st: dict, views: dict, now_ms: int, alerts_root: Path = store.ROOT) -> list[dict]:
    """New proposals: one per fresh lot that is the only lot of its position, has no SL, and matches a setup."""
    if not active(st):
        return []
    seen = {p["lot"] for p in st["proposals"].values()}
    out = []
    from bots.tradegenome_sentinel.account import wallets
    for market, m, w in ((k, mm, w) for k, mm in store.MARKETS.items() for w in wallets.WALLETS):
        v = views.get(wallets.book(m.pair, w)) or {}  # each wallet is its own position (65_TWO_WALLETS.md)
        lots = v.get("lots") or []
        if len(lots) != 1:
            continue
        lot = lots[0]
        if lot.get("key") in seen or lot.get("sl") or now_ms - int(lot.get("opened_ms") or 0) > FRESH_LOT_MS:
            continue
        if placed_by_sentinel(market, w, lot):  # owner 1 Dec: a ▶ Place trade already got its SL + TP from the auto job
            continue
        c = match(lot, setups(market, alerts_root))
        if not c:
            continue
        pid = "p" + secrets.token_hex(4)
        p = {"id": pid, "lot": lot["key"], "market": market, "pair": m.pair, "wallet": w, "label": f"{m.label} {wallets.tag(w)}",
             "side": lot["side"], "qty": lot["qty"],
             "entry": lot["entry"], "stop": str(c["stop"]), "engine": c["engine"], "setup_key": c["key"], "at_ms": now_ms,
             "tp": str(c["target"]) if c.get("target") else None, "tp_label": "rule target" if c.get("target") else None,
             "rule_tp": str(c["target"]) if c.get("target") else None,
             "trails": bool(c.get("trail")),
             "expires_ms": now_ms + EXPIRE_MS, "state": "offered", "mode": st["mode"]}
        st["proposals"][pid] = p
        out.append(p)
    return out


# ---- the checks at the moment of the PIN ---------------------------------------------------------------------------------


def check(st: dict, p: dict, positions: list[dict], orders: list[dict], prices: dict, now_ms: int) -> tuple[str | None, str | None]:
    """(why not, position id). Every reason is a plain sentence for the Telegram reply."""
    if not active(st):
        return "order placing is off", None
    if p.get("state") != "pin":
        return "this SL was already handled", None
    if now_ms > p["expires_ms"]:
        return "the 10 minutes to approve it are over", None
    day = (datetime.fromtimestamp(now_ms / 1000, UTC) + IST).strftime("%Y-%m-%d")
    if st["day"].get("date") == day and st["day"].get("count", 0) >= DAILY_CAP:
        return f"the daily limit of {DAILY_CAP} SLs is reached", None
    from bots.tradegenome_sentinel.account import wallets
    row = wallets.find(positions, p["pair"], p.get("wallet") or wallets.DEFAULT)
    if row is None:
        return "the position is closed", None
    size = _d(row["active_pos"])
    if (size > 0) != (p["side"] == "long"):
        return "the position is now on the other side", None
    if abs(size) != _d(p["qty"]):
        return f"the position is now {abs(size)}, not {p['qty']} (another entry or a part close)", None
    if _d(row.get("stop_loss_trigger")):
        return f"the position already has an SL at {row['stop_loss_trigger']}", None
    stops = [o for o in wallets.orders_of(orders, p["pair"], p.get("wallet") or wallets.DEFAULT) if o.get("order_type") in STOP_TYPES]
    if stops:
        return f"a stop order is already open at {stops[0].get('stop_price')}", None
    last = _d((prices.get(p["pair"]) or {}).get("last"))
    stop = _d(p["stop"])
    if last is None:
        return "no live price to check the SL against", None
    if (p["side"] == "long" and stop >= last) or (p["side"] == "short" and stop <= last):
        return f"the price {last} is already past the SL {stop}", None
    if abs(last - stop) > last * MAX_MOVE:
        return f"the SL is more than {int(MAX_MOVE * 100)}% from the price {last}: refused as a likely mistake", None
    if not row.get("id"):
        return "CoinDCX gave no position id", None
    return None, str(row["id"])


def count_placed(st: dict, now_ms: int) -> None:
    day = (datetime.fromtimestamp(now_ms / 1000, UTC) + IST).strftime("%Y-%m-%d")
    st["day"] = {"date": day, "count": (st["day"].get("count", 0) if st["day"].get("date") == day else 0) + 1}


def ist(ms: int) -> str:
    return (datetime.fromtimestamp(ms / 1000, UTC) + IST).strftime("%H:%M")
