"""Trading Rules window: view, edit, validate, reset, save, activate, compare, import/export; the coach's
header button names the active version."""
from __future__ import annotations

import json
from datetime import datetime, timedelta
from decimal import Decimal as D

import pytest

from bots.xau_screenshot.config import CHART_TZ
from bots.xau_screenshot.rulebook import BUILTIN_ID, V1, RulebookStore
from bots.xau_screenshot.rulebook.model import SECTIONS


class Clock:
    def __init__(self):
        self.t = datetime(2026, 10, 11, 10, 0, tzinfo=CHART_TZ)

    def __call__(self):
        self.t += timedelta(minutes=1)
        return self.t


@pytest.fixture
def root():
    tk = pytest.importorskip("tkinter")
    try:
        r = tk.Tk()
    except tk.TclError:
        pytest.skip("no display")
    r.withdraw()
    yield r
    r.destroy()


@pytest.fixture
def store(tmp_path):
    return RulebookStore(tmp_path / "bot-rules", clock=Clock())


def window(root, store, **kw):
    from bots.xau_screenshot.coach.rules_view import TradingRulesWindow

    w = TradingRulesWindow(root, store, **kw)
    root.update()
    return w


def edit(w, key, text):
    w.vars[key].set(text)
    w.edited()


def tab_titles(w):
    return [w.tabs.tab(t, "text") for t in w.tabs.tabs()]


def test_shows_the_active_version_tabs_formulas_and_the_stage_note(root, store):
    w = window(root, store)
    assert w.active_label.cget("text") == f"Active: v1.0 (built-in) · {V1.hash}"
    assert tab_titles(w) == [t for _, t in SECTIONS] + ["Chart display", "Compare with Active", "Version History"]
    stops = w.formula_labels["stops"].cget("text")
    assert "BUY initial stop = E1 − 10.00" in stops and "stop 4187.76" in stops and "stop 4207.76" in stops
    assert "BUY stop = reference − 5.00" in stops and "BUY stop = reference + 5.00" in stops
    assert w.vars["min_room"].get() == "10.00" and w.vars["tp2_mode"].get() == "Close All"
    assert str(w.widgets["ema_length"].cget("state")) == "disabled"  # locked signal logic
    assert not w.dirty and w.dirty_label.cget("text") == ""
    assert "No differences" in w.compare_text.get("1.0", "end")
    w.close()


def test_unsaved_edits_never_change_the_active_version_and_reset_discards_them(root, store):
    w = window(root, store)
    edit(w, "initial_stop", "12.00")
    assert w.dirty and "Unsaved" in w.dirty_label.cget("text")
    assert "E1 − 12.00" in w.formula_labels["stops"].cget("text")
    text = w.compare_text.get("1.0", "end")
    assert "Initial stop distance from E1: 10.00 → 12.00" in text and "unsaved edits" in text
    assert w.activate() is None and "cannot be activated" in w.status.cget("text")
    assert store.active().version.id == BUILTIN_ID and not store.root.exists()
    w.reset()
    assert not w.dirty and w.vars["initial_stop"].get() == "10.00"
    assert not store.root.exists()  # reset touches nothing on disk
    w.close()


def test_invalid_edits_are_shown_and_cannot_be_saved(root, store):
    w = window(root, store)
    edit(w, "m2_points", "4.00")
    assert "Milestones must increase" in w.status.cget("text")
    assert w.check() is False and w.save() is None
    edit(w, "m2_points", "ten")
    assert "is not a number" in w.status.cget("text") and w.save() is None
    assert not store.root.exists()
    w.close()


def test_save_creates_an_inactive_version_then_activate_makes_it_the_only_active_one(root, store):
    changes = []
    w = window(root, store, on_change=lambda: changes.append(1))
    edit(w, "min_room", "12.00")
    w.note.set("more room")
    v = w.save()
    assert v.id == "v1.1" and v.note == "more room" and v.parent == BUILTIN_ID
    assert store.active().version.id == BUILTIN_ID and "NOT active" in w.status.cget("text")
    assert w.base.id == "v1.1" and not w.dirty
    assert "Rule 5 · minimum room: 10.00 → 12.00" in w.compare_text.get("1.0", "end")
    assert w.activate().id == "v1.1"
    assert store.active().version.id == "v1.1" and w.active_label.cget("text").startswith("Active: v1.1")
    assert [w.table.set(i, "active") for i in w.table.get_children()] == ["", "●"]
    assert "No differences" in w.compare_text.get("1.0", "end")
    assert changes == [1, 1]
    w.choose(0)  # view v1.0 again; activation stays with v1.1
    assert w.base.id == BUILTIN_ID and store.active().version.id == "v1.1"
    w.close()


