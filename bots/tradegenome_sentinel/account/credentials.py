"""API keys, one owner: TradeGenome's Connections page (docs/api-work/19_BROKER_CONNECTIONS.md).

A key saved on the page is read from TradeGenome on this machine (internal/sentinel/credentials/<slot>: the Sentinel
key + a request from 127.0.0.1), cached for CACHE_S so a replaced key is used within a minute. No row there, or
TradeGenome not answering → the old .env value (moving a key can never stop Sentinel). Never logged, never printed.
"""
from __future__ import annotations

import json
import time
import urllib.error
import urllib.request

from bots.tradegenome_sentinel.store.db import SENTINEL_ENV, _read_env

CACHE_S = 60
LOCAL = "http://127.0.0.1"  # the T40 itself: the credentials address answers nothing else
ENV = {"coindcx_read": ("COINDCX_API_KEY", "COINDCX_API_SECRET"), "coindcx_trade": ("COINDCX_TRADE_KEY", "COINDCX_TRADE_SECRET")}
_cache: dict[str, tuple[float, tuple[str, str], str]] = {}


def _from_tradegenome(slot: str, opener=urllib.request.urlopen) -> tuple[str, str] | None:
    key = _read_env(SENTINEL_ENV).get("SENTINEL_JOURNAL_KEY", "")
    if not key:
        return None
    req = urllib.request.Request(f"{LOCAL}/internal/sentinel/credentials/{slot}",
                                 headers={"X-Sentinel-Key": key, "Accept": "application/json"})
    try:
        with opener(req, timeout=5) as r:
            f = (json.loads(r.read().decode() or "{}").get("fields") or {})
    except (urllib.error.URLError, TimeoutError, OSError, ValueError):
        return None
    return (f["key"], f["secret"]) if f.get("key") and f.get("secret") else None


def get(slot: str, opener=urllib.request.urlopen, now=time.monotonic) -> tuple[str, str]:
    """(key, secret) for a slot: TradeGenome first, else the .env names of ENV[slot]."""
    hit = _cache.get(slot)
    if hit and now() - hit[0] < CACHE_S:
        return hit[1]
    pair = _from_tradegenome(slot, opener)
    where = "tradegenome"
    if pair is None:
        env = _read_env(SENTINEL_ENV)
        k, s = ENV[slot]
        pair, where = (env.get(k, ""), env.get(s, "")), ".env"
    _cache[slot] = (now(), pair, where)
    return pair


def source(slot: str) -> str | None:
    """Where the cached key came from ("tradegenome" / ".env"), for health lines; never the value."""
    hit = _cache.get(slot)
    return hit[2] if hit else None
