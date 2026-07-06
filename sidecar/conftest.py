"""Put the sidecar root on sys.path so tests can import top-level modules
(candle_aggregator, neo_client, config) regardless of how pytest is invoked."""
import os
import sys

sys.path.insert(0, os.path.dirname(__file__))
