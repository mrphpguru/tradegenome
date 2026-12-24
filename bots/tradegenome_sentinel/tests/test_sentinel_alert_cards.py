"""The card rule for every strategy with steps (86_ALERT_CARDS.md, owner 19 Nov 2026): one Telegram card per setup,
edited at each step with the step as a reply under it; silent before ready, ringing from ready on; pop-ups only when
it rings, one per setup (tag); an ended-before-ready card deleted after its day; replies found by message id."""
from datetime import UTC, datetime

from bots.tradegenome_sentinel.alerts import cards


class FakeNotify:
    def __init__(self):
        self.posts, self.edits, self.deleted, self.pushes, self.next = [], [], [], [], 500

    def telegram_post(self, text, buttons=None, reply_to=None, silent=False):
        self.next += 1
        self.posts.append({"id": self.next, "text": text, "reply_to": reply_to, "silent": silent, "buttons": buttons})
        return "sent", self.next

    def telegram_edit(self, mid, text, buttons=None):
        self.edits.append({"id": mid, "text": text})
        return "edited"

    def telegram_delete(self, mid):
        self.deleted.append(mid)
        return "deleted"

    def push(self, title, text, url, tag=None):
        self.pushes.append(tag)
        return "sent 1/1"


def ms(h, mi, day=19):
    return int(datetime(2026, 11, day, h, mi, tzinfo=UTC).timestamp() * 1000)


def step(n, root, sid, name, at, ready=False, end=None, after=False, send=True, now=None):
    spec = {"id": sid, "head": "⚪ NOT A SETUP · GOLD · EMA5 near miss · SELL from 17:03", "step": name, "ready": ready, "end": end, "after": after}
    row = {"id": f"r-{name}", "at_ms": at, "url": "http://127.0.0.1:8766/"}
    return cards.post("xau", root, spec, row, "TradeGenome · GOLD", f"{name} text\nline two", None, send, ("push", "telegram"), n,
                      now_ms=now or at)


def test_one_card_edited_at_each_step_with_a_reply_under_it(tmp_path):
    n = FakeNotify()
    sid = "ema5_near|short|1"
    a = step(n, tmp_path, sid, "Step 1 of 3 · small gap", ms(11, 33))
    assert a["ring"] is False and n.posts[0]["silent"] and n.posts[0]["reply_to"] is None and not n.pushes
    b = step(n, tmp_path, sid, "Step 2 of 3 · return candle", ms(11, 39))
    assert b["ring"] is False and n.posts[1]["reply_to"] == n.posts[0]["id"] and n.posts[1]["silent"]
    assert n.posts[1]["text"] == "↪ Step 2 of 3 · return candle · Step 2 of 3 · return candle text"  # one line when silent
    card = n.edits[-1]["text"]
    assert card.splitlines()[:3] == ["⚪ NOT A SETUP · GOLD · EMA5 near miss · SELL from 17:03", "✓ 17:03  Step 1 of 3 · small gap",
                                     "● 17:09  Step 2 of 3 · return candle"]
    c = step(n, tmp_path, sid, "Step 3 of 3 · near miss", ms(11, 42), ready=True)
    assert c["ring"] and not n.posts[2]["silent"] and n.posts[2]["text"].startswith("↪ Step 3 of 3 · near miss\nStep 3")  # full text when it rings
    d = step(n, tmp_path, sid, "Result", ms(12, 10), after=True, end="done")
    assert d["ring"] and n.pushes == [sid, sid]  # pop-ups only when it rings, one per setup (the same tag replaces it)
    saved = cards.load("xau", tmp_path)[sid]
    assert saved["state"] == "done" and saved["ready"] and len(saved["steps"]) == 4 and len(saved["replies"]) == 3
    assert cards.find_by_message("xau", tmp_path, n.posts[2]["id"])["id"] == sid and cards.find_by_message("xau", tmp_path, n.posts[0]["id"])


def test_a_setup_that_starts_ready_rings_on_its_first_card(tmp_path):
    n = FakeNotify()
    step(n, tmp_path, "ngfvg|k", "Setup · place the limit", ms(13, 0), ready=True, after=True)
    assert len(n.posts) == 1 and not n.posts[0]["silent"] and n.pushes == ["ngfvg|k"]


