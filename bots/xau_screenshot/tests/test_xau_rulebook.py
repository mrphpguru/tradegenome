"""Canonical rulebook: model, validation, immutable versions, activation, history, import/export, compare."""
from __future__ import annotations

import json
from datetime import datetime, timedelta
from decimal import Decimal as D
from pathlib import Path

import pytest

from bots.xau_screenshot.config import CHART_TZ
from bots.xau_screenshot.rulebook import BUILTIN_ID, V1, RuleError, RulebookStore, compare, validate
from bots.xau_screenshot.rulebook.formulas import formulas
from bots.xau_screenshot.rulebook.model import FIELD, FIELDS, LOCKED, SECTIONS, field_names, from_dict, parse_value


class Clock:
    def __init__(self):
        self.t = datetime(2026, 10, 11, 10, 0, tzinfo=CHART_TZ)

    def __call__(self):
        self.t += timedelta(minutes=1)
        return self.t


@pytest.fixture
def store(tmp_path):
    return RulebookStore(tmp_path / "bot-rules", clock=Clock())


def files(root: Path) -> dict[str, bytes]:
    return {str(p.relative_to(root)): p.read_bytes() for p in sorted(root.rglob("*")) if p.is_file()} \
        if root.exists() else {}


# --- v1.0 ------------------------------------------------------------------------------------------------------------
def test_v1_is_valid_and_matches_the_approved_rulebook():
    assert validate(V1) == []
    assert (V1.min_room, V1.initial_stop, V1.e2_offset, V1.e3_offset) == (D("10.00"), D("10.00"), D("3.00"), D("6.00"))
    assert (V1.e1_qty, V1.e2_qty, V1.e3_qty, V1.max_qty) == (D("0.30"), D("0.30"), D("0.30"), D("0.90"))
    assert (V1.m1_points, V1.m2_points, V1.m3_points) == (D("5.00"), D("10.00"), D("15.00"))
    assert (V1.m1_book_pct, V1.m2_book_pct, V1.m1_stop, V1.m2_stop) == (D(30), D(30), D("-5.00"), D("5.00"))
    assert (V1.tp2_mode, V1.stop_policy, V1.lot_step, V1.replay_days) == ("close_all", "fixed", D("0.01"), 14)
    assert V1.stops_never_loosen is True and V1.usdt_inr == D(102)


def test_every_field_is_described_once_and_in_a_known_section():
    assert field_names() == set(FIELD) and len(FIELDS) == len(FIELD)
    assert {f.section for f in FIELDS} <= {k for k, _ in SECTIONS}
    assert not any("pip" in (f.key + f.label + f.unit).lower() for f in FIELDS)


def test_formulas_show_the_regression_examples_and_d1_d4():
    f = formulas(V1)
    stops = "\n".join(f["stops"])
    assert "BUY initial stop = E1 − 10.00; SELL initial stop = E1 + 10.00" in stops
    assert "BUY E1 4197.76 → stop 4187.76; SELL E1 4197.76 → stop 4207.76" in stops
    assert "BUY stop = reference − 5.00; SELL stop = reference + 5.00" in stops
    assert "book another 30%; BUY stop = reference + 5.00; SELL stop = reference − 5.00" in stops
    assert ("D1 · Stops never loosen for Fixed, Structural, Wider and Manual initial-stop policies. At each stop "
            "movement, choose the more protective valid stop and log both candidate levels and the selected level."
            ) in stops
    assert FIELD["stops_never_loosen"].help.startswith("Stops never loosen for Fixed, Structural, Wider and Manual")
    assert "Manual is a per-trade stop choice, not a default policy." in FIELD["stops_never_loosen"].help
    assert "manual" not in FIELD["stop_policy"].choices
    assert "books 0.09, stop 4192.76" in stops and "books 0.09, stop 4202.76" in stops and "0.12 remain" in stops
    assert "≥ 10.00 price points" in f["signal"][0]
    assert any("EMA cross / retest / continuation" in x for x in f["display"])
    assert any("unverified convention" in x for x in f["units"])
    assert "BUY E1 4197.76 → E2 4194.76, E3 4191.76" in "\n".join(f["entries"])


