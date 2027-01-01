<?php
use Backend\Core\ApiResponse;
use Backend\Core\RestApiBootstrap;
use Backend\Core\TenantContext;
use Backend\Models\DataRequest;
use Backend\Models\DataSubject;
use Backend\Models\RequestHistory;
use Backend\Services\DsrService;

require_once __DIR__ . '/../../../backend/core/RestApiBootstrap.php';
require_once __DIR__ . '/../../../backend/models/DataRequest.php';
require_once __DIR__ . '/../../../backend/models/DataSubject.php';
require_once __DIR__ . '/../../../backend/models/RequestHistory.php';
require_once __DIR__ . '/../../../backend/services/DsrService.php';

$method = RestApiBootstrap::requireMethod('GET', 'POST', 'PATCH');
$keyRow = RestApiBootstrap::authenticate($pdo, $method === 'GET' ? ['read', 'dsar:read', 'write'] : ['write', 'dsar:write']);
$tid = TenantContext::getCurrentTenantId(isset($keyRow['tenant_id']) ? (int)$keyRow['tenant_id'] : null);
$actorUserId = (int)$keyRow['user_id'];

$drModel = new DataRequest($pdo);
$svc = new DsrService($pdo, $drModel, new DataSubject($pdo), new RequestHistory($pdo));

try {
    if ($method === 'GET') {
        if (!empty($_GET['id'])) {
            $row = $drModel->findById((int)$_GET['id'], $tid);
            if (!$row) {
                ApiResponse::error('DSAR not found', [], 404);
            }
            ApiResponse::success('DSAR retrieved', $row);
        }
        $page = max(1, (int)($_GET['page'] ?? 1));
        $limit = max(1, min(100, (int)($_GET['limit'] ?? 20)));
        $data = $drModel->getList(
            trim((string)($_GET['search'] ?? '')),
            trim((string)($_GET['status'] ?? '')),
            trim((string)($_GET['priority'] ?? '')),
            trim((string)($_GET['type'] ?? '')),
            '',
            '',
            '',
            '',
            'id',
            'DESC',
            $limit,
            ($page - 1) * $limit,
            $tid
        );
        ApiResponse::success('DSAR list retrieved', $data);
    }

    if ($method === 'POST') {
        $idempKey = RestApiBootstrap::checkIdempotency($pdo, $keyRow, 'v1/dsar');
        $body = RestApiBootstrap::getJsonBody();
        if (empty($body['channel'])) {
            $body['channel'] = 'api';
        }
        $res = $svc->submitCitizenRequest($body, $actorUserId, $tid, false);
        $envelope = ['success' => true, 'message' => 'DSAR created', 'data' => $res];
        RestApiBootstrap::storeIdempotency($pdo, $keyRow, 'v1/dsar', $idempKey, 201, $envelope);
        ApiResponse::success('DSAR created', $res, 201);
    }

    // PATCH fulfilment
    $body = RestApiBootstrap::getJsonBody();
    $svc->fulfilRequest((int)($body['request_id'] ?? ($_GET['id'] ?? 0)), $body, $actorUserId, $tid);
    ApiResponse::success('DSAR updated/fulfilled');
} catch (\InvalidArgumentException $e) {
    ApiResponse::error($e->getMessage(), [], 400);
} catch (\Throwable $e) {
    ApiResponse::error($e->getMessage(), [], 422);
}
