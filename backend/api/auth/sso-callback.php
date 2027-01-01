<?php
require_once __DIR__ . '/../../../backend/core/PublicBootstrap.php';
require_once __DIR__ . '/../../../backend/services/SsoService.php';

use Backend\Core\ApiResponse;
use Backend\Core\PublicBootstrap;
use Backend\Services\SsoService;

try {
    $tid = PublicBootstrap::resolveTenantId($pdo);
    $body = PublicBootstrap::getJsonBody();
    $input = array_merge($_GET, $_POST, $body);
    $code = trim((string)($input['provider'] ?? ($_SESSION['sso_pending']['provider_code'] ?? '')));
    if ($code === '') {
        ApiResponse::error('SSO provider code missing in callback.', [], 400);
    }

    $svc = new SsoService($pdo);
    $res = $svc->handleCallback($code, $input, $tid);

    if (isset($input['redirect']) || (!isset($_GET['json']) && $_SERVER['REQUEST_METHOD'] === 'GET')) {
        header('Location: ../../../index.php?page=dashboard');
        exit;
    }
    ApiResponse::success('SSO authentication successful', $res);
} catch (\Throwable $e) {
    ApiResponse::error($e->getMessage(), [], 401);
}
