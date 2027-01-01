<?php
namespace Backend\Services;

use Backend\Core\SchemaHelper;
use Backend\Core\TenantContext;

require_once __DIR__ . '/../core/SchemaHelper.php';
require_once __DIR__ . '/../core/TenantContext.php';

class DashboardService {
    private $pdo;

    public function __construct(\PDO $pdo) {
        $this->pdo = $pdo;
    }

    /**
     * Execute a tenant-scoped COUNT(*) query for a table that may or may not have tenant_id yet.
     */
    private function countScoped(string $table, string $where = '1=1', string $joins = '', string $alias = '', array $params = [], ?int $tenantId = null): int {
        if (!SchemaHelper::hasTable($this->pdo, $table)) {
            return 0;
        }
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $prefix = $alias !== '' ? $alias . '.' : '';
        $sql = "SELECT COUNT(*) FROM {$table}" . ($alias !== '' ? " {$alias}" : "") . ($joins !== '' ? " {$joins}" : "") . " WHERE {$where}";
        if (SchemaHelper::hasColumn($this->pdo, $table, 'tenant_id')) {
            $sql .= " AND {$prefix}tenant_id = ?";
            $params[] = $tid;
        }
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return (int)$stmt->fetchColumn();
    }

    /**
     * Get central dashboard KPIs.
     */
    public function getKPIs($userId = null, ?int $tenantId = null) {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $kpis = [];

        // 1. Pending Tasks
        $taskWhere = "status != 'Completed'";
        $taskParams = [];
        if ($userId) {
            $taskWhere .= " AND assigned_to = ?";
            $taskParams[] = $userId;
        }
        $kpis['pending_tasks'] = $this->countScoped('tasks', $taskWhere, '', '', $taskParams, $tid);

        // 2. Open Incidents
        $incWhere = "status = 'Open'";
        if (SchemaHelper::hasColumn($this->pdo, 'incidents', 'deleted_at')) {
            $incWhere .= " AND deleted_at IS NULL";
        }
        $kpis['open_incidents'] = $this->countScoped('incidents', $incWhere, '', '', [], $tid);

        // 3. Pending DSR (prefer actual schema table data_requests; fall back to dsr_requests if present)
        if (SchemaHelper::hasTable($this->pdo, 'data_requests')) {
            $dsrWhere = "status IN ('open', 'assigned', 'verifying', 'processing', 'waiting') AND deleted_at IS NULL";
            $kpis['pending_dsr'] = $this->countScoped('data_requests', $dsrWhere, '', '', [], $tid);
        } else {
            $kpis['pending_dsr'] = $this->countScoped('dsr_requests', "status IN ('New', 'Under Review', 'In Progress')", '', '', [], $tid);
        }

        // 4. Pending Assessments
        $assWhere = "s.status_name IN ('Draft', 'Assigned', 'In Progress', 'Submitted', 'Under Review')";
        if (SchemaHelper::hasColumn($this->pdo, 'privacy_assessments', 'deleted_at')) {
            $assWhere .= " AND p.deleted_at IS NULL";
        }
        $kpis['pending_assessments'] = $this->countScoped(
            'privacy_assessments',
            $assWhere,
            'JOIN assessment_statuses s ON p.status_id = s.id',
            'p',
            [],
            $tid
        );

        // 5. High Risks
        $kpis['high_risks'] = $this->countScoped('risk_register', "(likelihood = 'High' OR impact = 'High')", '', '', [], $tid);

        // 6. Policy Reviews (prefer actual schema table privacy_policies; fall back to policies if present)
        if (SchemaHelper::hasTable($this->pdo, 'privacy_policies')) {
            $kpis['policy_reviews'] = $this->countScoped('privacy_policies', "LOWER(status) IN ('draft', 'under_review', 'under review')", '', '', [], $tid);
        } else {
            $kpis['policy_reviews'] = $this->countScoped('policies', "status IN ('Draft', 'Under Review')", '', '', [], $tid);
        }

        // 7. Vendor Reviews (Vendors in Under Audit status)
        $kpis['vendor_reviews'] = $this->countScoped('vendor_assessments', "status = 'Under Audit'", '', '', [], $tid);

        return $kpis;
    }
}
