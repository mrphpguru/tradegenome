import ctypes
from ctypes import wintypes

user32 = ctypes.windll.user32


def find_chrome_windows():
    windows = []

    @ctypes.WINFUNCTYPE(ctypes.c_bool, wintypes.HWND, wintypes.LPARAM)
    def callback(hwnd, _):
        if not user32.IsWindowVisible(hwnd):
            return True

        length = user32.GetWindowTextLengthW(hwnd)

        if length == 0:
            return True

        title = ctypes.create_unicode_buffer(length + 1)
        user32.GetWindowTextW(hwnd, title, length + 1)

        if "Chrome" in title.value:
            windows.append((hwnd, title.value))

        return True

    user32.EnumWindows(callback, 0)

    return windows


if __name__ == "__main__":
    for hwnd, title in find_chrome_windows():
        print(f"HWND={hwnd} | {title}")