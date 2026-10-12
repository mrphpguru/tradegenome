"""Rulebook versions on local disk — `storage/bot-rules/` (gitignored, like the coach's own state).

    versions/v1.1.json   one saved version per file, written once (exclusive create), never overwritten
    active.json          {"active": id, "hash": …, "activated_at": …} — the one active version (atomic replace)
    history.jsonl        append-only: every save, import and activation (when, by whom, from where)

The built-in v1.0 lives in code and is active until another version is activated. A saved file is trusted only if
its hash matches its rules and its rules validate. Invalid saves and imports raise RuleError and change nothing.
"""
from __future__ import annotations

import json
import os
import re
from collections.abc import Callable
from dataclasses import dataclass
from datetime import datetime
from pathlib import Path

from bots.xau_screenshot.config import CHART_TZ, REPO_ROOT
from bots.xau_screenshot.rulebook.builtin import BUILTIN_ID, BUILTIN_NOTE, V1
from bots.xau_screenshot.rulebook.model import FORMAT, SCHEMA, RuleError, RuleSet, from_dict, validate

RULES_DIR = REPO_ROOT / "storage" / "bot-rules"
BY = "local user"
_ID = re.compile(r"^v1\.(\d+)$")


@dataclass(frozen=True)
class Version:
    id: str
    rules: RuleSet
    created_at: datetime | None  # None for the built-in version
    note: str
    parent: str | None
    source: str  # "built-in" | "Trading Rules window" | "import"
    imported_from: str | None = None

    @property
    def builtin(self) -> bool:
        return self.id == BUILTIN_ID

    @property
    def hash(self) -> str:
        return self.rules.hash

    def to_document(self) -> dict:
        return {"format": FORMAT, "schema": SCHEMA, "id": self.id,
                "created_at": None if self.created_at is None else self.created_at.isoformat(),
                "note": self.note, "parent": self.parent, "source": self.source, "imported_from": self.imported_from,
                "hash": self.hash, "rules": self.rules.to_dict()}


BUILTIN = Version(BUILTIN_ID, V1, None, BUILTIN_NOTE, None, "built-in")


@dataclass(frozen=True)
class Active:
    version: Version
    activated_at: datetime | None
    warning: str | None = None  # set when active.json is unusable and the built-in version is shown instead

    @property
    def label(self) -> str:
        v = self.version
        return f"{v.id}{' (built-in)' if v.builtin else ''} · {v.hash}"


def parse_document(doc, *, check_hash: bool = True) -> tuple[dict, RuleSet]:
    """Check a rulebook JSON document (format, schema, rules, hash, validity); raises RuleError."""
    if not isinstance(doc, dict):
        raise RuleError("not a rulebook file: expected a JSON object")
    if doc.get("format") != FORMAT:
        raise RuleError(f"not a rulebook file: format must be {FORMAT!r}")
    if doc.get("schema") != SCHEMA:
        raise RuleError(f"unsupported rulebook schema {doc.get('schema')!r} (this version reads schema {SCHEMA})")
    rules = from_dict(doc.get("rules"))
    if check_hash and doc.get("hash") is not None and doc["hash"] != rules.hash:
        raise RuleError(f"hash mismatch: the file says {doc['hash']}, its rules hash to {rules.hash} — the file was "
                        "edited after it was saved")
    errors = validate(rules)
    if errors:
        raise RuleError(errors)
    return doc, rules


