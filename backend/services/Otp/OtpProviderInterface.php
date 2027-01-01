<?php
namespace Backend\Services\Otp;

interface OtpProviderInterface
{
    public function getProviderName(): string;

    public function isConfigured(): bool;

    /**
     * Dispatch a one-time passcode over email/SMS/gateway without logging raw OTPs.
     *
     * @return array{sent:bool,provider:string,message_id:?string,error:?string}
     */
    public function sendOtp(string $identifier, string $otpCode, string $channel, string $purpose, int $ttlSeconds): array;
}
