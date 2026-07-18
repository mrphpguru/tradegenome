from SmartApi import SmartConnect
from pyotp import TOTP

from config import (
    API_KEY,
    CLIENT_CODE,
    PIN,
    TOTP_SECRET,
)


class SmartBroker:
    def __init__(self):
        self.client = None

    def connect(self):
        self.client = SmartConnect(api_key=API_KEY)

        session = self.client.generateSession(
            CLIENT_CODE,
            PIN,
            TOTP(TOTP_SECRET).now()
        )

        if not session["status"]:
            raise Exception("Smart API login failed.")

        return self.client