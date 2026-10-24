"""Market Observer snapshot: lq-0.2 session series + liquidity facts (+ zone facts from lq-0.5) + the regime of the
definition (regime-0.1; regime-0.2 from lq-0.5) for the gated dataset, saved once
with its identity so the replay viewer and every review read the same, hashed facts.

    python -m bots.tradegenome_sentinel.observer [lq-0.2|…|lq-0.5]   (default: the latest definition)
        → storage/bot-sentinel/observer/<lq02_dataset_id>/snapshot_<definition>_<regime>_<facts sha>.json

The definition is selected for the whole build (calendar, fact ids, dataset identity); `lq02_dataset_id` is the
identity key's historical name and is computed per definition.
"""
from __future__ import annotations

import hashlib
import json
import sys
from datetime import datetime
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parents[2]))

from bots.tradegenome_sentinel import definition  # noqa: E402
from bots.tradegenome_sentinel.data import gate  # noqa: E402
from bots.tradegenome_sentinel.data.aggregate import MINUTE, aggregate  # noqa: E402
from bots.tradegenome_sentinel.data.bars import AGGREGATED, UTC, Timeframe  # noqa: E402
from bots.tradegenome_sentinel.data.gate_lq02 import PERIODS, identity  # noqa: E402
from bots.tradegenome_sentinel.data.identity import file_identity  # noqa: E402
from bots.tradegenome_sentinel.data.loader import load_cache  # noqa: E402
from bots.tradegenome_sentinel.data.session_series import build  # noqa: E402
from bots.tradegenome_sentinel.facts.liquidity import liquidity_facts  # noqa: E402
from bots.tradegenome_sentinel.facts.regime import REGIME_TFS, regime  # noqa: E402
from bots.tradegenome_sentinel.facts.zones import zone_facts  # noqa: E402

OBSERVER_DIR = gate.nat.STORAGE / "observer"


def session_series(m1=None) -> dict:
    """The session series of the gated 1M cache. `m1`: that cache already loaded (load_cache(gate.CACHE_1M)), so a
    caller holding it does not keep a second copy of every minute."""
    m1 = m1 or load_cache(gate.CACHE_1M, Timeframe.M1)
    end = m1.last + MINUTE
    aggregates = {tf: aggregate(m1.bars, tf) for tf in AGGREGATED}
    return {tf: build(tf, m1.bars, aggregates, end) for tf in (Timeframe.M1, *AGGREGATED)}


def build_all():
    series = session_series()
    facts = liquidity_facts(series)
    if definition.zone_facts():
        facts = sorted(facts + zone_facts(series), key=lambda f: (f.confirmed_at, f.kind))
    return series, facts, {tf: regime(series[tf], definition.regime_version()) for tf in REGIME_TFS}


def snapshot(now: datetime | None = None) -> dict:
    now = now or datetime.now(UTC)
    stage2_like = {"DQ-1": {"dataset_id": gate.dataset_id([gate.CACHE_1M, gate.CACHE_15M]),
                            "files": [file_identity(p).__dict__ for p in (gate.CACHE_1M, gate.CACHE_15M)]}}
    ident = identity(stage2_like)
    series, facts, regimes = build_all()
    body = {
        "identity": ident, "definition": definition.current(), "regime_version": definition.regime_version(), "built_at": now.isoformat(),
        "periods": {n: [a.isoformat(), b.isoformat() if b else None] for n, (a, b) in PERIODS.items()},
        "facts": [f.to_json() for f in facts],
        "regime": {tf.label: [{"at": r.at.isoformat(), "opened_at": r.opened_at.isoformat(), "label": r.label,
                                "structure": r.structure, "volatility": r.volatility,
                                "atr": None if r.atr is None else str(r.atr)} for r in rows]
                   for tf, rows in regimes.items()},
    }
    body["facts_sha256"] = hashlib.sha256(json.dumps(body["facts"], sort_keys=True).encode()).hexdigest()
    return body


def write(now: datetime | None = None) -> Path:
    body = snapshot(now)
    folder = OBSERVER_DIR / body["identity"]["lq02_dataset_id"]
    folder.mkdir(parents=True, exist_ok=True)
    path = folder / f"snapshot_{body['definition']}_{body['regime_version']}_{body['facts_sha256'][:12]}.json"
    if not path.exists():  # content-addressed: the same facts are never rewritten
        path.write_text(json.dumps(body, default=str), encoding="utf-8")
    return path


if __name__ == "__main__":
    with definition.active(sys.argv[1] if len(sys.argv) > 1 else definition.LATEST):
        print(write())
