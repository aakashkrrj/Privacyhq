<?php
use Backend\Core\ApiResponse;
use Backend\Core\RestApiBootstrap;
use Backend\Core\TenantContext;
use Backend\Models\ConsentPurpose;

require_once __DIR__ . '/../../../backend/core/RestApiBootstrap.php';
require_once __DIR__ . '/../../../backend/models/ConsentPurpose.php';

$method = RestApiBootstrap::requireMethod('GET', 'POST', 'PUT');
$keyRow = RestApiBootstrap::authenticate($pdo, $method === 'GET' ? ['read', 'consent:read', 'write'] : ['write', 'consent:write']);
$tid = TenantContext::getCurrentTenantId(isset($keyRow['tenant_id']) ? (int)$keyRow['tenant_id'] : null);
$model = new ConsentPurpose($pdo);

try {
    if ($method === 'GET') {
        $activeOnly = isset($_GET['active_only']) && $_GET['active_only'] === '1';
        ApiResponse::success('Consent purposes retrieved', $model->listAll($tid, $activeOnly));
    }
    $body = RestApiBootstrap::getJsonBody();
    if ($method === 'POST') {
        $id = $model->createRich($body, $tid);
        ApiResponse::success('Purpose created', ['id' => $id], 201);
    }
    $id = (int)($body['id'] ?? ($_GET['id'] ?? 0));
    if ($id <= 0) {
        ApiResponse::error('Valid purpose id is required', [], 400);
    }
    $model->update($id, $body, $tid);
    ApiResponse::success('Purpose updated');
} catch (\Throwable $e) {
    ApiResponse::error($e->getMessage(), [], 422);
}
