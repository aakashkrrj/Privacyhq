<?php
use Backend\Core\ApiResponse;
use Backend\Core\RestApiBootstrap;
use Backend\Core\TenantContext;
use Backend\Services\ConsentNoticeService;

require_once __DIR__ . '/../../../backend/core/RestApiBootstrap.php';
require_once __DIR__ . '/../../../backend/services/ConsentNoticeService.php';

$method = RestApiBootstrap::requireMethod('GET', 'POST');
$keyRow = RestApiBootstrap::authenticate($pdo, $method === 'GET' ? ['read', 'consent:read', 'write'] : ['write', 'consent:write']);
$tid = TenantContext::getCurrentTenantId(isset($keyRow['tenant_id']) ? (int)$keyRow['tenant_id'] : null);
$svc = new ConsentNoticeService($pdo);

try {
    if ($method === 'GET') {
        if (!empty($_GET['localized'])) {
            $lang = trim((string)($_GET['lang'] ?? 'en'));
            $code = !empty($_GET['notice_code']) ? trim((string)$_GET['notice_code']) : null;
            ApiResponse::success('Localized notice retrieved', $svc->getLocalizedPublishedNotice($code, $lang, $tid));
        }
        ApiResponse::success('Consent notices retrieved', $svc->listNotices($tid, $_GET['status'] ?? null));
    }
    $body = RestApiBootstrap::getJsonBody();
    if (($body['action'] ?? '') === 'publish') {
        $svc->publishNotice((int)($body['id'] ?? 0), (int)$keyRow['user_id'], $tid);
        ApiResponse::success('Notice published');
    }
    $id = $svc->createNotice($body, (int)$keyRow['user_id'], $tid);
    ApiResponse::success('Notice created', ['id' => $id], 201);
} catch (\Throwable $e) {
    ApiResponse::error($e->getMessage(), [], 422);
}