def test_switching_versions_with_unsaved_edits_is_refused(root, store):
    store.save(V1.with_values(min_room=D("12.00")), "a", BUILTIN_ID)
    w = window(root, store)
    edit(w, "min_room", "11.00")
    w.choose(1)
    assert w.base.id == BUILTIN_ID and w.vars["min_room"].get() == "11.00"
    assert "Unsaved edits" in w.status.cget("text")
    w.close()


def test_export_and_import_through_the_window(root, store, tmp_path):
    out = tmp_path / "x.json"
    w = window(root, store, ask_save=lambda **kw: str(out), ask_open=lambda **kw: str(tmp_path / "in.json"))
    assert w.export() == out and json.loads(out.read_text(encoding="utf-8"))["id"] == BUILTIN_ID
    doc = json.loads(out.read_text(encoding="utf-8"))
    doc["rules"]["m3_points"] = "20.00"
    doc.pop("hash")
    (tmp_path / "in.json").write_text(json.dumps(doc), encoding="utf-8")
    v = w.import_()
    assert v.id == "v1.1" and v.rules.m3_points == D("20.00") and store.active().version.id == BUILTIN_ID
    doc["rules"]["m3_points"] = "8.00"
    (tmp_path / "in.json").write_text(json.dumps(doc), encoding="utf-8")
    assert w.import_() is None and "Import rejected" in w.status.cget("text")
    assert [x.id for x in store.versions()] == [BUILTIN_ID, "v1.1"]
    w.close()


def test_an_unusable_active_pointer_is_reported_not_hidden(root, store):
    store.root.mkdir(parents=True)
    (store.root / "active.json").write_text('{"active": "v1.7", "hash": "x"}', encoding="utf-8")
    w = window(root, store)
    assert "could not be used" in w.warning.cget("text") and w.warning.winfo_manager()
    assert w.active_label.cget("text").startswith("Active: v1.0")
    w.close()


def test_coach_header_button_names_the_active_version_and_opens_the_window(root, store):
    from bots.xau_screenshot.coach.desktop import CoachWindow, DesktopBridge

    c = CoachWindow(root, DesktopBridge())
    c.rules_store = store
    assert c.refresh_rules_badge() == "Rules v1.0"
    w = c.open_rules()
    assert c.open_rules() is w
    edit(w, "min_room", "12.00")
    w.save()
    w.activate()
    assert c.rules_button.cget("text") == "Rules v1.1"
    (store.root / "active.json").write_text("{broken", encoding="utf-8")
    assert c.refresh_rules_badge() == "Rules v1.0 ⚠"
    w.close()


def test_header_badge_follows_an_activation_made_outside_this_window(root, store):
    """Another process (the CLI, another coach window) activates a version: the badge updates without a restart."""
    import time

    from bots.xau_screenshot.coach.desktop import CoachWindow, DesktopBridge

    c = CoachWindow(root, DesktopBridge())
    c.rules_store = store
    c.rules_poll_ms = 30
    c._poll_rules()
    assert c.rules_button.cget("text") == "Rules v1.0"
    outside = RulebookStore(store.root)  # a separate store object on the same folder = another process
    outside.activate(outside.save(V1.with_values(min_room=D("12.00")), "outside", BUILTIN_ID).id)
    end = time.monotonic() + 3
    while c.rules_button.cget("text") != "Rules v1.1" and time.monotonic() < end:
        root.update()
        time.sleep(0.01)
    assert c.rules_button.cget("text") == "Rules v1.1"
    calls = []
    c.refresh_rules_badge = lambda: calls.append(1) or "x"
    for _ in range(3):
        c._poll_rules()
    assert calls == []  # unchanged files: nothing re-read
    outside.activate(BUILTIN_ID)
    c._poll_rules()
    assert calls == [1]
