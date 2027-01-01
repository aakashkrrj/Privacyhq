<?php
require_once __DIR__ . '/../../../backend/core/PublicBootstrap.php';
require_once __DIR__ . '/../../../backend/services/SsoService.php';

use Backend\Core\ApiResponse;
use Backend\Core\PublicBootstrap;
use Backend\Services\SsoService;

try {
    $tid = PublicBootstrap::resolveTenantId($pdo);
    $svc = new SsoService($pdo);
    $code = trim((string)($_GET['provider'] ?? ''));

    if ($code === '') {
        $active = $svc->listProviders($tid, true);
        if (empty($active)) {
            ApiResponse::error('No active SSO identity provider is configured for this tenant.', [], 404);
        }
        $code = $active[0]['provider_code'];
    }

    $res = $svc->initiateLogin($code, $tid);
    if (!empty($res['redirect_url']) && !isset($_GET['json'])) {
        header('Location: ' . $res['redirect_url']);
        exit;
    }
    ApiResponse::success('SSO login initiated', $res);
} catch (\Throwable $e) {
    ApiResponse::error($e->getMessage(), [], 400);
}