def test_late_steps_go_on_the_card_only(tmp_path):
    n = FakeNotify()
    out = step(n, tmp_path, "x|1", "Forming", ms(10, 0), send=False)
    assert not n.posts and "telegram" not in out and cards.load("xau", tmp_path)["x|1"]["steps"][0]["step"] == "Forming"


def test_ended_before_ready_is_silent_and_deleted_after_its_day(tmp_path):
    n = FakeNotify()
    step(n, tmp_path, "y|1", "Step 1 of 3 · small gap", ms(10, 0))
    step(n, tmp_path, "y|1", "Ended · no return candle", ms(10, 6), end="ended")
    assert n.posts[-1]["silent"] and cards.load("xau", tmp_path)["y|1"]["state"] == "ended"
    assert cards.sweep("xau", tmp_path, n, now_ms=ms(17, 0)) == [] and not n.deleted  # same IST day: kept
    assert cards.sweep("xau", tmp_path, n, now_ms=ms(19, 0)) == ["deleted y|1"]  # 00:30 IST the next day
    assert sorted(n.deleted) == sorted([n.posts[0]["id"], n.posts[1]["id"]])
    assert cards.sweep("xau", tmp_path, n, now_ms=ms(20, 0)) == []  # once


def test_a_ready_card_that_ends_is_kept(tmp_path):
    n = FakeNotify()
    step(n, tmp_path, "z|1", "Setup ready", ms(10, 0), ready=True)
    step(n, tmp_path, "z|1", "Result", ms(11, 0), after=True, end="done")
    assert cards.sweep("xau", tmp_path, n, now_ms=ms(10, 0, day=20)) == [] and not n.deleted


def test_a_stale_card_before_ready_ends_by_itself(tmp_path):
    n = FakeNotify()
    step(n, tmp_path, "s|1", "Forming", ms(8, 0))
    assert cards.sweep("xau", tmp_path, n, now_ms=ms(8, 0) + cards.STALE_MS + 60_000) == ["expired s|1"]
    c = cards.load("xau", tmp_path)["s|1"]
    assert c["state"] == "ended" and "✕" in n.edits[-1]["text"] and "no further step" in n.edits[-1]["text"]


def test_render_marks_and_keeps_under_telegrams_limit():
    c = {"head": "H", "steps": [{"ms": ms(1, 0), "step": "a"}, {"ms": ms(1, 3), "step": "b"}], "state": "ended", "text": "x" * 5000}
    out = cards.render(c)
    assert out.startswith("H\n✓ 06:30  a\n✕ 06:33  b\n────────\n") and len(out) == 4000


def test_the_alerts_page_shows_one_row_per_setup_with_its_steps(tmp_path):
    from bots.tradegenome_sentinel.alerts import board
    n = FakeNotify()
    step(n, tmp_path, "ema5_near|short|1", "Step 1 of 3 · small gap", ms(11, 33))
    step(n, tmp_path, "ema5_near|short|1", "Step 2 of 3 · return candle", ms(11, 39))
    rows = [{"id": "r-Step 1 of 3 · small gap", "market": "xau", "at_ms": ms(11, 33), "card": "ema5_near|short|1", "text": "gap\nx", "event": "near_gap"},
            {"id": "r-Step 2 of 3 · return candle", "market": "xau", "at_ms": ms(11, 39), "card": "ema5_near|short|1", "text": "forming\ny",
             "event": "near_forming", "decision": None, "notes": []},
            {"id": "p", "market": "xau", "at_ms": ms(11, 40), "text": "price alert"}]
    out = board.group_cards(rows, tmp_path)
    assert len(out) == 2
    card = next(r for r in out if r.get("steps"))
    assert card["id"] == "r-Step 2 of 3 · return candle" and card["card_head"].startswith("⚪ NOT A SETUP · GOLD")
    assert [s["step"] for s in card["steps"]] == ["Step 1 of 3 · small gap", "Step 2 of 3 · return candle"]
    assert [s["line"] for s in card["steps"]] == ["gap", "forming"]


