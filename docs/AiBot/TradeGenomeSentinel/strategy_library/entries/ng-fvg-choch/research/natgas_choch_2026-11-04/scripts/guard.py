"""Keeps research runs from hurting live Sentinel on this Windows machine: below-normal priority, one maths thread, and the process ends itself when free memory runs low."""
from __future__ import annotations

import ctypes
import os
import threading
import time
from ctypes import wintypes

MIN_FREE_GB = 3.0
EXIT_LOW_MEMORY = 3
BELOW_NORMAL = 0x4000
for name in ("OPENBLAS_NUM_THREADS", "OMP_NUM_THREADS", "MKL_NUM_THREADS"):
    os.environ[name] = "1"


class _Status(ctypes.Structure):
    _fields_ = [("length", wintypes.DWORD), ("load", wintypes.DWORD), ("total", ctypes.c_ulonglong), ("avail", ctypes.c_ulonglong), ("total_page", ctypes.c_ulonglong), ("avail_page", ctypes.c_ulonglong), ("total_virtual", ctypes.c_ulonglong), ("avail_virtual", ctypes.c_ulonglong), ("extended", ctypes.c_ulonglong)]


class _Counters(ctypes.Structure):
    _fields_ = [("cb", wintypes.DWORD), ("faults", wintypes.DWORD), ("peak_ws", ctypes.c_size_t), ("ws", ctypes.c_size_t), ("a", ctypes.c_size_t), ("b", ctypes.c_size_t), ("c", ctypes.c_size_t), ("d", ctypes.c_size_t), ("e", ctypes.c_size_t), ("f", ctypes.c_size_t)]


def free_gb() -> float:
    s = _Status()
    s.length = ctypes.sizeof(s)
    ctypes.windll.kernel32.GlobalMemoryStatusEx(ctypes.byref(s))
    return s.avail / 2 ** 30


def peak_mb() -> float:
    c = _Counters()
    c.cb = ctypes.sizeof(c)
    process = ctypes.windll.kernel32.GetCurrentProcess
    process.restype = wintypes.HANDLE
    get = ctypes.windll.psapi.GetProcessMemoryInfo
    get.argtypes = [wintypes.HANDLE, ctypes.POINTER(_Counters), wintypes.DWORD]
    get(process(), ctypes.byref(c), c.cb)
    return c.peak_ws / 2 ** 20


def _watch(min_free: float) -> None:
    while True:
        free = free_gb()
        if free < min_free:
            print(f"STOPPED ITSELF: free memory {free:.2f} GB is below {min_free} GB. Peak use {peak_mb():.0f} MB.", flush=True)
            os._exit(EXIT_LOW_MEMORY)
        time.sleep(2)


def start(min_free: float = MIN_FREE_GB) -> None:
    current = ctypes.windll.kernel32.GetCurrentProcess
    current.restype = wintypes.HANDLE
    set_priority = ctypes.windll.kernel32.SetPriorityClass
    set_priority.argtypes = [wintypes.HANDLE, wintypes.DWORD]
    set_priority(current(), BELOW_NORMAL)
    threading.Thread(target=_watch, args=(min_free,), daemon=True).start()
