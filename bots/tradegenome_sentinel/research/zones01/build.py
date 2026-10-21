"""zone-0.1 build artifact (28_FVG_OB_ZONES_ZONE_0_1_SPEC.md §10; Phase 2B Slice 5).

Scope: the gated 1M cache truncated before DEV_TO (the development period of doc 28 §5.4; validation and holdout are
not read). Detection (Slice 1) and the lifecycle over final data at T = DEV_TO (Slice 2) for 5M / 15M / 30M / 1H.
The file is content-addressed by its rows' sha256 and written once; it carries no wall-clock time, so two builds are
byte-identical (ZT-19). It is a research artifact, not the dataset-wide artifact a loader would read (Slice 6).

    python -m bots.tradegenome_sentinel.research.zones01.build            # summary only
    python -m bots.tradegenome_sentinel.research.zones01.build --write    # write the artifact (write-once)
"""
from __future__ import annotations

import hashlib
import json
import sys
from datetime import datetime, timezone
from pathlib import Path

from bots.tradegenome_sentinel import definition
from bots.tradegenome_sentinel.data.bars import Timeframe
from bots.tradegenome_sentinel.data.session_series import HISTORY_START, SessionSeries, build
from bots.tradegenome_sentinel.facts import zones01 as z

PKG = Path(__file__).resolve().parents[2]
REPO = PKG.parents[1]
OUT = REPO / "storage" / "bot-sentinel" / "research" / "zones01"
CODE = ("facts/zones.py", "facts/zones01.py", "state/structure.py", "state/swings.py", "state/lifecycle.py",
        "state/indicators.py", "research/zones01/build.py")
UTC = timezone.utc
DEV_FROM = datetime.fromisoformat("2026-02-19T00:00:00+05:30").astimezone(UTC)
DEV_TO = datetime.fromisoformat("2026-06-24T00:00:00+05:30").astimezone(UTC)


class WriteOnceConflict(RuntimeError):
    pass


def ms(t: datetime) -> int:
    return int(t.timestamp() * 1000)


def code_sha256() -> dict[str, str]:
    """LF-normalized, so a CRLF checkout of the same commit records the same hashes."""
    return {p: hashlib.sha256((PKG / p).read_bytes().replace(b"\r\n", b"\n")).hexdigest() for p in CODE}


def series_and_m1(m1: dict, end: datetime, start: datetime = HISTORY_START
                  ) -> tuple[dict[Timeframe, SessionSeries], SessionSeries]:
    series = z.build_series(m1, end, start)
    with definition.active(z.CALENDAR):
        return series, build(Timeframe.M1, m1, None, end, start=start)


def zone_row(q: z.Zone, lc: z.Lifecycle) -> dict:
    return {"key": q.key, "kind": q.kind, "tf": q.tf, "side": q.side, "top": str(q.top), "bottom": str(q.bottom),
            "formed_at_ms": ms(q.formed_at), "confirmed_at_ms": ms(q.confirmed_at), "derived_from": list(q.derived_from),
            "attributes": dict(q.attributes), "observation_pending": lc.observation_pending,
            "events": [[e.kind, ms(e.at), dict(e.attributes)] for e in lc.events]}


def rows(series: dict[Timeframe, SessionSeries], m1: SessionSeries, T: datetime) -> dict:
    out = {}
    for tf in z.ZONE_TFS:
        det = z.detect(series[tf])
        L = z.lifecycles(det, series[tf], m1, T)
        out[tf.label] = {"zones": [zone_row(q, L[q.key]) for q in det.zones if q.key in L],
                         "counts": [[c.kind, c.key, ms(c.at)] for c in det.counts if c.at <= T]}
    return out


def canonical(obj) -> bytes:
    return json.dumps(obj, sort_keys=True, separators=(",", ":"), ensure_ascii=False).encode("utf-8")


def artifact(m1: dict, end: datetime, identity: dict, start: datetime = HISTORY_START) -> dict:
    series, m1s = series_and_m1(m1, end, start)
    r = rows(series, m1s, end)
    return {"layer": z.VERSION, "params": z.params(), "params_hash": z.params_hash(), "calendar": z.CALENDAR,
            "identity": identity, "span": {"start": start.isoformat(), "end": end.isoformat(),
                                           "scope": "data before the end instant only"},
            "code_sha256": code_sha256(),
            "counts": {tf: {"zones": len(v["zones"]), "counts": len(v["counts"]),
                            "events": sum(len(q["events"]) for q in v["zones"])} for tf, v in r.items()},
            "rows_sha256": hashlib.sha256(canonical(r)).hexdigest(), "rows": r}


def write(body: dict, folder: Path = OUT) -> Path:
    """Write-once: an existing file with the same name must hold the same bytes."""
    folder.mkdir(parents=True, exist_ok=True)
    path = folder / f"zones_{body['layer']}_{body['rows_sha256'][:12]}.json"
    data = canonical(body)
    if path.exists():
        if path.read_bytes() != data:
            raise WriteOnceConflict(f"{path} exists with different content")
        return path
    path.write_bytes(data)
    return path


def gated_development() -> tuple[dict, dict]:
    """The gated 1M bars before DEV_TO, and the dataset identity (the same identity as the mtf artifact)."""
    from bots.tradegenome_sentinel.data import gate
    from bots.tradegenome_sentinel.data.gate_lq02 import identity
    from bots.tradegenome_sentinel.data.identity import file_identity
    from bots.tradegenome_sentinel.data.loader import load_cache
    raw = load_cache(gate.CACHE_1M, Timeframe.M1)
    with definition.active(z.CALENDAR):
        ident = identity({"DQ-1": {"dataset_id": gate.dataset_id([gate.CACHE_1M, gate.CACHE_15M]),
                                   "files": [file_identity(p).__dict__ for p in (gate.CACHE_1M, gate.CACHE_15M)]}})
    return {t: b for t, b in raw.bars.items() if t < DEV_TO}, ident


if __name__ == "__main__":
    m1, ident = gated_development()
    body = artifact(m1, DEV_TO, ident)
    print(json.dumps({k: body[k] for k in ("layer", "params_hash", "counts", "rows_sha256")}
                     | {"dataset": ident["lq02_dataset_id"]}, indent=1))
    if "--write" in sys.argv[1:]:
        print(write(body))
