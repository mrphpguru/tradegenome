<?php

namespace App\Domain\BrokerFeed\Services;

use InvalidArgumentException;

/**
 * RFC 6238 TOTP from a base32 secret. Pure and deterministic — given a
 * secret and a timestamp it always returns the same code, which is what
 * makes the SmartAPI login automatable with no daily OTP.
 */
final class TotpGenerator
{
    public function generate(string $base32Secret, ?int $timestamp = null, int $digits = 6, int $period = 30): string
    {
        $key = $this->base32Decode($base32Secret);

        if ($key === '') {
            throw new InvalidArgumentException('Empty or invalid TOTP secret.');
        }

        $counter = intdiv($timestamp ?? time(), $period);
        $binCounter = pack('N*', 0) . pack('N*', $counter);

        $hash = hash_hmac('sha1', $binCounter, $key, true);
        $offset = ord($hash[strlen($hash) - 1]) & 0x0f;

        $truncated = (
            ((ord($hash[$offset]) & 0x7f) << 24)
            | ((ord($hash[$offset + 1]) & 0xff) << 16)
            | ((ord($hash[$offset + 2]) & 0xff) << 8)
            | (ord($hash[$offset + 3]) & 0xff)
        );

        $code = $truncated % (10 ** $digits);

        return str_pad((string) $code, $digits, '0', STR_PAD_LEFT);
    }

    private function base32Decode(string $secret): string
    {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $secret = preg_replace('/[^A-Z2-7]/', '', strtoupper($secret)) ?? '';

        if ($secret === '') {
            return '';
        }

        $bits = '';
        for ($i = 0, $len = strlen($secret); $i < $len; $i++) {
            $bits .= str_pad(decbin(strpos($alphabet, $secret[$i])), 5, '0', STR_PAD_LEFT);
        }

        $bytes = '';
        for ($i = 0, $len = strlen($bits); $i + 8 <= $len; $i += 8) {
            $bytes .= chr(bindec(substr($bits, $i, 8)));
        }

        return $bytes;
    }
}
