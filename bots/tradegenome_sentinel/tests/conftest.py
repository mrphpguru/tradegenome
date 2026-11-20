"""Put the repo root on sys.path (for `bots.tradegenome_sentinel`). No coach fixtures: this package is independent."""
import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parents[3]))

# The chart pages' scripts ask palette.js for their colours (docs/DESIGN_SYSTEM.md F27). Tests that run a script under
# node get it preloaded, with the dark theme's values from design/tokens.json.
import os  # noqa: E402

_ROOT = Path(__file__).resolve().parents[3]
os.environ["TG_TOKENS"] = str(_ROOT / "design" / "tokens.json")
os.environ["NODE_OPTIONS"] = (os.environ.get("NODE_OPTIONS", "") + f" --require={_ROOT / 'bots/tradegenome_sentinel/viewer/static/palette.js'}").strip()
