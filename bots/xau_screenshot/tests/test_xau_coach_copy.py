"""Desktop coach: copy the window's text (Copy button / Ctrl+C / right-click). Read-only; layout unchanged."""
import pytest

from bots.xau_screenshot.coach.desktop import CoachWindow, DesktopBridge, build_view, live_note
from bots.xau_screenshot.coach.questions import rule_question
from bots.xau_screenshot.rules import evaluate

from test_xau_coach_auto import at
from test_xau_coach_desktop import ctx_at

# Recorded fixtures were BUY/SELL under the retired 1.00 room; see conftest.signal_rules.
pytestmark = pytest.mark.usefixtures("signal_rules")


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


def test_copy_waiting_panel(root):
    win = CoachWindow(root, DesktopBridge())
    text = win.copy_text()
    assert text.splitlines()[:3] == ["🧠 SENIOR EMA COACH", "XAU-USDT | 15M", "WAITING FOR NEXT CANDLE"]
    assert "No decision yet. Let the candle close." in text


def test_copy_active_panel_has_every_section_in_order(root):
    win = CoachWindow(root, DesktopBridge())
    ctx = ctx_at(at(18, 0, 20))
    win.handle("candle", build_view(ctx, rule_question(ctx)))
    root.update_idletasks()
    text = win.copy_text()
    # Phase 8 B1 reading order: decision band, LIVE NOW, completed analysis, tabs, action bar, map, battle
    order = ["Completed candle closed 2026-10-08 18:00 (17:45–18:00)   ·   next close 18:15", "\nBUY\n",
             "MARKET STATE: TRANSITION (bullish break)", "\nWATCH THIS\nRule 2 — live price 4136.23",
             "LIVE NOW · at analysis 18:00:20", "WHAT I'M SEEING", "✓ Control: BUYERS",
             "✓ LIVE  Price vs EMA: ABOVE  (4136.23 vs 4132.56)", "✓ Close vs EMA", "✓ Structure", "✓ Room", "✓ SL",
             "– EMA phase / Context: EMA continuation / BREAKOUT ACCEPTANCE", "CANDLE · Buyers controlled", "\nSENIOR\n",
             "ENTRY LOCATION · continuation at 17:45", "Live values in this card are from the analysis at 18:00:20",
             "EMA JOURNEY — bullish, since 16:45", "Notes:\nNo live check for this candle yet.",
             "QUESTION", "Which rule would invalidate this BUY first? (1-6)", "MARKET MAP",
             "Room YES: 1.52 points from close 4136.23 to resistance 4137.75 (needs 1.00)", "CURRENT BATTLE",
             "CLOSED ABOVE SWING HIGH", "close 4136.23: 1.60 pts above the swing high"]
    positions = [text.index(part) for part in order]
    assert positions == sorted(positions)


def test_copy_to_clipboard_and_status(root):
    win = CoachWindow(root, DesktopBridge())
    ctx = ctx_at(at(18, 0, 20))
    win.handle("candle", build_view(ctx, rule_question(ctx)))
    copied = win.copy_to_clipboard()
    assert root.clipboard_get() == copied
    assert win.status.cget("text") == "Copied the coach text to the clipboard."
    win.copy_button.invoke()
    assert "Status: Copied the coach text to the clipboard." in root.clipboard_get()


def test_copy_includes_live_updates(root):
    win = CoachWindow(root, DesktopBridge())
    before, after = ctx_at(at(18, 0, 20)), ctx_at(at(18, 2, 17), live=4129.82)
    win.handle("candle", build_view(before, rule_question(before)))
    win.handle("live", live_note(before, after, at(18, 2, 17)))
    text = win.copy_text()
    assert "\nBUY\n" in text and "WAIT   (was BUY)" not in text  # the completed decision is not overwritten
    assert "Now: WAIT — Rule 2 failing (live). Completed-candle decision above: BUY (unchanged)." in text
    assert "⚠ Senior:  The completed candle hasn't changed." in text
    assert "LIVE 4129.82 is back inside the range" in text


def test_ctrl_c_in_reason_box_keeps_normal_copy(root):
    win = CoachWindow(root, DesktopBridge())
    ctx = ctx_at(at(18, 0, 20))
    win.handle("candle", build_view(ctx, rule_question(ctx)))
    root.clipboard_clear()
    root.clipboard_append("selected words")

    class Event:
        widget = win.reason

    win._ctrl_c(Event())
    assert root.clipboard_get() == "selected words"

    class Elsewhere:
        widget = win.header

    win._ctrl_c(Elsewhere())
    assert root.clipboard_get().startswith("🧠 SENIOR EMA COACH · XAU-USDT | 15M")


def test_copy_is_read_only_and_layout_unchanged(root):
    win = CoachWindow(root, DesktopBridge())
    ctx = ctx_at(at(18, 0, 20))
    engine = evaluate(ctx.diagnostics.snapshot.facts, min_room=ctx.rules.rules.min_room, expected_candle=ctx.diagnostics.snapshot.expected_candle)
    win.handle("candle", build_view(ctx, rule_question(ctx)))
    root.update_idletasks()
    height = root.winfo_reqheight()
    header, decision = win.header.cget("text"), win.decision.cget("text")
    win.copy_to_clipboard()
    root.update_idletasks()
    assert root.winfo_reqheight() == height <= 900
    assert (win.header.cget("text"), win.decision.cget("text")) == (header, decision)
    assert ctx.evaluation == engine
    assert win.copy_button.master.cget("bg") == "#1f2a36"  # lives in the title bar, not in the 900 px body
