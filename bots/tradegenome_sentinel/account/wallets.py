"""One market, one position per wallet (65_TWO_WALLETS.md).

CoinDCX keeps a separate futures position per margin wallet, so one pair can hold an INR position and a USDT
position at the same time, each with its own id, size, side, SL and target. This was tested live on 09-11-2026:
an INR short of 0.002 and a USDT long of 0.002 on gold stayed side by side. Inside one wallet every order nets into
the single position, and Sentinel shows those orders as lots.

A "book" is one wallet's position of one pair. The INR book keeps the plain pair as its key, so every key that
existed before 09-11-2026 still means the same thing. Every other wallet's book key is `<pair>@<WALLET>`.
"""
from __future__ import annotations

from decimal import Decimal, InvalidOperation

WALLETS = ("INR", "USDT")  # the order books and buttons list them in this order
DEFAULT = "INR"  # the owner's first wallet: older state, buttons and requests without a wallet mean it


def wallet(row: dict | None) -> str:
    w = str((row or {}).get("margin_currency_short_name") or (row or {}).get("wallet") or DEFAULT).upper()
    return w if w in WALLETS else DEFAULT


def book(pair: str, w: str | None = None) -> str:
    w = (w or DEFAULT).upper()
    return pair if w == DEFAULT else f"{pair}@{w}"


def split(key: str) -> tuple[str, str]:
    """book key → (pair, wallet)."""
    pair, _, w = key.partition("@")
    return pair, (w or DEFAULT)


def books(pair: str) -> list[str]:
    return [book(pair, w) for w in WALLETS]


def _qty(row: dict) -> Decimal:
    try:
        return Decimal(str(row.get("active_pos") or 0))
    except (InvalidOperation, ValueError):
        return Decimal(0)


def open_rows(rows: list[dict], pair: str) -> list[dict]:
    """The open positions of `pair`, one per wallet, in WALLETS order."""
    out = [r for r in rows if r.get("pair") == pair and _qty(r)]
    return sorted(out, key=lambda r: WALLETS.index(wallet(r)))


def find(rows: list[dict], pair: str, w: str | None = None, position_id: str | None = None) -> dict | None:
    """The open position of `pair` in wallet `w` (or with that id). Without either: the only open one, else None,
    because a guess between two wallets could act on the wrong trade."""
    live = open_rows(rows, pair)
    if position_id:
        return next((r for r in live if str(r.get("id")) == str(position_id)), None)
    if w:
        return next((r for r in live if wallet(r) == w.upper()), None)
    return live[0] if len(live) == 1 else None


def orders_of(rows: list[dict], pair: str, w: str) -> list[dict]:
    """The orders of one book. An order without a wallet counts as INR, like everything before USDT was used."""
    return [o for o in rows if o.get("pair") == pair and wallet(o) == w.upper()]


def tag(w: str) -> str:
    return {"INR": "₹ INR", "USDT": "$ USDT"}.get(w, w)
