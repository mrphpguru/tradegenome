from __future__ import annotations

import hashlib
import json
from dataclasses import dataclass
from datetime import datetime
from pathlib import Path

from pydantic import ValidationError

from bots.xau_screenshot.models import VisionFacts
from bots.xau_screenshot.vision.prompt import (
    PROMPT_VERSION,
    SYSTEM_PROMPT,
    VISION_SCHEMA,
    build_user_prompt,
)
from bots.xau_screenshot.vision.provider import VisionProvider, VisionProviderError, VisionRequest

_MEDIA_TYPES = {".png": "image/png", ".jpg": "image/jpeg", ".jpeg": "image/jpeg", ".webp": "image/webp"}


@dataclass(frozen=True)
class VisionOutcome:
    facts: VisionFacts
    valid: bool
    error: str | None
    raw: str | None
    cached: bool


def cache_path_for(image_path: Path) -> Path:
    return image_path.with_name(image_path.name + ".facts.json")


class VisionAnalyzer:
    """Screenshot -> validated VisionFacts. Any failure degrades to all-UNCLEAR facts, never to a guess."""

    def __init__(self, provider: VisionProvider, use_cache: bool = True) -> None:
        self._provider = provider
        self._use_cache = use_cache

    def analyze(
        self,
        image_path: Path,
        captured_at: datetime | None = None,
        expected_candle_open: datetime | None = None,
    ) -> VisionOutcome:
        image = image_path.read_bytes()
        media_type = _MEDIA_TYPES.get(image_path.suffix.lower())
        if media_type is None:
            return self._invalid(f"Unsupported image type: {image_path.suffix}", None)

        user_prompt = build_user_prompt(captured_at, expected_candle_open)
        cache_key = hashlib.sha256(
            b"|".join(
                [
                    image,
                    self._provider.identity.encode(),
                    PROMPT_VERSION.encode(),
                    user_prompt.encode(),
                ]
            )
        ).hexdigest()

        cached_raw = self._read_cache(image_path, cache_key)
        if cached_raw is not None:
            return self._validate(cached_raw, cached=True)

        try:
            raw = self._provider.describe(
                VisionRequest(
                    image=image,
                    media_type=media_type,
                    system_prompt=SYSTEM_PROMPT,
                    user_prompt=user_prompt,
                    json_schema=VISION_SCHEMA,
                )
            )
        except VisionProviderError as e:
            return self._invalid(str(e), None)

        outcome = self._validate(raw, cached=False)
        if outcome.valid:
            self._write_cache(image_path, cache_key, raw)
        return outcome

    def _validate(self, raw: str, cached: bool) -> VisionOutcome:
        try:
            facts = VisionFacts.from_json(raw)
        except ValidationError as e:
            return self._invalid(f"Vision JSON failed validation: {e.error_count()} error(s): {e}", raw)
        return VisionOutcome(facts=facts, valid=True, error=None, raw=raw, cached=cached)

    @staticmethod
    def _invalid(error: str, raw: str | None) -> VisionOutcome:
        return VisionOutcome(facts=VisionFacts.unclear(), valid=False, error=error, raw=raw, cached=False)

    def _read_cache(self, image_path: Path, key: str) -> str | None:
        if not self._use_cache:
            return None
        path = cache_path_for(image_path)
        if not path.is_file():
            return None
        try:
            entry = json.loads(path.read_text(encoding="utf-8"))
        except (OSError, json.JSONDecodeError):
            return None
        return entry.get("raw") if entry.get("key") == key else None

    def _write_cache(self, image_path: Path, key: str, raw: str) -> None:
        if not self._use_cache:
            return
        cache_path_for(image_path).write_text(
            json.dumps(
                {
                    "key": key,
                    "provider": self._provider.identity,
                    "prompt_version": PROMPT_VERSION,
                    "raw": raw,
                },
                indent=2,
            ),
            encoding="utf-8",
        )
