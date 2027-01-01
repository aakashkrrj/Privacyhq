<?php
use Backend\Core\ApiResponse;
use Backend\Core\RestApiBootstrap;
use Backend\Core\TenantContext;
use Backend\Services\ConsentManagerService;

require_once __DIR__ . '/../../../backend/core/RestApiBootstrap.php';
require_once __DIR__ . '/../../../backend/services/ConsentManagerService.php';

$method = RestApiBootstrap::requireMethod('GET', 'POST');
$keyRow = RestApiBootstrap::authenticate($pdo, $method === 'GET' ? ['read', 'consent:read', 'write'] : ['write', 'consent:write']);
$tid = TenantContext::getCurrentTenantId(isset($keyRow['tenant_id']) ? (int)$keyRow['tenant_id'] : null);
$svc = new ConsentManagerService($pdo);

try {
    if ($method === 'GET') {
        if (!empty($_GET['artefacts'])) {
            ApiResponse::success('Consent artefacts retrieved', $svc->listArtefacts(!empty($_GET['manager_id']) ? (int)$_GET['manager_id'] : null, $tid));
        }
        ApiResponse::success('Consent Managers retrieved', $svc->listManagers($tid));
    }
    $idempKey = RestApiBootstrap::checkIdempotency($pdo, $keyRow, 'v1/consent-manager');
    $body = RestApiBootstrap::getJsonBody();
    $managerId = $svc->authorizeApiRequest((int)($body['manager_id'] ?? 0), $keyRow, $body, $tid);

    $res = $svc->syncArtefact($managerId, $body, (int)$keyRow['user_id'], $tid);
    RestApiBootstrap::storeIdempotency($pdo, $keyRow, 'v1/consent-manager', $idempKey, 200, ['success' => true, 'message' => 'Artefact synced', 'data' => $res]);
    ApiResponse::success('Consent artefact synced', $res);
} catch (\Throwable $e) {
    $code = ($e->getCode() >= 400 && $e->getCode() < 500) ? (int)$e->getCode() : 422;
    ApiResponse::error($e->getMessage(), [], $code);
}
