"""The canonical trading rulebook — every module reads its distances and trade-management rules from here."""
from bots.xau_screenshot.rulebook.builtin import BUILTIN_ID, V1
from bots.xau_screenshot.rulebook.model import FIELDS, RuleError, RuleSet, compare, validate
from bots.xau_screenshot.rulebook.store import BUILTIN, Active, RulebookStore, Version


def current(store: RulebookStore | None = None) -> Active:
    """The active version (with a visible warning when the saved pointer is unusable and v1.0 is used instead)."""
    return (store or RulebookStore()).active()


__all__ = ["BUILTIN", "BUILTIN_ID", "FIELDS", "V1", "Active", "RuleError", "RuleSet", "RulebookStore", "Version",
           "compare", "current", "validate"]
