from core.data.market_data_service import MarketDataService

print("Testing Market Data Service...")

service = MarketDataService()

if service.is_connected():
    print("✅ Market Data Service Ready")
else:
    print("❌ Connection Failed")