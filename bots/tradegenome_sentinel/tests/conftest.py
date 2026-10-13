"""Put the repo root on sys.path (for `bots.tradegenome_sentinel`). No coach fixtures: this package is independent."""
import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parents[3]))
