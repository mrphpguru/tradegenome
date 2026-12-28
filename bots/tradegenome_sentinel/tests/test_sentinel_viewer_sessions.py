"""Viewer session overlay (viewer/static/sessions.js, sess-0.1): the 05:30 IST analysis day, Tokyo/London/New York
sessions and kill zones across daylight saving, the London–New York overlap, replay clipping, timeframe-independent
placement and the Asian range's causality. sessions.js runs in Node; every window is checked against Python's zoneinfo
(tzdata pinned in requirements.txt) as an independent reference. Display context only — no fact or observer input."""
from __future__ import annotations

import json
import re
import shutil
import subprocess
from datetime import date, datetime, time, timedelta, timezone
from pathlib import Path
from zoneinfo import ZoneInfo

import pytest
CATALOG_PRELUDE = ('globalThis.SESSION_CATALOG = JSON.parse(require("fs").readFileSync(%r, "utf8"));\n'
                   % str(__import__("pathlib").Path(__file__).resolve().parents[3] / "config" / "sessions.json"))  # doc 75


pytestmark = pytest.mark.skipif(shutil.which("node") is None, reason="node not installed")

STATIC = Path(__file__).resolve().parents[1] / "viewer/static"
SESSIONS_JS = STATIC / "sessions.js"
UTC, IST = timezone.utc, ZoneInfo("Asia/Kolkata")

# The spec's table, restated independently of sessions.js.
SPEC = {
    "asia": ("Asia/Tokyo", "09:00", "18:00", "session"),
    "london": ("Europe/London", "08:00", "17:00", "session"),
    "newyork": ("America/New_York", "08:00", "17:00", "session"),
    "london_kz": ("Europe/London", "07:00", "10:00", "killzone"),
    "ny_kz": ("America/New_York", "07:00", "10:00", "killzone"),
}


def node(body: str):
    script = ('const S = new Function(require("fs").readFileSync(process.argv[1], "utf8") + "; return Sessions;")();\n'
              'const u = (iso) => Date.parse(iso) / 1000;\n' + body)
    out = subprocess.run(["node", "-e", CATALOG_PRELUDE + script, str(SESSIONS_JS)], capture_output=True, text=True, check=True).stdout
    return json.loads(out)


def sec(*a) -> int:
    return int(datetime(*a, tzinfo=UTC).timestamp())


def ist(s: int) -> str:
    return datetime.fromtimestamp(s, UTC).astimezone(IST).strftime("%H:%M")


def windows_on(d: str):
    return {w["id"]: w for w in node(f'''
const d0 = S.analysisDayStart("{d}");
process.stdout.write(JSON.stringify(S.windowsBetween(d0, d0 + 86400).filter((w) => w.start >= d0 && w.start < d0 + 86400)));''')}


def test_the_analysis_day_starts_at_0530_ist_and_equals_the_utc_day():
    out = node('''
const at = ["2026-10-13T23:59:59Z", "2026-10-14T00:00:00Z", "2026-10-14T00:00:01Z"].map((x) => S.analysisDay(u(x)));
let mismatch = 0;
for (let t = u("2026-01-01T00:00:00Z"); t < u("2027-01-01T00:00:00Z"); t += 1800)
  for (const dt of [-1, 0, 1]) if (S.analysisDay(t + dt) !== new Date((t + dt) * 1000).toISOString().slice(0, 10)) mismatch++;
process.stdout.write(JSON.stringify({ at, start: S.analysisDayStart("2026-10-14"), mismatch, cfg: S.ANALYSIS_DAY }));''')
    assert out["at"] == ["2026-10-13", "2026-10-14", "2026-10-14"]  # 05:29:59 / 05:30:00 / 05:30:01 IST
    assert out["start"] == sec(2026, 10, 14)  # 05:30 IST on the 14th = 00:00 UTC
    assert out["cfg"] == {"tz": "Asia/Kolkata", "time": "05:30"}
    # IST has no DST, so the analysis day is exactly the viewer's existing UTC day (/api/day, Replay.dayOf).
    assert out["mismatch"] == 0


def test_every_2026_window_matches_zoneinfo_including_dst_and_weekends():
    got = node('process.stdout.write(JSON.stringify(S.windowsBetween(u("2026-01-01T00:00:00Z"), u("2027-01-01T00:00:00Z"))));')
    expected = set()
    for wid, (tz, start, end, kind) in SPEC.items():
        z = ZoneInfo(tz)
        for i in range(-1, 367):
            d = date(2026, 1, 1) + timedelta(days=i)
            if d.isoweekday() > 5:
                continue
            a = datetime.combine(d, time.fromisoformat(start), z).astimezone(UTC)
            b = datetime.combine(d, time.fromisoformat(end), z).astimezone(UTC)
            if a < datetime(2027, 1, 1, tzinfo=UTC) and b > datetime(2026, 1, 1, tzinfo=UTC):
                expected.add((wid, kind, d.isoformat(), int(a.timestamp()), int(b.timestamp())))
    assert {(w["id"], w["kind"], w["date"], w["start"], w["end"]) for w in got} == expected
    assert len(expected) == 5 * 261  # Mon–Fri only, every weekday of 2026


