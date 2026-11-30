<?php

namespace App\Domain\BrokerFeed\Credentials;

/**
 * Every API key the product uses, and where it lives (docs/api-work/19_BROKER_CONNECTIONS.md). `managed` keys are kept
 * in TradeGenome (phase 1: CoinDCX); the others are listed with the file they still live in until their phase.
 */
final class CredentialCatalog
{
    /** @return array<string, array{label: string, used_for: string, fields: array<string, string>, ip_bound: bool, managed: bool, env: string, health: ?string}> */
    public static function slots(): array
    {
        return [
            'coindcx_read' => ['label' => 'CoinDCX · read key', 'used_for' => 'Balances, positions, orders, the account ledger',
                'fields' => ['key' => 'API key', 'secret' => 'API secret'], 'ip_bound' => true, 'managed' => true,
                'env' => 'bots/tradegenome_sentinel/.env (COINDCX_API_KEY / SECRET)', 'health' => 'read'],
            'coindcx_trade' => ['label' => 'CoinDCX · trade key', 'used_for' => 'Place SL, Close, trailing SL, ▶ Place',
                'fields' => ['key' => 'API key', 'secret' => 'API secret'], 'ip_bound' => true, 'managed' => true,
                'env' => 'bots/tradegenome_sentinel/.env (COINDCX_TRADE_KEY / SECRET)', 'health' => 'trade'],
            'smartapi' => ['label' => 'Angel One SmartAPI', 'used_for' => 'Bars, futures quotes, option chains (primary feed)',
                'fields' => [], 'ip_bound' => true, 'managed' => false, 'env' => 'Laravel .env (SMARTAPI_*) · moves in phase 2', 'health' => null],
            'kotak' => ['label' => 'Kotak Neo', 'used_for' => 'Quotes, option chains, positions',
                'fields' => [], 'ip_bound' => false, 'managed' => false, 'env' => 'sidecar/.env (KOTAK_*) · moves in phase 3', 'health' => null],
            'fyers' => ['label' => 'Fyers', 'used_for' => 'Bars and option chains (backup)',
                'fields' => [], 'ip_bound' => false, 'managed' => false, 'env' => 'sidecar/.env + Laravel .env (FYERS_*) · moves in phase 2–3', 'health' => null],
            'twelvedata' => ['label' => 'TwelveData', 'used_for' => 'Spare market data',
                'fields' => [], 'ip_bound' => false, 'managed' => false, 'env' => 'Laravel .env (TWELVEDATA_API_KEY) · moves in phase 2', 'health' => null],
            'telegram' => ['label' => 'Telegram bots (trade, ops, Lens)', 'used_for' => 'Alerts and buttons',
                'fields' => [], 'ip_bound' => false, 'managed' => false, 'env' => 'bots/tradegenome_sentinel/.env (SENTINEL_*_TOKEN) · moves in phase 3', 'health' => null],
        ];
    }

    public static function managed(string $slot): ?array
    {
        $s = self::slots()[$slot] ?? null;

        return $s !== null && $s['managed'] ? $s : null;
    }
}
