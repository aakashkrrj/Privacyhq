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

RestApiBootstrap::requireMethod('POST');
$keyRow = RestApiBootstrap::authenticate($pdo, ['write', 'consent:write']);
$tid = TenantContext::getCurrentTenantId(isset($keyRow['tenant_id']) ? (int)$keyRow['tenant_id'] : null);
$actorUserId = (int)$keyRow['user_id'];
$idempKey = RestApiBootstrap::checkIdempotency($pdo, $keyRow, 'v1/consents-withdraw');

try {
    $body = RestApiBootstrap::getJsonBody();
    if (empty($body['channel'])) {
        $body['channel'] = 'rest_api_v1';
    }
    $svc = new ConsentService(
        $pdo,
        new Consent($pdo),
        new DataSubject($pdo),
        new ConsentPurpose($pdo),
        new ConsentHistory($pdo)
    );
    $res = $svc->withdrawOneClick($body, $actorUserId, $tid);
    $envelope = ['success' => true, 'message' => 'Consent withdrawn', 'data' => $res];
    RestApiBootstrap::storeIdempotency($pdo, $keyRow, 'v1/consents-withdraw', $idempKey, 200, $envelope);
    ApiResponse::success('Consent withdrawn', $res, 200);
} catch (\InvalidArgumentException $e) {
    ApiResponse::error($e->getMessage(), [], 400);
} catch (\Throwable $e) {
    ApiResponse::error($e->getMessage(), [], 404);
}
