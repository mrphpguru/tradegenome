<?php

namespace App\Domain\BrokerFeed\Providers\SmartApi;

use App\Domain\BrokerFeed\Exceptions\BrokerAuthException;
use App\Domain\BrokerFeed\Exceptions\BrokerFeedException;
use GuzzleHttp\Handler\CurlHandler;
use Illuminate\Contracts\Redis\LimiterTimeoutException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;
use Throwable;

/**
 * Low-level authenticated HTTP against SmartAPI. Builds the required header
 * set, unwraps the `{status, message, errorcode, data}` envelope, and never
 * logs token material. Uses the Http facade so tests can fake it.
 */
final class SmartApiClient
{
    private const TIMEOUT = 20;

    /** A new connection to Angel takes 1-10 s when its route drops packets; a reused one does not (see http()). */
    private const CONNECT_TIMEOUT = 5;

    /** One curl handler per process: its handles keep the TCP + TLS connection to Angel open between requests. */
    private static ?CurlHandler $handler = null;

    public function __construct(private readonly SmartApiConfig $config) {}

    /**
     * Wait for a slot in the limiter every process shares (docs/api-work/17): separate capture runs, the bar sync and
     * the backfill each paced themselves, but together they reached SmartAPI's 10 a second and got HTTP 403 (23 Nov).
     * A request that would exceed the group's rate waits instead of being refused. Redis unavailable → no shared
     * limiter (never a lost request because of the limiter itself).
     */
    private function permit(string $group): void
    {
        if (! config('brokerfeed.smartapi.shared_limiter', true)) {
            return;
        }
        $perSecond = (int) (config("brokerfeed.smartapi.per_second.{$group}") ?? 3);
        try {
            Redis::throttle("smartapi:limit:{$group}")->allow(max(1, $perSecond))->every(1)->block(20)->then(fn () => true);
        } catch (LimiterTimeoutException) {
            throw new BrokerFeedException("SmartAPI {$group}: waited 20 s for our own rate limit (too many requests queued)");
        } catch (Throwable) {
            // Redis down: go on without the shared limiter
        }
    }

    /**
     * Every request goes through one shared curl handler, so the connection to Angel is opened once per process and
     * reused (keep-alive). 7 Dec 2026 from 17:30 IST: Angel's endpoint answered a NEW connection in 1-10 s (dropped
     * SYNs, slow TLS; other brokers fine). A fresh connection for each of the ~40 quote calls an MCX capture makes took
     * the run from ~20 s to 100-130 s, so withoutOverlapping skipped every other minute (NATURALGAS / CRUDEOIL /
     * GOLD / SILVER chains lost). Measured from the T40 that evening: 20 calls fresh 38.8 s, reused 6.6 s.
     * Reads (quotes, candles) are retried once on a connection failure: a quote is safe to ask for twice.
     *
     * @param  array<string, string>  $headers
     */
    private function http(array $headers, bool $retry = false): PendingRequest
    {
        $request = Http::withHeaders($headers)
            ->setHandler(self::$handler ??= new CurlHandler())
            ->connectTimeout(self::CONNECT_TIMEOUT)
            ->timeout(self::TIMEOUT);

        // throw: false keeps an HTTP error a Response (unwrap() reports it as before); only a connection failure retries
        return $retry ? $request->retry(2, 200, fn ($e) => $e instanceof ConnectionException, throw: false) : $request;
    }

    /**
     * @return array<string, mixed> the `data` payload (jwtToken, refreshToken, feedToken)
     */
    public function loginByPassword(string $totp, ?string $privateKey = null): array
    {
        $this->permit('login');
        $response = $this->http($this->baseHeaders($privateKey))
            ->post($this->url('/rest/auth/angelbroking/user/v1/loginByPassword'), [
                'clientcode' => $this->config->clientCode,
                'password'   => $this->config->mpin,
                'totp'       => $totp,
            ]);

        return $this->unwrap($response, 'login');
    }

