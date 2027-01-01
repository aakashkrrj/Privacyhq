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

PublicBootstrap::requireMethod('POST');

try {
    $payload = PublicBootstrap::getJsonBody();
    $tid = PublicBootstrap::resolveTenantId($pdo, $payload);
    $email = trim((string)($payload['email'] ?? ($payload['user_identifier'] ?? '')));
    PublicBootstrap::enforceRateLimit('public_capture', 30, 60, $pdo, $email);

    if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        ApiResponse::error("A valid email address is required.", [], 400);
    }

    // Security gate: if Data Subject already exists with stored consent preferences,
    // require OTP verification before allowing modifications from an unauthenticated session.
    $subjectModel = new DataSubject($pdo);
    $consentModel = new Consent($pdo);
    $existingSubject = $subjectModel->findByEmail($email, $tid);
    if ($existingSubject) {
        $existingConsents = $consentModel->findAllBySubject((int)$existingSubject['id'], $tid);
        if (!empty($existingConsents)) {
            $vToken = trim((string)($payload['verification_token'] ?? ''));
            $otpSvc = new OtpService($pdo);
            $valid = $otpSvc->validateVerificationToken($email, $vToken, 'consent_capture', $tid)
                || $otpSvc->validateVerificationToken($email, $vToken, 'consent_withdraw', $tid);
            if (!$valid) {
                ApiResponse::error(
                    "OTP verification is required to modify preferences for an already-registered email address.",
                    ['requires_otp' => true, 'otp_purpose' => 'consent_capture'],
                    401
                );
            }
        }
    }

    if (empty($payload['channel'])) {
        $payload['channel'] = 'citizen_portal';
    }
    if (empty($payload['source'])) {
        $payload['source'] = 'Citizen Preference Centre';
    }

    $service = new ConsentService(
        $pdo,
        $consentModel,
        $subjectModel,
        new ConsentPurpose($pdo),
        new ConsentHistory($pdo)
    );
    $result = $service->captureGranularConsents($payload, null, $tid);
    ApiResponse::success('Consent preferences recorded', $result, 201);
} catch (\InvalidArgumentException $e) {
    ApiResponse::error($e->getMessage(), [], 400);
} catch (\Throwable $e) {
    ApiResponse::error($e->getMessage(), [], 422);
}
