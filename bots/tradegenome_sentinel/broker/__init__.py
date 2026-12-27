"""Brokers for NSE and MCX orders (doc 115). Every broker is one class with the same calls, so auto/legs.py never knows
which one it talks to; a new broker (Fyers next, Dhan later) is a new file here and nothing else changes.

  contract(leg, underlying, size)  the leg's own contract at this broker: {token, symbol, segment, lot, tick}
  quotes(contracts)                token → {bid, ask, ltp}
  place(order)                     order number; Refused = a clear no; Unknown = no clear answer (never send again, read)
  cancel(order_id)
  orders()                         the day's orders: {order_id, token, side, quantity, price, filled, avg, state, why}
  positions()                      token → net quantity
  orders_on()                      the broker's own order switch
  funds()                          rupees free for new trades
"""


class Refused(RuntimeError):
    """The broker said no: nothing is at the exchange."""


class Unknown(RuntimeError):
    """No clear answer: the order may exist. Read the order book, never send it again."""
