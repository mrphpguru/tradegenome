from engine.broker.manager import BrokerManager

manager = BrokerManager()

broker = manager.broker()

print(type(broker).__name__)