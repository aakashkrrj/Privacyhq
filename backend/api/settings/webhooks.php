<?php
require_once __DIR__ . '/../../../backend/core/ApiBootstrap.php';
require_once __DIR__ . '/../../../backend/services/WebhookService.php';

use Backend\Core\ApiResponse;
use Backend\Core\BaseController;
use Backend\Services\WebhookService;

$ctrl = new class extends BaseController {
    public function handle(\PDO $pdo): void
    {
        $svc = new WebhookService($pdo);
        $tid = $this->getTenantId();
        $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
        try {
            if ($method === 'GET') {
                $this->checkPermission('manage_webhooks');
                if (isset($_GET['deliveries'])) {
                    ApiResponse::success('Webhook deliveries loaded', $svc->listDeliveries($tid));
                }
                ApiResponse::success('Webhook subscriptions loaded', $svc->listSubscriptions($tid));
            }
            $this->checkPermission('manage_webhooks');
            $raw = file_get_contents('php://input');
            $payload = ($raw && ($decoded = json_decode($raw, true)) && is_array($decoded)) ? $decoded : $_POST;
            $action = trim((string)($payload['action'] ?? 'create'));

            if ($action === 'create') {
                $res = $svc->createSubscription($payload, $this->getUserId(), $tid);
                ApiResponse::success('Webhook subscription created (save secret now)', $res);
            }
            if ($action === 'delete') {
                $svc->deleteSubscription((int)($payload['id'] ?? 0), $tid);
                ApiResponse::success('Webhook subscription deleted');
            }
            if ($action === 'retry') {
                $summary = $svc->retryPendingDeliveries($tid, (int)($payload['limit'] ?? 20));
                ApiResponse::success('Webhook retry sweep completed', $summary);
            }
            throw new \InvalidArgumentException("Unsupported webhook action.");
        } catch (\Throwable $e) {
            ApiResponse::error($e->getMessage());
        }
    }
};
$ctrl->handle($pdo);
