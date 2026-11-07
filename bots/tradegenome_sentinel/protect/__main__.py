"""Place SL controls, on the home machine only (61_PLACE_SL.md). Nothing here can be reached from the phone.

    python -m bots.tradegenome_sentinel.protect status
    python -m bots.tradegenome_sentinel.protect set-pin      # asks twice, never shown, stored only as a hash
    python -m bots.tradegenome_sentinel.protect off | dry | live
    python -m bots.tradegenome_sentinel.protect unlock       # after 3 wrong PINs; leaves both switches off
    python -m bots.tradegenome_sentinel.protect close off | dry | live   # Close from Telegram (63), its own switch
"""
from __future__ import annotations

import getpass
import sys

from bots.tradegenome_sentinel.protect import core, orders


def main(argv: list[str]) -> int:
    cmd = argv[0] if argv else "status"
    st = core.load()
    if cmd == "set-pin":
        a, b = getpass.getpass(f"New {core.PIN_LEN}-digit PIN: "), getpass.getpass("Again: ")
        if a != b:
            print("The two PINs differ. Nothing changed.")
            return 1
        try:
            core.set_pin(st, a)
        except ValueError as e:
            print(f"{e}. Nothing changed.")
            return 1
        core.save(st)
        core.audit("pin set on machine")
        print("PIN set.")
        return 0
    if cmd == "close":
        want = argv[1] if len(argv) > 1 else ""
        if want not in core.MODES:
            print(__doc__)
            return 1
        if want != "off" and st["locked"]:
            print("Locked after wrong PINs. Run unlock first.")
            return 1
        if want != "off" and not st.get("pin"):
            print("Set a PIN first: set-pin")
            return 1
        if want == "live" and not all(orders.credentials()):
            print("No trade key: add COINDCX_TRADE_KEY and COINDCX_TRADE_SECRET to bots/tradegenome_sentinel/.env")
            return 1
        st["close_mode"] = want
        core.save(st)
        core.audit(f"close switched {want} on machine")
    elif cmd in core.MODES:
        if cmd != "off" and st["locked"]:
            print("Locked after wrong PINs. Run unlock first.")
            return 1
        if cmd != "off" and not st.get("pin"):
            print("Set a PIN first: set-pin")
            return 1
        if cmd == "live" and not all(orders.credentials()):
            print("No trade key: add COINDCX_TRADE_KEY and COINDCX_TRADE_SECRET to bots/tradegenome_sentinel/.env")
            return 1
        st["mode"] = cmd
        core.save(st)
        core.audit(f"switched {cmd} on machine")
    elif cmd == "unlock":
        st["locked"], st["wrong"], st["mode"], st["close_mode"] = False, 0, "off", "off"
        core.save(st)
        core.audit("unlocked on machine")
    elif cmd != "status":
        print(__doc__)
        return 1
    print(f"Place SL: {st['mode'].upper()}{' | LOCKED' if st['locked'] else ''} | PIN {'set' if st.get('pin') else 'NOT set'}"
          f" | trade key {'present' if all(orders.credentials()) else 'missing'} | wrong PINs {st['wrong']}")
    print(f"Close from Telegram: {st['close_mode'].upper()}{' | LOCKED' if st['locked'] else ''}")
    return 0


if __name__ == "__main__":
    sys.exit(main(sys.argv[1:]))
