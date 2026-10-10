from __future__ import annotations

from dataclasses import dataclass
from typing import Protocol


class VisionProviderError(RuntimeError):
    pass


@dataclass(frozen=True)
class VisionRequest:
    image: bytes
    media_type: str
    system_prompt: str
    user_prompt: str
    json_schema: dict


class VisionProvider(Protocol):
    """Returns the raw JSON text describing what the chart shows. Never a trade decision."""

    @property
    def identity(self) -> str:
        """Stable provider+model id, used as part of the result cache key."""
        ...

    def describe(self, request: VisionRequest) -> str: ...
