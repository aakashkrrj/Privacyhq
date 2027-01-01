<?php
require_once __DIR__ . '/../../../backend/core/ApiBootstrap.php';
require_once __DIR__ . '/../../../backend/models/DataRequest.php';
require_once __DIR__ . '/../../../backend/models/DataSubject.php';
require_once __DIR__ . '/../../../backend/models/RequestHistory.php';
require_once __DIR__ . '/../../../backend/models/DsrNomination.php';
require_once __DIR__ . '/../../../backend/services/DsrService.php';

use Backend\Core\ApiResponse;
use Backend\Core\BaseController;
use Backend\Models\DataRequest;
require_once __DIR__ . '/../../../backend/core/TenantContext.php';

$ctrl = new class extends BaseController {
    public function handle(\PDO $pdo): void
    {
        $this->checkPermission('manage_dsr');
        $tid = $this->getTenantId();
        $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
        $nomModel = new \Backend\Models\DsrNomination($pdo);
        $svc = new \Backend\Services\DsrService($pdo, new DataRequest($pdo), new \Backend\Models\DataSubject($pdo), new \Backend\Models\RequestHistory($pdo));

        try {
            if ($method === 'GET') {
                $subjectId = (int)($_GET['subject_id'] ?? 0);
                if ($subjectId > 0) {
                    ApiResponse::success('Nominations fetched', $nomModel->listBySubject($subjectId, $tid));
                }
                $requestId = (int)($_GET['request_id'] ?? 0);
                if ($requestId > 0) {
                    ApiResponse::success('Nomination fetched', $nomModel->findByRequestId($requestId, $tid));
                }
                ApiResponse::error('Provide subject_id or request_id', [], 400);
            }

            $body = \Backend\Core\ApiBootstrap::getJsonBody() ?: $_POST;
            $action = trim((string)($body['action'] ?? ''));

            if ($action === 'revoke') {
                $ok = $nomModel->revoke((int)($body['nomination_id'] ?? 0), (string)($body['reason'] ?? 'Revoked'), $tid);
                if (!$ok) {
                    ApiResponse::error('Active nomination not found', [], 404);
                }
                ApiResponse::success('Nomination revoked');
            }
            if ($action === 'fulfil') {
                $svc->fulfilRequest((int)($body['request_id'] ?? 0), $body, $this->getUserId(), $tid);
                ApiResponse::success('DSAR fulfilment recorded');
            }
            ApiResponse::error('Unsupported action', [], 400);
        } catch (\Throwable $e) {
            ApiResponse::error($e->getMessage(), [], 422);
        }
    }
};
$ctrl->handle($pdo);
