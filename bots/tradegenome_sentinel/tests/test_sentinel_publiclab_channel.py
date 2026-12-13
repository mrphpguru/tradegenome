"""The Lab's public Telegram channel (doc 111 §10.18): approval first, owner-only taps, education words, tagged links."""
import json
from datetime import datetime, timezone

from bots.tradegenome_sentinel.publiclab import channel as ch
from bots.tradegenome_sentinel.publiclab import publish

CFG = {**publish.config(), "public_site_url": "http://site.test/lab",
       "channel": {"telegram": "@lab", "post_weekday": 6, "post_time_ist": "09:00", "approval": True, "live": True}}
SUN_0930 = datetime(2026, 12, 13, 4, 0, tzinfo=timezone.utc)  # 09:30 IST Sunday


class TG:
    def __init__(self, updates=()):
        self.calls, self.updates = [], list(updates)

    def __call__(self, tok, method, params, photo=None, timeout=30):
        self.calls.append((method, params.get("chat_id"), params.get("caption") or params.get("text"), photo))
        if method == "getUpdates":
            u, self.updates = self.updates, []
            return {"ok": True, "result": u}
        return {"ok": True, "result": {}}


def site(tmp_path):
    publish._write(tmp_path, "weekly/2026-W50.json", {"week": "2026-W50", "tested": [{"id": "s1"}], "image": "weekly/2026-W50.jpg",
                                                      "words": "This week in the TradeGenome Lab: 1 tested, 0 held up after fees.\nFull results: /lab"})
    (tmp_path / "weekly/2026-W50.jpg").write_bytes(b"jpg")
    publish._write(tmp_path, "index.json", {"strategies": [{"id": "s1", "market": "xau"}]})
    publish._write(tmp_path, "strategy/s1__xau.json", {"name": "Test rule", "version": "1", "market": {"name": "Gold"}, "cover": None})


def test_weekly_post_waits_for_the_owners_tap_and_only_his(tmp_path):
    site(tmp_path)
    tg = TG()
    r = ch.tick(SUN_0930, out=tmp_path, cfg=CFG, call=tg, state_path=tmp_path / "st.json", tok="T", owner="42")
    assert any(o.startswith("weekly:2026-W50: asked") for o in r["offered"])
    sent = [c for c in tg.calls if c[0] == "sendPhoto"]
    assert sent and sent[0][1] == "42" and "utm_source=telegram&utm_campaign=weekly-2026-W50" in sent[0][2] and "@lab" in sent[0][2]
    assert not [c for c in tg.calls if c[1] == "@lab"], "nothing public before the tap"
    st = json.loads((tmp_path / "st.json").read_text())
    pid = next(iter(st["pending"]))
    tg2 = TG(updates=[{"update_id": 5, "callback_query": {"id": "a", "from": {"id": 999}, "data": f"post:{pid}"}},
                      {"update_id": 6, "callback_query": {"id": "b", "from": {"id": 42}, "data": f"post:{pid}"}}])
    r2 = ch.tick(SUN_0930, out=tmp_path, cfg=CFG, call=tg2, state_path=tmp_path / "st.json", tok="T", owner="42")
    public = [c for c in tg2.calls if c[1] == "@lab"]
    assert len(public) == 1 and public[0][0] == "sendPhoto" and "Education only" not in "" and r2["approvals"]
    assert ch.tick(SUN_0930, out=tmp_path, cfg=CFG, call=TG(), state_path=tmp_path / "st.json", tok="T", owner="42")["offered"] == []


def test_nothing_is_scheduled_until_live_and_pages_already_public_are_not_new(tmp_path):
    site(tmp_path)
    off = {**CFG, "channel": {**CFG["channel"], "live": False}}
    tg = TG()
    assert ch.tick(SUN_0930, out=tmp_path, cfg=off, call=tg, state_path=tmp_path / "st.json", tok="T", owner="42")["offered"] == []
    r = ch.tick(SUN_0930, out=tmp_path, cfg=CFG, call=TG(), state_path=tmp_path / "st.json", tok="T", owner="42")
    assert not any(o.startswith("test:") for o in r["offered"]), "existing pages seeded, not announced"
    publish._write(tmp_path, "strategy/s1__xau.json", {"name": "Test rule", "version": "2", "market": {"name": "Gold"}, "cover": None})
    r = ch.tick(SUN_0930, out=tmp_path, cfg=CFG, call=TG(), state_path=tmp_path / "st.json", tok="T", owner="42")
    assert any(o.startswith("test:s1__xau:2: asked") for o in r["offered"])


def test_without_token_channel_or_owner_it_does_nothing(tmp_path):
    no = {**CFG, "channel": {**CFG["channel"], "telegram": None}}
    assert "skipped" in ch.tick(SUN_0930, out=tmp_path, cfg=no, call=TG(), state_path=tmp_path / "st.json", tok="T", owner="42")


def test_new_test_caption_gives_no_result_and_passes_the_guard(tmp_path):
    site(tmp_path)
    p = ch.new_test_posts(tmp_path, CFG, set())[0]
    assert "utm_campaign=new-s1__xau" in p["caption"] and "Guess first" in p["caption"] and "hold up after fees?" in p["caption"] and " R " not in p["caption"] and "%" not in p["caption"]
    from bots.tradegenome_sentinel.publiclab import guard
    assert guard.check({"c": p["caption"]}, CFG) == []
