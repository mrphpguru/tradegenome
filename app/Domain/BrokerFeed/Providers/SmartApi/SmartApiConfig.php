<?php

namespace App\Domain\BrokerFeed\Providers\SmartApi;

/**
 * Typed view over config('brokerfeed.smartapi') + client_context, so the
 * client and authenticator never reach for env() or array keys directly.
 */
final readonly class SmartApiConfig
{
    public function __construct(
        public string $base,
        public string $apiKey,
        public string $clientCode,
        public string $mpin,
        public string $totpSecret,
        public string $localIp,
        public string $publicIp,
        public string $mac,
        public string $historicalApiKey = '',
        public string $marketApiKey = '',
    ) {}

    public static function fromConfig(): self
    {
        $api = (array) config('brokerfeed.smartapi', []);
        $ctx = (array) config('brokerfeed.client_context', []);

        return new self(
            base: rtrim((string) ($api['base'] ?? ''), '/'),
            apiKey: (string) ($api['api_key'] ?? ''),
            clientCode: (string) ($api['client_code'] ?? ''),
            mpin: (string) ($api['mpin'] ?? ''),
            totpSecret: (string) ($api['totp_secret'] ?? ''),
            localIp: (string) ($ctx['local_ip'] ?? '127.0.0.1'),
            publicIp: (string) ($ctx['public_ip'] ?? '127.0.0.1'),
            mac: (string) ($ctx['mac'] ?? '00:00:00:00:00:00'),
            historicalApiKey: (string) ($api['historical_api_key'] ?? ''),
            marketApiKey: (string) ($api['market_api_key'] ?? ''),
        );
    }

    /** X-PrivateKey for the Historical Data API; falls back to the main key when unset. */
    public function historicalKey(): string
    {
        return $this->historicalApiKey !== '' ? $this->historicalApiKey : $this->apiKey;
    }

    /**
     * X-PrivateKey for the Market Data API. Angel binds market-feed (and historical)
     * entitlement to the app key used AT LOGIN — the trading/connect key is rejected with
     * "Invalid API Key". One "data" key serves both market + historical, so this defaults to
     * the historical (data) key; an explicit market_api_key overrides only if you split them.
     */
    public function marketKey(): string
    {
        return $this->marketApiKey !== '' ? $this->marketApiKey : $this->historicalKey();
    }
}
