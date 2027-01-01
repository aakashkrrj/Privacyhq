<?php
use Backend\Core\ApiResponse;
use Backend\Core\RestApiBootstrap;
use Backend\Core\TenantContext;
use Backend\Models\Consent;
use Backend\Models\ConsentHistory;
use Backend\Models\ConsentPurpose;
use Backend\Models\DataSubject;
use Backend\Services\ConsentService;

require_once __DIR__ . '/../../../backend/core/RestApiBootstrap.php';
require_once __DIR__ . '/../../../backend/models/Consent.php';
require_once __DIR__ . '/../../../backend/models/DataSubject.php';
require_once __DIR__ . '/../../../backend/models/ConsentPurpose.php';
require_once __DIR__ . '/../../../backend/models/ConsentHistory.php';
require_once __DIR__ . '/../../../backend/services/ConsentService.php';

$method = RestApiBootstrap::requireMethod('GET', 'POST', 'PATCH', 'PUT');
$requiredScope = $method === 'GET' ? ['read', 'consent:read', 'write'] : ['write', 'consent:write'];
$keyRow = RestApiBootstrap::authenticate($pdo, $requiredScope);
$tid = TenantContext::getCurrentTenantId(isset($keyRow['tenant_id']) ? (int)$keyRow['tenant_id'] : null);
$actorUserId = (int)$keyRow['user_id'];

$svc = new ConsentService(
    $pdo,
    new Consent($pdo),
    new DataSubject($pdo),
    new ConsentPurpose($pdo),
    new ConsentHistory($pdo)
);

try {
    if ($method === 'GET') {
        if (!empty($_GET['id'])) {
            $id = (int)$_GET['id'];
            if (!empty($_GET['history'])) {
                ApiResponse::success('Consent history retrieved', $svc->getConsentHistory($id, $tid));
            }
            $row = (new Consent($pdo))->findById($id, $tid);
            if (!$row) {
                ApiResponse::error('Consent record not found', [], 404);
            }
            ApiResponse::success('Consent record retrieved', $row);
        }
        $search = trim((string)($_GET['search'] ?? ''));
        $status = trim((string)($_GET['status'] ?? ''));
        $category = trim((string)($_GET['category'] ?? ''));
        $date = trim((string)($_GET['date'] ?? ''));
        $page = max(1, (int)($_GET['page'] ?? 1));
        $limit = max(1, min(100, (int)($_GET['limit'] ?? 20)));
        ApiResponse::success('Consents retrieved', $svc->getList($search, $status, $category, $date, $page, $limit, $tid));
    }

    if ($method === 'POST') {
        $idempKey = RestApiBootstrap::checkIdempotency($pdo, $keyRow, 'v1/consents');
        $body = RestApiBootstrap::getJsonBody();
        $result = $svc->captureGranularConsents($body, $actorUserId, $tid);
        $envelope = ['success' => true, 'message' => 'Granular consents captured', 'data' => $result];
        RestApiBootstrap::storeIdempotency($pdo, $keyRow, 'v1/consents', $idempKey, 201, $envelope);
        ApiResponse::success('Granular consents captured', $result, 201);
    }

    // PATCH / PUT
    $body = RestApiBootstrap::getJsonBody();
    $consentId = (int)($body['consent_id'] ?? ($_GET['id'] ?? 0));
    $status = trim((string)($body['status'] ?? ''));
    $reason = trim((string)($body['reason'] ?? 'Updated via REST API v1'));
    $svc->updatePreference($consentId, $status, $actorUserId, $reason, $tid, $body);
    ApiResponse::success('Consent preference updated');
} catch (\InvalidArgumentException $e) {
    ApiResponse::error($e->getMessage(), [], 400);
} catch (\Throwable $e) {
    ApiResponse::error($e->getMessage(), [], 422);
}
