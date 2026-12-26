"""The note that starts a queued test at once (publiclab/wake.py), with the minute check as the fallback."""
import subprocess
import sys

from bots.tradegenome_sentinel.publiclab import wake


class Clock:
    t = 0.0

    def now(self):
        return self.t

    def sleep(self, s):
        self.t += max(s, 0.001)


class FakeRedis:
    """One list; an empty blpop costs its timeout on the clock. `down` = the calls that fail, counted from 1."""

    def __init__(self, clock, notes=0, down=()):
        self.clock, self.notes, self.down, self.calls = clock, notes, down, 0

    def blpop(self, key, timeout):
        assert 1 <= timeout <= wake.SLICE_S  # never 0 (= for ever), always under the connection's own timeout
        self.calls += 1
        if self.calls in self.down:
            raise ConnectionError("gone")
        if not self.notes:
            self.clock.t += timeout
            return None
        self.notes -= 1
        return key, "1"

    def delete(self, key):
        self.notes = 0

    def rpush(self, key, v):
        self.notes += 1

    def ltrim(self, key, a, b):
        assert (a, b) == (-1, -1)
        self.notes = min(self.notes, 1)


def bell(r, clock):
    return wake.Bell(connect=lambda: (r, "k"), now=clock.now, sleep=clock.sleep)


def test_a_note_wakes_at_once_and_old_notes_are_one_wake_up():
    c = Clock()
    r = FakeRedis(c, notes=50)
    b = bell(r, c)
    assert b.wait(60) is True and c.t == 0 and r.notes == 0
    assert b.wait(60) is False and c.t >= 60  # nothing left: the full wait, no spinning


def test_without_a_note_it_is_the_old_minute():
    c = Clock()
    r = FakeRedis(c)
    assert bell(r, c).wait(60) is False
    assert 60 <= c.t < 62 and r.calls == 3


def test_a_connection_dropped_in_the_wait_comes_back_and_still_hears_the_note():
    c = Clock()
    r = FakeRedis(c, notes=1, down=(1,))
    assert bell(r, c).wait(60) is True and c.t == wake.RETRY_S


def test_redis_away_for_good_is_the_old_minute_without_a_tight_loop():
    c, tries = Clock(), []

    def connect():
        tries.append(1)
        raise ConnectionError("refused")
    assert wake.Bell(connect=connect, now=c.now, sleep=c.sleep).wait(60) is False
    assert 60 <= c.t < 61 and len(tries) <= 13
    wake.ring(connect)  # never raises


def test_the_end_of_a_test_rings_so_the_next_one_starts():
    c = Clock()
    r = FakeRedis(c)
    p = subprocess.Popen([sys.executable, "-c", "raise SystemExit(3)"])
    wake.watch(p, lambda: (wake.ring(lambda: (r, "k")), wake.ring(lambda: (r, "k")))).join(10)
    assert r.notes == 1 and p.returncode == 3  # rung after the process ended, never more than one note