def test_every_message_of_a_strategy_card_opens_its_story():
    from bots.tradegenome_sentinel.alerts import __main__ as loop
    u = loop.story_url("ema5|short|1795134240000", "http://127.0.0.1:8766/?mode=live&view=trading&show=2026-11-20T00:42:00Z&tf=1M")
    assert u == "http://127.0.0.1:8766/?mode=live&story=ema5%7Cshort%7C1795134240000"
    assert loop.story_url("price|x", "http://h/?show=1") == "http://h/?show=1"  # not a strategy: its moment, as before
    assert loop.story_url("ema5|short|1", None) is None


def test_a_story_note_is_saved_on_the_cards_trade_and_read_back(tmp_path):
    """89_TRADE_STORY.md: a note from the Story view goes in the decisions record on the card's trade (the step that
    asked Left / Took), as a Telegram reply does; a near miss (no Left / Took) takes notes on its card too."""
    from bots.tradegenome_sentinel.alerts import store
    from bots.tradegenome_sentinel.decisions import core as dec
    m, aroot, droot = store.MARKETS["xau"], tmp_path / "alerts", tmp_path / "dec"
    store.record(m, {"id": "f1", "kind": "ema5", "event": "heads_up", "card": "ema5|short|9", "ema5_key": "short|9", "at_utc": "2026-11-20T00:00:00+00:00"}, aroot)
    store.record(m, {"id": "f2", "kind": "ema5", "event": "ready", "card": "ema5|short|9", "ema5_key": "short|9", "at_utc": "2026-11-20T00:03:00+00:00"}, aroot)
    store.record(m, {"id": "f3", "kind": "ema5", "event": "result", "card": "ema5|short|9", "ema5_key": "short|9", "at_utc": "2026-11-20T00:40:00+00:00"}, aroot)
    row = dec.story_row("xau", "ema5|short|9", aroot)
    assert row["id"] == "f2"  # the ready step: where Left / Took was asked
    dec.record("xau", row, "note", "stalled at the Asia low", source="story", root=droot)
    assert [n["text"] for n in dec.notes_of("xau", row, droot)] == ["stalled at the Asia low"]
    store.record(m, {"id": "n1", "kind": "ema5_near", "event": "near_ready", "card": "ema5_near|short|5", "at_utc": "2026-11-20T01:00:00+00:00"}, aroot)
    near = dec.story_row("xau", "ema5_near|short|5", aroot)
    assert near["id"] == "n1" and dec.trade_of(near) == ("ema5_near", "ema5_near|short|5")
    assert dec.story_row("xau", "ema5|long|1", aroot) is None


def test_story_link_lands_on_the_message_step():
    """Owner 1 Dec 2026: a Telegram step's "Show on chart" opens its story on that step (step_at = the step's candle)."""
    from bots.tradegenome_sentinel.alerts import cards
    u = cards.story_url("ngfvg|1796091300000", "http://127.0.0.1:8774/?mode=live&view=trading&show=x", 1796095200000)
    assert u == "http://127.0.0.1:8774/?mode=live&story=ngfvg%7C1796091300000&step_at=1796095200000"
    assert cards.story_url("ngfvg|1", "http://h/?a=1") == "http://h/?mode=live&story=ngfvg%7C1"  # no step: the story as before


def test_a_builder_rules_paper_card_links_its_story_page_in_the_builder():
    """Owner 24 Dec 2026: one rule, one story everywhere, made by sentinel@builder (never a chart viewer). Only the link
    changes: the card's text is untouched."""
    from bots.tradegenome_sentinel import appmap
    u = cards.story_url("irpaper|v41|1795134240000", "http://127.0.0.1:8766/?mode=live&show=x", 1795134300000)
    assert u == appmap.local_url(appmap.port_of("journal"), "admin/system/strategy-builder/story/41/1795134240000")
    assert cards.has_story("irpaper|v41|1") and not cards.has_story("price|x")
    assert cards.rule_story_url("irpaper|bad|1") is None and cards.story_url("irpaper|bad|1", "http://h/?a=1") == "http://h/?a=1"
    assert cards.story_url("irpaper|v41|1", None) is None  # MCX rules have no chart moment: no button, as before
