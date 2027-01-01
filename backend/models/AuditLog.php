<?php
// governance/backend/models/AuditLog.php

namespace Backend\Models;

use Backend\Core\AuditChainService;
use Backend\Core\SchemaHelper;
use Backend\Core\TenantContext;

class AuditLog
{
    private $pdo;

    public function __construct(\PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    /**
     * Dashboard Telemetry Metrics (Row 124)
     */
    public function getDashboardMetrics(?int $tenantId = null)
    {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $hasTenant = SchemaHelper::hasColumn($this->pdo, 'audit_logs', 'tenant_id');
        $tWhere = $hasTenant ? " WHERE tenant_id = ?" : "";
        $tAnd = $hasTenant ? " AND tenant_id = ?" : "";
        $tParams = $hasTenant ? [$tid] : [];

        $scalar = function (string $sql) use ($tParams): int {
            $s = $this->pdo->prepare($sql);
            $s->execute($tParams);
            return (int)$s->fetchColumn();
        };

        $totalEvents = $scalar("SELECT COUNT(*) FROM audit_logs{$tWhere}");
        $eventsToday = $scalar("SELECT COUNT(*) FROM audit_logs WHERE DATE(created_at) = CURRENT_DATE(){$tAnd}");
        $periodEvents = $scalar("SELECT COUNT(*) FROM audit_logs WHERE created_at >= NOW() - INTERVAL 30 DAY{$tAnd}");

        $loginEvents = $scalar("
            SELECT COUNT(*) FROM audit_logs
            WHERE (action LIKE '%Login%' OR action LIKE '%Auth%' OR module LIKE '%Auth%' OR action LIKE '%Logout%'){$tAnd}
        ");

        $mutationEvents = $scalar("
            SELECT COUNT(*) FROM audit_logs
            WHERE (action LIKE '%Create%' OR action LIKE '%Update%' OR action LIKE '%Delete%' OR action LIKE '%Generate%' OR action LIKE '%Purge%' OR action LIKE '%Revoke%'){$tAnd}
        ");

        $securityEvents = $scalar("
            SELECT COUNT(*) FROM audit_logs
            WHERE (action LIKE '%Security%' OR action LIKE '%Denied%' OR action LIKE '%Failed%' OR action LIKE '%Retention%' OR action LIKE '%Permission%'){$tAnd}
        ");

        $failedEvents = $scalar("
            SELECT COUNT(*) FROM audit_logs
            WHERE (action LIKE '%Failed%' OR action LIKE '%Denied%' OR new_value LIKE '%failed%' OR old_value LIKE '%failed%'){$tAnd}
        ");

        $modStmt = $this->pdo->prepare("
            SELECT IFNULL(NULLIF(module, ''), 'General System') AS module_name, COUNT(*) AS count
            FROM audit_logs{$tWhere}
            GROUP BY module_name
            ORDER BY count DESC
        ");
        $modStmt->execute($tParams);
        $moduleDist = [];
        while ($row = $modStmt->fetch(\PDO::FETCH_ASSOC)) {
            $moduleDist[$row['module_name']] = (int)$row['count'];
        }

        $userStmt = $this->pdo->prepare("
            SELECT
                COALESCE(u.email, CONCAT('User #', a.user_id)) AS user_identifier,
                COUNT(*) AS count
            FROM audit_logs a
            LEFT JOIN users u ON a.user_id = u.id
            " . ($hasTenant ? "WHERE a.tenant_id = ? " : "") . "
            GROUP BY a.user_id
            ORDER BY count DESC
            LIMIT 5
        ");
        $userStmt->execute($tParams);
        $topUsers = $userStmt->fetchAll(\PDO::FETCH_ASSOC);

        $trendStmt = $this->pdo->prepare("
            SELECT DATE_FORMAT(created_at, '%Y-%m-%d') AS log_date, COUNT(*) AS count
            FROM audit_logs
            WHERE created_at >= NOW() - INTERVAL 14 DAY{$tAnd}
            GROUP BY log_date
            ORDER BY log_date ASC
        ");
        $trendStmt->execute($tParams);
        $dailyTrend = [];
        while ($row = $trendStmt->fetch(\PDO::FETCH_ASSOC)) {
            $dailyTrend[$row['log_date']] = (int)$row['count'];
        }

        return [
            'total_events' => $totalEvents,
            'events_today' => $eventsToday,
            'period_events' => $periodEvents,
            'login_events' => $loginEvents,
            'mutation_events' => $mutationEvents,
            'security_events' => $securityEvents,
            'failed_events' => $failedEvents,
            'module_distribution' => $moduleDist,
            'top_active_users' => $topUsers,
            'daily_trend' => $dailyTrend
        ];
    }

    /**
     * Server-Side Paginated Log Inventory (Rows 125, 126, 127)
     */
    public function getLogsList($search = null, $module = null, $action = null, $userId = null, $dateFrom = null, $dateTo = null, $limit = 20, $offset = 0, $sortField = 'created_at', $sortDir = 'DESC', ?int $tenantId = null)
    {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $hasTenant = SchemaHelper::hasColumn($this->pdo, 'audit_logs', 'tenant_id');
        $whereClauses = [];
        $params = [];

        if ($hasTenant) {
            $whereClauses[] = "a.tenant_id = ?";
            $params[] = $tid;
        }

        if (!empty($search)) {
            $whereClauses[] = "(a.module LIKE ? OR a.action LIKE ? OR u.email LIKE ? OR a.ip_address LIKE ? OR a.user_agent LIKE ? OR CAST(a.record_id AS CHAR) LIKE ?)";
            $term = "%" . trim($search) . "%";
            for ($i = 0; $i < 6; $i++) {
                $params[] = $term;
            }
        }

        if (!empty($module)) {
            $whereClauses[] = "a.module = ?";
            $params[] = trim($module);
        }

        if (!empty($action)) {
            $whereClauses[] = "a.action LIKE ?";
            $params[] = "%" . trim($action) . "%";
        }

        if (!empty($userId)) {
            $whereClauses[] = "a.user_id = ?";
            $params[] = (int)$userId;
        }

        if (!empty($dateFrom)) {
            $whereClauses[] = "a.created_at >= ?";
            $params[] = $dateFrom . ' 00:00:00';
        }

        if (!empty($dateTo)) {
            $whereClauses[] = "a.created_at <= ?";
            $params[] = $dateTo . ' 23:59:59';
        }

        $whereSql = count($whereClauses) ? "WHERE " . implode(" AND ", $whereClauses) : "";

        // Count Total
        $countSql = "SELECT COUNT(*) FROM audit_logs a LEFT JOIN users u ON a.user_id = u.id $whereSql";
        $stmtCount = $this->pdo->prepare($countSql);
        $stmtCount->execute($params);
        $total = (int)$stmtCount->fetchColumn();

        // Allowed Sorts
        $allowedSorts = [
            'id' => 'a.id',
            'created_at' => 'a.created_at',
            'module' => 'a.module',
            'action' => 'a.action',
            'user_id' => 'a.user_id',
            'ip_address' => 'a.ip_address'
        ];
        $orderBy = $allowedSorts[$sortField] ?? 'a.created_at';
        $direction = strtoupper($sortDir) === 'ASC' ? 'ASC' : 'DESC';

        $sql = "
            SELECT 
                a.*, 
                u.email AS user_email,
                CONCAT(IFNULL(u.first_name,''), ' ', IFNULL(u.last_name,'')) AS user_full_name
            FROM audit_logs a
            LEFT JOIN users u ON a.user_id = u.id
            $whereSql
            ORDER BY $orderBy $direction
            LIMIT " . (int)$limit . " OFFSET " . (int)$offset;

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $items = $stmt->fetchAll(\PDO::FETCH_ASSOC);

        return ['total' => $total, 'items' => $items];
    }

    /**
     * Get Single Audit Log Details by ID (Row 128)
     */
    public function getLogById($id, ?int $tenantId = null)
    {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $hasTenant = SchemaHelper::hasColumn($this->pdo, 'audit_logs', 'tenant_id');
        $stmt = $this->pdo->prepare("
            SELECT
                a.*,
                u.email AS user_email,
                CONCAT(IFNULL(u.first_name,''), ' ', IFNULL(u.last_name,'')) AS user_full_name,
                u.role_id
            FROM audit_logs a
            LEFT JOIN users u ON a.user_id = u.id
            WHERE a.id = ?" . ($hasTenant ? " AND a.tenant_id = ?" : "") . "
            LIMIT 1
        ");
        $stmt->execute($hasTenant ? [(int)$id, $tid] : [(int)$id]);
        $rec = $stmt->fetch(\PDO::FETCH_ASSOC);

        if (!$rec) {
            return null;
        }

        return $rec;
    }

    /**
     * Get Retention Settings (Row 130)
     */
    public function getRetentionSettings(?int $tenantId = null)
    {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $hasTenant = SchemaHelper::hasColumn($this->pdo, 'audit_retention_settings', 'tenant_id');
        if ($hasTenant) {
            $stmt = $this->pdo->prepare("SELECT * FROM audit_retention_settings WHERE tenant_id = ? ORDER BY id ASC LIMIT 1");
            $stmt->execute([$tid]);
        } else {
            $stmt = $this->pdo->query("SELECT * FROM audit_retention_settings ORDER BY id ASC LIMIT 1");
        }
        $res = $stmt->fetch(\PDO::FETCH_ASSOC);
        if (!$res) {
            return [
                'id' => 1,
                'tenant_id' => $tid,
                'retention_days' => AuditChainService::MIN_COMPLIANCE_RETENTION_DAYS,
                'min_compliance_retention_days' => AuditChainService::MIN_COMPLIANCE_RETENTION_DAYS,
                'auto_purge_enabled' => 0,
                'archive_before_purge' => 1,
                'last_purge_at' => null,
                'updated_by' => 1,
                'updated_at' => date('Y-m-d H:i:s')
            ];
        }
        $res['min_compliance_retention_days'] = (int)($res['min_compliance_retention_days'] ?? AuditChainService::MIN_COMPLIANCE_RETENTION_DAYS);
        return $res;
    }

    /**
     * Save Retention Settings (Row 130) — enforces minimum 7-year (2557-day) compliance floor.
     */
    public function saveRetentionSettings($days, $autoPurge, $archiveBeforePurge = 1, $userId = 1, ?int $tenantId = null)
    {
        $days = (int)$days;
        if ($days < AuditChainService::MIN_COMPLIANCE_RETENTION_DAYS) {
            throw new \Exception(
                "Minimum 7-year audit log retention (" . AuditChainService::MIN_COMPLIANCE_RETENTION_DAYS . " days) is required under DPDP Rules Schedule I-B."
            );
        }
        $days = min(36500, $days);
        $autoPurge = $autoPurge ? 1 : 0;
        $archiveBeforePurge = $archiveBeforePurge ? 1 : 0;
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $hasTenant = SchemaHelper::hasColumn($this->pdo, 'audit_retention_settings', 'tenant_id');

        if ($hasTenant) {
            $stmt = $this->pdo->prepare("
                UPDATE audit_retention_settings
                SET retention_days = ?, auto_purge_enabled = ?, archive_before_purge = ?, updated_by = ?, updated_at = NOW()
                WHERE tenant_id = ?
            ");
            $stmt->execute([$days, $autoPurge, $archiveBeforePurge, $userId, $tid]);
        } else {
            $stmt = $this->pdo->prepare("
                UPDATE audit_retention_settings
                SET retention_days = ?, auto_purge_enabled = ?, archive_before_purge = ?, updated_by = ?, updated_at = NOW()
                WHERE id = 1
            ");
            $stmt->execute([$days, $autoPurge, $archiveBeforePurge, $userId]);
        }
        return true;
    }

    /**
     * Purge Expired Audit Logs (Row 130) — never deletes logs within the 7-year floor or protected compliance modules.
     */
    public function purgeOldLogs($retentionDays = null, $userId = 1, ?int $tenantId = null)
    {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $settings = $this->getRetentionSettings($tid);
        $effectiveDays = $retentionDays !== null ? (int)$retentionDays : (int)$settings['retention_days'];

        if ($effectiveDays < AuditChainService::MIN_COMPLIANCE_RETENTION_DAYS) {
            throw new \Exception(
                "Retention purge rejected: minimum retention is " . AuditChainService::MIN_COMPLIANCE_RETENTION_DAYS . " days (7 years)."
            );
        }

        $hasTenant = SchemaHelper::hasColumn($this->pdo, 'audit_logs', 'tenant_id');
        $hasRetUntil = SchemaHelper::hasColumn($this->pdo, 'audit_logs', 'retention_until');
        $protected = AuditChainService::getProtectedComplianceModules();
        $placeholders = implode(',', array_fill(0, count($protected), '?'));

        $where = [
            "created_at < NOW() - INTERVAL ? DAY",
            "module NOT IN ({$placeholders})"
        ];
        $params = array_merge([$effectiveDays], $protected);

        if ($hasRetUntil) {
            $where[] = "(retention_until IS NOT NULL AND retention_until <= CURDATE())";
        }
        if ($hasTenant) {
            $where[] = "tenant_id = ?";
            $params[] = $tid;
        }

        $whereSql = implode(' AND ', $where);

        $stmtCount = $this->pdo->prepare("SELECT COUNT(*) FROM audit_logs WHERE {$whereSql}");
        $stmtCount->execute($params);
        $purgeCount = (int)$stmtCount->fetchColumn();

        if ($purgeCount > 0) {
            $stmtDel = $this->pdo->prepare("DELETE FROM audit_logs WHERE {$whereSql}");
            $stmtDel->execute($params);
        }

        if (SchemaHelper::hasColumn($this->pdo, 'audit_retention_settings', 'tenant_id')) {
            $stmtUpdate = $this->pdo->prepare("
                UPDATE audit_retention_settings
                SET last_purge_at = NOW(), updated_by = ?
                WHERE tenant_id = ?
            ");
            $stmtUpdate->execute([$userId, $tid]);
        } else {
            $stmtUpdate = $this->pdo->prepare("
                UPDATE audit_retention_settings
                SET last_purge_at = NOW(), updated_by = ?
                WHERE id = 1
            ");
            $stmtUpdate->execute([$userId]);
        }

        return ['purged_count' => $purgeCount, 'retention_days' => $effectiveDays];
    }
}
