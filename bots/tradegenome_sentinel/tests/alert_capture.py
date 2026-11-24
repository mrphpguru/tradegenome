"""Test helper: what reaches the phone under the card rule (alerts/cards.py). Every Telegram message the loop posts
(a new card, or a step under it) is appended to the returned list as its text; plain alerts too (notify.send).
`posts` keeps each message's details: text, silent, reply_to, buttons; `edits` the card edits."""
import itertools


def capture(monkeypatch, notify):
    sent, posts, edits = [], [], []
    ids = itertools.count(1000)

    def post(text, buttons=None, reply_to=None, silent=False, bot="trade"):
        sent.append(text)
        posts.append({"text": text, "silent": silent, "reply_to": reply_to, "buttons": buttons})
        return "sent", next(ids)

    def edit(message_id, text, buttons=None, bot="trade"):
        edits.append({"id": message_id, "text": text, "buttons": buttons})
        return "edited"

    def send(title, text, url, channels=("push", "telegram"), buttons=None, bot="trade"):
        sent.append(text)
        return {c: "sent" for c in channels}

    monkeypatch.setattr(notify, "telegram_post", post)
    monkeypatch.setattr(notify, "telegram_edit", edit)
    monkeypatch.setattr(notify, "telegram_delete", lambda mid: "deleted")
    monkeypatch.setattr(notify, "push", lambda title, text, url, tag=None: "off")
    monkeypatch.setattr(notify, "send", send)
    capture.posts, capture.edits = posts, edits
    return sent
