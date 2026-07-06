"""Tick Replay utility — rebuild aggregator state after a sidecar restart (Step 4, §5B).

On restart the in-flight (not-yet-finalized) minute lives only in the WAL. This replays it back into a
fresh aggregator, seeding the per-instrument volume baseline from the WAL's cum-checkpoints so the
reconstructed minute produces a correct volume delta (not a full-day figure).

Contract: the pipeline truncates the WAL to the last finalized minute on each close, so the WAL holds
only in-flight ticks; replaying them cannot double-emit an already-delivered candle.
"""
from __future__ import annotations

from candle_aggregator import OhlcAggregator
from tick_wal import TickWal


def restore_aggregator(wal: TickWal, grace_seconds: int = 2) -> OhlcAggregator:
    agg = OhlcAggregator(grace_seconds=grace_seconds)
    for instrument, cum in wal.cum_checkpoints().items():
        agg.seed_prev_cum(instrument, cum)
    for tick in wal.replay():
        agg.add_tick(tick)
    return agg