@pytest.mark.parametrize("day, expect", [
    # winter: GMT and EST
    ("2026-01-14", {"asia": "05:30–14:30", "london": "13:30–22:30", "newyork": "18:30–03:30", "london_kz": "12:30–15:30", "ny_kz": "17:30–20:30"}),
    # US on EDT (from 03-08), UK still GMT (until 03-29): the offsets differ by one hour from usual
    ("2026-03-16", {"asia": "05:30–14:30", "london": "13:30–22:30", "newyork": "17:30–02:30", "london_kz": "12:30–15:30", "ny_kz": "16:30–19:30"}),
    # summer: BST and EDT
    ("2026-07-15", {"asia": "05:30–14:30", "london": "12:30–21:30", "newyork": "17:30–02:30", "london_kz": "11:30–14:30", "ny_kz": "16:30–19:30"}),
    # UK back on GMT (10-25), US still EDT (until 11-01)
    ("2026-10-28", {"asia": "05:30–14:30", "london": "13:30–22:30", "newyork": "17:30–02:30", "london_kz": "12:30–15:30", "ny_kz": "16:30–19:30"}),
    ("2026-11-04", {"asia": "05:30–14:30", "london": "13:30–22:30", "newyork": "18:30–03:30", "london_kz": "12:30–15:30", "ny_kz": "17:30–20:30"}),
])
def test_ist_display_follows_each_zone_s_own_dst(day, expect):
    ws = windows_on(day)
    assert {k: f"{ist(w['start'])}–{ist(w['end'])}" for k, w in ws.items()} == expect


@pytest.mark.parametrize("day, hours, start_utc", [
    ("2026-01-14", 4, (13, 0)), ("2026-03-16", 5, (12, 0)), ("2026-07-15", 4, (12, 0)), ("2026-10-28", 5, (12, 0)),
])
def test_london_new_york_overlap(day, hours, start_utc):
    y, m, d = map(int, day.split("-"))
    out = node(f'''
const d0 = S.analysisDayStart("{day}"), ws = S.windowsBetween(d0, d0 + 86400);
process.stdout.write(JSON.stringify({{ ov: S.overlaps(ws), act: S.activeAt({sec(y, m, d, *start_utc) + 1800}).map((w) => w.id) }}));''')
    assert len(out["ov"]) == 1
    assert out["ov"][0]["start"] == sec(y, m, d, *start_utc) and out["ov"][0]["end"] - out["ov"][0]["start"] == hours * 3600
    assert {"london", "newyork", "ldn_ny"} <= set(out["act"])  # both sessions stay labelled inside the overlap


def test_replay_clipping_depends_only_on_the_clock_and_crosses_ist_midnight():
    out = node('''
const ny = S.windowsBetween(u("2026-10-14T00:00:00Z"), u("2026-10-15T00:00:00Z"), ["newyork"])[0];
const at = (iso) => S.clip(ny, u(iso));
const late = at("2026-10-14T23:00:00Z"), back = at("2026-10-14T13:00:00Z"), fresh = S.clip(ny, u("2026-10-14T13:00:00Z"));
process.stdout.write(JSON.stringify({ ny, before: at("2026-10-14T12:00:00Z"), mid: back, late, fresh,
  day: S.analysisDay(ny.start), endDay: new Date(ny.end * 1000).toISOString().slice(0, 10),
  over: S.windowsBetween(u("2026-10-14T18:00:00Z"), u("2026-10-14T19:00:00Z")).map((w) => w.id) }));''')
    assert out["ny"]["start"] == sec(2026, 10, 14, 12) and out["ny"]["end"] == sec(2026, 10, 14, 21)
    assert out["before"] is None  # a window that has not started is not drawn
    assert out["mid"]["shownEnd"] == sec(2026, 10, 14, 13) and out["mid"]["complete"] is False  # no future end
    assert out["late"]["complete"] is True and out["late"]["shownEnd"] == out["ny"]["end"]
    assert out["mid"] == out["fresh"]  # stepping back after a later clock removes what was not yet known
    assert out["day"] == "2026-10-14"  # NY ends at 02:30 IST on the 15th but belongs to the 14th's analysis day
    assert out["over"] == ["newyork"]  # 23:30–00:30 IST: still New York across IST midnight


