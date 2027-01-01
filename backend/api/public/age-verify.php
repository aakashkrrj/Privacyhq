<?php
use Backend\Core\PublicBootstrap;
use Backend\Core\ApiResponse;
use Backend\Services\ParentalConsentService;

require_once __DIR__ . '/../../../backend/core/PublicBootstrap.php';
require_once __DIR__ . '/../../../backend/services/ParentalConsentService.php';

try {
    $payload = PublicBootstrap::getJsonBody();
    $tid = PublicBootstrap::resolveTenantId($pdo, $payload);
    $svc = new ParentalConsentService($pdo);
    $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');

    PublicBootstrap::enforceRateLimit('public_age_verify', 20, 60, $pdo, (string)($payload['child_email'] ?? ''));

    if ($method === 'GET') {
        $providers = array_values(array_filter(
            $svc->getProviderStatuses(),
            static fn($p) => !PublicBootstrap::isProductionEnv() || $p['provider'] !== 'sandbox'
        ));
        ApiResponse::success('Age verification providers', $providers);
    }
    if ($method === 'POST') {
        $reqProvider = strtolower(trim((string)($payload['provider'] ?? '')));
        if (($reqProvider === '' || $reqProvider === 'sandbox') && !PublicBootstrap::allowSandboxAdapters()) {
            ApiResponse::error('Sandbox age verification adapter is disabled in production environment.', [], 403);
        }
        $res = $svc->verifyAndRecordGuardian($payload, null, $tid);
        $code = $res['verification_status'] === 'verified' ? 200 : 422;
        if ($code === 200) {
            ApiResponse::success($res['message'], $res, 200);
        } else {
            ApiResponse::error($res['message'], $res, 422);
        }
    }
    ApiResponse::error("Method not allowed", [], 405);
} catch (\InvalidArgumentException $e) {
    ApiResponse::error($e->getMessage(), [], 400);
} catch (\RuntimeException $e) {
    ApiResponse::error($e->getMessage(), [], 403);
} catch (\Throwable $e) {
    ApiResponse::error($e->getMessage(), [], 500);
}
