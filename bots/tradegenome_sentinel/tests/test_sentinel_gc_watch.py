"""viewer/gc_watch.py (doc 92 step 3a): collections are timed, frozen objects are skipped and still freed."""
import gc
import weakref

from bots.tradegenome_sentinel.viewer import gc_watch


class Thing:
    pass


def test_collections_are_counted():
    gc_watch.install()
    gc_watch.install()  # once only
    assert gc.callbacks.count(gc_watch._callback) == 1
    before = gc_watch.stats()["collections"][2]
    gc.collect()
    s = gc_watch.stats()
    assert s["collections"][2] == before + 1 and len(s["max_ms"]) == 3


def test_frozen_objects_are_still_freed_by_reference_counting():
    t = Thing()
    ref = weakref.ref(t)
    gc_watch.freeze("test")
    try:
        assert gc.get_freeze_count() > 0 and gc_watch.stats()["freezes"][-1]["why"] == "test"
        del t
        assert ref() is None  # nothing holds it: freed at once, frozen or not
    finally:
        gc.unfreeze()
