"""The viewer's CoinDCX account view (36_COINDCX_ACCOUNT_SYNC.md P1): position, open orders and recent fills of one
pair, fetched read-only at most once per TTL however many pages poll, and served from the cache in between."""
from __future__ import annotations

import threading
import time
from datetime import UTC, datetime, timedelta

from bots.tradegenome_sentinel.account import client, view

TTL = 8.0  # seconds between CoinDCX account reads (signed, rate-limited)
PRICE_TTL = 2.0  # seconds between public price reads: open P&L follows the market every 2 s
FILL_DAYS = 3  # fills drawn on the chart: today and the two days before


RATE_TTL = 300.0  # the USDT → INR conversion changes rarely
LOTS_STALE_MS = 90_000  # the account-sync job writes the lots every 15 s; older than this it is not running


def lot_views(path=None, now_ms=None) -> tuple[dict, str | None]:
    """book → the lots view the account-sync job wrote (38_COINDCX_LOTS.md), or ({}, why). A book is the pair for the
    INR wallet and pair@WALLET for any other (account/wallets.py, 65_TWO_WALLETS.md)."""
    import json
    from bots.tradegenome_sentinel.account.lots import LOT_LEVELS, LOTS_VIEW
    try:
        d = json.loads((path or LOTS_VIEW).read_text(encoding="utf-8"))
    except (OSError, ValueError):
        return {}, "lots not available yet (the account-sync job writes them)"
    try:  # typed levels show at once, not after the next sync
        manual = json.loads(LOT_LEVELS.read_text(encoding="utf-8")) if path is None else {}
    except (OSError, ValueError):
        manual = {}
    for v in (d.get("markets") or {}).values():
        for r in v.get("lots") or []:
            if r.get("key") in manual:
                r["manual"] = manual[r["key"]]
            elif path is None:
                r["manual"] = None
    age = (now_ms or int(time.time() * 1000)) - int(d.get("updated_ms") or 0)
    views = {v.get("book") or v.get("pair"): v for v in (d.get("markets") or {}).values() if v.get("pair")}
    if age > LOTS_STALE_MS:
        return views, f"lots last updated {age // 1000} s ago: is the account-sync job running?"
    kept = sorted(b for b, v in views.items() if v.get("stale"))
    if kept:   # a market whose fills CoinDCX did not serve shows its last good view: never act on it as current
        return views, f"{', '.join(kept)}: CoinDCX did not serve the fills ({views[kept[0]]['stale'].get('error', '')[:120]})"
    return views, None


def live_prices(fetch) -> tuple[dict | None, str | None]:
    """The public live prices, or (None, why): P&L then falls back to the positions API's mark snapshot."""
    try:
        return fetch(), None
    except client.AccountError as e:
        return None, f"{e} · P&L at CoinDCX's last mark snapshot"


class PortfolioCache:
    """Every open position on the account (all instruments) with open P&L in USDT and INR. The live price is read
    every PRICE_TTL (public, no key) and P&L recomputed; the positions themselves (signed, rate-limited) once per TTL,
    the conversion rate per RATE_TTL. A failed read keeps the last good rows with the error."""

    def __init__(self, positions=None, rate=None, prices=None, clock=time.monotonic, lots=None) -> None:
        self.positions, self.rate_fn, self.clock = positions or client.positions, rate or client.inr_rate, clock
        self.lots = lots or lot_views
        self.prices = prices or client.prices
        self.lock, self.at, self.rows_at, self.rate_at = threading.Lock(), -1e9, -1e9, -1e9
        self.rows, self.rows_err, self.rate, self.data = None, None, None, None

    def get(self) -> dict:
        with self.lock:
            if self.clock() - self.at < PRICE_TTL and self.data is not None:
                return self.data
            self.at = self.clock()
            key, secret = client.credentials()
            if not key or not secret:
                self.data, self.rows = {"enabled": False, "reason": "no CoinDCX API key in bots/tradegenome_sentinel/.env"}, None
                return self.data
            err = None
            if self.clock() - self.rate_at >= RATE_TTL or self.rate is None:
                try:
                    self.rate, self.rate_at = self.rate_fn(), self.clock()
                except client.AccountError as e:  # the last rate stays; P&L in USDT does not need it
                    err = str(e)
            if self.clock() - self.rows_at >= TTL or self.rows is None:
                self.rows_at = self.clock()
                try:
                    self.rows, self.rows_err = self.positions(), None
                except client.AccountError as e:  # keep the last good rows, say why they are old
                    self.rows_err = str(e)
            open_ = [r for r in self.rows or [] if r.get("active_pos")]
            px, perr = live_prices(self.prices) if open_ else (None, None)
            lv, lerr = self.lots() if open_ else ({}, None)
            self.data = {"enabled": True, "checked_ms": int(time.time() * 1000), "error": self.rows_err or err or perr,
                         "lots_error": lerr, **view.portfolio(self.rows or [], self.rate, px, lv)}
            return self.data


class AccountCache:
    def __init__(self, pair: str, fetch=None, clock=time.monotonic) -> None:
        self.pair, self.clock, self.lock = pair, clock, threading.Lock()
        self.fetch = fetch or self._fetch
        self.at, self.data = -1e9, None

    def _fetch(self) -> dict:
        now = datetime.now(UTC)
        frm, to = (now - timedelta(days=FILL_DAYS - 1)).strftime("%Y-%m-%d"), (now + timedelta(days=1)).strftime("%Y-%m-%d")
        px, perr = live_prices(client.prices)
        return {"positions": client.positions([self.pair]), "orders": client.orders(),
                "trades": client.trades(self.pair, frm, to), "prices": px, "prices_error": perr}

    def get(self) -> dict:
        with self.lock:
            if self.clock() - self.at < TTL and self.data is not None:
                return self.data
            key, secret = client.credentials()
            if not key or not secret:
                self.data = {"enabled": False, "reason": "no CoinDCX API key in bots/tradegenome_sentinel/.env"}
            else:
                try:
                    raw = self.fetch()
                    self.data = {"enabled": True, "pair": self.pair, "checked_ms": int(time.time() * 1000),
                                 "error": raw.get("prices_error"),
                                 "positions": view.positions(raw["positions"], self.pair, raw.get("prices")),
                                 "orders": view.orders(raw["orders"], self.pair), "fills": view.fills(raw["trades"], self.pair)}
                    self.data["position"] = (self.data["positions"] or [None])[0]  # the INR wallet's first; older pages
                except client.AccountError as e:  # keep the last good view, say why it is old
                    old = self.data if self.data and self.data.get("enabled") else {"enabled": True, "pair": self.pair,
                                                                                    "position": None, "positions": [], "orders": [], "fills": []}
                    self.data = {**old, "error": str(e)}
            self.at = self.clock()
            return self.data
