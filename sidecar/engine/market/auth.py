from SmartApi import SmartConnect
from pyotp import TOTP

from config import (
    API_KEY,
    CLIENT_CODE,
    PIN,
    TOTP_SECRET,
)

print("Connecting to Smart API...")

smart = SmartConnect(api_key=API_KEY)

session = smart.generateSession(
    CLIENT_CODE,
    PIN,
    TOTP(TOTP_SECRET).now()
)

if session["status"]:
    print("✅ Login Successful")
else:
    print("❌ Login Failed")
    print(session)