"""Past days saved on disk (doc 92 step 2, F48): a market's replay days are worked out once by a short-lived worker
process and read one day at a time, instead of every viewer holding years of replay layers in memory.

The worker runs the viewer's own replay code (State / MarketState in memory mode), so a saved day is byte for byte
what the in-memory viewer answers (proven by viewer/answers.py). A saved set is used only while it is still right:

  · data — the gated cache file's sha256 (gold: plus the MySQL snapshot's facts sha256) and the definition;
  · code — the sha256 of every module of this package that the build actually ran, recorded by the worker; any one
    changed (a deploy that touched replay code) and the set is rebuilt. Unrelated changes keep it.

One worker at a time on the machine (a file lock), at low priority, so a deploy that restarts every viewer never runs
six replay builds at once beside the live charts. The worker exits when done and its memory goes back to the system.

    python -m bots.tradegenome_sentinel.viewer.replay_store build --market cl
"""
from __future__ import annotations

import fcntl
import gzip
import hashlib
import json
import os
import shutil
import subprocess
import sys
import threading
import time
from collections import OrderedDict
from datetime import date, datetime, timezone
from pathlib import Path

from bots.tradegenome_sentinel.data.native import STORAGE

UTC = timezone.utc
VERSION = "replay-store-0.1"
ROOT = STORAGE / "replay"
LOGS = STORAGE / "logs"
PKG = Path(__file__).resolve().parents[1]  # bots/tradegenome_sentinel
REPO = PKG.parents[1]
KEEP_DAYS_IN_MEMORY = 8
# the parts of /api/meta that the replay build decides (copied from the worker's state into the manifest)
META_MTF = ("status", "error", "build_seconds")
META_Z01 = ("status", "error", "build_seconds", "reject_seconds", "setup_seconds", "setup_error", "rows_sha256")


def file_sha(path: Path) -> str:
    h = hashlib.sha256()
    with open(path, "rb") as f:
        for chunk in iter(lambda: f.read(1 << 20), b""):
            h.update(chunk)
    return h.hexdigest()


def data_identity(cache_files: list[Path], definition: str, facts_sha256: str | None = None) -> str:
    """What the replay days are computed from: the gated cache file(s), the definition and (gold) the snapshot."""
    parts = [VERSION, definition, *(f"{p.name}:{file_sha(p)}" for p in cache_files), facts_sha256 or ""]
    return hashlib.sha256("|".join(parts).encode()).hexdigest()


def code_hashes() -> dict[str, str]:
    """sha256 of every module of this package loaded in this process (what the build ran)."""
    out = {}
    for m in list(sys.modules.values()):
        f = getattr(m, "__file__", None)
        if not f:
            continue
        p = Path(f).resolve()
        if p.suffix == ".py" and PKG in p.parents and "tests" not in p.parts:
            out[p.relative_to(PKG).as_posix()] = file_sha(p)
    return dict(sorted(out.items()))


def code_still_same(code: dict[str, str]) -> bool:
    for rel, sha in code.items():
        p = PKG / rel
        if not p.exists() or file_sha(p) != sha:
            return False
    return True


def market_dir(market: str) -> Path:
    return ROOT / market


def find(market: str, data_id: str) -> Path | None:
    """The newest complete saved set for `market` that is still right for this data and this code, or None."""
    d = market_dir(market)
    if not d.exists():
        return None
    for sub in sorted((p for p in d.iterdir() if p.is_dir() and not p.name.startswith(".")), reverse=True):
        try:
            m = json.loads((sub / "manifest.json").read_text(encoding="utf-8"))
        except (OSError, ValueError):
            continue
        if m.get("version") == VERSION and m.get("data") == data_id and code_still_same(m.get("code", {})):
            return sub
    return None


def write_gz(path: Path, obj) -> None:
    with gzip.open(path, "wt", encoding="utf-8", compresslevel=6) as f:
        json.dump(obj, f, default=str, separators=(",", ":"))


def read_gz(path: Path):
    with gzip.open(path, "rt", encoding="utf-8") as f:
        return json.load(f)


class Saved:
    """One complete saved set, read by the viewer: the manifest, the source (facts) and a day at a time."""

    def __init__(self, folder: Path) -> None:
        self.folder = folder
        self.manifest = json.loads((folder / "manifest.json").read_text(encoding="utf-8"))
        self.data_days: list[str] = self.manifest["data_days"]
        self._days: OrderedDict = OrderedDict()
        self._lock = threading.Lock()

    def source(self) -> dict | None:
        p = self.folder / "source.json.gz"
        return read_gz(p) if p.exists() else None

    def day(self, d: date) -> dict | None:
        key = d.isoformat()
        with self._lock:
            if key in self._days:
                self._days.move_to_end(key)
                return self._days[key]
        p = self.folder / "days" / f"{key}.json.gz"
        if not p.exists():
            return None
        out = read_gz(p)
        with self._lock:
            self._days[key] = out
            while len(self._days) > KEEP_DAYS_IN_MEMORY:
                self._days.popitem(last=False)
        return out


