<?php

namespace App\Support;

/**
 * Time-based one-time codes (RFC 6238), as shown by Google Authenticator, Microsoft Authenticator, 1Password and
 * the like: six digits, a new one every 30 seconds, from a secret shared once at setup.
 */
class Totp
{
    private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    private const PERIOD = 30;

    private const DIGITS = 6;

    /** A new 160-bit secret in base32, the form authenticator apps accept. */
    public static function generateSecret(): string
    {
        return self::base32Encode(random_bytes(20));
    }

    public static function currentStep(): int
    {
        return intdiv(now()->getTimestamp(), self::PERIOD);
    }

    public static function codeAt(string $secret, int $step): string
    {
        $hash = hash_hmac('sha1', pack('J', $step), self::base32Decode($secret), true);
        $offset = ord($hash[19]) & 0x0F;
        $number = unpack('N', substr($hash, $offset, 4))[1] & 0x7FFFFFFF;

        return str_pad((string) ($number % 10 ** self::DIGITS), self::DIGITS, '0', STR_PAD_LEFT);
    }

    /**
     * The time step this code belongs to, or null if it is wrong. One step either side is allowed, because phone
     * clocks drift and people type slowly.
     */
    public static function matchingStep(string $secret, string $code): ?int
    {
        $now = self::currentStep();

        foreach ([$now, $now - 1, $now + 1] as $step) {
            if (hash_equals(self::codeAt($secret, $step), $code)) {
                return $step;
            }
        }

        return null;
    }

    /** The link an authenticator app on the same device opens to add the account. */
    public static function uri(string $secret, string $account, string $issuer): string
    {
        return 'otpauth://totp/'.rawurlencode($issuer).':'.rawurlencode($account).'?'.http_build_query(
            ['secret' => $secret, 'issuer' => $issuer],
            encoding_type: PHP_QUERY_RFC3986,
        );
    }

    public static function base32Encode(string $bytes): string
    {
        $bits = '';
        foreach (str_split($bytes) as $byte) {
            $bits .= str_pad(decbin(ord($byte)), 8, '0', STR_PAD_LEFT);
        }

        return implode('', array_map(fn (string $chunk) => self::ALPHABET[bindec(str_pad($chunk, 5, '0'))], str_split($bits, 5)));
    }

    private static function base32Decode(string $secret): string
    {
        $bits = '';
        foreach (str_split($secret) as $character) {
            $bits .= str_pad(decbin((int) strpos(self::ALPHABET, $character)), 5, '0', STR_PAD_LEFT);
        }

        return implode('', array_map(fn (string $chunk) => chr(bindec($chunk)), array_filter(str_split($bits, 8), fn (string $chunk) => strlen($chunk) === 8)));
    }
}
