import ctypes
import time
from ctypes import wintypes
from datetime import datetime
from pathlib import Path

from PIL import ImageGrab
from pywinauto import Desktop


OUTPUT_DIR = (
    Path(__file__).resolve().parents[3]
    / "storage"
    / "bot-captures"
)

COIN_DCX_TEXT = "CoinDCX"
CHROME_TITLE_SUFFIX = " - Google Chrome"
ACTIVATION_TIMEOUT_SECONDS = 5.0

user32 = ctypes.windll.user32


def _window_title(hwnd):
    length = user32.GetWindowTextLengthW(hwnd)

    if length == 0:
        return ""

    title = ctypes.create_unicode_buffer(length + 1)
    user32.GetWindowTextW(hwnd, title, length + 1)

    return title.value


def _chrome_windows():
    windows = []

    @ctypes.WINFUNCTYPE(ctypes.c_bool, wintypes.HWND, wintypes.LPARAM)
    def callback(hwnd, _):
        if user32.IsWindowVisible(hwnd) and _window_title(hwnd).endswith(CHROME_TITLE_SUFFIX):
            windows.append(hwnd)

        return True

    user32.EnumWindows(callback, 0)

    return windows


def _coindcx_tab(hwnd):
    chrome = Desktop(backend="uia").window(handle=hwnd)

    for tab in chrome.descendants(control_type="TabItem"):
        if COIN_DCX_TEXT.lower() in tab.window_text().lower():
            return tab

    return None


def find_chrome_window():
    """The Chrome window that has a CoinDCX tab, whichever tab is currently active."""
    for hwnd in _chrome_windows():
        if _coindcx_tab(hwnd) is not None:
            return hwnd

    raise RuntimeError("No Chrome window with a CoinDCX tab found")


def _coindcx_is_active(hwnd):
    return (
        COIN_DCX_TEXT.lower() in _window_title(hwnd).lower()
        and user32.GetForegroundWindow() == hwnd
    )


def activate_coindcx_tab(hwnd):
    """Select the CoinDCX tab (the only browser interaction) and verify it is in front."""
    chrome = Desktop(backend="uia").window(handle=hwnd)

    chrome.set_focus()
    time.sleep(1)

    tab = _coindcx_tab(hwnd)

    if tab is None:
        raise RuntimeError("CoinDCX tab not found")

    title = tab.window_text()
    tab.click_input()

    deadline = time.monotonic() + ACTIVATION_TIMEOUT_SECONDS

    while time.monotonic() < deadline:
        if _coindcx_is_active(hwnd):
            # Give the chart a moment to repaint after the tab switch.
            time.sleep(1.5)
            return title

        time.sleep(0.25)

    raise RuntimeError(
        f"CoinDCX tab did not become active (window title: {_window_title(hwnd)!r})"
    )


def capture_chrome(hwnd):
    if not _coindcx_is_active(hwnd):
        raise RuntimeError("CoinDCX is not the active foreground tab; refusing to capture")

    rect = wintypes.RECT()

    if not user32.GetWindowRect(hwnd, ctypes.byref(rect)):
        raise RuntimeError("Could not get Chrome window bounds")

    OUTPUT_DIR.mkdir(parents=True, exist_ok=True)

    timestamp = datetime.now().strftime("%Y%m%d_%H%M%S")
    output_path = OUTPUT_DIR / f"xau_{timestamp}.png"

    image = ImageGrab.grab(
        bbox=(rect.left, rect.top, rect.right, rect.bottom)
    )

    image.save(output_path)

    return output_path, image.size


def capture_coindcx():
    hwnd = find_chrome_window()

    tab_title = activate_coindcx_tab(hwnd)

    path, size = capture_chrome(hwnd)

    return path, size, tab_title


if __name__ == "__main__":
    path, size, tab_title = capture_coindcx()

    print(f"CoinDCX tab: {tab_title}")
    print(f"Screenshot saved: {path}")
    print(f"Image size: {size}")
