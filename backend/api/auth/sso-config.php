<?php
require_once __DIR__ . '/../../../backend/core/ApiBootstrap.php';
require_once __DIR__ . '/../../../backend/services/SsoService.php';

use Backend\Core\ApiResponse;
use Backend\Core\BaseController;
use Backend\Services\SsoService;

$ctrl = new class extends BaseController {
    public function handle(\PDO $pdo): void
    {
        $this->checkPermission('manage_users');
        $tid = $this->getTenantId();
        $svc = new SsoService($pdo);
        $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
        try {
            if ($method === 'GET') {
                ApiResponse::success('SSO providers loaded', $svc->listProviders($tid, false));
            }
            $body = \Backend\Core\ApiBootstrap::getJsonBody() ?: $_POST;
            $id = $svc->upsertProvider($body, $this->getUserId(), $tid);
            ApiResponse::success('SSO provider configuration saved', ['id' => $id]);
        } catch (\Throwable $e) {
            ApiResponse::error($e->getMessage(), [], 422);
        }
    }
};
$ctrl->handle($pdo);
