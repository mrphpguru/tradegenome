"""One live machine only (doc 71). The live machine serves the home page on :8760 to the tailnet; a machine about to
start live jobs (Telegram, CoinDCX trail/sync) asks every other live-capable machine that is online whether it serves
:8760, and refuses to start if one does. Used by ops/linux/sentinel_job.py (T40) and ops/start_sentinel.ps1 (Windows).

    python ops/live_guard.py      -> prints the live peer and exits 1, or exits 0 when no other machine is live
"""
from __future__ import annotations

import json
import shutil
import ssl
import subprocess
import sys
import urllib.request
from pathlib import Path

LIVE_CAPABLE = {"t40", "desktop-eulmnmo"}  # the T40 and the OptiPlex; the office PC never runs live
HOME_PORT = 8760


def _tailscale() -> str:
    win = Path(r"C:\Program Files\Tailscale\tailscale.exe")
    return str(win) if win.exists() else (shutil.which("tailscale") or "tailscale")


def _status() -> dict:
    out = subprocess.run([_tailscale(), "status", "--json"], capture_output=True, text=True, timeout=15,
                         creationflags=getattr(subprocess, "CREATE_NO_WINDOW", 0)).stdout
    return json.loads(out)


def _serves_home(dns: str) -> bool:
    try:
        with urllib.request.urlopen(f"https://{dns}:{HOME_PORT}/", timeout=6, context=ssl.create_default_context()) as r:
            return r.status == 200
    except Exception:
        return False


def other_live() -> str | None:
    """Host name of another live-capable machine that is serving the home page, else None. When Tailscale cannot be
    asked, None: the guard never blocks on its own failure (the supervisor log shows the error)."""
    try:
        st = _status()
    except (OSError, ValueError, subprocess.SubprocessError) as e:
        print(f"live_guard: tailscale status failed ({type(e).__name__}); not blocking", file=sys.stderr)
        return None
    me = (st.get("Self") or {}).get("HostName", "").lower()
    for peer in (st.get("Peer") or {}).values():
        host = (peer.get("HostName") or "").lower()
        if host in LIVE_CAPABLE and host != me and peer.get("Online") and _serves_home(peer.get("DNSName", "").rstrip(".")):
            return host
    return None


if __name__ == "__main__":
    p = other_live()
    print(f"other machine live: {p}" if p else "no other machine live")
    raise SystemExit(1 if p else 0)
