"""Phase 7 — Personal Learning Profile (approved 2026-10-10): deterministic counts from the learning log only."""
import hashlib
import json

import pytest

from bots.xau_screenshot.coach import cli
from bots.xau_screenshot.coach.coach import FORBIDDEN_PHRASES
from bots.xau_screenshot.coach.desktop import CoachWindow, DesktopBridge, build_view
from bots.xau_screenshot.coach.profile import HALF, MIN_ATTEMPTS, MIN_GROUP, build_profile, profile_lines
from bots.xau_screenshot.coach.profile_view import BANNER, ProfileWindow
from bots.xau_screenshot.coach.questions import rule_question
from bots.xau_screenshot.config import REPO_ROOT

from test_xau_coach_auto import at
from test_xau_coach_desktop import ctx_at

WAIT_Q = "Which rule is blocking a signal right now? (1-6)"
BUY_Q = "Which rule would invalidate this BUY first? (1-6)"


def rec(i, rule, accepted, score=None, state="TRANSITION", question=WAIT_Q, text="", decision="none", bias=(),
        context=True):
    score = (100 if rule in accepted else 0) if score is None else score
    row = {"timestamp": f"2026-10-10T{i // 60:02d}:{i % 60:02d}:00+05:30", "scenario": f"live@20261010_{i:04d}",
           "answers": {"rule": rule, "text": text}, "score": score, "mistakes": [] if score else ["Rule question"],
           "candle": f"2026-10-10T00:{i % 60:02d}:00+05:30", "decision": "WAIT", "question": question,
           "bias": list(bias)}
    if context:
        row |= {"context": {"accepted_rules": sorted(accepted), "market_state": state}, "user_decision": decision,
                "decision_reasoning": "", "decision_bias": []}
    return row


def write(tmp_path, rows, extra_lines=()):
    path = tmp_path / "attempts.jsonl"
    path.write_text("\n".join([json.dumps(r) for r in rows] + list(extra_lines)) + "\n", encoding="utf-8")
    return path


def test_not_enough_data_below_the_minimum(tmp_path):
    rows = [rec(i, 5, {5}) for i in range(MIN_ATTEMPTS - 1)]
    p = build_profile(write(tmp_path, rows))
    lines = profile_lines(p)
    assert not p.enough
    assert f"Not enough data yet (n={MIN_ATTEMPTS - 1} graded attempts, need {MIN_ATTEMPTS})." in lines
    assert not any(line.startswith("Overall") for line in lines)
    assert build_profile(write(tmp_path, rows + [rec(99, 5, {5})])).enough


def test_counts_are_exact_with_denominators(tmp_path):
    rows = ([rec(i, 5, {5}, state="TRANSITION") for i in range(8)]  # 8 right on Rule 5
            + [rec(10 + i, 2, {1}, state="TRENDING BULLISH") for i in range(3)]  # 3 wrong: said 2, answer 1
            + [rec(20 + i, 1, {1}, state="TRENDING BULLISH") for i in range(4)]  # 4 right on Rule 1
            + [rec(30 + i, 4, {4, 5}, question=BUY_Q) for i in range(5)]  # 5 right, accepted {4,5}
            + [rec(40, 3, {6}, context=False, score=0)])  # older record: no context
    p = build_profile(write(tmp_path, rows))
    assert (p.overall.k, p.overall.n) == (17, 21) and p.without_context == 1
    rules = {n: (r.k, r.n) for n, r in p.by_rule}
    assert rules == {1: (4, 7), 4: (5, 5), 5: (13, 13)}
    assert {s: (r.k, r.n) for s, r in p.by_state} == {"TRANSITION": (13, 13), "TRENDING BULLISH": (4, 7)}
    assert p.wrong == [("answered Rule 2 when the answer was Rule 1", 3)]
    lines = profile_lines(p)
    assert "Overall rule-question accuracy: 81% (17/21)" in lines
    assert "  Rule 1 (Market control): 57% (4/7)" in lines and "  Rule 5 (100-pip room): 100% (13/13)" in lines
    assert "  Highest accuracy: Rule 5 (100-pip room) 100% (13/13)" in lines
    assert "  Lowest accuracy: Rule 1 (Market control) 57% (4/7)" in lines
    assert "  answered Rule 2 when the answer was Rule 1 — 3×" in lines
    kinds = dict(p.by_question)
    assert (kinds["BUY/SELL candles — which rule would invalidate the signal first"].n,
            kinds["WAIT candles — which rule is blocking a signal"].n) == (5, 16)


def test_small_groups_say_not_enough_instead_of_a_percentage(tmp_path):
    rows = [rec(i, 5, {5}) for i in range(MIN_ATTEMPTS)] + [rec(50, 6, {6}), rec(51, 6, {6})]
    lines = profile_lines(build_profile(write(tmp_path, rows)))
    assert f"  Rule 6 (Structural SL): 2/2 — not enough data yet (n=2, need {MIN_GROUP})" in lines
    assert not any("Highest accuracy" in line for line in lines)  # needs two groups with enough data


def test_earlier_vs_recent_needs_two_halves(tmp_path):
    rows = [rec(i, 2, {1}) for i in range(HALF)] + [rec(HALF + i, 1, {1}) for i in range(HALF)]
    p = build_profile(write(tmp_path, rows))
    assert (p.earlier.k, p.earlier.n, p.recent.k, p.recent.n) == (0, HALF, HALF, HALF)
    assert f"Earlier vs recent: first {HALF} graded answers 0% (0/{HALF}) · last {HALF} 100% ({HALF}/{HALF})" in \
        profile_lines(p)


