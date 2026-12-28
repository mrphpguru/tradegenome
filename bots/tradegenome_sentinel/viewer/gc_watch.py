"""Python's cyclic garbage collector, watched and kept off the long-lived data (doc 92 step 3a, F53).

A full collection scans every tracked object while holding the interpreter lock; a viewer holds millions (the gated
minutes, the live caches), so one scan stalls every page request for a second or more. `freeze()` moves the objects
alive now into the permanent generation, which collections skip. Nothing is computed differently: frozen objects are
still freed by reference counting when nothing uses them (only a reference cycle among them would stay until exit).

`stats()` reports every generation's collections, their slowest and the slow ones (/api/live/build `gc`).
"""
from __future__ import annotations

import ctypes
import gc
import threading
import time
from collections import deque
from datetime import datetime, timezone

SLOW_MS = 100
_lock = threading.Lock()
_start: list[float] = [0.0]
_count = [0, 0, 0]
_max_ms = [0.0, 0.0, 0.0]
_slow: deque = deque(maxlen=20)
_freezes: list[dict] = []


def _callback(phase: str, info: dict) -> None:
    if phase == "start":
        _start[0] = time.perf_counter()
        return
    ms = (time.perf_counter() - _start[0]) * 1000
    g = min(int(info.get("generation", 0)), 2)
    with _lock:
        _count[g] += 1
        _max_ms[g] = max(_max_ms[g], ms)
        if ms >= SLOW_MS:
            _slow.append({"at": datetime.now(timezone.utc).isoformat(timespec="seconds"), "generation": g,
                          "ms": round(ms), "collected": info.get("collected")})


def install() -> None:
    if _callback not in gc.callbacks:
        gc.callbacks.append(_callback)


def freeze(why: str) -> None:
    """Move every object alive now out of the collector's scans."""
    t = time.perf_counter()
    gc.freeze()
    _freezes.append({"at": datetime.now(timezone.utc).isoformat(timespec="seconds"), "why": why,
                     "frozen": gc.get_freeze_count(), "ms": round((time.perf_counter() - t) * 1000)})


def freeze_after(ready, why: str, stop: threading.Event | None = None) -> None:
    """freeze(why) once `ready()` is true (polled every 5 s in a thread), e.g. after the first live build."""
    def run() -> None:
        while not ready():
            if stop is not None and stop.wait(5):
                return
            if stop is None:
                time.sleep(5)
        freeze(why)
    threading.Thread(target=run, daemon=True).start()


def trim() -> None:
    """Give the memory a finished build freed back to the system (glibc keeps it otherwise: ~100 MB per chart, doc 96
    §7.5). Nothing where the C library has no malloc_trim."""
    try:
        ctypes.CDLL(None).malloc_trim(0)
    except (AttributeError, OSError):
        pass


def stats() -> dict:
    with _lock:
        return {"collections": list(_count), "max_ms": [round(x) for x in _max_ms], "slow": list(_slow),
                "freezes": list(_freezes), "frozen_now": gc.get_freeze_count(), "tracked_young": gc.get_count()}
