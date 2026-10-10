"""Screenshot source for the XAU bot. Only activates the CoinDCX tab and captures it — never touches order controls."""
from __future__ import annotations

import re
from datetime import datetime
from pathlib import Path

from bots.xau_screenshot.config import CAPTURE_DIR

_NAME_PATTERN = re.compile(r"^xau_(\d{8}_\d{6})\.png$")


def captured_at_from_name(path: Path) -> datetime | None:
    match = _NAME_PATTERN.match(path.name)
    return datetime.strptime(match.group(1), "%Y%m%d_%H%M%S") if match else None


def latest_capture(directory: Path = CAPTURE_DIR) -> Path:
    captures = sorted(directory.glob("xau_*.png"), key=lambda p: p.stat().st_mtime)
    if not captures:
        raise FileNotFoundError(f"No xau_*.png captures in {directory}")
    return captures[-1]


def capture_now() -> Path:
    from bots.common.screenshot.capture import capture_coindcx

    path, _size, _tab_title = capture_coindcx()
    return Path(path)
