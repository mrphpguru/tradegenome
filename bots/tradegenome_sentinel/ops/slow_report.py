"""What a failed test night means, and one message about it (owner 30 Dec 2026: "teach bot to handle these").

Called by ops/linux/run_slow_tests.sh after the nightly slow tests, with the same temporary checkout. For each test that
failed and is not already known:
  1. run again on the same commit: passes now = a passing disturbance, logged; a message only on the 3rd such night in a row;
  2. the last commit where it passed is run again today: fails there too = no code change broke it (stored data, the clock or
     the machine did), and that is what the message says;
  3. else the commits between are halved until the one that broke it is found.
The message starts with the live charts: their own self-check (/api/live/status, every market with a chart), and says
whether the breaking commit is live. A known failure is not told in full again: each later night brings a short reminder with
its age until it passes (owner 30 Dec 2026: "we might miss it prob remain"), then one message that it is fixed. It never changes code: a wrong automatic fix could hide a real
chart error. State: storage/bot-sentinel/logs/slow_tests_state.json (`open` = what still fails, since when, which commit).
"""
from __future__ import annotations

import argparse
import json
import os
import re
import subprocess
import time
import urllib.request
from datetime import UTC, datetime, timedelta, timezone
from pathlib import Path

IST = timezone(timedelta(hours=5, minutes=30))
TESTS = "bots/tradegenome_sentinel/tests/"
BUDGET_S = 3600          # searching for the cause stops after this (04:45 → 05:45 IST, before the market day)
FLAKY_NIGHTS = 3
RUN = "(the test run itself)"


def failed_ids(out: str) -> list[str]:
    """The test ids (or files that could not be loaded) of pytest's short summary, in order, each once."""
    ids = [m.group(1).split(" - ")[0].strip() for m in re.finditer(r"^(?:FAILED|ERROR) (.+)$", out, re.M)]
    return list(dict.fromkeys(ids))


def last_good_in_log(log: str) -> str | None:
    """The commit of the newest night without a failure (slow_tests.log), for the first night of this report."""
    good = re.findall(r"rc=0 main@([0-9a-f]+)", log)
    return good[-1] if good else None


# ---- running tests at a commit ---------------------------------------------------------------------------------------

class Runner:
    def __init__(self, tree: Path, python: str, deadline: float) -> None:
        self.tree, self.python, self.deadline = tree, python, deadline
        self.seen: dict[str, set[str]] = {}

    def git(self, *args: str) -> str:
        r = subprocess.run(["git", "-C", str(self.tree), *args], capture_output=True, text=True, check=True)
        return r.stdout.strip()

    def pytest(self, ids: list[str]) -> tuple[int, str]:
        left = self.deadline - time.monotonic()
        if left <= 0:
            raise TimeoutError
        try:
            r = subprocess.run(["nice", "-n", "15", self.python, "-m", "pytest", "-q", "-p", "no:cacheprovider", "--slow", *ids],
                               cwd=self.tree, capture_output=True, text=True, timeout=left,
                               env={**os.environ, "PYTHONDONTWRITEBYTECODE": "1"})  # two commits checked out in one second: never old bytecode
        except subprocess.TimeoutExpired:
            raise TimeoutError from None
        return r.returncode, r.stdout + "\n" + r.stderr

    def fails(self, sha: str, ids: list[str], again: bool = False) -> set[str]:
        """Which of `ids` fail at `sha`. A test that does not exist there yet counts as not failing."""
        if sha in self.seen and not again:
            return self.seen[sha]
        self.git("checkout", "-q", "--force", "--detach", sha)
        ask, bad = list(ids), set()
        while ask:
            rc, out = self.pytest(ask)
            missing = [i for i in ask if re.search(r"not found: \S*" + re.escape(i) + r"(\s|$)", out)] if rc == 4 else []
            if missing:
                ask = [i for i in ask if i not in missing]
                continue
            got = failed_ids(out)
            if rc not in (0, 1, 5) and not got:
                raise RuntimeError(f"pytest stopped with code {rc} at {sha[:8]}")
            bad = {i for i in ask if i in got or i.split("::")[0] in got}
            break
        self.seen[sha] = bad
        return bad