# --- validation -------------------------------------------------------------------------------------------------------
@pytest.mark.parametrize("changes, fragment", [
    ({"initial_stop": D("-10.00")}, "Initial stop distance from E1: must be greater than 0"),
    ({"e1_qty": D("0")}, "E1 quantity: must be greater than 0"),
    ({"e2_qty": D("0.305")}, "multiple of the lot step"),
    ({"e3_offset": D("2.00")}, "must be greater than E2 distance"),
    ({"e3_offset": D("10.00")}, "must be inside the initial stop"),
    ({"m2_points": D("4.00")}, "Milestones must increase"),
    ({"m1_book_pct": D("60"), "m2_book_pct": D("40")}, "must leave a remaining quantity"),
    ({"m1_stop": D("5.00")}, "is not protective"),
    ({"m1_stop": D("-10.00")}, "looser than the initial stop"),
    ({"m2_stop": D("-6.00")}, "looser than Stop after milestone 1"),
    ({"m2_stop": D("10.00")}, "must be below the milestone 2 level"),
    ({"replay_days": 15}, "between 1 and 14 days"),
    ({"min_room": D("-1")}, "cannot be negative"),
    ({"initial_stop": D("10.005")}, "at most 2 decimals"),
    ({"usdt_inr": D("0")}, "must be greater than 0"),
    ({"tp2_mode": "hold"}, "unsupported value"),
    ({"e1_qty": D("0.03")}, "rounds down to 0"),
    ({"ema_length": 8}, "is locked"),
    ({"stops_never_loosen": False}, "is locked"),
])
def test_invalid_rule_sets_are_rejected(changes, fragment):
    errors = validate(V1.with_values(**changes))
    assert any(fragment in e for e in errors), errors


def test_parsing_is_exact_and_rejects_floats_and_garbage():
    assert parse_value("initial_stop", "12.50") == D("12.50")
    assert parse_value("m1_stop", "−5.00") == D("-5.00")
    assert parse_value("tp2_mode", "Close All") == "close_all"
    for key, raw in (("initial_stop", 10.0), ("initial_stop", "ten"), ("initial_stop", "NaN"), ("replay_days", "1.5"),
                     ("lot_step", "0.05"), ("stops_never_loosen", "maybe"), ("stop_policy", "manual")):
        with pytest.raises(RuleError):
            parse_value(key, raw)
    data = V1.to_dict()
    assert from_dict(data) == V1
    with pytest.raises(RuleError, match="missing fields: min_room"):
        from_dict({k: v for k, v in data.items() if k != "min_room"})
    with pytest.raises(RuleError, match="unknown fields: pip_size"):
        from_dict({**data, "pip_size": "0.01"})


def test_compare_lists_only_the_differences():
    other = V1.with_values(initial_stop=D("12.00"), tp2_mode="trail")
    diffs = compare(V1, other)
    assert [(d.key, d.before, d.after) for d in diffs] == [("initial_stop", "10.00", "12.00"),
                                                            ("tp2_mode", "Close All", "Trail (15-minute close across EMA5)")]
    assert compare(V1, V1) == []


# --- versions -------------------------------------------------------------------------------------------------------
def test_nothing_saved_means_the_builtin_v1_is_active_and_nothing_is_written(store):
    active = store.active()
    assert active.version.id == BUILTIN_ID and active.version.rules == V1 and active.warning is None
    assert [v.id for v in store.versions()] == [BUILTIN_ID]
    assert not store.root.exists()


def test_save_creates_a_new_immutable_version_and_activation_is_explicit(store):
    v = store.save(V1.with_values(initial_stop=D("12.00")), "wider stop", BUILTIN_ID)
    assert v.id == "v1.1" and v.parent == BUILTIN_ID and v.note == "wider stop"
    assert store.active().version.id == BUILTIN_ID  # saving never activates
    store.activate(v.id)
    active = store.active()
    assert active.version.id == "v1.1" and active.version.rules.initial_stop == D("12.00")
    saved = (store.versions_dir / "v1.1.json").read_bytes()
    v2 = store.save(V1.with_values(initial_stop=D("11.00")), "", "v1.1")
    assert v2.id == "v1.2" and (store.versions_dir / "v1.1.json").read_bytes() == saved
    assert store.active().version.id == "v1.1"
    store.activate(BUILTIN_ID)
    assert store.active().version.id == BUILTIN_ID
    assert [r["event"] for r in store.history()] == ["saved", "activated", "saved", "activated"]
    assert all(r["by"] == "local user" and r["at"] for r in store.history())


def test_exactly_one_active_version_after_any_sequence(store):
    a = store.save(V1.with_values(min_room=D("12.00")), "a", BUILTIN_ID)
    b = store.save(V1.with_values(min_room=D("8.00")), "b", BUILTIN_ID)
    for vid in (a.id, b.id, BUILTIN_ID, a.id):
        store.activate(vid)
        pointer = json.loads((store.root / "active.json").read_text())
        assert pointer["active"] == vid and store.active().version.id == vid
    assert not (store.root / "active.json.tmp").exists()


