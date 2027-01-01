<?php
namespace Backend\Services\Otp;

use Backend\Core\PublicBootstrap;

require_once __DIR__ . '/../../core/PublicBootstrap.php';
require_once __DIR__ . '/OtpProviderInterface.php';

/**
 * Local development / QA OTP delivery adapter.
 * Strictly disabled when PRIVACYHQ_ENV=production or OTP dev preview is off.
 */
class SandboxOtpProvider implements OtpProviderInterface
{
    public function getProviderName(): string
    {
        return 'sandbox';
    }

    public function isConfigured(): bool
    {
        return !PublicBootstrap::isProductionEnv();
    }

    public function sendOtp(string $identifier, string $otpCode, string $channel, string $purpose, int $ttlSeconds): array
    {
        if (PublicBootstrap::isProductionEnv()) {
            return [
                'sent' => false,
                'provider' => 'sandbox',
                'message_id' => null,
                'error' => 'Sandbox OTP provider is blocked in production environments.',
            ];
        }
        return [
            'sent' => true,
            'provider' => 'sandbox',
            'message_id' => 'SBX-OTP-' . strtoupper(bin2hex(random_bytes(4))),
            'error' => null,
        ];
    }
}
