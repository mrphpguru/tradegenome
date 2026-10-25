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

    def __init__(self, positions=None, rate=None, prices=None, clock=time.monotonic) -> None:
        self.positions, self.rate_fn, self.clock = positions or client.positions, rate or client.inr_rate, clock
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
            self.data = {"enabled": True, "checked_ms": int(time.time() * 1000), "error": self.rows_err or err or perr,
                         **view.portfolio(self.rows or [], self.rate, px)}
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
                                 "position": view.position(raw["positions"], self.pair, raw.get("prices")),
                                 "orders": view.orders(raw["orders"], self.pair), "fills": view.fills(raw["trades"], self.pair)}
                except client.AccountError as e:  # keep the last good view, say why it is old
                    old = self.data if self.data and self.data.get("enabled") else {"enabled": True, "pair": self.pair,
                                                                                    "position": None, "orders": [], "fills": []}
                    self.data = {**old, "error": str(e)}
            self.at = self.clock()
            return self.data
