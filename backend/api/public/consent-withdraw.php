<?php
use Backend\Core\PublicBootstrap;
use Backend\Core\ApiResponse;
use Backend\Models\Consent;
use Backend\Models\DataSubject;
use Backend\Models\ConsentPurpose;
use Backend\Models\ConsentHistory;
use Backend\Services\ConsentService;
use Backend\Services\OtpService;

require_once __DIR__ . '/../../../backend/core/PublicBootstrap.php';
require_once __DIR__ . '/../../../backend/models/Consent.php';
require_once __DIR__ . '/../../../backend/models/DataSubject.php';
require_once __DIR__ . '/../../../backend/models/ConsentPurpose.php';
require_once __DIR__ . '/../../../backend/models/ConsentHistory.php';
require_once __DIR__ . '/../../../backend/services/ConsentService.php';
require_once __DIR__ . '/../../../backend/services/OtpService.php';

try {
    $payload = PublicBootstrap::getJsonBody();
    $tid = PublicBootstrap::resolveTenantId($pdo, $payload);
    $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'POST');

    if ($method === 'GET') {
        $token = trim((string)($_GET['token'] ?? ''));
        if (strlen($token) < 32) {
            ApiResponse::error("A valid cryptographic withdrawal token is required.", [], 400);
        }
        PublicBootstrap::enforceRateLimit('public_withdraw', 30, 60, $pdo, substr($token, 0, 12));
        $payload = [
            'withdrawal_token' => $token,
            'channel' => 'one_click_link',
            'reason' => trim((string)($_GET['reason'] ?? 'One-click link withdrawal by data principal')),
        ];
    } elseif ($method === 'POST') {
        if (empty($payload['channel'])) {
            $payload['channel'] = 'citizen_portal';
        }
        $rawToken = trim((string)($payload['withdrawal_token'] ?? ''));
        $email = trim((string)($payload['email'] ?? ''));
        PublicBootstrap::enforceRateLimit('public_withdraw', 30, 60, $pdo, $email ?: substr($rawToken, 0, 12));

        // Security gate: NEVER allow public withdrawal by email alone or arbitrary consent_id!
        // Require EITHER high-entropy withdrawal_token (>=32 chars) OR OTP verification_token for email
        if ($rawToken !== '') {
            if (strlen($rawToken) < 32) {
                ApiResponse::error("Invalid withdrawal token format.", [], 400);
            }
            unset($payload['consent_id'], $payload['email']);
        } elseif ($email !== '') {
            unset($payload['consent_id']);
            $vToken = trim((string)($payload['verification_token'] ?? ''));
            $otpSvc = new OtpService($pdo);
            $validOtp = $otpSvc->validateVerificationToken($email, $vToken, 'consent_withdraw', $tid)
                || $otpSvc->validateVerificationToken($email, $vToken, 'consent_capture', $tid);
            if (!$validOtp) {
                ApiResponse::error("OTP identity verification is required before withdrawing consent by email.", ['requires_otp' => true, 'otp_purpose' => 'consent_withdraw'], 401);
            }
        } else {
            ApiResponse::error("Provide a valid withdrawal_token, or verified email + OTP verification_token.", [], 400);
        }
    } else {
        ApiResponse::error("Method not allowed", [], 405);
    }

    $service = new ConsentService(
        $pdo,
        new Consent($pdo),
        new DataSubject($pdo),
        new ConsentPurpose($pdo),
        new ConsentHistory($pdo)
    );
    $res = $service->withdrawOneClick($payload, null, $tid);
    ApiResponse::success('Consent withdrawn successfully', $res);
} catch (\InvalidArgumentException $e) {
    ApiResponse::error($e->getMessage(), [], 400);
} catch (\Throwable $e) {
    ApiResponse::error($e->getMessage(), [], 404);
}
