<?php
require_once __DIR__ . '/../../../backend/core/ApiBootstrap.php';
require_once __DIR__ . '/../../../backend/services/ConsentManagerService.php';

use Backend\Core\ApiResponse;
use Backend\Core\BaseController;
use Backend\Services\ConsentManagerService;

$ctrl = new class extends BaseController {
    public function handle(\PDO $pdo): void
    {
        $svc = new ConsentManagerService($pdo);
        $tid = $this->getTenantId();
        $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
        try {
            if ($method === 'GET') {
                $this->checkPermission('view_dashboard');
                if (isset($_GET['artefacts'])) {
                    $mid = !empty($_GET['manager_id']) ? (int)$_GET['manager_id'] : null;
                    ApiResponse::success('Consent Manager artefacts fetched', $svc->listArtefacts($mid, $tid));
                }
                ApiResponse::success('Consent Managers fetched', $svc->listManagers($tid));
            }
            $this->checkPermission('manage_consents');
            $raw = file_get_contents('php://input');
            $payload = ($raw && ($decoded = json_decode($raw, true)) && is_array($decoded)) ? $decoded : $_POST;
            $action = trim((string)($payload['action'] ?? 'register'));

            if ($action === 'register') {
                $res = $svc->registerManager($payload, $this->getUserId(), $tid);
                ApiResponse::success('Consent Manager registered', $res);
            }
            if ($action === 'status') {
                $svc->updateStatus((int)($payload['id'] ?? 0), (string)($payload['status'] ?? ''), $this->getUserId(), $tid);
                ApiResponse::success('Consent Manager status updated');
            }
            if ($action === 'sync') {
                $res = $svc->syncArtefact((int)($payload['manager_id'] ?? 0), $payload, $this->getUserId(), $tid);
                ApiResponse::success('Consent artefact synchronized', $res);
            }
            throw new \InvalidArgumentException("Unsupported Consent Manager action.");
        } catch (\Throwable $e) {
            ApiResponse::error($e->getMessage());
        }
    }
};
$ctrl->handle($pdo);
