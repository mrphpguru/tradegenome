"""The auto-trade settings in force, read from the panel (Laravel, 98_AUTO_TRADE_CONTROL_PANEL.md §11), fail closed.

Laravel owns the settings; this only reads them (internal/sentinel/auto-trade/settings) and checks them:
- the body must carry its sha256 hash, computed by Laravel over the JSON without it (same bytes in Python: checked
  against the live endpoint 27 Nov 2026), and every part Sentinel needs;
- a read older than MAX_AGE_S, a bad hash or a broken body = no settings = OFF (99_AUTO_TRADE_EXECUTION.md §2).
"""
from __future__ import annotations

import hashlib
import json
import time

EVERY_S = 30
MAX_AGE_S = 60
PARTS = ("account", "default", "strategies", "version", "locked_modes", "qty_ceiling")
MASTERS = ("off", "dry", "live")


def verify(doc) -> str | None:
    """None when the settings are whole and unchanged; else why they cannot be used."""
    if not isinstance(doc, dict):
        return "not a settings document"
    want = doc.get("hash")
    body = {k: v for k, v in doc.items() if k != "hash"}
    got = hashlib.sha256(json.dumps(body, ensure_ascii=False, separators=(",", ":")).encode("utf-8")).hexdigest()
    if not want or got != want:
        return "the settings' hash does not match"
    missing = [p for p in PARTS if p not in doc]
    if missing:
        return "no " + ", ".join(missing)
    if (doc.get("account") or {}).get("master") not in MASTERS:
        return "unknown master switch"
    return None


def master(doc: dict | None) -> str:
    return (doc or {}).get("account", {}).get("master", "off") if doc else "off"


def mode(doc: dict, strategy: str, market: str, wallet: str) -> str:
    """The cell's entry mode; a locked or unknown mode reads as off."""
    m = (((doc.get("strategies") or {}).get(strategy) or {}).get("modes") or {}).get(market, {}).get(wallet, "off")
    return "off" if m in (doc.get("locked_modes") or []) else m


def rules(doc: dict, strategy: str, market: str, wallet: str) -> dict | None:
    """The cell's rules in force (its own, else the strategy's, else Default — resolved by Laravel) incl. its size;
    None when the panel has no such cell (then nothing is planned)."""
    cell = (((doc.get("strategies") or {}).get(strategy) or {}).get("cells") or {})
    return ((cell.get(market) or {}).get(wallet)) or None


class Settings:
    """The last good settings, refreshed every EVERY_S; None once they are older than MAX_AGE_S."""

    def __init__(self, ticket=None, clock=time.monotonic) -> None:
        self.ticket, self.clock = ticket, clock
        self.doc, self.at, self.tried, self.why = None, None, None, "not read yet"

    def _ticket(self, method: str, path: str) -> tuple[int, dict]:
        if self.ticket is None:
            from bots.tradegenome_sentinel.viewer.journal import ticket  # noqa: PLC0415
            self.ticket = ticket
        return self.ticket(method, path)

    def get(self) -> tuple[dict | None, str | None]:
        now = self.clock()
        if self.tried is None or now - self.tried >= EVERY_S:
            self.tried = now
            code, out = self._ticket("GET", "auto-trade/settings")
            why = f"the panel did not answer (HTTP {code})" if code != 200 else verify(out)
            if why is None:
                self.doc, self.at, self.why = out, now, None
            else:
                self.why = why
        if self.doc is None or self.at is None or now - self.at > MAX_AGE_S:
            return None, self.why or "the settings are older than a minute"
        return self.doc, None
