"""Test helper: activate a rule set in the (temporary) default rulebook store."""
from bots.xau_screenshot.rulebook import V1, RulebookStore


def activate(note: str = "test rule set", **changes):
    """Save and activate v1.0 with `changes` in the default store (tests: a temporary folder). Returns the version."""
    store = RulebookStore()
    version = store.save(V1.with_values(**changes), note, "v1.0")
    store.activate(version.id)
    return version
