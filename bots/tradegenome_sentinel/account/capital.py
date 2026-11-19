"""The trading-account ledger feed (docs/ACC-1_ACCOUNT_LEDGER.md): CoinDCX futures wallet entries and balances →
TradeGenome (POST internal/sentinel/account/sync). Read-only on CoinDCX; TradeGenome keeps the ledger, the balance check
and the month-by-month journey, and adds an entry only once however often it is sent.

Hourly from the account-sync loop. The first send carries the whole history; later sends carry the entries since the
last one sent, less OVERLAP_MS (an entry CoinDCX books late is still caught; a re-sent one is a no-op).
"""
from __future__ import annotations

import time
from decimal import Decimal, InvalidOperation

SEND_EVERY_SECONDS = 3600
OVERLAP_MS = 2 * 86_400_000
PAGE = 100
MAX_PAGES = 500


def _num(v) -> str:
    try:
        return format(Decimal(str(v)), "f")
    except InvalidOperation:
        return "0"


def entries_since(since_ms: int | None, read) -> list[dict]:
    """Every wallet entry with created_at >= since_ms (all when None), oldest first. `read(page, size)` → newest first."""
    out = []
    for page in range(1, MAX_PAGES + 1):
        rows = read(page, PAGE)
        out += [r for r in rows if since_ms is None or int(r.get("created_at") or 0) >= since_ms]
        if len(rows) < PAGE or (since_ms is not None and rows and int(rows[-1].get("created_at") or 0) < since_ms):
            break
    else:
        raise RuntimeError(f"more than {MAX_PAGES * PAGE} wallet entries: raise MAX_PAGES")
    return sorted(out, key=lambda r: int(r.get("created_at") or 0))


def body(wallet_rows: list[dict], entries: list[dict], read_at_ms: int) -> dict:
    return {
        "broker": "coindcx",
        "read_at": read_at_ms,
        "wallets": [{"currency": str(w.get("currency_short_name") or "").upper(), "balance": _num(w.get("balance")),
                     "locked": _num(w.get("locked_balance")),
                     "available": _num(Decimal(_num(w.get("balance"))) - Decimal(_num(w.get("locked_balance")))
                                       - Decimal(_num(w.get("cross_order_margin"))) - Decimal(_num(w.get("cross_user_margin")))),
                     **({"wallet_id": str(w["id"])} if w.get("id") else {})}
                    for w in wallet_rows if w.get("currency_short_name")],
        "transactions": [{"currency": str(e.get("currency_short_name") or "").upper(), "transaction_type": e.get("transaction_type"),
                          "amount": _num(e.get("amount")), "reason": e.get("reason"), "created_at": int(e.get("created_at"))}
                         for e in entries],
    }


def send(state: dict, now: float | None = None, read_wallets=None, read_entries=None, post=None, log=print) -> bool | None:
    """One send when SEND_EVERY_SECONDS have passed since the last attempt; None when not due. Never raises."""
    now = time.time() if now is None else now
    tried = state.get("capital_tried")
    if tried is not None and now - tried < SEND_EVERY_SECONDS:
        return None
    state["capital_tried"] = now
    if read_wallets is None or read_entries is None or post is None:
        from bots.tradegenome_sentinel.account import client
        from bots.tradegenome_sentinel.viewer import journal
        read_wallets = read_wallets or client.wallets
        read_entries = read_entries or (lambda page, size: client.wallet_transactions(page, size))
        post = post or (lambda b: journal.ticket("POST", "account/sync", b))
    sent = state.get("capital_sent_ms")
    try:
        wallets = read_wallets()
        entries = entries_since(None if sent is None else int(sent) - OVERLAP_MS, read_entries)
    except Exception as e:  # noqa: BLE001 — CoinDCX unreachable: try again next hour
        log("account ledger: CoinDCX not read:", f"{type(e).__name__}: {e}"[:200])
        return False
    code, out = post(body(wallets, entries, int(now * 1000)))
    if code != 200:
        log(f"account ledger: TradeGenome refused: HTTP {code} {out.get('message', '')}"[:300])
        return False
    if entries:
        state["capital_sent_ms"] = max(int(sent or 0), max(int(e["created_at"]) for e in entries))
    acc = out.get("account") or {}
    if acc.get("added"):
        log(f"account ledger: {acc['added']} new wallet entries sent")
    return True