def test_boundaries_land_on_the_same_instant_on_every_timeframe():
    out = node('''
const day = u("2026-10-14T00:00:00Z");
const grid = (tf, px) => { const bars = []; for (let t = day; t < day + 86400; t += tf) if (t < day + 75600 || t >= day + 79200 || tf > 3600) bars.push({ t }); return { bars, px }; };
const xs = {};
for (const [name, tf, px] of [["15M", 900, 10], ["1H", 3600, 40], ["4H", 14400, 160]]) {
  const g = grid(tf, px), coord = (i) => (i + 0.5) * px;
  xs[name] = [u("2026-10-14T07:00:00Z"), u("2026-10-14T11:00:00Z"), u("2026-10-14T20:15:00Z")].map((t) => S.timeToX(t, g.bars, tf, coord));
  xs[name + "gap"] = S.timeToX(u("2026-10-14T21:30:00Z"), g.bars, tf, coord);
}
process.stdout.write(JSON.stringify(xs));''')
    assert out["15M"] == out["1H"] == out["4H"] == [280, 440, 810]  # 07:00 / 11:00 / 20:15 UTC, linear in time
    assert out["15Mgap"] == out["1Hgap"] == 840  # inside the 21:00–22:00 UTC daily break: the edge after the last candle


def asia_fixture():
    bars = []
    for i in range(48):  # Mon 2026-10-12 00:00 → 12:00 UTC, 15M
        t = sec(2026, 10, 12) + i * 900
        high = 4100 + (i % 7) + (30 if i == 12 else 0) + (80 if i == 40 else 0)  # 03:00 inside, 10:00 outside the session
        low = 4090 - (i % 5) - (25 if i == 30 else 0)  # 07:30 inside
        bars.append({"t": t, "ct": t + 900, "o": "4095", "h": str(high), "l": str(low), "c": "4096"})
    return bars


def asia(clock_iso: str, bars, filter_future=False):
    data = json.dumps(bars)
    return node(f'''
const bars = {data}, clock = u("{clock_iso}");
const use = {str(filter_future).lower()} ? bars.filter((b) => b.ct <= clock) : bars;
process.stdout.write(JSON.stringify(S.asianRanges(use, u("2026-10-11T00:00:00Z"), clock)));''')


def test_asian_range_forms_then_completes_only_at_the_session_end():
    bars = asia_fixture()
    forming = asia("2026-10-12T04:00:00Z", bars)
    assert len(forming) == 1 and forming[0]["state"] == "forming" and forming[0]["knowableAt"] is None
    assert forming[0]["high"] == "4135" and forming[0]["n"] == 16  # only the 16 candles closed by 04:00
    assert forming[0]["extendUntil"] is None
    almost = asia("2026-10-12T08:59:59Z", bars)[0]
    assert almost["state"] == "forming" and almost["low"] == "4065"
    done = asia("2026-10-12T09:00:00Z", bars)[0]
    assert done["state"] == "complete" and done["knowableAt"] == sec(2026, 10, 12, 9)
    assert (done["high"], done["low"], done["n"]) == ("4135", "4065", 36)  # the 10:00 spike is outside the session
    assert done["highAt"] == sec(2026, 10, 12, 3) and done["lowAt"] == sec(2026, 10, 12, 7, 30)
    later = asia("2026-10-12T11:00:00Z", bars)[0]
    assert later["extendUntil"] == sec(2026, 10, 12, 11)  # extended only up to the clock, toward Tue 00:00 UTC


def test_asian_range_never_uses_later_or_forming_candles():
    bars = asia_fixture() + [{"t": sec(2026, 10, 12, 8, 45), "ct": sec(2026, 10, 12, 9), "h": "9999", "l": "1",
                              "o": "1", "c": "1", "forming": True}]
    for step in range(0, 12 * 4 + 1):
        clock = (datetime(2026, 10, 12, tzinfo=UTC) + timedelta(minutes=15 * step)).strftime("%Y-%m-%dT%H:%M:%SZ")
        assert asia(clock, bars) == asia(clock, bars, filter_future=True), clock
    assert asia("2026-10-12T12:00:00Z", bars)[0]["high"] == "4135"


def test_friday_asian_range_extends_to_monday_s_asian_session():
    out = node('''
const fri = [{ t: u("2026-10-16T00:00:00Z"), ct: u("2026-10-16T00:15:00Z"), h: "10", l: "5" }];
process.stdout.write(JSON.stringify(S.asianRanges(fri, u("2026-10-15T12:00:00Z"), u("2026-10-20T00:00:00Z"))));''')
    fri = [r for r in out if r["date"] == "2026-10-16"][0]
    assert fri["extendUntil"] == sec(2026, 10, 19)  # Mon 09:00 Tokyo; no Saturday/Sunday window