    /**
     * @return array<string, mixed>
     */
    public function generateTokens(string $jwtToken, string $refreshToken): array
    {
        $response = $this->http($this->authHeaders($jwtToken))
            ->post($this->url('/rest/auth/angelbroking/jwt/v1/generateTokens'), [
                'refreshToken' => $refreshToken,
            ]);

        return $this->unwrap($response, 'refresh');
    }

    /**
     * @return array<string, mixed>
     */
    public function getProfile(string $jwtToken): array
    {
        $response = $this->http($this->authHeaders($jwtToken))
            ->get($this->url('/rest/secure/angelbroking/user/v1/getProfile'));

        return $this->unwrap($response, 'profile');
    }

    /**
     * Day position book — net position per symbol with realised P&L.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getPositionBook(string $jwtToken): array
    {
        $response = $this->http($this->authHeaders($jwtToken))
            ->get($this->url('/rest/secure/angelbroking/order/v1/getPosition'));

        return $this->unwrapList($response, 'positions');
    }

    /**
     * Trade book — individual executed fills for the day.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getTradeBook(string $jwtToken): array
    {
        $response = $this->http($this->authHeaders($jwtToken))
            ->get($this->url('/rest/secure/angelbroking/order/v1/getTradeBook'));

        return $this->unwrapList($response, 'tradebook');
    }

    /**
     * Historical OHLCV candles. `data` is a list of [timestamp, open, high, low,
     * close, volume] rows. Requires the Historical Data API tier on the key.
     *
     * @return array<int, array<int, mixed>>
     */
    public function getCandleData(
        string $jwtToken,
        string $exchange,
        string $symbolToken,
        string $interval,
        string $fromDate,
        string $toDate,
    ): array {
        // Historical Data is a separate SmartAPI app, so its X-PrivateKey may differ
        // from the login/feeds key (falls back to the main key when not configured).
        $this->permit('candles');
        $response = $this->http($this->authHeaders($jwtToken, $this->config->historicalKey()), retry: true)
            ->post($this->url('/rest/secure/angelbroking/historical/v1/getCandleData'), [
                'exchange'    => $exchange,
                'symboltoken' => $symbolToken,
                'interval'    => $interval,
                'fromdate'    => $fromDate,
                'todate'      => $toDate,
            ]);

        return $this->unwrapList($response, 'candles');
    }

    /**
     * Live market-data quote (LTP/OHLC/FULL). FULL mode carries opnInterest + tradeVolume,
     * which the option-chain capture needs. `exchangeTokens` groups symbol tokens by SmartAPI
     * exchange, e.g. ['NFO' => ['12345', …], 'MCX' => […]]. `data` is {fetched: [...], unfetched: [...]}.
     *
     * @param  array<string, array<int, string>>  $exchangeTokens
     * @return array<string, mixed>
     */
    public function getMarketData(string $jwtToken, string $mode, array $exchangeTokens, ?string $privateKey = null): array
    {
        // Market Data is entitled to the data app key (which may differ from the login key),
        // so it carries its own X-PrivateKey — same arrangement as getCandleData.
        $this->permit('quotes');
        $response = $this->http($this->authHeaders($jwtToken, $privateKey), retry: true)
            ->post($this->url('/rest/secure/angelbroking/market/v1/quote/'), [
                'mode'           => $mode,
                'exchangeTokens' => $exchangeTokens,
            ]);

        return $this->unwrap($response, 'marketData');
    }

