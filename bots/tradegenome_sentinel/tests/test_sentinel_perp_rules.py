"""The crypto perpetual library (config/perp_rules.json, owner 23 Dec 2026): the bench's fees and the auto gates'
liquidation estimate come from it, the same values Laravel's PerpRules.php reads."""
import json
from decimal import Decimal
from pathlib import Path

from bots.tradegenome_sentinel import perp_rules
from bots.tradegenome_sentinel.auto import gates
from bots.tradegenome_sentinel.strategies import bench

CFG = json.loads((Path(__file__).resolve().parents[3] / "config" / "perp_rules.json").read_text(encoding="utf-8"))


def test_bench_fees_come_from_the_library():
    assert bench.fee_rate("xau") == float(CFG["fees"]["per_fill"]["xau"]) == 0.0001
    assert bench.fee_rate("eth") == float(CFG["fees"]["per_fill_other"]) == 0.000118
    assert bench.FEE["nifty"] == 0.0001


def test_auto_liquidation_estimate_comes_from_the_library():
    assert gates.LIQ_MM == Decimal(CFG["liquidation_share"]) == perp_rules.liquidation_share() == Decimal("0.9")


def test_every_wallet_has_its_defaults_and_the_default_leverage_is_a_choice():
    assert CFG["default_wallet"] in CFG["wallets"]
    for w in CFG["wallets"].values():
        assert w["size_default"] > 0 and w["test_wallet_default"] > 0
    assert CFG["leverage"]["default"] in CFG["leverage"]["choices"]
