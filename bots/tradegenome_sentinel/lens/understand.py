"""A question in the trader's own words → (topic, details). Keyword rules for now; an AI router can replace this later
with the same output, so nothing else changes (doc 97 §5 step 1). Unknown questions get the topic "help"."""
from __future__ import annotations

import re
from dataclasses import dataclass, field

from bots.tradegenome_sentinel.status.now import WORDS as MARKET_WORDS

# the ten categories (GPT's list, doc 97 §10): button text → topic
CATEGORIES = [("01 Daily review", "day"), ("02 Trade analysis", "trades"), ("03 Missed chances", "missed"),
              ("04 Behaviour", "behaviour"), ("05 P&L", "pnl"), ("06 Strategies", "strategies"),
              ("07 Account & risk", "account"), ("08 Instruments", "instruments"), ("09 Time & sessions", "time"),
              ("10 Learning", "learning")]
BUTTON = {label.lower(): topic for label, topic in CATEGORIES}

STRATEGY_WORDS = {"ema5": "ema5", "ema 5": "ema5", "snap": "ema5", "snapback": "ema5", "ema buy": "emabuy", "emabuy": "emabuy",
                  "ema34": "emabuy", "fvg": "ngfvg", "choch": "ngfvg", "trendline": "trend200", "trend200": "trend200",
                  "ema200": "trend200", "f1": "trend200", "asia box": "asiabo", "asiabo": "asiabo", "asia": "asiabo", "asia sweep": "asiafvg", "asiafvg": "asiafvg", "sweep fvg": "asiafvg",
                  "news bracket": "newsbr", "newsbr": "newsbr", "bracket": "newsbr"}
# first match wins; more specific topics first
RULES: list[tuple[str, tuple[str, ...]]] = [
    ("help", ("help", "what can you", "what do you know", "/start")),
    ("review", ("weekly review", "week review", "review", "deviat", "what deviated", "how did my strategies")),
    ("learning", ("work on", "improve", "learn", "better at", "what should i")),
    ("missed", ("miss", "left", "skipped", "opportunit", "didn't take", "did not take")),
    ("behaviour", ("behaviour", "behavior", "discipline", "follow my rule", "followed", "rule")),
    ("time", ("session", "what time", "which hour", "hours", "time of day", "timing")),
    ("instruments", ("instrument", "by market", "which market", "markets did")),
    ("trades", ("last trade", "recent", "executions", "my trades", "trade list", "last 20", "show my")),
    ("account", ("account", "balance", "capital", "money", "wallet", "fees", "funding", "deposit", "withdraw", "risk")),
    ("strategies", ("strateg", "backtest", "expected", "paper", "rule doing")),
    ("day", ("yesterday", "today", "daily", "how was", "my day")),
    ("pnl", ("p&l", "pnl", "profit", "loss", "made", "earn", "result", "performance", "trading saying", "my trading",
             "and my trading", "how am i doing", "how did i do")),
    ("overview", ("how are things", "how is it going", "how's it going", "hows it going", "status", "overall", "summary",
                  "how are we", "how is everything", "how are things going")),
    ("market", ("market", "bias", "trend", "what did", "doing", "price")),
]
PERIODS = [("today", "today"), ("yesterday", "yesterday"), ("this week", "week"), ("last week", "last_week"), ("week", "week"),
           ("last month", "last_month"), ("month", "month"), ("quarter", "quarter"), ("year", "year"),
           ("all time", "all"), ("ever", "all"), ("since start", "all")]


@dataclass
class Ask:
    topic: str
    period: str | None = None
    markets: list[str] = field(default_factory=list)
    strategy: str | None = None


def _has(text: str, word: str) -> bool:
    if word.startswith("/") or not word[0].isalnum():
        return word in text
    return re.search(rf"(?<![a-z0-9]){re.escape(word)}", text) is not None


def understand(text: str) -> Ask:
    t = " ".join((text or "").lower().replace("’", "'").split())
    if t in BUTTON:
        return Ask(BUTTON[t])
    markets = list(dict.fromkeys(MARKET_WORDS[w] for w in re.findall(r"[a-z]+", t) if w in MARKET_WORDS))
    strategy = next((v for k, v in STRATEGY_WORDS.items() if _has(t, k)), None)
    period = next((v for k, v in PERIODS if _has(t, k)), None)
    topic = next((name for name, words in RULES if any(_has(t, w) for w in words)), None)
    if strategy and topic in (None, "market", "pnl", "overview", "day"):
        topic = "strategies"
    if topic is None:
        topic = "market" if markets else "help"
    if topic == "market" and not markets and not _has(t, "market"):
        topic = "help"
    return Ask(topic, period, markets, strategy)
