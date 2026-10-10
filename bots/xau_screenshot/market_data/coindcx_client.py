"""Read-only client for CoinDCX's public futures candle endpoint. No credentials, no other endpoints."""
from __future__ import annotations

import json
import urllib.error
import urllib.parse
import urllib.request
from dataclasses import dataclass
from datetime import datetime, timedelta
from pathlib import Path

from bots.xau_screenshot.config import (
    CHART_TZ,
    COINDCX_CANDLES_URL,
    COINDCX_PAIR,
    COINDCX_RESOLUTION,
    FETCH_BARS,
    HTTP_TIMEOUT_SECONDS,
    TIMEFRAME_MINUTES,
)


class MarketDataError(RuntimeError):
    pass


@dataclass(frozen=True)
class CandleResponse:
    """A raw endpoint response plus the moment it was fetched, so it can be replayed exactly."""

    fetched_at: datetime
    payload: dict

    def to_json(self) -> str:
        return json.dumps(
            {
                "pair": COINDCX_PAIR,
                "resolution": COINDCX_RESOLUTION,
                "fetched_at": self.fetched_at.isoformat(),
                "response": self.payload,
            },
            indent=1,
        )

    @classmethod
    def from_file(cls, path: Path) -> CandleResponse:
        data = json.loads(path.read_text(encoding="utf-8"))
        return cls(fetched_at=datetime.fromisoformat(data["fetched_at"]), payload=data["response"])

    def save(self, directory: Path, suffix: str = "") -> Path:
        directory.mkdir(parents=True, exist_ok=True)
        path = directory / f"candles_{self.fetched_at:%Y%m%d_%H%M%S}{suffix}.json"
        path.write_text(self.to_json(), encoding="utf-8")
        return path


def fetch_candles(now: datetime | None = None, bars: int = FETCH_BARS) -> CandleResponse:
    now = now or datetime.now(CHART_TZ)
    to_ts = int(now.timestamp())
    from_ts = int((now - timedelta(minutes=TIMEFRAME_MINUTES * bars)).timestamp())
    query = urllib.parse.urlencode(
        {"pair": COINDCX_PAIR, "from": from_ts, "to": to_ts, "resolution": COINDCX_RESOLUTION, "pcode": "f"}
    )
    request = urllib.request.Request(
        f"{COINDCX_CANDLES_URL}?{query}",
        headers={"Accept": "application/json", "User-Agent": "tradegenome-xau-reader/1"},
    )
    try:
        with urllib.request.urlopen(request, timeout=HTTP_TIMEOUT_SECONDS) as response:
            payload = json.loads(response.read().decode("utf-8"))
    except urllib.error.HTTPError as e:
        raise MarketDataError(f"CoinDCX candles HTTP {e.code}") from e
    except (urllib.error.URLError, TimeoutError) as e:
        raise MarketDataError(f"Could not reach CoinDCX: {e}") from e
    except json.JSONDecodeError as e:
        raise MarketDataError("CoinDCX returned non-JSON") from e
    return CandleResponse(fetched_at=now, payload=payload)
