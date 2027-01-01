<?php
require_once __DIR__ . '/../../../backend/core/ApiBootstrap.php';
require_once __DIR__ . '/../../../backend/services/DpoAnalyticsService.php';
require_once __DIR__ . '/../../../backend/models/ConsentPurpose.php';

use Backend\Core\ApiResponse;
use Backend\Core\BaseController;
use Backend\Services\DpoAnalyticsService;

$ctrl = new class extends BaseController {
    public function handle(\PDO $pdo): void
    {
        $this->checkPermission('view_dpo_analytics');
        $svc = new DpoAnalyticsService($pdo);
        $tid = $this->getTenantId();
        $filters = [
            'from_date' => $_GET['from_date'] ?? null,
            'to_date' => $_GET['to_date'] ?? null,
            'purpose_id' => $_GET['purpose_id'] ?? null,
        ];

        try {
            if (isset($_GET['export']) && $_GET['export'] === 'csv') {
                $csv = $svc->exportCsv($filters, $tid);
                header('Content-Type: text/csv; charset=utf-8');
                header('Content-Disposition: attachment; filename="privacyhq_dpo_analytics_' . date('Ymd_His') . '.csv"');
                echo $csv;
                exit;
            }
            $data = $svc->getAnalytics($filters, $tid);
            $data['purposes_catalog'] = (new \Backend\Models\ConsentPurpose($pdo))->listAll($tid, false);
            ApiResponse::success('DPO analytics computed from database', $data);
        } catch (\Throwable $e) {
            ApiResponse::error($e->getMessage(), [], 500);
        }
    }
};
$ctrl->handle($pdo);
