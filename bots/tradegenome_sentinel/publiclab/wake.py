"""Wakes the public-lab loop as soon as there is a test to start (26 Dec 2026: a test waited 43 s in the queue and ran 4 s).

Laravel (Strategy\\Support\\TestRunWake) drops a note on a Redis list when a test is queued, and watch() drops one when a
test's process ends. The loop waits here instead of sleeping. A note only means "look now": the database stays the
queue, so a lost note costs at most the old one-minute wait, and several notes are one wake-up.
"""
from __future__ import annotations

import threading
import time

NOTES = "strategy-tests:wake"
SLICE_S = 20  # one blocking read, below the connection's own 30 s timeout
RETRY_S = 5.0  # Redis away: wait this long before the next try, never a tight loop


class Bell:
    def __init__(self, connect=None, now=time.monotonic, sleep=time.sleep):
        self._connect, self._now, self._sleep = connect or _connect, now, sleep
        self._redis = None

    def wait(self, seconds: float) -> bool:
        """Back at once when a note comes (True), else after `seconds` (False). Never raises."""
        end = self._now() + seconds
        while (left := end - self._now()) > 0:
            try:
                if self._redis is None:
                    self._redis = self._connect()
                r, key = self._redis
                if r.blpop(key, timeout=max(1, min(SLICE_S, int(left)))) is not None:
                    r.delete(key)  # the rest say the same: their tests are stored already, so this round finds them
                    return True
            except Exception:  # noqa: BLE001 - Redis away: the loop goes on by the clock
                self._redis = None
                self._sleep(min(RETRY_S, max(0.0, end - self._now())))
        return False


def _connect():
    from bots.tradegenome_sentinel.publiclab import builder
    r, prefix = builder.connect()
    return r, prefix + NOTES


def ring(connect=None) -> None:
    try:
        r, key = (connect or _connect)()
        r.rpush(key, "1")
        r.ltrim(key, -1, -1)
    except Exception:  # noqa: BLE001 - the loop looks by itself every minute
        pass


def watch(child, ringer=ring) -> threading.Thread:
    """Ring when this test's process has ended, so the next test in the queue starts at once."""
    def _run():
        child.wait()
        ringer()
    t = threading.Thread(target=_run, daemon=True, name="test-run-end")
    t.start()
    return t
