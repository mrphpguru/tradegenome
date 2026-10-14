"""Data-source contract: completed 1M history and the modelled decision delay."""
from __future__ import annotations

from collections.abc import Mapping
from datetime import datetime, timedelta
from typing import Protocol

from bots.tradegenome_sentinel.data.bars import Bar


class DataSource(Protocol):
    decision_delay: timedelta  # D of lq-0.1 §3.1: a decision at close C is available at C + D
    revision_policy: str  # how the source treats late changes to a closed minute (documented, not re-implemented)

    @property
    def data_end(self) -> datetime: ...

    def history_m1(self, start: datetime, end: datetime) -> Mapping[datetime, Bar]: ...
