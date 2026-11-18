"""CoinDCX futures wallet balances for the decision coach's sizing (82_DECISION_COACH_C1_PLAN.md §8.1). Read-only.

The account sync loop reads the wallets once a minute (client.wallets) and writes BALANCES. The coach sizes a trade from
a wallet's `balance` (cash, without open P&L) and checks margin against `available` = balance − locked_balance −
cross_order_margin − cross_user_margin (CoinDCX's wallet fields). A read older than STALE_SECONDS, or a failed read, is
reported as such by `load`; the last good figures are kept with their time and never guessed.
"""
from __future__ import annotations

import json
import time
from decimal import Decimal, InvalidOperation
from pathlib import Path

from bots.tradegenome_sentinel.data import native

BALANCES = native.STORAGE / "logs" / "account_wallets.json"
READ_EVERY_SECONDS = 60
STALE_SECONDS = 15 * 60


def _d(v) -> Decimal:
    try:
        return Decimal(str(v or "0"))
    except InvalidOperation:
        return Decimal(0)


def rows_to_wallets(rows: list[dict]) -> dict[str, dict]:
    """CoinDCX rows → {"INR": {balance, locked, available, ...}, "USDT": {...}} as strings."""
    out = {}
    for r in rows:
        cur = str(r.get("currency_short_name") or "").upper()
        if not cur:
            continue
        bal, locked = _d(r.get("balance")), _d(r.get("locked_balance"))
        com, cum = _d(r.get("cross_order_margin")), _d(r.get("cross_user_margin"))
        out[cur] = {"balance": str(bal), "locked": str(locked), "cross_order_margin": str(com), "cross_user_margin": str(cum),
                    "available": str(bal - locked - com - cum)}
    return out


def refresh(state: dict, read=None, path: Path = BALANCES, now: float | None = None, log=print) -> None:
    """Read the wallets when READ_EVERY_SECONDS have passed since the last attempt (state["wallets_tried"]). A good read
    replaces the file; a failure keeps the last good figures and records the error and its time."""
    now = time.time() if now is None else now
    if now - state.get("wallets_tried", 0) < READ_EVERY_SECONDS:
        return
    state["wallets_tried"] = now
    if read is None:
        from bots.tradegenome_sentinel.account import client
        read = client.wallets
    old = load(path, now=now)
    try:
        wallets = rows_to_wallets(read())
        if not wallets:
            raise ValueError("no wallet rows")
        body = {"read_at": now, "wallets": wallets, "error": None, "error_at": None}
    except Exception as e:  # never stops the sync; the coach shows the error with the last good figures
        msg = f"{type(e).__name__}: {e}"[:200]
        if msg != old.get("error"):
            log("wallet balances not read:", msg)
        body = {"read_at": old.get("read_at"), "wallets": old.get("wallets") or {}, "error": msg, "error_at": now}
    path.parent.mkdir(parents=True, exist_ok=True)
    tmp = path.with_suffix(".tmp")
    tmp.write_text(json.dumps(body, indent=1), encoding="utf-8")
    tmp.replace(path)


def load(path: Path = BALANCES, now: float | None = None) -> dict:
    """{"wallets": {...}, "read_at": epoch s | None, "age_s": …, "stale": bool, "error": str | None}."""
    now = time.time() if now is None else now
    try:
        body = json.loads(path.read_text(encoding="utf-8"))
    except (OSError, ValueError):
        body = {}
    read_at = body.get("read_at")
    age = None if read_at is None else max(0.0, now - read_at)
    return {"wallets": body.get("wallets") or {}, "read_at": read_at, "age_s": age,
            "stale": age is None or age > STALE_SECONDS, "error": body.get("error"), "error_at": body.get("error_at")}
