from core.broker.smart import SmartBroker

print("Connecting...")

broker = SmartBroker()
client = broker.connect()

print("✅ Broker Connected Successfully")