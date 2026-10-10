"""Phase 7 — Learning Profile window: the profile text from the learning log (read-only), with section headings."""
from __future__ import annotations

from pathlib import Path

from bots.xau_screenshot.coach.profile import LOG, MIN_ATTEMPTS, build_profile, profile_lines

INK, MUTED, BG, WARN_BG = "#1f2a36", "#5f6b76", "#f7f9fb", "#fdf2e0"
BANNER = ("LEARNING PROFILE — counts of your logged answers only. It describes past answers; it does not grade you "
          "as a trader or predict anything.")


class ProfileWindow:
    def __init__(self, root, log_path: Path = LOG) -> None:
        import tkinter as tk

        self.tk = tk
        self.log_path = log_path
        top = self.top = tk.Toplevel(root)
        top.title("Learning Profile · from your learning log, read-only")
        top.geometry("760x700")
        top.minsize(520, 400)
        top.configure(bg=BG)
        tk.Label(top, text=BANNER, font=("Segoe UI", 9, "bold"), fg="#7a4a00", bg=WARN_BG, anchor="w", justify="left",
                 padx=10, pady=6, wraplength=730).pack(fill="x")
        head = tk.Frame(top, bg=BG)
        head.pack(fill="x", padx=12, pady=(6, 0))
        self.gate = tk.Label(head, anchor="w", font=("Segoe UI", 10, "bold"), fg=INK, bg=BG)
        self.gate.pack(side="left")
        tk.Button(head, text="Close", command=top.destroy).pack(side="right")
        tk.Button(head, text="Refresh", command=self.load).pack(side="right", padx=4)
        frame = tk.Frame(top, bg=BG)
        frame.pack(fill="both", expand=True, padx=12, pady=8)
        self.text = tk.Text(frame, font=("Segoe UI", 10), wrap="word", bg="white", relief="flat", padx=10, pady=8)
        scroll = tk.Scrollbar(frame, command=self.text.yview)
        self.text.configure(yscrollcommand=scroll.set)
        scroll.pack(side="right", fill="y")
        self.text.pack(side="left", fill="both", expand=True)
        self.text.tag_configure("heading", font=("Segoe UI", 10, "bold"), foreground=INK, spacing1=6)
        self.text.tag_configure("muted", foreground=MUTED)
        self.load()

    def load(self) -> None:
        self.profile = p = build_profile(self.log_path)
        n = len(p.graded)
        self.gate.configure(text=f"{n} graded attempts — minimum {MIN_ATTEMPTS} "
                                 + ("reached" if p.enough else f"not reached ({MIN_ATTEMPTS - n} to go)"))
        self.text.configure(state="normal")
        self.text.delete("1.0", "end")
        for line in profile_lines(p):
            tag = "heading" if line and not line.startswith("  ") and line.rstrip().endswith(":") else \
                "muted" if line.startswith("Every figure") or line.startswith("The profile appears") else ()
            self.text.insert("end", line + "\n", tag)
        self.text.configure(state="disabled")  # read-only; selection and copy still work
