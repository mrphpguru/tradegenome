"""Put the repo root (for `bots.xau_screenshot`) and this directory (for shared test helpers) on sys.path."""
import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parents[3]))
sys.path.insert(0, str(Path(__file__).resolve().parent))
