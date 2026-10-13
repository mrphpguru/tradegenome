"""Trading day (05:30 IST), sessions and ICT Kill Zones: display only, defined in each city's own time so daylight
saving moves the IST times; the choice of session hours is a chart setting outside every rule version and hash."""
import json
from datetime import datetime, timedelta

import pytest

from bots.xau_screenshot import sessions as S
from bots.xau_screenshot.config import CHART_TZ
from bots.xau_screenshot.rulebook.store import RulebookStore


def ist(m, d, h, mi=0):
    return datetime(2026, m, d, h, mi, tzinfo=CHART_TZ)


def labels(windows, day):
    start = S.trading_day_start(day)
    return [o.label() for o in S.occurrences(windows, start, start + timedelta(days=1))]


def test_trading_day_starts_at_0530_ist():
    assert S.trading_day_start(ist(10, 13, 12)) == ist(10, 13, 5, 30)
    assert S.trading_day_start(ist(10, 13, 5, 29)) == ist(10, 12, 5, 30)
    assert S.trading_day(ist(10, 13, 3)) == ist(10, 12, 0).date()
    assert S.trading_day(ist(10, 13, 5, 30)) == ist(10, 13, 0).date()


@pytest.mark.parametrize("day, london, new_york, kz", [
    ((10, 13), "London (12:30–21:30 IST)", "New York (17:30–02:30 IST)",
     ["Asian Kill Zone (05:30–07:30 IST)", "London Open Kill Zone (11:30–14:30 IST)",
      "New York Open Kill Zone (16:30–19:30 IST)", "London Close Kill Zone (19:30–21:30 IST)"]),
    ((10, 28), "London (13:30–22:30 IST)", "New York (17:30–02:30 IST)", None),  # only London changed (25 Oct)
    ((11, 3), "London (13:30–22:30 IST)", "New York (18:30–03:30 IST)",
     ["Asian Kill Zone (06:30–08:30 IST)", "London Open Kill Zone (12:30–15:30 IST)",
      "New York Open Kill Zone (17:30–20:30 IST)", "London Close Kill Zone (20:30–22:30 IST)"]),
])
def test_forex_sessions_and_kill_zones_follow_each_citys_daylight_saving(day, london, new_york, kz):
    noon = ist(*day, 12)
    found = labels(S.SESSION_PRESETS["forex"][1], noon)
    assert "Asia (Tokyo) (05:30–14:30 IST)" in found and london in found and new_york in found
    if kz:
        assert labels(S.KILL_ZONES, noon) == kz


def test_ict_session_ranges():
    assert labels(S.SESSION_PRESETS["ict"][1], ist(10, 13, 12))[:3] == [
        "Asia (Tokyo) (05:30–09:30 IST)", "London (11:30–14:30 IST)", "New York (16:30–19:30 IST)"]


def test_describe_names_session_kill_zone_and_trading_day(isolated_rulebook):
    assert S.describe(ist(10, 13, 7, 15)) == ("Session: Asia (Tokyo) · Asian Kill Zone (05:30–07:30 IST) · "
                                              "trading day 13 Oct")
    assert S.describe(ist(10, 13, 18)) == ("Session: London + New York · New York Open Kill Zone (16:30–19:30 IST) · "
                                           "trading day 13 Oct")
    assert S.describe(ist(10, 13, 3)) == "Session: between sessions · trading day 12 Oct"


def test_display_settings_live_beside_the_rulebook_and_never_touch_a_version(isolated_rulebook):
    store = RulebookStore()
    before = store.active().version.hash
    assert S.load_display() == S.DisplaySettings()
    S.save_display(S.DisplaySettings("ict", True, False))
    assert json.loads((isolated_rulebook / "display.json").read_text(encoding="utf-8"))["session_hours"] == "ict"
    assert S.load_display() == S.DisplaySettings("ict", True, False)
    assert store.active().version.hash == before
    (isolated_rulebook / "display.json").write_text("{broken", encoding="utf-8")
    assert S.load_display() == S.DisplaySettings()
    with pytest.raises(ValueError):
        S.save_display(S.DisplaySettings("nope"))


@pytest.fixture
def root():
    tk = pytest.importorskip("tkinter")
    try:
        r = tk.Tk()
    except tk.TclError:
        pytest.skip("no display")
    r.withdraw()
    yield r
    r.update()
    r.destroy()


def test_trading_rules_window_selects_session_hours_and_redraws(root, isolated_rulebook):
    from bots.xau_screenshot.coach.rules_view import TradingRulesWindow

    redraws = []
    win = TradingRulesWindow(root, RulebookStore(isolated_rulebook), on_display=lambda: redraws.append(1),
                             clock=lambda: ist(10, 13, 12))
    assert "Chart display" in [win.tabs.tab(t, "text") for t in win.tabs.tabs()]
    assert "London                     12:30–21:30 IST" in win.display_table.get("1.0", "end")
    win.session_hours.set("ICT session ranges")
    win.show_kill_zones.set(False)
    assert win.apply_display() == S.DisplaySettings("ict", True, False) and redraws == [1]
    table = win.display_table.get("1.0", "end")
    assert "London                     11:30–14:30 IST" in table and "Kill Zones (hidden on the chart)" in table
    assert S.load_display(isolated_rulebook) == S.DisplaySettings("ict", True, False)
    win.top.destroy()
