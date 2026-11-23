"""doc 17: the sidecar never sends Kotak more than MAX_CALLS_PER_SECOND calls a second, however many threads call it."""
import threading
import time

import neo_client
from config import config


def test_calls_from_many_threads_are_spaced_by_the_limit(monkeypatch):
    monkeypatch.setattr(config, "MAX_CALLS_PER_SECOND", 20.0)
    neo_client._pace_last[0] = 0.0
    stamps = []
    lock = threading.Lock()

    def call():
        neo_client._pace()
        with lock:
            stamps.append(time.monotonic())

    threads = [threading.Thread(target=call) for _ in range(6)]
    for t in threads:
        t.start()
    for t in threads:
        t.join()
    stamps.sort()
    gaps = [b - a for a, b in zip(stamps, stamps[1:])]
    assert min(gaps) >= 1 / 20 - 0.005  # never two calls closer than 1/20 s
