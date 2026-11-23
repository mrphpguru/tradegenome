"""The Feed Guard's request budget watch (docs/api-work/17 Z2).

Laravel counts every request to a market-data source (ProviderUsage: per provider per minute and per day, Redis);
`market:feed-plan` passes the declared limits (config/provider_limits.php). Once a minute this compares the last
complete minute and today's total with each known limit:
  ≥ 80 %   one warning (per provider and limit, at most once an hour for the minute limit, once a day for the day limit)
  ≥ 100 %  one OVER message — a broker may answer with refusals, Fyers blocks the account for the day after the third
           per-minute breach
Writes storage/bot-sentinel/logs/usage_health.json (latest counts and limits).
"""
from __future__ import annotations

import json
from datetime import datetime, timedelta, timezone
from pathlib import Path

WARN, OVER = 0.8, 1.0


class UsageWatch:
    def __init__(self, alert, logs: Path, redis_factory=None) -> None:
        self.alert, self.logs = alert, logs
        self.redis_factory = redis_factory
        self.r = None
        self.last_minute: datetime | None = None
        self.said: dict[tuple, datetime] = {}

    def _redis(self):
        if self.r is None:
            if self.redis_factory is not None:
                self.r = self.redis_factory()
            else:
                from bots.tradegenome_sentinel.live import bus
                self.r = bus.RedisBus().r
        return self.r

    def tick(self, now: datetime, plan_doc: dict | None) -> dict | None:
        if not plan_doc or not plan_doc.get("usage"):
            return None
        minute = now.astimezone(timezone.utc).replace(second=0, microsecond=0) - timedelta(minutes=1)  # last complete minute
        if self.last_minute == minute:
            return None
        self.last_minute = minute
        u = plan_doc["usage"]
        r = self._redis()
        out = {}
        for p in u["providers"]:
            m = int(r.get(f"{u['prefix']}:{p}:m:{minute:%Y%m%d%H%M}") or 0)
            secs = [f"{u['prefix']}:{p}:s:{minute + timedelta(seconds=s):%Y%m%d%H%M%S}" for s in range(60)]
            per_s = [int(v or 0) for v in r.mget(secs)]
            peak = max(per_s) if per_s else 0
            peak_at = per_s.index(peak) if peak else None
            d = int(r.get(f"{u['prefix']}:{p}:d:{minute:%Y%m%d}") or 0)
            lim = (u.get("limits") or {}).get(p, {})
            out[p] = {"last_minute": m, "today": d, "peak_second": peak, "peak_at_second": peak_at,
                      "limits": {k: v["value"] for k, v in lim.items()}}
            for key, used, every in (("per_minute", m, timedelta(hours=1)), ("per_day", d, timedelta(days=1))):
                cap = (lim.get(key) or {}).get("value")
                if not cap:
                    continue
                level = "OVER" if used >= cap * OVER else "near" if used >= cap * WARN else None
                if level is None:
                    continue
                k = (p, key, level)
                if k in self.said and now - self.said[k] < every:
                    continue
                self.said[k] = now
                what = "last minute" if key == "per_minute" else "today"
                note = (lim[key].get("note") or "")[:90]
                self.alert(f"{p} requests {what}: {used} of {int(cap)} allowed {'— OVER the limit' if level == 'OVER' else f'({used / cap:.0%})'}"
                           f" [{lim[key].get('source')}{': ' + note if note else ''}]")
        try:
            (self.logs / "usage_health.json").write_text(json.dumps({"checked_utc": now.isoformat(), "minute": minute.isoformat(),
                                                                    "providers": out}, indent=1), encoding="utf-8")
        except OSError:
            pass
        return out
