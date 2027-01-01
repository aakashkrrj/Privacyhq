<?php
namespace Backend\Services\Otp;

require_once __DIR__ . '/OtpProviderInterface.php';

/**
 * Production Email/SMS OTP Gateway Adapter.
 * Configured via OTP_PROVIDER_ENDPOINT, OTP_PROVIDER_API_KEY, and OTP_SENDER_ID.
 * Fails closed whenever gateway credentials are absent.
 */
class HttpGatewayOtpProvider implements OtpProviderInterface
{
    public function getProviderName(): string
    {
        return 'http_gateway';
    }

    public function isConfigured(): bool
    {
        return trim((string)(getenv('OTP_PROVIDER_ENDPOINT') ?: '')) !== ''
            && trim((string)(getenv('OTP_PROVIDER_API_KEY') ?: '')) !== '';
    }

    public function sendOtp(string $identifier, string $otpCode, string $channel, string $purpose, int $ttlSeconds): array
    {
        if (!$this->isConfigured()) {
            return [
                'sent' => false,
                'provider' => 'http_gateway',
                'message_id' => null,
                'error' => 'Live Email/SMS OTP gateway credentials (OTP_PROVIDER_ENDPOINT, OTP_PROVIDER_API_KEY) are not configured.',
            ];
        }

        $endpoint = trim((string)getenv('OTP_PROVIDER_ENDPOINT'));
        $apiKey = trim((string)getenv('OTP_PROVIDER_API_KEY'));
        $senderId = trim((string)(getenv('OTP_SENDER_ID') ?: 'PRIVACYHQ'));

        if (!function_exists('curl_init')) {
            return [
                'sent' => false,
                'provider' => 'http_gateway',
                'message_id' => null,
                'error' => 'PHP cURL extension is required for OTP gateway dispatch.',
            ];
        }

        $payload = json_encode([
            'channel' => $channel,
            'recipient' => $identifier,
            'sender_id' => $senderId,
            'purpose' => $purpose,
            'otp' => $otpCode,
            'expires_in_seconds' => $ttlSeconds,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $ch = curl_init($endpoint);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $payload,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 5,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'Authorization: Bearer ' . $apiKey,
            ],
        ]);
        $resp = curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);

        if ($resp === false || $httpCode < 200 || $httpCode >= 300) {
            return [
                'sent' => false,
                'provider' => 'http_gateway',
                'message_id' => null,
                'error' => $err ?: ("OTP gateway HTTP {$httpCode}"),
            ];
        }

        $decoded = json_decode((string)$resp, true);
        return [
            'sent' => true,
            'provider' => 'http_gateway',
            'message_id' => is_array($decoded) ? (string)($decoded['message_id'] ?? 'GW-OK') : 'GW-OK',
            'error' => null,
        ];
    }
}
