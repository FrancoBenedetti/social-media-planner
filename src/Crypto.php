<?php
declare(strict_types=1);

namespace App;

use RuntimeException;

/**
 * Authenticated AES-256-GCM encryption for OAuth tokens at rest.
 */
final class Crypto
{
    private const CIPHER = 'aes-256-gcm';
    private const IV_LEN = 12;
    private const TAG_LEN = 16;

    public static function encrypt(string $plaintext, string $appKey): string
    {
        if ($appKey === '') {
            throw new RuntimeException('APP_KEY is required for token encryption.');
        }

        $key = hash('sha256', $appKey, true);
        $iv = random_bytes(self::IV_LEN);
        $tag = '';
        $ciphertext = openssl_encrypt($plaintext, self::CIPHER, $key, OPENSSL_RAW_DATA, $iv, $tag, '', self::TAG_LEN);

        if ($ciphertext === false || strlen($tag) !== self::TAG_LEN) {
            throw new RuntimeException('Encryption failed.');
        }

        return base64_encode($iv . $tag . $ciphertext);
    }

    public static function decrypt(string $encoded, string $appKey): string
    {
        if ($appKey === '') {
            throw new RuntimeException('APP_KEY is required for token decryption.');
        }

        $raw = base64_decode($encoded, true);
        if ($raw === false || strlen($raw) <= self::IV_LEN + self::TAG_LEN) {
            throw new RuntimeException('Invalid encrypted payload.');
        }

        $key = hash('sha256', $appKey, true);
        $iv = substr($raw, 0, self::IV_LEN);
        $tag = substr($raw, self::IV_LEN, self::TAG_LEN);
        $ciphertext = substr($raw, self::IV_LEN + self::TAG_LEN);

        $plaintext = openssl_decrypt($ciphertext, self::CIPHER, $key, OPENSSL_RAW_DATA, $iv, $tag);
        if ($plaintext === false) {
            throw new RuntimeException('Decryption failed or ciphertext tampered.');
        }

        return $plaintext;
    }
}