def test_existing_markers_and_feed_status_are_untouched_by_the_overlay():
    app = (STATIC / "app.js").read_text(encoding="utf-8")
    letters = re.search(r'text: TVOK \? TV.EVENT_WORD\[e.kind\] \|\| e.kind : \{ taken: "T", sweep: "S", run: "R", sweep_failed: "F", sweep_unresolved: "U", pooled: "P", '
                        r'expired: "X", gap: "G",\s+touch: "Z", ce: "CE", fill: "FL", invalid: "I", mitigated: "M" \}', app)
    assert letters, "the Z/T/S/R/F/U marker letters changed"
    assert app.count("setMarkers(") == 1  # only the fact markers; the overlay draws on its own canvases
    block = app[app.index("// ---- Session / kill-zone"):app.index("function initSessions")]
    assert "feedState" not in block and "showStatus" not in block  # session status never reads the feed
    assert "feed" not in SESSIONS_JS.read_text(encoding="utf-8").lower()


def test_named_windows_match_python_resolve_and_ranges_are_causal():
    """Owner 18 Dec 2026 ("this session must be available in the Sentinel chart too"): the chart's named windows
    (Globex / pre-Tokyo range, initial balances, NY cash, CME / NSE / MCX day) are the same instances as Python's
    session_catalog.resolve on winter and summer days, and a range is only known once its window has ended."""
    from bots.tradegenome_sentinel import session_catalog as sc
    cases = [(w["id"], d, tz) for w in sc.named()["windows"]
             for d in ("2026-01-13", "2026-03-10", "2026-07-14", "2026-11-02", "2026-01-16", "2026-01-18")
             for tz in ("America/New_York", "Asia/Kolkata", "Europe/London")]
    got = node("console.log(JSON.stringify(%s.map(([i, d, z]) => S.namedResolve(i, d, z))));" % json.dumps(cases))
    for (wid, d, tz), js in zip(cases, got):
        py = sc.resolve(wid, date.fromisoformat(d), tz)
        assert (None if py is None else [py[0] // 1000, py[1] // 1000]) == js, (wid, d, tz)
    # Tue 13 Jan 2026: Globex 23:00–00:00 UTC; one 15M bar each quarter, highs 100 + i
    t0 = int(datetime(2026, 1, 13, 23, tzinfo=UTC).timestamp())
    bars = [{"t": t0 + i * 900, "ct": t0 + (i + 1) * 900, "h": 100 + i, "l": 90 - i} for i in range(4)]
    r = node("console.log(JSON.stringify([S.namedRanges('pre_tokyo', %s, %d, %d), S.namedRanges('pre_tokyo', %s, %d, %d)]));"
             % (json.dumps(bars), t0 - 3600, t0 + 1800, json.dumps(bars), t0 - 3600, t0 + 7200))
    forming, done = r[0][-1], r[1][-1]
    assert forming["state"] == "forming" and (forming["high"], forming["low"]) == (101, 89) and forming["short"] == "Globex"
    assert done["state"] == "complete" and (done["high"], done["low"]) == (103, 87) and done["extendUntil"] == t0 + 7200


def test_the_first_minutes_of_any_session_match_python():
    """Owner 28 Dec 2026 ("only the first 3 hours of London", globally like session management): any named session may be
    cut to its first N minutes, never past its end; the chart's sessions.js gives the same instants as Python."""
    from bots.tradegenome_sentinel import session_catalog as sc
    cases = [(wid, d, "America/New_York", m) for wid in ("london", "asia", "ny_cash", "pre_tokyo", "tokyo_ib")
             for d in ("2026-01-13", "2026-07-14") for m in (30, 180, 2000)]
    got = node("console.log(JSON.stringify(%s.map(([i, d, z, m]) => S.namedResolve(i, d, z, m))));" % json.dumps(cases))
    for (wid, d, tz, m), js in zip(cases, got):
        py = sc.resolve(wid, date.fromisoformat(d), tz, m)
        assert (None if py is None else [py[0] // 1000, py[1] // 1000]) == js, (wid, d, m)
    full = sc.resolve("london", date(2026, 1, 13), "America/New_York")
    first3 = sc.resolve("london", date(2026, 1, 13), "America/New_York", 180)
    assert first3[0] == full[0] and first3[1] == full[0] + 180 * 60_000
    assert sc.resolve("london", date(2026, 1, 13), "America/New_York", 2000) == full  # never past its end
