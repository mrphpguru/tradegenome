"""Worker threads never hold a Tk window. A worker closure that holds the last reference to a window frees its Tcl
variables on the worker thread: tkinter then blocks inside Tcl waiting for the main loop ("main thread is not in main
loop") while the Tk thread may be destroying the interpreter — an unsafe concurrent Tcl access (the cause of a rare
access violation in a test teardown). Workers capture plain callables, data and queues only."""
import ast
import sys
import threading
import time
import tkinter as tk

import pytest

from bots.xau_screenshot.config import PACKAGE_DIR

TK_NAMES = {"self", "window", "win", "root", "panel", "top"}


def _thread_targets():
    for path in sorted((PACKAGE_DIR / "coach").glob("*.py")):
        tree = ast.parse(path.read_text(encoding="utf-8"))
        for outer in ast.walk(tree):
            if not isinstance(outer, (ast.FunctionDef, ast.AsyncFunctionDef)):
                continue
            local = {n.name: n for n in outer.body if isinstance(n, ast.FunctionDef)}
            for node in ast.walk(outer):
                if isinstance(node, ast.Call) and getattr(node.func, "attr", "") == "Thread":
                    target = next((k.value for k in node.keywords if k.arg == "target"), None)
                    if isinstance(target, ast.Name) and target.id in local:
                        yield path.name, outer.name, local[target.id], local


def test_every_worker_thread_target_is_free_of_tk_objects():
    seen, offenders = 0, []
    for name, outer, fn, local in _thread_targets():
        seen += 1
        todo, done = [fn], set()
        while todo:  # the target and every local helper it calls (e.g. a progress callback)
            f = todo.pop()
            if f.name in done:
                continue
            done.add(f.name)
            for n in ast.walk(f):
                if isinstance(n, ast.Name) and n.id in local and local[n.id] is not f:
                    todo.append(local[n.id])
                if isinstance(n, ast.Name) and n.id in TK_NAMES and not (outer == "run_desktop" and n.id == "window"):
                    offenders.append(f"{name}:{n.lineno} {outer}.{f.name} uses {n.id}")
    assert seen >= 7  # past signals, history mode, coach loop, inspector, ladder backtest, simulator, timeline
    assert offenders == []


def test_the_mechanism_a_worker_holding_the_last_reference_frees_tk_on_its_thread():
    """Evidence for the rule above, reproduced in isolation."""
    try:
        root = tk.Tk()
    except tk.TclError:
        pytest.skip("no display")
    root.withdraw()
    events = []
    old = sys.unraisablehook
    sys.unraisablehook = lambda u: events.append((threading.current_thread().name, type(u.exc_value).__name__))
    try:
        class Window:
            def __init__(self):
                self.var = tk.StringVar(root, "x")

        gate = threading.Event()
        w = Window()

        def work(holder=w):
            gate.wait(5)

        threading.Thread(target=work, name="holds-the-window", daemon=True).start()
        del w, work  # the worker thread now holds the last reference
        gate.set()
        deadline = time.monotonic() + 5
        while not events and time.monotonic() < deadline:
            time.sleep(0.05)
    finally:
        sys.unraisablehook = old
        root.destroy()
    assert events == [("holds-the-window", "RuntimeError")]


def test_the_second_mechanism_cyclic_garbage_is_freed_on_whichever_thread_collects():
    """Evidence for conftest's main-thread collection: a worker that touches no Tk object at all still frees a Tk
    window held only by a reference cycle, when its allocations trigger the cyclic garbage collector."""
    import gc

    try:
        root = tk.Tk()
    except tk.TclError:
        pytest.skip("no display")
    root.withdraw()
    events = []
    old = sys.unraisablehook
    sys.unraisablehook = lambda u: events.append((threading.current_thread().name, type(u.exc_value).__name__))
    gc.collect()
    gc.enable()  # conftest disables automatic collection during Tk tests; this test shows why
    try:
        class Window:
            def __init__(self):
                self.var = tk.StringVar(root, "x")
                self.me = self  # a reference cycle

        Window()

        def allocate():
            keep = [[] for _ in range(300_000)]
            return len(keep)

        t = threading.Thread(target=allocate, name="only-allocates")
        t.start()
        t.join()
        deadline = time.monotonic() + 5
        while not events and time.monotonic() < deadline:
            time.sleep(0.05)
    finally:
        gc.disable()  # back to the conftest state for this Tk test
        sys.unraisablehook = old
        root.destroy()
    assert events == [("only-allocates", "RuntimeError")]


def test_a_root_destroyed_right_after_live_toasts_survives():
    """The single-threaded crash trigger: ~28 borderless, topmost toasts created and the root destroyed before Tk
    processed them (without the fix this crashed the interpreter in 2 of 3 standalone runs of 60 cycles — an in-process
    test cannot assert a crash, so this one exercises the exact pattern under the fixed destroy). conftest makes every
    test root process its events before destroying; the app does the same on close (coach.desktop.destroy_root)."""
    from bots.xau_screenshot.coach.desktop import CoachWindow, DesktopBridge, LiveNote

    for _ in range(10):
        try:
            root = tk.Tk()
        except tk.TclError:
            pytest.skip("no display")
        root.withdraw()
        win = CoachWindow(root, DesktopBridge())
        for _ in range(28):
            win.toast(LiveNote("Live check", "the decision changed", True, senior="Senior: live check"))
        root.destroy()
