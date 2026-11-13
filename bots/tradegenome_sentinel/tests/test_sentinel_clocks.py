"""Clocks and the session board (viewer/static/sessions.js, doc 73 §4): zone clocks follow daylight saving, the board
gives each session open / closed with its countdown, the ribbon line picks kill zone > overlap > open session > next,
and the CME daily close is 17:00 New York (the 1D boundary of data/daily.py)."""
from __future__ import annotations

import json
import shutil
import subprocess
from datetime import datetime, timezone
from pathlib import Path

import pytest
CATALOG_PRELUDE = ('globalThis.SESSION_CATALOG = JSON.parse(require("fs").readFileSync(%r, "utf8"));\n'
                   % str(__import__("pathlib").Path(__file__).resolve().parents[3] / "config" / "sessions.json"))  # doc 75


pytestmark = pytest.mark.skipif(shutil.which("node") is None, reason="node not installed")
JS = Path(__file__).resolve().parents[1] / "viewer/static/sessions.js"
UTC = timezone.utc


def node(body: str):
    script = 'const S = new Function(require("fs").readFileSync(process.argv[1], "utf8") + "; return Sessions;")();\n' + body
    return json.loads(subprocess.run(["node", "-e", CATALOG_PRELUDE + script, str(JS)], capture_output=True, text=True, check=True).stdout)


def ts(*a) -> int:
    return int(datetime(*a, tzinfo=UTC).timestamp())


def test_zone_clocks_follow_daylight_saving():
    summer, winter = ts(2026, 7, 14, 15, 37), ts(2026, 11, 12, 15, 37)
    got = node(f"process.stdout.write(JSON.stringify([{summer}, {winter}].map((t) => S.ZONES.map((z) => S.hhmm(t, z.tz)))));")
    assert got == [["21:07", "11:37", "16:37", "15:37"], ["21:07", "10:37", "15:37", "15:37"]]


def test_board_countdowns_and_ribbon_priority():
    t = ts(2026, 11, 12, 15, 37)  # Thu: NY 10:37 EST, London 15:37 GMT -> NY open, London open, overlap on, NY KZ ended
    b, h = node(f"process.stdout.write(JSON.stringify([S.board({t}), S.headline({t})]));")
    by = {w["id"]: w for w in b}
    assert by["newyork"]["on"] and by["newyork"]["left"] == ts(2026, 11, 12, 22) - t  # 17:00 EST = 22:00 UTC
    assert by["london"]["on"] and by["ldn_ny"]["on"] and not by["ny_kz"]["on"] and not by["asia"]["on"]
    assert by["asia"]["start"] == ts(2026, 11, 13, 0)  # 09:00 Tokyo Friday
    assert h == {"on": True, "id": "ldn_ny", "text": "LDN/NY overlap · 1h 23m left"}
    kz = node(f"process.stdout.write(JSON.stringify(S.headline({ts(2026, 11, 12, 13, 0)})));")
    assert kz["id"] == "ny_kz" and kz["text"].startswith("NY KZ · ")
    sat = node(f"process.stdout.write(JSON.stringify(S.headline({ts(2026, 11, 14, 12, 0)})));")
    assert not sat["on"] and sat["text"].startswith("Asia opens in ")


def test_cme_close_is_17_new_york_and_reopen_18():
    thu, fri = ts(2026, 11, 12, 15, 37), ts(2026, 11, 13, 23, 0)
    got = node(f"process.stdout.write(JSON.stringify([S.cme({thu}), S.cme({fri})]));")
    assert got[0] == {"close": ts(2026, 11, 12, 22), "reopen": ts(2026, 11, 12, 23)}
    assert got[1] == {"close": ts(2026, 11, 16, 22), "reopen": ts(2026, 11, 15, 23)}  # Friday night: Sunday 18:00 reopens
