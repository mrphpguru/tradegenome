"""The single-runner lease, Sentinel's side (99_AUTO_TRADE_EXECUTION.md §4).

The auto job sends nothing unless THIS machine holds the lease in TradeGenome (set only by `php artisan
auto-trade:lease <host>` on the machine) and the last heartbeat that said so is at most FRESH_S old. A failed or
refused heartbeat means "not held": fail closed. The host is this machine's name (socket.gethostname()).
"""
from __future__ import annotations

import socket
import time

EVERY_S = 10
FRESH_S = 30


class Lease:
    def __init__(self, ticket=None, host: str | None = None, clock=time.monotonic) -> None:
        self.ticket, self.host, self.clock = ticket, host or socket.gethostname(), clock
        self.ok_at: float | None = None
        self.asked_at: float | None = None
        self.last: dict = {}

    def _ticket(self, method: str, path: str, body: dict | None = None):
        if self.ticket is None:
            from bots.tradegenome_sentinel.viewer.journal import ticket  # noqa: PLC0415
            self.ticket = ticket
        return self.ticket(method, path, body)

    def beat(self) -> None:
        """Every EVERY_S (called each pass): ask TradeGenome; remember when it last said "held"."""
        now = self.clock()
        if self.asked_at is not None and now - self.asked_at < EVERY_S:
            return
        self.asked_at = now
        try:
            code, out = self._ticket("POST", "auto-trade/lease", {"host": self.host})
        except Exception as e:  # noqa: BLE001
            code, out = 0, {"message": type(e).__name__}
        self.last = {"code": code, **(out or {})}
        if code == 200 and out.get("held"):
            self.ok_at = now
        else:
            self.ok_at = None

    def held(self) -> tuple[bool, str | None]:
        """(may send now, why not)."""
        if self.ok_at is not None and self.clock() - self.ok_at <= FRESH_S:
            return True, None
        holder = self.last.get("holder")
        if self.last.get("code") == 200 and not self.last.get("held"):
            return False, (f"this machine ({self.host}) does not hold the auto trade lease (held by {holder})" if holder else
                           f"no machine holds the auto trade lease: on the machine run php artisan auto-trade:lease {self.host}")
        return False, f"the lease could not be checked ({self.last.get('message') or self.last.get('code')})"