class RulebookStore:
    def __init__(self, root: Path | None = None, clock: Callable[[], datetime] = lambda: datetime.now(CHART_TZ)):
        self.root = Path(root) if root is not None else RULES_DIR  # resolved now, so tests can redirect it
        self.clock = clock

    @property
    def versions_dir(self) -> Path:
        return self.root / "versions"

    # --- reading -------------------------------------------------------------------------------------------------
    def _load(self, path: Path) -> Version:
        try:
            doc = json.loads(path.read_text(encoding="utf-8"))
        except (OSError, ValueError) as e:
            raise RuleError(f"{path.name}: unreadable ({e})") from None
        try:
            doc, rules = parse_document(doc)
        except RuleError as e:
            raise RuleError([f"{path.name}: {m}" for m in e.errors]) from None
        if doc.get("id") != path.stem:
            raise RuleError(f"{path.name}: its id {doc.get('id')!r} does not match the file name")
        created = doc.get("created_at")
        return Version(doc["id"], rules, datetime.fromisoformat(created) if created else None, doc.get("note") or "",
                       doc.get("parent"), doc.get("source") or "Trading Rules window", doc.get("imported_from"))

    def scan(self) -> tuple[list[Version], list[str]]:
        """Every version (built-in first, then saved in order) and the problems with unusable saved files."""
        found, problems = [], []
        if self.versions_dir.is_dir():
            for path in self.versions_dir.glob("*.json"):
                if not _ID.match(path.stem):
                    problems.append(f"{path.name}: not a rulebook version file name")
                    continue
                try:
                    found.append(self._load(path))
                except RuleError as e:
                    problems += e.errors
        found.sort(key=lambda v: int(_ID.match(v.id).group(1)))
        return [BUILTIN, *found], problems

    def versions(self) -> list[Version]:
        return self.scan()[0]

    def get(self, version_id: str) -> Version:
        if version_id == BUILTIN_ID:
            return BUILTIN
        if not _ID.match(version_id or ""):
            raise RuleError(f"unknown rulebook version {version_id!r}")
        path = self.versions_dir / f"{version_id}.json"
        if not path.is_file():
            raise RuleError(f"unknown rulebook version {version_id!r}")
        return self._load(path)

    def active(self) -> Active:
        path = self.root / "active.json"
        if not path.exists():
            return Active(BUILTIN, None)
        try:
            pointer = json.loads(path.read_text(encoding="utf-8"))
            version = self.get(pointer["active"])
            if pointer.get("hash") != version.hash:
                raise RuleError(f"active.json names {version.id} with hash {pointer.get('hash')}, but {version.id} "
                                f"hashes to {version.hash}")
            at = pointer.get("activated_at")
            return Active(version, datetime.fromisoformat(at) if at else None)
        except (OSError, ValueError, KeyError, TypeError) as e:
            why = "; ".join(e.errors) if isinstance(e, RuleError) else f"unreadable ({e})"
            return Active(BUILTIN, None, f"The saved active version could not be used ({why}). Showing the built-in "
                                         f"{BUILTIN_ID}; activate a version in Trading Rules to fix this.")

    def signature(self) -> tuple:
        """A cheap fingerprint of what decides the active version (the active pointer's bytes; each version file's
        size and modification time). It changes whenever a version is activated, saved, imported or edited — by
        this process or any other."""
        def stat(path: Path):
            try:
                s = path.stat()
            except OSError:
                return None
            return s.st_mtime_ns, s.st_size

        try:
            pointer = (self.root / "active.json").read_bytes()  # tiny: its exact content, not only its timestamp
        except OSError:
            pointer = None
        files = sorted(self.versions_dir.glob("*.json")) if self.versions_dir.is_dir() else []
        return pointer, tuple((p.name, stat(p)) for p in files)

    def history(self) -> list[dict]:
        path = self.root / "history.jsonl"
        if not path.is_file():
            return []
        out = []
        for line in path.read_text(encoding="utf-8").splitlines():
            try:
                out.append(json.loads(line))
            except ValueError:
                out.append({"event": "unreadable history line", "text": line})
        return out

    # --- writing -------------------------------------------------------------------------------------------------
    def _record(self, event: str, version: Version, **extra) -> None:
        self.root.mkdir(parents=True, exist_ok=True)
        row = {"at": self.clock().isoformat(), "event": event, "id": version.id, "hash": version.hash, "by": BY,
               **extra}
        with (self.root / "history.jsonl").open("a", encoding="utf-8") as f:
            f.write(json.dumps(row, ensure_ascii=False) + "\n")

    def _next_id(self) -> str:
        used = [int(m.group(1)) for p in self.versions_dir.glob("*.json") if (m := _ID.match(p.stem))] \
            if self.versions_dir.is_dir() else []
        return f"v1.{max(used, default=0) + 1}"

    def _duplicate(self, rules: RuleSet) -> Version | None:
        return next((v for v in self.versions() if v.hash == rules.hash), None)

    def save(self, rules: RuleSet, note: str, parent: str | None, source: str = "Trading Rules window",
             imported_from: str | None = None) -> Version:
        """Save `rules` as a new immutable version (not activated). Raises RuleError if invalid or already saved."""
        errors = validate(rules)
        if errors:
            raise RuleError(errors)
        same = self._duplicate(rules)
        if same is not None:
            raise RuleError(f"These rules are identical to {same.id} — nothing new to save")
        self.versions_dir.mkdir(parents=True, exist_ok=True)
        version = Version(self._next_id(), rules, self.clock(), note.strip(), parent, source, imported_from)
        with (self.versions_dir / f"{version.id}.json").open("x", encoding="utf-8") as f:  # never overwrites
            json.dump(version.to_document(), f, indent=2, ensure_ascii=False)
        self._record("saved" if source != "import" else "imported", version, parent=parent, note=version.note,
                     source=source)
        return version

    def activate(self, version_id: str) -> Version:
        version = self.get(version_id)  # raises for an unknown or invalid version: the active one is unchanged
        self.root.mkdir(parents=True, exist_ok=True)
        tmp = self.root / "active.json.tmp"
        tmp.write_text(json.dumps({"active": version.id, "hash": version.hash,
                                   "activated_at": self.clock().isoformat()}, indent=2), encoding="utf-8")
        os.replace(tmp, self.root / "active.json")
        self._record("activated", version)
        return version

    def export(self, version_id: str, path: Path) -> Path:
        version = self.get(version_id)
        Path(path).write_text(json.dumps(version.to_document(), indent=2, ensure_ascii=False), encoding="utf-8")
        return Path(path)

    def import_file(self, path: Path) -> Version:
        """Validate a rulebook file and save it as a new version (never activated, never overwriting)."""
        try:
            doc = json.loads(Path(path).read_text(encoding="utf-8"))
        except (OSError, ValueError) as e:
            raise RuleError(f"{Path(path).name}: unreadable ({e})") from None
        doc, rules = parse_document(doc)
        note = f"Imported from {Path(path).name}" + (f" — {doc['note']}" if doc.get("note") else "")
        return self.save(rules, note, None, source="import", imported_from=doc.get("id"))
