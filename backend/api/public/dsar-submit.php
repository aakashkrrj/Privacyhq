<?php
use Backend\Core\PublicBootstrap;
use Backend\Core\ApiResponse;
use Backend\Models\DataRequest;
use Backend\Models\DataSubject;
use Backend\Models\RequestHistory;
use Backend\Services\DsrService;

require_once __DIR__ . '/../../../backend/core/PublicBootstrap.php';
require_once __DIR__ . '/../../../backend/models/DataRequest.php';
require_once __DIR__ . '/../../../backend/models/DataSubject.php';
require_once __DIR__ . '/../../../backend/models/RequestHistory.php';
require_once __DIR__ . '/../../../backend/services/DsrService.php';

PublicBootstrap::requireMethod('POST');

try {
    $body = PublicBootstrap::getJsonBody();
    $tid = PublicBootstrap::resolveTenantId($pdo, $body);
    PublicBootstrap::enforceRateLimit('public_dsar_submit', 20, 60, $pdo, (string)($body['email'] ?? ''));
    $svc = new DsrService($pdo, new DataRequest($pdo), new DataSubject($pdo), new RequestHistory($pdo));
    $res = $svc->submitCitizenRequest($body, null, $tid, true);
    ApiResponse::success('Citizen DSAR submitted', $res, 201);
} catch (\InvalidArgumentException $e) {
    ApiResponse::error($e->getMessage(), [], 400);
} catch (\Throwable $e) {
    ApiResponse::error($e->getMessage(), [], 422);
}
