from engine.broker.smart import SmartBroker


class BrokerManager:

    def __init__(self):
        self._broker = SmartBroker()

    def broker(self):
        return self._broker