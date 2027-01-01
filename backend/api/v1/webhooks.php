<?php
use Backend\Core\ApiResponse;
use Backend\Core\RestApiBootstrap;
use Backend\Core\TenantContext;
use Backend\Services\WebhookService;

require_once __DIR__ . '/../../../backend/core/RestApiBootstrap.php';
require_once __DIR__ . '/../../../backend/services/WebhookService.php';

$method = RestApiBootstrap::requireMethod('GET', 'POST');
$keyRow = RestApiBootstrap::authenticate($pdo, $method === 'GET' ? ['read', 'write'] : ['write', 'admin']);
$tid = TenantContext::getCurrentTenantId(isset($keyRow['tenant_id']) ? (int)$keyRow['tenant_id'] : null);
$svc = new WebhookService($pdo);

try {
    if ($method === 'GET') {
        if (!empty($_GET['deliveries'])) {
            ApiResponse::success('Webhook deliveries retrieved', $svc->listDeliveries($tid));
        }
        ApiResponse::success('Webhook subscriptions retrieved', $svc->listSubscriptions($tid));
    }
    $body = RestApiBootstrap::getJsonBody();
    $res = $svc->createSubscription($body, (int)$keyRow['user_id'], $tid);
    ApiResponse::success('Webhook subscription created', $res, 201);
} catch (\Throwable $e) {
    ApiResponse::error($e->getMessage(), [], 422);
}