    /**
     * Several quote requests at once (one per batch of at most 50 tokens), answers in the batches' order: the `data`
     * payload, or the Throwable that batch failed with. 7 Dec 2026 evening: Angel answered each quote call in 2-18 s
     * (its side: no limiter wait, same connection, other brokers fine). An MCX capture asks ~40 of them; one after
     * another the run took 100-130 s and the scheduler skipped every other minute. Asked together, a chain costs one
     * slow answer. Each batch still takes a slot of the shared per-second limit first, so the rate stays inside Angel's.
     *
     * @param  list<array<string, array<int, string>>>  $batches
     * @return array<int, array<string, mixed>|Throwable>
     */
    public function getMarketDataMany(string $jwtToken, string $mode, array $batches, ?string $privateKey = null): array
    {
        foreach ($batches as $_) {
            $this->permit('quotes');
        }
        $headers = $this->authHeaders($jwtToken, $privateKey);
        $url = $this->url('/rest/secure/angelbroking/market/v1/quote/');
        $responses = Http::pool(fn (Pool $pool) => array_map(
            fn ($i) => $pool->as('b'.$i)->withHeaders($headers)
                ->connectTimeout(self::CONNECT_TIMEOUT)->timeout(self::TIMEOUT)
                ->post($url, ['mode' => $mode, 'exchangeTokens' => $batches[$i]]),
            array_keys($batches),
        ));

        $out = [];
        foreach (array_keys($batches) as $i) {
            $r = $responses['b'.$i] ?? null;
            try {
                if ($r instanceof Throwable) {
                    throw $r;
                }
                if (! $r instanceof Response) {
                    throw new BrokerFeedException('SmartAPI marketData: no answer');
                }
                $out[$i] = $this->unwrap($r, 'marketData');
            } catch (Throwable $e) {
                $out[$i] = $e;
            }
        }

        return $out;
    }

    public function logout(string $jwtToken): void
    {
        $this->http($this->authHeaders($jwtToken))
            ->post($this->url('/rest/secure/angelbroking/user/v1/logout'), [
                'clientcode' => $this->config->clientCode,
            ]);
    }

    /**
     * @return array<string, string>
     */
    private function baseHeaders(?string $privateKey = null): array
    {
        return [
            'Content-Type'    => 'application/json',
            'Accept'          => 'application/json',
            'X-UserType'      => 'USER',
            'X-SourceID'      => 'WEB',
            'X-ClientLocalIP' => $this->config->localIp,
            'X-ClientPublicIP' => $this->config->publicIp,
            'X-MACAddress'    => $this->config->mac,
            'X-PrivateKey'    => $privateKey ?? $this->config->apiKey,
        ];
    }

    /**
     * @return array<string, string>
     */
    private function authHeaders(string $jwtToken, ?string $privateKey = null): array
    {
        return ['Authorization' => 'Bearer ' . $jwtToken] + $this->baseHeaders($privateKey);
    }

    private function url(string $path): string
    {
        return $this->config->base . $path;
    }

    /**
     * @return array<string, mixed>
     */
    private function unwrap(Response $response, string $operation): array
    {
        if ($response->failed()) {
            throw new BrokerFeedException("SmartAPI {$operation} transport error (HTTP {$response->status()}).");
        }

        $json = $response->json();

        if (($json['status'] ?? false) !== true) {
            $message = $json['message'] ?? 'unknown error';
            $code = $json['errorcode'] ?? '';

            throw new BrokerAuthException("SmartAPI {$operation} failed: {$message} [{$code}]");
        }

        return (array) ($json['data'] ?? []);
    }

    /**
     * Like unwrap(), but for list endpoints whose `data` is an array (or null
     * when there is nothing — e.g. no open positions, an empty trade book).
     *
     * @return array<int, array<string, mixed>>
     */
    private function unwrapList(Response $response, string $operation): array
    {
        if ($response->failed()) {
            throw new BrokerFeedException("SmartAPI {$operation} transport error (HTTP {$response->status()}).");
        }

        $json = $response->json();

        if (($json['status'] ?? false) !== true) {
            $message = $json['message'] ?? 'unknown error';
            $code = $json['errorcode'] ?? '';

            throw new BrokerFeedException("SmartAPI {$operation} failed: {$message} [{$code}]");
        }

        return array_values((array) ($json['data'] ?? []));
    }
}