# ---- the worker -----------------------------------------------------------------------------------------------------
def build(market: str) -> Path:
    """Work out every replay day of `market` with the viewer's in-memory replay code and save them. Holds the machine's
    build lock for the whole build (one replay build at a time)."""
    from bots.tradegenome_sentinel import definition
    from bots.tradegenome_sentinel.instrument import profile as ip
    from bots.tradegenome_sentinel.viewer import state as server  # the viewer's state, not its HTTP routes
    definition.use(definition.LQ05)
    p = ip.get(market)
    ROOT.mkdir(parents=True, exist_ok=True)
    with open(ROOT / ".build.lock", "w") as lock:
        fcntl.flock(lock, fcntl.LOCK_EX)
        t0 = time.perf_counter()
        gold = p.key == ip.DEFAULT
        state = server.State(False) if gold else server.MarketState(False, p)
        while (state.mtf is None and state.mtf_error is None) or (state.z01 is None and state.z01_error is None):
            time.sleep(1)
        data_id = server.replay_data_identity(p, state.source)
        tmp = market_dir(market) / f".tmp-{os.getpid()}"
        shutil.rmtree(tmp, ignore_errors=True)
        (tmp / "days").mkdir(parents=True)
        for d in state.data_days:
            write_gz(tmp / "days" / f"{d}.json.gz", json.loads(json.dumps(state.day(date.fromisoformat(d)), default=str)))
        if not gold:  # gold's source is the MySQL snapshot, read by the viewer itself
            write_gz(tmp / "source.json.gz", state.source)
        meta = state.meta()
        manifest = {"version": VERSION, "market": market, "definition": definition.current(), "data": data_id,
                    "data_days": state.data_days, "mtf": {k: meta["mtf"].get(k) for k in META_MTF},
                    "zones01": {k: meta["zones01"].get(k) for k in META_Z01},
                    "built_at": datetime.now(UTC).isoformat(), "seconds": round(time.perf_counter() - t0, 1),
                    "code": code_hashes()}
        (tmp / "manifest.json").write_text(json.dumps(manifest, indent=1), encoding="utf-8")
        final = market_dir(market) / f"{datetime.now(UTC):%Y%m%dT%H%M%S}-{data_id[:12]}"
        tmp.rename(final)
        for old in market_dir(market).iterdir():  # one saved set per market: the older ones go
            if old != final and old.is_dir():
                shutil.rmtree(old, ignore_errors=True)
        return final


class Builder:
    """The viewer's side: start the worker for this market and wait for it in a thread; `error` says why it failed."""

    def __init__(self, market: str, on_done) -> None:
        self.market, self.on_done = market, on_done
        self.error: str | None = None
        self.started_at = datetime.now(UTC)
        self.proc: subprocess.Popen | None = None
        threading.Thread(target=self._run, daemon=True).start()

    def _run(self) -> None:
        LOGS.mkdir(parents=True, exist_ok=True)
        log = LOGS / f"replay_build_{self.market}.log"
        code = ("import os, sys; os.nice(10); sys.path.insert(0, %r); "
                "from bots.tradegenome_sentinel.viewer import replay_store as r; "
                "print(r.build(%r), flush=True)") % (str(REPO), self.market)
        try:
            with open(log, "a", encoding="utf-8") as out:
                out.write(f"\n== {datetime.now(UTC).isoformat()} replay build {self.market}\n")
                out.flush()
                self.proc = subprocess.Popen([sys.executable, "-I", "-c", code], stdout=out, stderr=subprocess.STDOUT,
                                             cwd=str(REPO))
                rc = self.proc.wait()
            if rc != 0:
                self.error = f"the past-days worker failed (exit {rc}); log: storage/bot-sentinel/logs/{log.name}"
        except Exception as e:  # surfaced on every replay day, never hidden
            self.error = f"{type(e).__name__}: {e}"[:300]
        self.on_done(self)

    def stop(self) -> None:
        if self.proc is not None and self.proc.poll() is None:
            self.proc.terminate()


def main(argv: list[str] | None = None) -> int:
    args = list(sys.argv[1:] if argv is None else argv)
    if len(args) == 3 and args[0] == "build" and args[1] == "--market":
        print(build(args[2]))
        return 0
    print(__doc__)
    return 2


if __name__ == "__main__":
    sys.exit(main())