def find_cause(run: Runner, good: str | None, bad: str, ids: list[str]) -> dict[str, dict]:
    """test id → {kind: commit | not_code | flaky | unknown, sha?}."""
    out: dict[str, dict] = {}
    try:
        now = run.fails(bad, ids, again=True)
        out = {i: {"kind": "flaky"} for i in ids if i not in now}
        left = [i for i in ids if i in now]
        if not left:
            return out
        if not good:
            return out | {i: {"kind": "unknown"} for i in left}
        before = run.fails(good, left)
        out |= {i: {"kind": "not_code"} for i in left if i in before}
        left = [i for i in left if i not in before]
        commits = run.git("rev-list", "--first-parent", "--reverse", f"{good}..{bad}").split()
        for i in left:
            lo, hi = -1, len(commits) - 1    # passes at lo (-1 = good), fails at hi (= bad)
            while hi - lo > 1:
                mid = (lo + hi) // 2
                if i in run.fails(commits[mid], left):
                    hi = mid
                else:
                    lo = mid
            out[i] = {"kind": "commit", "sha": commits[hi]} if commits else {"kind": "not_code"}
    except (TimeoutError, RuntimeError, subprocess.CalledProcessError):
        out |= {i: {"kind": "unknown"} for i in ids if i not in out}
    return out


# ---- the live charts' own check ---------------------------------------------------------------------------------------

def _checks(o, path: str = "") -> list[str]:
    """Every self-check in a status that says it is not ok ("ok": false beside "at", or a switched-off fast path)."""
    bad = []
    if isinstance(o, dict):
        if o.get("ok") is False and "at" in o:
            bad.append(path or "check")
        if o.get("healthy") is False:
            bad.append(str(o.get("disabled_reason") or path))
        for k, v in o.items():
            bad += _checks(v, k if k != "check" else path)
    return bad


def charts(markets: list[tuple[str, int]], get) -> dict:
    """{ok: [...], bad: {label: reason}, unread: [...]}: what each live chart says about itself."""
    out: dict = {"ok": [], "bad": {}, "unread": []}
    for label, port in markets:
        try:
            mtf = get(port).get("mtf")
            if not isinstance(mtf, dict) or "resumable" not in mtf:
                raise ValueError("no self-check in the status")
            bad = _checks(mtf)
        except Exception:  # noqa: BLE001 - a chart that cannot be asked is said, never guessed
            out["unread"].append(label)
            continue
        if bad:
            out["bad"][label] = ", ".join(dict.fromkeys(bad))[:160]
        else:
            out["ok"].append(label)
    return out


def chart_line(c: dict) -> str:
    if c["bad"]:
        return ("🔴 Check the live charts: " + "; ".join(f"{k} found a difference in its own check ({v})" for k, v in c["bad"].items())
                + ". The chart recalculates everything in full by itself when this happens.")
    if c["unread"]:
        return f"🟡 Live charts: {len(c['ok'])} fine, could not read {', '.join(c['unread'])}."
    return f"🟢 Live charts are fine: all {len(c['ok'])} pass their own check."


# ---- the message --------------------------------------------------------------------------------------------------------

def _names(ids: list[str]) -> list[str]:
    return ["• " + i.replace(TESTS, "").split("::")[-1].replace("_", " ") for i in ids[:6]] + ([f"• and {len(ids) - 6} more"] if len(ids) > 6 else [])


def message(new: dict[str, dict], fixed: list[str], still: int, c: dict, chart_news: bool, about) -> str | None:
    """`about(sha)` → (short sha, subject, is it live: True / False / None)."""
    if not new and not fixed and not chart_news:
        return None
    lines = [chart_line(c)]
    if new:
        lines += ["", f"❌ Nightly tests: {len(new)} new failure{'s' if len(new) > 1 else ''}"]
        groups: dict[tuple, list[str]] = {}
        for i, x in new.items():
            groups.setdefault((x["kind"], x.get("sha")), []).append(i)
        for (kind, sha), ids in groups.items():
            lines += _names(ids)
            if kind == "commit":
                short, subject, live = about(sha)
                where = {True: "It is live.", False: "It is not live yet.", None: "Could not tell if it is live."}[live]
                lines.append(f"Broken by {short}: {subject[:140]}\n{where}")
            elif kind == "not_code":
                lines.append("No code change broke it: the last good version fails today too. Stored data, the date or the machine changed.")
            elif kind == "flaky":
                lines.append(f"Fails at night and passes on a second try, {FLAKY_NIGHTS} nights in a row.")
            else:
                lines.append("The change that broke it was not found.")
    if fixed:
        lines += ["", f"✅ Nightly tests: {len(fixed)} fixed", *_names(fixed)]
    if still:
        lines += ["", f"{still} older failure{'s' if still > 1 else ''} still open (told before)."]
    if new:
        lines += ["", "To fix it: tell Claude. A short reminder comes every day until it is fixed."]
    return "\n".join(lines)


def reminder(open_: dict[str, dict], c: dict, now: datetime) -> str:
    """The short daily line while something still fails: how many, for how long, which commit."""
    days = max((now - datetime.fromisoformat(x["since"])).days if x.get("since") else 0 for x in open_.values())
    by = sorted({x["sha"][:8] for x in open_.values() if x.get("sha")})
    n = len(open_)
    lines = [f"⏰ Still not fixed: {n} nightly test{'s' if n > 1 else ''}, {'since last night' if days < 1 else f'day {days + 1}'}"
             + (f" (broken by {', '.join(by)})" if by else ""), *_names(list(open_)), chart_line(c), "To fix it: tell Claude."]
    return "\n".join(lines)


