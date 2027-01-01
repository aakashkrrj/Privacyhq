<?php
use Backend\Core\ApiResponse;
use Backend\Core\RestApiBootstrap;
use Backend\Core\TenantContext;
use Backend\Services\ParentalConsentService;

require_once __DIR__ . '/../../../backend/core/RestApiBootstrap.php';
require_once __DIR__ . '/../../../backend/services/ParentalConsentService.php';

$method = RestApiBootstrap::requireMethod('GET', 'POST');
$keyRow = RestApiBootstrap::authenticate($pdo, $method === 'GET' ? ['read', 'consent:read', 'write'] : ['write', 'consent:write']);
$tid = TenantContext::getCurrentTenantId(isset($keyRow['tenant_id']) ? (int)$keyRow['tenant_id'] : null);
$svc = new ParentalConsentService($pdo);

try {
    if ($method === 'GET') {
        if (!empty($_GET['providers'])) {
            ApiResponse::success('Age verification providers', $svc->getProviderStatuses());
        }
        ApiResponse::success('Guardian verifications retrieved', $svc->listVerifications($tid));
    }
    $body = RestApiBootstrap::getJsonBody();
    if (($body['action'] ?? '') === 'revoke') {
        $count = $svc->revokeVerification((int)($body['id'] ?? 0), (int)$keyRow['user_id'], (string)($body['reason'] ?? 'Revoked via API v1'), $tid);
        ApiResponse::success('Guardian verification revoked', ['revoked_consents' => $count]);
    }
    $res = $svc->verifyAndRecordGuardian($body, (int)$keyRow['user_id'], $tid);
    ApiResponse::success('Guardian verification processed', $res, $res['verification_status'] === 'verified' ? 200 : 422);
} catch (\Throwable $e) {
    ApiResponse::error($e->getMessage(), [], 422);
}
