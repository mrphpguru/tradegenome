"""THE crypto perpetual library's reader for Sentinel (config/perp_rules.json, SC-1 R19). The bench's fees and the auto
gates' liquidation estimate come from here; Laravel's PerpRules.php reads the same file."""
from __future__ import annotations

import json
from decimal import Decimal
from functools import lru_cache
from pathlib import Path

CONFIG = Path(__file__).resolve().parents[2] / "config" / "perp_rules.json"


@lru_cache(maxsize=1)
def rules() -> dict:
    return json.loads(CONFIG.read_text(encoding="utf-8"))


def fee_by_market() -> dict[str, float]:
    return {k: float(v) for k, v in rules()["fees"]["per_fill"].items()}


def fee_other() -> float:
    return float(rules()["fees"]["per_fill_other"])


def margin_of(value: float, leverage: float) -> float:
    """The wallet money a position of this value locks (Laravel PerpRules::marginOf is the same)."""
    return value / max(1.0, leverage)


def liquidation_share() -> Decimal:
    return Decimal(rules()["liquidation_share"])


def risk_of(money: dict | None) -> tuple[float, str]:
    """(money at risk a trade, its symbol) of a rule's How much (Laravel PerpRules::riskOf is the same): a fixed amount, or
    a % of the test wallet; the default wallet's default size when the rule has none."""
    r = rules()
    m = money or {}
    w = r["wallets"].get(m.get("wallet") or r["default_wallet"]) or r["wallets"][r["default_wallet"]]
    size = m.get("size") or {"mode": r["default_size_mode"], "value": w["size_default"]}
    v = float(size.get("value") or 0)
    if size.get("mode") == "pct":
        v = float(m.get("test_wallet") or w["test_wallet_default"]) * v / 100
    return v, w["symbol"]
