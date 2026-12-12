"""The public site's uptime watch (doc 111 §10.8): one message after 2 failed looks, one "back up" on recovery."""
from datetime import datetime, timedelta, timezone

from bots.tradegenome_sentinel.feedguard import public_site as ps
from bots.tradegenome_sentinel.feedguard.incident import Board

T0 = datetime(2026, 12, 12, 18, 0, tzinfo=timezone.utc)


class IO:
    def __init__(self):
        self.posts, self.edits, self.n = [], [], 0

    def post(self, text, bot):
        self.n += 1
        self.posts.append(text)
        return "sent", self.n

    def edit(self, mid, text, bot):
        self.edits.append(text)


def watch(answers, tmp_path):
    io, seq = IO(), iter(answers)
    w = ps.PublicSiteWatch(Board(io.post, io.edit, path=tmp_path / "b.json"), url="http://example.test/lab", get=lambda url: next(seq))
    return w, io


def test_one_failure_is_not_an_alert_two_are_and_recovery_says_back_up(tmp_path):
    w, io = watch([(None, "timeout"), (200, "ok"), (502, "HTTP 502"), (None, "refused"), (None, "refused"), (200, "ok")], tmp_path)
    states = [w.tick(T0 + i * ps.EVERY) for i in range(6)]
    assert states == ["down", "up", "down", "down", "down", "up"]
    assert len(io.posts) == 1 and "DOWN" in io.posts[0]
    inc = w.board.get(ps.KEY)
    assert (inc is None or inc.state != "open") and any("back up" in t for t in io.edits + io.posts)


def test_it_looks_only_every_five_minutes_and_needs_the_url_from_config(tmp_path):
    w, _ = watch([(200, "ok")], tmp_path)
    assert w.tick(T0) == "up" and w.tick(T0 + timedelta(minutes=1)) is None
    assert ps.PublicSiteWatch(Board(lambda *a: ("sent", 1), lambda *a: None, path=tmp_path / "c.json"), url="").tick(T0) is None
    assert ps.site_url() and ps.site_url().startswith("http")


def test_an_answer_without_the_lab_page_counts_as_down(tmp_path):
    w, io = watch([(200, "answered without the Lab page"), (200, "answered without the Lab page")], tmp_path)
    w.tick(T0), w.tick(T0 + ps.EVERY)
    assert len(io.posts) == 1