def test_ungraded_malformed_contest_decisions_and_reasoning(tmp_path):
    rows = [rec(i, 5, {5}, text="room under 100", bias=("will",) if i == 0 else ()) for i in range(MIN_ATTEMPTS)]
    rows.append(rec(60, None, {5}, score=None, decision="skip_location") | {"score": None})
    rows.append(rec(61, 5, {5}, decision="enter"))
    rows.append({"timestamp": "2026-10-10T23:00:00+05:30", "scenario": "candles_x@20261008_1745", "score": 70,
                 "mistakes": ["Structure", "Phase"], "answers": {}})
    p = build_profile(write(tmp_path, rows, ["not json", "[1, 2]"]))
    assert p.malformed == 2 and p.ungraded_only == 1 and len(p.graded) == MIN_ATTEMPTS + 1
    assert dict(p.decisions) == {"skip_location": 1, "enter": 1}
    assert p.with_reasoning == MIN_ATTEMPTS and p.bias["will"] == 1
    contest = dict(p.contest)
    assert (contest["Structure"].k, contest["Structure"].n, contest["Control"].k) == (0, 1, 1)
    lines = profile_lines(p)
    assert "Ungraded decisions on BUY/SELL candles: 2 — Enter 1 · Skip — location 1" in lines
    assert 'Prediction-style phrases found in reasoning: "will" 1×' in lines
    assert lines[0].endswith("2 unreadable lines skipped")


def test_every_log_shape_is_read(tmp_path):
    v2 = {"timestamp": "2026-10-09T12:25:00+05:30", "scenario": "live@20261009_1210", "answers": {"rule": 2, "text": ""},
          "score": 100, "mistakes": [], "candle": "2026-10-09T12:10:00+05:30", "decision": "WAIT",
          "question": WAIT_Q, "bias": []}
    p6a = rec(1, 5, {5})
    b1 = rec(2, 4, {4}) | {"decision_time": None}
    p = build_profile(write(tmp_path, [v2, p6a, b1]))
    assert (p.overall.k, p.overall.n, p.without_context) == (3, 3, 1)


def test_profile_reads_only_and_uses_no_judgment_words(tmp_path):
    rows = [rec(i, 5 if i % 3 else 2, {5}, state="TRENDING BULLISH" if i % 2 else "TRANSITION") for i in range(30)]
    path = write(tmp_path, rows)
    before = path.read_bytes()
    text = " ".join(profile_lines(build_profile(path))).lower()
    assert path.read_bytes() == before
    for word in FORBIDDEN_PHRASES + ("strong", "weak", "good", "bad", "should", "must", "talent", "skill",
                                     "improv", "better", "worse", "because", "probab", "predict "):
        assert word not in text, word


def test_real_log_profile_is_consistent():
    path = REPO_ROOT / "storage" / "bot-coach" / "attempts.jsonl"
    if not path.exists():
        pytest.skip("no learning log on this machine")
    before = hashlib.sha256(path.read_bytes()).hexdigest()
    p = build_profile(path)
    assert p.overall.n == len(p.graded) and p.overall.k == sum(1 for r in p.graded if r["score"] == 100)
    assert hashlib.sha256(path.read_bytes()).hexdigest() == before


def test_cli_profile(tmp_path):
    path = write(tmp_path, [rec(i, 5, {5}) for i in range(MIN_ATTEMPTS)])
    out = []
    assert cli.main(["profile", "--log", str(path)], say=out.append) == 0
    assert out[0] == "\n".join(profile_lines(build_profile(path)))


# --- window ---------------------------------------------------------------------------------------------------------------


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


def test_window_shows_the_profile_and_the_gate(root, tmp_path):
    path = write(tmp_path, [rec(i, 5, {5}) for i in range(MIN_ATTEMPTS - 3)])
    win = ProfileWindow(root, path)
    assert win.gate.cget("text") == f"{MIN_ATTEMPTS - 3} graded attempts — minimum {MIN_ATTEMPTS} not reached (3 to go)"
    assert win.text.get("1.0", "end-1c").strip() == "\n".join(profile_lines(build_profile(path))).strip()
    assert win.text.cget("state") == "disabled" and "does not grade you" in BANNER
    path.write_text("\n".join(json.dumps(rec(i, 5, {5})) for i in range(MIN_ATTEMPTS)) + "\n", encoding="utf-8")
    win.load()
    assert win.gate.cget("text").endswith("reached") and "Overall rule-question accuracy" in win.text.get("1.0", "end")


def test_profile_button_opens_it_and_changes_nothing_live(root, tmp_path):
    path = write(tmp_path, [rec(i, 5, {5}) for i in range(MIN_ATTEMPTS)])
    before = path.read_bytes()
    coach = CoachWindow(root, DesktopBridge())
    coach.profile_log_path = path
    ctx = ctx_at(at(18, 0, 20))
    coach.handle("candle", build_view(ctx, rule_question(ctx)))
    coach.handle("await_answer", None)
    root.update_idletasks()
    state = (coach.decision.cget("text"), coach.question.cget("text"), [b.cget("state") for b in coach.rule_buttons],
             root.winfo_reqheight())
    assert coach.profile_button.cget("text") == "Profile"
    win = coach.open_profile()
    assert coach.open_profile() is win and win.profile.enough
    root.update_idletasks()
    assert (coach.decision.cget("text"), coach.question.cget("text"), [b.cget("state") for b in coach.rule_buttons],
            root.winfo_reqheight()) == state
    assert state[-1] <= 900 and path.read_bytes() == before and coach.bridge._answers.empty()
