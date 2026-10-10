from __future__ import annotations

from pathlib import Path

from bots.xau_screenshot.config import FIXTURE_DIR
from bots.xau_screenshot.vision.provider import VisionRequest


def resolve_fixture(name_or_path: str) -> Path:
    path = Path(name_or_path)
    if path.is_file():
        return path
    candidate = FIXTURE_DIR / (name_or_path if name_or_path.endswith(".json") else f"{name_or_path}.json")
    if candidate.is_file():
        return candidate
    raise FileNotFoundError(f"Mock fixture not found: {name_or_path}")


class MockVisionProvider:
    """Deterministic provider for development and tests: returns a saved fact fixture, no API call."""

    def __init__(self, fixture: str = "unclear") -> None:
        self._path = resolve_fixture(fixture)

    @property
    def identity(self) -> str:
        return f"mock:{self._path.name}"

    def describe(self, request: VisionRequest) -> str:
        return self._path.read_text(encoding="utf-8")
