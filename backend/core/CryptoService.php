<?php
namespace Backend\Core;

/**
 * AES-256-GCM authenticated encryption and HMAC-SHA256 blind indexing.
 * Keys are strictly loaded from external environment variables or an external
 * key file outside source control; no keys are hardcoded in source code.
 */
class CryptoService
{
    private const CIPHER = 'aes-256-gcm';
    private const TAG_LENGTH = 16;

    private static ?array $cachedConfig = null;

    public static function resetCache(): void
    {
        self::$cachedConfig = null;
    }

    public static function isConfigured(): bool
    {
        try {
            $cfg = self::loadKeyConfig();
            return !empty($cfg['keys'][$cfg['active_version']]);
        } catch (\Throwable $e) {
            return false;
        }
    }

    public static function getActiveKeyVersion(): int
    {
        $cfg = self::loadKeyConfig();
        return (int)$cfg['active_version'];
    }

    /**
     * Encrypt UTF-8 plaintext using AES-256-GCM.
     * Format: v<version>:<base64(iv[12] . tag[16] . ciphertext)>
     */
    public static function encrypt(?string $plaintext, string $aad = ''): ?string
    {
        if ($plaintext === null || $plaintext === '') {
            return $plaintext;
        }
        if (!function_exists('openssl_encrypt')) {
            throw new \RuntimeException('OpenSSL extension is required for AES-256-GCM encryption.');
        }

        $cfg = self::loadKeyConfig();
        $version = (int)$cfg['active_version'];
        $key = $cfg['keys'][$version] ?? null;
        if (!$key || strlen($key) !== 32) {
            throw new \RuntimeException('Active AES-256 encryption key is missing or invalid.');
        }

        $ivLen = openssl_cipher_iv_length(self::CIPHER);
        $iv = random_bytes($ivLen);
        $tag = '';
        $ciphertext = openssl_encrypt(
            $plaintext,
            self::CIPHER,
            $key,
            OPENSSL_RAW_DATA,
            $iv,
            $tag,
            $aad,
            self::TAG_LENGTH
        );

        if ($ciphertext === false || strlen($tag) !== self::TAG_LENGTH) {
            throw new \RuntimeException('AES-256-GCM encryption failed.');
        }

        return 'v' . $version . ':' . base64_encode($iv . $tag . $ciphertext);
    }

    public static function decrypt(?string $payload, string $aad = ''): ?string
    {
        if ($payload === null || $payload === '') {
            return $payload;
        }
        if (!preg_match('/^v(\d+):(.+)$/', $payload, $matches)) {
            throw new \RuntimeException('Invalid encrypted payload envelope.');
        }
        if (!function_exists('openssl_decrypt')) {
            throw new \RuntimeException('OpenSSL extension is required for AES-256-GCM decryption.');
        }

        $version = (int)$matches[1];
        $raw = base64_decode($matches[2], true);
        if ($raw === false) {
            throw new \RuntimeException('Malformed base64 encrypted payload.');
        }

        $cfg = self::loadKeyConfig();
        $key = $cfg['keys'][$version] ?? null;
        if (!$key || strlen($key) !== 32) {
            throw new \RuntimeException("Encryption key version v{$version} is not available.");
        }

        $ivLen = openssl_cipher_iv_length(self::CIPHER);
        if (strlen($raw) < ($ivLen + self::TAG_LENGTH)) {
            throw new \RuntimeException('Truncated encrypted payload.');
        }

        $iv = substr($raw, 0, $ivLen);
        $tag = substr($raw, $ivLen, self::TAG_LENGTH);
        $ciphertext = substr($raw, $ivLen + self::TAG_LENGTH);

        $plaintext = openssl_decrypt(
            $ciphertext,
            self::CIPHER,
            $key,
            OPENSSL_RAW_DATA,
            $iv,
            $tag,
            $aad
        );

        if ($plaintext === false) {
            throw new \RuntimeException('AES-256-GCM decryption or authentication tag verification failed.');
        }

        return $plaintext;
    }

