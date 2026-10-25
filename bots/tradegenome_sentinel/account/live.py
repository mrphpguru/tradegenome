"""The viewer's CoinDCX account view (36_COINDCX_ACCOUNT_SYNC.md P1): position, open orders and recent fills of one
pair, fetched read-only at most once per TTL however many pages poll, and served from the cache in between."""
from __future__ import annotations

import threading
import time
from datetime import UTC, datetime, timedelta

from bots.tradegenome_sentinel.account import client, view

TTL = 8.0  # seconds between CoinDCX reads
FILL_DAYS = 3  # fills drawn on the chart: today and the two days before


RATE_TTL = 300.0  # the USDT → INR conversion changes rarely


class PortfolioCache:
    """Every open position on the account (all instruments) with open P&L in USDT and INR: one CoinDCX positions read
    per TTL, the public conversion rate per RATE_TTL; the last good view is kept with the error when a read fails."""

    def __init__(self, positions=None, rate=None, clock=time.monotonic) -> None:
        self.positions, self.rate_fn, self.clock = positions or client.positions, rate or client.inr_rate, clock
        self.lock, self.at, self.rate_at, self.rate, self.data = threading.Lock(), -1e9, -1e9, None, None

    def get(self) -> dict:
        with self.lock:
            if self.clock() - self.at < TTL and self.data is not None:
                return self.data
            key, secret = client.credentials()
            if not key or not secret:
                self.data = {"enabled": False, "reason": "no CoinDCX API key in bots/tradegenome_sentinel/.env"}
            else:
                err = None
                if self.clock() - self.rate_at >= RATE_TTL or self.rate is None:
                    try:
                        self.rate, self.rate_at = self.rate_fn(), self.clock()
                    except client.AccountError as e:  # the last rate stays; P&L in USDT does not need it
                        err = str(e)
                try:
                    self.data = {"enabled": True, "checked_ms": int(time.time() * 1000), "error": err,
                                 **view.portfolio(self.positions(), self.rate)}
                except client.AccountError as e:
                    old = self.data if self.data and self.data.get("enabled") else {"enabled": True, "positions": [],
                                                                                    "rate": self.rate, "total_usdt": None, "total_inr": None}
                    self.data = {**old, "error": str(e)}
            self.at = self.clock()
            return self.data


class AccountCache:
    def __init__(self, pair: str, fetch=None, clock=time.monotonic) -> None:
        self.pair, self.clock, self.lock = pair, clock, threading.Lock()
        self.fetch = fetch or self._fetch
        self.at, self.data = -1e9, None

    def _fetch(self) -> dict:
        now = datetime.now(UTC)
        frm, to = (now - timedelta(days=FILL_DAYS - 1)).strftime("%Y-%m-%d"), (now + timedelta(days=1)).strftime("%Y-%m-%d")
        return {"positions": client.positions([self.pair]), "orders": client.orders(),
                "trades": client.trades(self.pair, frm, to)}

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
                    self.data = {"enabled": True, "pair": self.pair, "checked_ms": int(time.time() * 1000), "error": None,
                                 "position": view.position(raw["positions"], self.pair),
                                 "orders": view.orders(raw["orders"], self.pair), "fills": view.fills(raw["trades"], self.pair)}
                except client.AccountError as e:  # keep the last good view, say why it is old
                    old = self.data if self.data and self.data.get("enabled") else {"enabled": True, "pair": self.pair,
                                                                                    "position": None, "orders": [], "fills": []}
                    self.data = {**old, "error": str(e)}
            self.at = self.clock()
            return self.data
