<?php
use Backend\Core\PublicBootstrap;
use Backend\Core\ApiResponse;
use Backend\Services\OtpService;

require_once __DIR__ . '/../../../backend/core/PublicBootstrap.php';
require_once __DIR__ . '/../../../backend/services/OtpService.php';

PublicBootstrap::requireMethod('POST');

try {
    $body = PublicBootstrap::getJsonBody();
    $tid = PublicBootstrap::resolveTenantId($pdo, $body);
    $action = trim((string)($body['action'] ?? 'send'));
    $identifier = trim((string)($body['email'] ?? ($body['identifier'] ?? '')));
    PublicBootstrap::enforceRateLimit('public_otp', 20, 60, $pdo, $identifier);
    $purpose = trim((string)($body['purpose'] ?? 'dsar'));
    $svc = new OtpService($pdo);

    if ($action === 'send') {
        $res = $svc->generateOtp($identifier, $purpose, (string)($body['channel'] ?? 'email'), $tid);
        ApiResponse::success('Verification OTP sent', $res);
    }
    if ($action === 'verify') {
        $otp = trim((string)($body['otp'] ?? ''));
        $res = $svc->verifyOtp($identifier, $otp, $purpose, $tid);
        ApiResponse::success('OTP verified', $res);
    }
    ApiResponse::error('Invalid OTP action', [], 400);
} catch (\InvalidArgumentException $e) {
    ApiResponse::error($e->getMessage(), [], 400);
} catch (\Throwable $e) {
    ApiResponse::error($e->getMessage(), [], 422);
}