# ---- one night ----------------------------------------------------------------------------------------------------------

def night(state: dict, rc: int, out: str, sha: str, good_in_log: str | None, cause, c: dict, about, now: datetime) -> tuple[dict, str | None]:
    """The new state and the message (None = nothing new and nothing open). `cause(good, bad, ids)` = find_cause."""
    open_ = {k: dict(v) for k, v in (state.get("open") or {}).items()}
    flaky = dict(state.get("flaky") or {})
    ids = failed_ids(out)
    if rc and not ids:
        ids = [RUN]
    whole = rc in (0, 1)              # else the run was cut short: a test not named may simply not have run
    fresh = [i for i in ids if i not in open_]
    search = [i for i in fresh if i != RUN]
    found = cause(state.get("last_sha") or good_in_log, sha, search) if search else {}
    if RUN in fresh:
        found[RUN] = {"kind": "unknown"}
    new = {}
    for i, x in found.items():
        if x["kind"] == "flaky":
            flaky[i] = flaky.get(i, 0) + 1
            if flaky[i] != FLAKY_NIGHTS:
                continue
        new[i] = x
    if whole:
        flaky = {i: n for i, n in flaky.items() if i in ids}
    fixed = [i for i in open_ if i not in ids] if whole else []
    for i in fixed:
        del open_[i]
    still = len(open_)
    open_ |= {i: {**x, "since": now.isoformat(timespec="seconds"), "seen_at": sha} for i, x in new.items() if x["kind"] != "flaky"}
    chart_news = bool(c["bad"]) and not state.get("charts_bad")
    text = message(new, fixed, still, c, chart_news and bool(open_), about)
    if text is None and open_:
        text = reminder(open_, c, now)
    return {"last_sha": sha if whole else state.get("last_sha") or good_in_log, "open": open_, "flaky": flaky,
            "charts_bad": bool(c["bad"]) and bool(open_), "at": now.isoformat(timespec="seconds")}, text


def main() -> int:
    ap = argparse.ArgumentParser()
    for a in ("--live", "--tree", "--out", "--python"):
        ap.add_argument(a, required=True)
    ap.add_argument("--rc", type=int, required=True)
    ap.add_argument("--dry", action="store_true", help="print the message, send nothing, keep no state")
    a = ap.parse_args()
    from bots.tradegenome_sentinel import markets
    from bots.tradegenome_sentinel.alerts import notify
    live, logs = Path(a.live), Path(a.live) / "storage" / "bot-sentinel" / "logs"
    path = logs / "slow_tests_state.json"
    try:
        state = json.loads(path.read_text(encoding="utf-8"))
    except (OSError, ValueError):
        state = {}
    run = Runner(Path(a.tree), a.python, time.monotonic() + BUDGET_S)
    sha = run.git("rev-parse", "HEAD")

    def get(port: int) -> dict:
        with urllib.request.urlopen(f"http://127.0.0.1:{port}/api/live/status", timeout=30) as r:
            return json.loads(r.read().decode("utf-8"))

    def about(s: str) -> tuple[str, str, bool | None]:
        head = subprocess.run(["git", "-C", str(live), "rev-parse", "HEAD"], capture_output=True, text=True).stdout.strip()
        rc = subprocess.run(["git", "-C", a.tree, "merge-base", "--is-ancestor", s, head], capture_output=True).returncode if head else 2
        return s[:8], run.git("log", "-1", "--format=%s", s), {0: True, 1: False}.get(rc)

    log = (logs / "slow_tests.log").read_text(encoding="utf-8") if (logs / "slow_tests.log").exists() else ""
    c = charts([(m.label, m.port) for m in markets.viewers()], get)
    new_state, text = night(state, a.rc, Path(a.out).read_text(encoding="utf-8", errors="replace"), sha, last_good_in_log(log),
                            lambda good, bad, ids: find_cause(run, good, bad, ids), c, about, datetime.now(UTC))
    if a.dry:
        print(text or "(nothing to say)")
        return 0
    if text:
        got = notify.telegram(text, bot="ops")
        if not (got.startswith("sent") or "; sent" in got):   # ops bot, or the trade bot carrying it
            print(f"telegram: {got}; the state is kept as it was, so the next night says it")
            return 1
    path.write_text(json.dumps(new_state, indent=1), encoding="utf-8")
    print(datetime.now(IST).strftime("%F %H:%M IST"), "said:" if text else "nothing new", (text or "").replace("\n", " | "))
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
