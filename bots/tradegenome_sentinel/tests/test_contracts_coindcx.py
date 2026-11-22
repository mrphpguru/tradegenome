"""contracts/ (SC-1 contracts, docs/api-work/14 P1): Sentinel's CoinDCX profiles agree with the one venue file Laravel
onboards from, and the standard market record is the agreed shape."""
import json
from decimal import Decimal
from pathlib import Path

from bots.tradegenome_sentinel.instrument import profile

CONTRACTS = Path(__file__).resolve().parents[3] / "contracts"


def test_every_coindcx_profile_matches_the_venue_contract():
    venue = json.loads((CONTRACTS / "venues" / "coindcx.json").read_text())
    by_pair = {m["pair"]: m for m in venue["markets"]}
    coindcx = {k: p for k, p in profile.PROFILES.items() if p.spec.venue == venue["provider"]}
    assert set(coindcx) == {m["key"] for m in venue["markets"]}
    for key, p in coindcx.items():
        m = by_pair[p.feed_pair]
        assert (m["key"], m["name"], m["quote_ccy"], m["display_decimals"]) == (key, p.name, p.spec.quote_ccy, p.display_decimals)
        assert Decimal(m["tick"]) == p.spec.tick_size, key


def test_market_record_shapes():
    schema = json.loads((CONTRACTS / "market_record.schema.json").read_text())
    d = schema["$defs"]
    assert d["bar"]["required"][:4] == ["record", "instrument_id", "granularity", "open_time"]
    assert d["bar"]["properties"]["state"]["enum"] == ["provisional", "final"]
    assert {"quote", "trade"} <= set(d)
