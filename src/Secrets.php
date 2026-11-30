<?php

/**
 * Encrypts small secrets (people's own API keys) for storage in the database, with
 * AES-256-GCM keyed from TC_SECRET_KEY in the settings file. Someone holding only the
 * database can't read them; someone holding the settings file too can. Each value is
 * bound to its owner's user id, so a stored key can't be moved to another account.
 *
 * Format: "v1." + base64(12-byte IV + 16-byte tag + ciphertext).
 */
final class Secrets
{
    /** TC_SECRET_KEY is set, long enough, and the openssl extension is there. */
    public static function available(): bool
    {
        return defined('TC_SECRET_KEY') && is_string(TC_SECRET_KEY) && strlen(TC_SECRET_KEY) >= 32
            && function_exists('openssl_encrypt') && in_array('aes-256-gcm', openssl_get_cipher_methods(), true);
    }

    public static function encrypt(string $plain, int $userId): string
    {
        if (!self::available()) {
            throw new RuntimeException('TC_SECRET_KEY is not set (at least 32 characters).');
        }
        $iv = random_bytes(12);
        $tag = '';
        $ct = openssl_encrypt($plain, 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, $iv, $tag, self::aad($userId), 16);
        if ($ct === false) {
            throw new RuntimeException('Encryption failed.');
        }
        return 'v1.' . base64_encode($iv . $tag . $ct);
    }

    /** The plain value, or null if it can't be read (wrong TC_SECRET_KEY, tampered, other user). */
    public static function decrypt(string $stored, int $userId)
    {
        if (!self::available() || strncmp($stored, 'v1.', 3) !== 0) {
            return null;
        }
        $raw = base64_decode(substr($stored, 3), true);
        if ($raw === false || strlen($raw) < 29) {
            return null;
        }
        $plain = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA,
            substr($raw, 0, 12), substr($raw, 12, 16), self::aad($userId));
        return $plain === false ? null : $plain;
    }

    private static function key(): string
    {
        return hash_hmac('sha256', 'thingcollector api keys v1', TC_SECRET_KEY, true);
    }

    private static function aad(int $userId): string
    {
        return 'user:' . $userId;
    }
}
