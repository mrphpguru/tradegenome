from dotenv import load_dotenv
import os

load_dotenv()

API_KEY = os.getenv("SMART_API_KEY")
CLIENT_CODE = os.getenv("SMART_CLIENT_CODE")
PIN = os.getenv("SMART_PIN")
TOTP_SECRET = os.getenv("SMART_TOTP_SECRET")