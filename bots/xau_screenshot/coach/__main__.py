import sys

from bots.xau_screenshot.coach.cli import main

try:
    sys.exit(main())
except (KeyboardInterrupt, EOFError):
    print("\nAborted.", file=sys.stderr)
    sys.exit(130)