def test_invalid_or_duplicate_saves_change_nothing(store):
    store.activate(store.save(V1.with_values(min_room=D("12.00")), "a", BUILTIN_ID).id)
    before = files(store.root)
    with pytest.raises(RuleError, match="must increase"):
        store.save(V1.with_values(m2_points=D("4.00")), "bad", BUILTIN_ID)
    with pytest.raises(RuleError, match="identical to v1.0"):
        store.save(V1, "same", BUILTIN_ID)
    with pytest.raises(RuleError, match="identical to v1.1"):
        store.save(V1.with_values(min_room=D("12.00")), "same", BUILTIN_ID)
    with pytest.raises(RuleError, match="unknown rulebook version"):
        store.activate("v1.9")
    assert files(store.root) == before and store.active().version.id == "v1.1"


def test_a_tampered_saved_version_is_never_used(store):
    v = store.save(V1.with_values(min_room=D("12.00")), "a", BUILTIN_ID)
    store.activate(v.id)
    path = store.versions_dir / "v1.1.json"
    doc = json.loads(path.read_text())
    doc["rules"]["initial_stop"] = "1.00"
    path.write_text(json.dumps(doc))
    with pytest.raises(RuleError, match="hash mismatch"):
        store.get("v1.1")
    versions, problems = store.scan()
    assert [x.id for x in versions] == [BUILTIN_ID] and any("hash mismatch" in p for p in problems)
    active = store.active()
    assert active.version.id == BUILTIN_ID and "could not be used" in active.warning


def test_reproducible_snapshot_survives_activation_of_another_version(store):
    v = store.save(V1.with_values(initial_stop=D("12.00")), "a", BUILTIN_ID)
    snapshot = store.get(v.id).rules
    store.save(V1.with_values(initial_stop=D("11.00")), "b", v.id)
    store.activate("v1.2")
    assert store.get(v.id).rules == snapshot and store.get(v.id).hash == snapshot.hash


# --- import / export --------------------------------------------------------------------------------------------------
def test_export_then_import_round_trips_as_a_new_inactive_version(store, tmp_path):
    other = RulebookStore(tmp_path / "other", clock=Clock())
    v = other.save(V1.with_values(m3_points=D("20.00")), "longer TP2", BUILTIN_ID)
    path = other.export(v.id, tmp_path / "export.json")
    doc = json.loads(path.read_text(encoding="utf-8"))
    assert doc["format"] == "xau-trading-rulebook" and doc["schema"] == 1 and doc["hash"] == v.hash
    imported = store.import_file(path)
    assert imported.rules == v.rules and imported.source == "import" and imported.imported_from == "v1.1"
    assert store.active().version.id == BUILTIN_ID
    with pytest.raises(RuleError, match="identical to v1.1"):
        store.import_file(path)
    assert store.export(BUILTIN_ID, tmp_path / "b.json").exists()


@pytest.mark.parametrize("mutate, fragment", [
    (lambda d: d.update(format="other"), "not a rulebook file"),
    (lambda d: d.update(schema=2), "unsupported rulebook schema"),
    (lambda d: d["rules"].pop("min_room"), "missing fields"),
    (lambda d: d["rules"].update(pip_size="0.01"), "unknown fields"),
    (lambda d: d["rules"].update(initial_stop=10.0), "number written as text"),
    (lambda d: d["rules"].update(m2_points="4.00"), "must increase"),
    (lambda d: d.update(hash="0" * 12), "hash mismatch"),
])
def test_invalid_imports_are_rejected_without_changing_anything(store, tmp_path, mutate, fragment):
    store.activate(store.save(V1.with_values(min_room=D("12.00")), "a", BUILTIN_ID).id)
    doc = store.get(BUILTIN_ID).to_document()
    doc["rules"]["min_room"] = "9.00"
    doc["hash"] = None
    mutate(doc)
    if doc.get("hash") is None:
        doc.pop("hash", None)
    path = tmp_path / "bad.json"
    path.write_text(json.dumps(doc), encoding="utf-8")
    before = files(store.root)
    with pytest.raises(RuleError) as e:
        store.import_file(path)
    assert any(fragment in m for m in e.value.errors), e.value.errors
    assert files(store.root) == before and store.active().version.id == "v1.1"
    (tmp_path / "junk.json").write_text("{not json", encoding="utf-8")
    with pytest.raises(RuleError, match="unreadable"):
        store.import_file(tmp_path / "junk.json")


def test_locked_values_are_those_of_v1():
    assert {k: getattr(V1, k) for k in LOCKED} == LOCKED