    /**
     * Deterministic tenant-scoped HMAC-SHA256 blind index for privacy-preserving lookup.
     */
    public static function blindIndex(string $value, int $tenantId = 1): string
    {
        $cfg = self::loadKeyConfig();
        $hmacKey = $cfg['hmac_key'] ?? null;
        if (!$hmacKey || strlen($hmacKey) < 16) {
            throw new \RuntimeException('HMAC key is not configured for blind indexing.');
        }
        $normalized = $tenantId . '|' . strtolower(trim($value));
        return hash_hmac('sha256', $normalized, $hmacKey);
    }

    private static function loadKeyConfig(): array
    {
        if (self::$cachedConfig !== null) {
            return self::$cachedConfig;
        }

        $keys = [];
        $activeVersion = (int)(self::readEnv('PRIVACYHQ_KEY_VERSION') ?: 1);
        $hmacKeyRaw = self::readEnv('PRIVACYHQ_HMAC_KEY');
        $encKeyRaw = self::readEnv('PRIVACYHQ_ENC_KEY');
        $keysJsonRaw = self::readEnv('PRIVACYHQ_ENC_KEYS_JSON');
        $keyFile = self::readEnv('PRIVACYHQ_KEY_FILE');

        if ($keyFile && is_readable($keyFile)) {
            $content = trim((string)file_get_contents($keyFile));
            $decoded = json_decode($content, true);
            if (is_array($decoded)) {
                if (!empty($decoded['active_version'])) {
                    $activeVersion = (int)$decoded['active_version'];
                }
                if (!empty($decoded['hmac_key']) && !$hmacKeyRaw) {
                    $hmacKeyRaw = (string)$decoded['hmac_key'];
                }
                if (!empty($decoded['enc_key']) && !$encKeyRaw) {
                    $encKeyRaw = (string)$decoded['enc_key'];
                }
                if (!empty($decoded['keys']) && is_array($decoded['keys'])) {
                    foreach ($decoded['keys'] as $ver => $val) {
                        $keys[(int)$ver] = self::decodeBinaryKey((string)$val);
                    }
                }
            }
        }

        if ($keysJsonRaw) {
            $decodedMap = json_decode($keysJsonRaw, true);
            if (is_array($decodedMap)) {
                foreach ($decodedMap as $ver => $val) {
                    $keys[(int)$ver] = self::decodeBinaryKey((string)$val);
                }
            }
        }

        if ($encKeyRaw) {
            $keys[$activeVersion] = self::decodeBinaryKey($encKeyRaw);
        }

        if (empty($keys[$activeVersion])) {
            throw new \RuntimeException(
                'Encryption key is not configured. Set PRIVACYHQ_ENC_KEY (base64:/hex) or PRIVACYHQ_KEY_FILE outside source control.'
            );
        }

        $hmacKey = $hmacKeyRaw
            ? self::decodeBinaryKey($hmacKeyRaw, false)
            : hash('sha256', 'hmac-subkey|' . $keys[$activeVersion], true);

        self::$cachedConfig = [
            'active_version' => $activeVersion,
            'keys' => $keys,
            'hmac_key' => $hmacKey,
        ];

        return self::$cachedConfig;
    }

    private static function readEnv(string $name): ?string
    {
        $val = getenv($name);
        if ($val !== false && $val !== '') {
            return $val;
        }
        if (!empty($_ENV[$name])) {
            return (string)$_ENV[$name];
        }
        if (!empty($_SERVER[$name])) {
            return (string)$_SERVER[$name];
        }
        return null;
    }

    private static function decodeBinaryKey(string $raw, bool $require32Bytes = true): string
    {
        $raw = trim($raw);
        if (str_starts_with($raw, 'base64:')) {
            $bin = base64_decode(substr($raw, 7), true);
        } elseif (ctype_xdigit($raw) && strlen($raw) === 64) {
            $bin = hex2bin($raw);
        } else {
            $bin = base64_decode($raw, true);
            if ($bin === false && strlen($raw) === 32) {
                $bin = $raw;
            }
        }

        if ($bin === false || ($require32Bytes && strlen($bin) !== 32)) {
            throw new \RuntimeException('Encryption key must decode to exactly 32 bytes (256 bits).');
        }

        return $bin;
    }
}
