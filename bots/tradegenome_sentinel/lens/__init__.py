"""TradeGenome Lens (docs/AiBot/TradeGenomeSentinel/97_ASK_BOT.md): the evening tea bot. The trader asks in his own
words and gets two to four calm sentences about his account, his trading, the market and his strategies.

Pull only: it never messages first. Read-only by construction: nothing here imports order, PIN, close, trail or SL
code (tests/test_sentinel_lens.py fails the build if it does). Every number is read from its owner (the Laravel
journal and account, the strategy tracker, the decisions record, the viewers' bias) and placed into fixed sentences.

    understand.py   the question → a topic + details (keywords now; an AI later, same output)
    facts.py        one fact sheet per topic, read from the owners
    words.py        the fact sheet → sentences
    __main__.py     the Telegram loop (its own bot token, the owner's chat only)
"""
