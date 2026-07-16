from engine.broker.smart import SmartBroker

print("Connecting...")

broker = SmartBroker()
client = broker.connect()

if client:
    print("✅ Broker Connected")
else:
    print("❌ Connection Failed")