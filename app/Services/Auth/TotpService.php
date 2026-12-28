<?php

namespace App\Services\Auth;

/**
 * RFC 6238 Time-based One-Time Password (TOTP) generator and verifier.
 *
 * Uses Base32 secrets, HMAC-SHA1, 6-digit codes, 30-second time steps, and
 * constant-time comparison with ±1 step clock-skew tolerance.
 */
class TotpService
{
    private const BASE32_ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    private const PERIOD_SECONDS = 30;

    private const DIGITS = 6;

    /**
     * A new 128-bit key, as the 26 Base32 characters authenticator apps accept.
     */
    public function generateSecret(): string
    {
        $bits = '';
        foreach (str_split(random_bytes(16)) as $byte) {
            $bits .= str_pad(decbin(ord($byte)), 8, '0', STR_PAD_LEFT);
        }

        $secret = '';
        foreach (str_split($bits, 5) as $chunk) {
            $secret .= self::BASE32_ALPHABET[(int) bindec(str_pad($chunk, 5, '0'))];
        }

        return $secret;
    }

    /**
     * The address authenticator apps read from a QR code.
     */
    public function uri(string $secret, string $account, string $issuer): string
    {
        return 'otpauth://totp/'.rawurlencode($issuer).':'.rawurlencode($account)
            .'?secret='.$secret.'&issuer='.rawurlencode($issuer);
    }

    /**
     * Verify a 6-digit TOTP code against a Base32-encoded secret.
     */
    public function verify(string $secret, string $code, ?int $timestamp = null, int $window = 1): bool
    {
        $cleanCode = preg_replace('/\s+/', '', $code) ?? '';
        if (! preg_match('/^\d{6}$/', $cleanCode)) {
            return false;
        }

        $key = $this->decodeBase32($secret);
        if ($key === '') {
            return false;
        }

        $timeSlice = (int) floor(($timestamp ?? time()) / self::PERIOD_SECONDS);

        for ($offset = -$window; $offset <= $window; $offset++) {
            $expected = $this->codeForSlice($key, $timeSlice + $offset);
            if (hash_equals($expected, $cleanCode)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Generate a 6-digit TOTP code for a given Base32 secret and timestamp.
     */
    public function generate(string $secret, ?int $timestamp = null): string
    {
        $key = $this->decodeBase32($secret);
        $timeSlice = (int) floor(($timestamp ?? time()) / self::PERIOD_SECONDS);

        return $this->codeForSlice($key, $timeSlice);
    }

    private function codeForSlice(string $binaryKey, int $timeSlice): string
    {
        $packed = pack('N*', 0).pack('N*', $timeSlice);
        $hash = hash_hmac('sha1', $packed, $binaryKey, true);
        $offset = ord($hash[strlen($hash) - 1]) & 0x0F;
        $binary = ((ord($hash[$offset]) & 0x7F) << 24)
            | ((ord($hash[$offset + 1]) & 0xFF) << 16)
            | ((ord($hash[$offset + 2]) & 0xFF) << 8)
            | (ord($hash[$offset + 3]) & 0xFF);

        $otp = $binary % (10 ** self::DIGITS);

        return str_pad((string) $otp, self::DIGITS, '0', STR_PAD_LEFT);
    }

    private function decodeBase32(string $secret): string
    {
        $cleaned = strtoupper(preg_replace('/[^A-Z2-7]/i', '', $secret) ?? '');
        if ($cleaned === '') {
            return '';
        }

        $bits = '';
        $length = strlen($cleaned);
        for ($i = 0; $i < $length; $i++) {
            $pos = strpos(self::BASE32_ALPHABET, $cleaned[$i]);
            if ($pos === false) {
                return '';
            }
            $bits .= str_pad(decbin($pos), 5, '0', STR_PAD_LEFT);
        }

        $bytes = '';
        foreach (str_split($bits, 8) as $chunk) {
            if (strlen($chunk) === 8) {
                $bytes .= chr((int) bindec($chunk));
            }
        }

        return $bytes;
    }
}
