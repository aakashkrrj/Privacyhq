<?php
// governance/backend/models/ReportSummary.php

namespace Backend\Models;

use Backend\Core\SchemaHelper;
use Backend\Core\TenantContext;

class ReportSummary
{
    private $pdo;

    public function __construct(\PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    private function tenantClause(string $table, string $alias = '', ?int $tenantId = null): array
    {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        if (!SchemaHelper::hasColumn($this->pdo, $table, 'tenant_id')) {
            return ['', []];
        }
        $col = $alias !== '' ? "{$alias}.tenant_id" : 'tenant_id';
        return [" AND {$col} = ?", [$tid]];
    }

    /**
     * Executive Dashboard Telemetry & Distribution Analytics (Row 116 & Row 121)
     */
    public function getDashboardMetrics(?int $tenantId = null)
    {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        [$reClause, $reParams] = $this->tenantClause('report_executions', '', $tid);
        [$rsClause, $rsParams] = $this->tenantClause('report_schedules', '', $tid);
        [$paClause, $paParams] = $this->tenantClause('privacy_assessments', '', $tid);
        [$drClause, $drParams] = $this->tenantClause('data_requests', '', $tid);
        [$arClause, $arParams] = $this->tenantClause('assessment_risks', '', $tid);

        // 1. Executive Report KPIs
        $execSql = "
            SELECT
                COUNT(*) AS total_reports,
                SUM(IF(status = 'completed', 1, 0)) AS generated_reports,
                SUM(IF(created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY), 1, 0)) AS period_reports,
                SUM(IF(status = 'failed', 1, 0)) AS failed_reports,
                SUM(IF(status IN ('pending', 'queued'), 1, 0)) AS pending_reports
            FROM report_executions
            WHERE deleted_at IS NULL{$reClause}
        ";
        $stmtExec = $this->pdo->prepare($execSql);
        $stmtExec->execute($reParams);
        $execMetrics = $stmtExec->fetch(\PDO::FETCH_ASSOC);

        // 2. Active Schedules Count
        $schedSql = "SELECT COUNT(*) FROM report_schedules WHERE status = 'active' AND deleted_at IS NULL{$rsClause}";
        $stmtSched = $this->pdo->prepare($schedSql);
        $stmtSched->execute($rsParams);
        $scheduledCount = (int)$stmtSched->fetchColumn();

        // 3. Domain Overview Metrics (Audits, DSR, Risk)
        $auditsQuery = "SELECT COUNT(*) FROM privacy_assessments WHERE status_id != 3 AND deleted_at IS NULL{$paClause}";
        $stmtAud = $this->pdo->prepare($auditsQuery);
        $stmtAud->execute($paParams);
        $activeAudits = (int)$stmtAud->fetchColumn();

        $dsarQuery = "SELECT COUNT(*) as total, SUM(IF(status = 'completed', 1, 0)) as completed FROM data_requests WHERE deleted_at IS NULL{$drClause}";
        $stmtDsr = $this->pdo->prepare($dsarQuery);
        $stmtDsr->execute($drParams);
        $dsarRes = $stmtDsr->fetch(\PDO::FETCH_ASSOC);
        $totalDsar = (int)($dsarRes['total'] ?? 0);
        $completedDsar = (int)($dsarRes['completed'] ?? 0);
        $dsarCompletion = $totalDsar > 0 ? (int)round(($completedDsar / $totalDsar) * 100) : 0;

        $riskQuery = "SELECT COUNT(*) as total, SUM(IF(status = 'mitigated', 1, 0)) as mitigated FROM assessment_risks WHERE 1=1{$arClause}";
        $stmtRisk = $this->pdo->prepare($riskQuery);
        $stmtRisk->execute($arParams);
        $riskRes = $stmtRisk->fetch(\PDO::FETCH_ASSOC);
        $totalRisks = (int)($riskRes['total'] ?? 0);
        $mitigatedRisks = (int)($riskRes['mitigated'] ?? 0);
        $riskMitigation = $totalRisks > 0 ? (int)round(($mitigatedRisks / $totalRisks) * 100) : 0;

        // 4. Distribution Visualizations (Row 121)
        $catSql = "
            SELECT report_type, COUNT(*) AS count
            FROM report_executions
            WHERE deleted_at IS NULL{$reClause}
            GROUP BY report_type
            ORDER BY count DESC
        ";
        $stmtCat = $this->pdo->prepare($catSql);
        $stmtCat->execute($reParams);
        $catDist = $stmtCat->fetchAll(\PDO::FETCH_KEY_PAIR);

        $typeSql = "
            SELECT execution_type, COUNT(*) AS count
            FROM report_executions
            WHERE deleted_at IS NULL{$reClause}
            GROUP BY execution_type
            ORDER BY count DESC
        ";
        $stmtType = $this->pdo->prepare($typeSql);
        $stmtType->execute($reParams);
        $typeDist = $stmtType->fetchAll(\PDO::FETCH_KEY_PAIR);

        $trendSql = "
            SELECT DATE_FORMAT(created_at, '%b %Y') as month, COUNT(*) as count
            FROM report_executions
            WHERE deleted_at IS NULL{$reClause}
            GROUP BY DATE_FORMAT(created_at, '%Y-%m')
            ORDER BY created_at ASC
            LIMIT 6
        ";
        $stmtTrend = $this->pdo->prepare($trendSql);
        $stmtTrend->execute($reParams);
        $trendDist = $stmtTrend->fetchAll(\PDO::FETCH_KEY_PAIR);

        $recentSql = "
            SELECT id, report_code, report_type, title, execution_type, file_format, file_size, status, created_at
            FROM report_executions
            WHERE deleted_at IS NULL{$reClause}
            ORDER BY id DESC
            LIMIT 5
        ";
        $stmtRecent = $this->pdo->prepare($recentSql);
        $stmtRecent->execute($reParams);
        $recent = $stmtRecent->fetchAll(\PDO::FETCH_ASSOC);

        return [
            'total_reports' => (int)($execMetrics['total_reports'] ?? 0),
            'generated_reports' => (int)($execMetrics['generated_reports'] ?? 0),
            'period_reports' => (int)($execMetrics['period_reports'] ?? 0),
            'scheduled_reports' => $scheduledCount,
            'failed_reports' => (int)($execMetrics['failed_reports'] ?? 0),
            'pending_reports' => (int)($execMetrics['pending_reports'] ?? 0),
            'active_audits' => $activeAudits,
            'dsar_completion' => $dsarCompletion,
            'risk_mitigation' => $riskMitigation,
            'total_dsar' => $totalDsar,
            'total_risks' => $totalRisks,
            'category_distribution' => $catDist ?: [],
            'execution_type_distribution' => $typeDist ?: [],
            'monthly_trend' => $trendDist ?: [],
            'recent_executions' => $recent ?: []
        ];
    }

    public function getSummary()
    {
        return $this->getDashboardMetrics();
    }

    /**
     * Paginated Report Executions List (Row 120 Filters)
     */
    public function getExecutionsList($search = null, $reportType = null, $status = null, $executionType = null, $dateFrom = null, $dateTo = null, $limit = 10, $offset = 0, $sortField = 'created_at', $sortDir = 'DESC', ?int $tenantId = null)
    {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $whereClauses = ["e.deleted_at IS NULL"];
        $params = [];

        if (SchemaHelper::hasColumn($this->pdo, 'report_executions', 'tenant_id')) {
            $whereClauses[] = "e.tenant_id = ?";
            $params[] = $tid;
        }

        if (!empty($search)) {
            $whereClauses[] = "(e.report_code LIKE ? OR e.title LIKE ? OR e.report_type LIKE ? OR e.file_name LIKE ?)";
            $term = "%" . trim($search) . "%";
            for ($i = 0; $i < 4; $i++) {
                $params[] = $term;
            }
        }

        if (!empty($reportType)) {
            $whereClauses[] = "e.report_type = ?";
            $params[] = trim($reportType);
        }

        if (!empty($status)) {
            $whereClauses[] = "e.status = ?";
            $params[] = strtolower(trim($status));
        }

        if (!empty($executionType)) {
            $whereClauses[] = "e.execution_type = ?";
            $params[] = strtolower(trim($executionType));
        }

        if (!empty($dateFrom)) {
            $whereClauses[] = "e.created_at >= ?";
            $params[] = $dateFrom . ' 00:00:00';
        }

        if (!empty($dateTo)) {
            $whereClauses[] = "e.created_at <= ?";
            $params[] = $dateTo . ' 23:59:59';
        }

        $whereSql = "WHERE " . implode(" AND ", $whereClauses);

        // Count total matching records
        $countSql = "SELECT COUNT(*) FROM report_executions e $whereSql";
        $stmt = $this->pdo->prepare($countSql);
        $stmt->execute($params);
        $total = (int)$stmt->fetchColumn();

        // Allowed sorts
        $allowedSorts = [
            'id' => 'id',
            'report_code' => 'report_code',
            'report_type' => 'report_type',
            'title' => 'title',
            'execution_type' => 'execution_type',
            'status' => 'status',
            'file_format' => 'file_format',
            'created_at' => 'created_at'
        ];
        $orderBy = $allowedSorts[$sortField] ?? 'created_at';
        $direction = strtoupper($sortDir) === 'ASC' ? 'ASC' : 'DESC';

        $sql = "
            SELECT e.*, u.email AS generator_email, u.first_name AS generator_first, u.last_name AS generator_last
            FROM report_executions e
            LEFT JOIN users u ON e.generated_by = u.id
            $whereSql
            ORDER BY e.$orderBy $direction
            LIMIT " . (int)$limit . " OFFSET " . (int)$offset;

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $items = $stmt->fetchAll(\PDO::FETCH_ASSOC);

        return ['total' => $total, 'items' => $items];
    }

    /**
     * Create execution log
     */
    public function createExecution($data, $userId = 1, ?int $tenantId = null)
    {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $hasTenant = SchemaHelper::hasColumn($this->pdo, 'report_executions', 'tenant_id');
        $reportType = trim($data['report_type'] ?? 'General Compliance');
        $title = trim($data['title'] ?? ($reportType . ' Governance Report'));
        $executionType = strtolower(trim($data['execution_type'] ?? 'manual'));
        $scheduleId = !empty($data['schedule_id']) ? (int)$data['schedule_id'] : null;
        $filtersJson = is_array($data['filters'] ?? null) ? json_encode($data['filters']) : ($data['filters'] ?? json_encode([]));
        $status = strtolower(trim($data['status'] ?? 'completed'));
        $filePath = $data['file_path'] ?? null;
        $fileName = $data['file_name'] ?? ($filePath ? basename($filePath) : null);
        $fileSize = (int)($data['file_size'] ?? 0);
        $fileFormat = strtolower(trim($data['file_format'] ?? 'pdf'));
        $errorMessage = $data['error_message'] ?? null;
        $executionTimeMs = (int)($data['execution_time_ms'] ?? 150);

        $stmtCount = $this->pdo->query("SELECT MAX(id) FROM report_executions");
        $nextId = ((int)$stmtCount->fetchColumn()) + 1;
        $reportCode = 'RPT-' . str_pad($nextId, 4, '0', STR_PAD_LEFT);

        if ($hasTenant) {
            $stmt = $this->pdo->prepare("
                INSERT INTO report_executions
                    (tenant_id, report_code, report_type, title, execution_type, schedule_id, filters, status, file_path, file_name, file_size, file_format, generated_by, error_message, execution_time_ms, created_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
            ");
            $stmt->execute([
                $tid,
                $reportCode, $reportType, $title, $executionType, $scheduleId, $filtersJson,
                $status, $filePath, $fileName, $fileSize, $fileFormat, $userId, $errorMessage, $executionTimeMs
            ]);
        } else {
            $stmt = $this->pdo->prepare("
                INSERT INTO report_executions
                    (report_code, report_type, title, execution_type, schedule_id, filters, status, file_path, file_name, file_size, file_format, generated_by, error_message, execution_time_ms, created_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
            ");
            $stmt->execute([
                $reportCode, $reportType, $title, $executionType, $scheduleId, $filtersJson,
                $status, $filePath, $fileName, $fileSize, $fileFormat, $userId, $errorMessage, $executionTimeMs
            ]);
        }

        return $this->pdo->lastInsertId();
    }

    /**
     * Get single execution record by ID
     */
    public function getExecutionById($id, ?int $tenantId = null)
    {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        [$tClause, $tParams] = $this->tenantClause('report_executions', 'e', $tid);
        $stmt = $this->pdo->prepare("
            SELECT e.*, u.email AS generator_email, u.first_name AS generator_first, u.last_name AS generator_last
            FROM report_executions e
            LEFT JOIN users u ON e.generated_by = u.id
            WHERE e.id = ? AND e.deleted_at IS NULL{$tClause}
            LIMIT 1
        ");
        $stmt->execute(array_merge([(int)$id], $tParams));
        return $stmt->fetch(\PDO::FETCH_ASSOC);
    }

    /**
     * Soft delete execution
     */
    public function deleteExecution($id, $userId = 1, ?int $tenantId = null)
    {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        [$tClause, $tParams] = $this->tenantClause('report_executions', '', $tid);
        $stmt = $this->pdo->prepare("UPDATE report_executions SET deleted_at = NOW() WHERE id = ?{$tClause}");
        return $stmt->execute(array_merge([(int)$id], $tParams));
    }

    /**
     * Report Schedules Management (Row 122)
     */
    public function getSchedulesList($search = null, $status = null, $reportType = null, $limit = 10, $offset = 0, ?int $tenantId = null)
    {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $whereClauses = ["s.deleted_at IS NULL"];
        $params = [];

        if (SchemaHelper::hasColumn($this->pdo, 'report_schedules', 'tenant_id')) {
            $whereClauses[] = "s.tenant_id = ?";
            $params[] = $tid;
        }

        if (!empty($search)) {
            $whereClauses[] = "(s.schedule_code LIKE ? OR s.title LIKE ? OR s.report_type LIKE ? OR s.recipients LIKE ?)";
            $term = "%" . trim($search) . "%";
            for ($i = 0; $i < 4; $i++) {
                $params[] = $term;
            }
        }

        if (!empty($status)) {
            $whereClauses[] = "s.status = ?";
            $params[] = strtolower(trim($status));
        }

        if (!empty($reportType)) {
            $whereClauses[] = "s.report_type = ?";
            $params[] = trim($reportType);
        }

        $whereSql = "WHERE " . implode(" AND ", $whereClauses);

        $countSql = "SELECT COUNT(*) FROM report_schedules s $whereSql";
        $stmt = $this->pdo->prepare($countSql);
        $stmt->execute($params);
        $total = (int)$stmt->fetchColumn();

        $sql = "
            SELECT s.*, u.email AS creator_email, u.first_name AS creator_first, u.last_name AS creator_last
            FROM report_schedules s
            LEFT JOIN users u ON s.created_by = u.id
            $whereSql
            ORDER BY s.id DESC
            LIMIT " . (int)$limit . " OFFSET " . (int)$offset;

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $items = $stmt->fetchAll(\PDO::FETCH_ASSOC);

        return ['total' => $total, 'items' => $items];
    }

    /**
     * Create report schedule
     */
    public function createSchedule($data, $userId = 1, ?int $tenantId = null)
    {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $hasTenant = SchemaHelper::hasColumn($this->pdo, 'report_schedules', 'tenant_id');
        $reportType = trim($data['report_type'] ?? 'DSR Performance');
        $title = trim($data['title'] ?? ($reportType . ' Recurring Digest'));
        $frequency = strtolower(trim($data['frequency'] ?? 'weekly'));
        $filtersJson = is_array($data['filters'] ?? null) ? json_encode($data['filters']) : ($data['filters'] ?? json_encode([]));
        $exportFormat = strtolower(trim($data['export_format'] ?? 'pdf'));
        $recipients = trim($data['recipients'] ?? 'dpo@privacyhq.com');
        $status = strtolower(trim($data['status'] ?? 'active'));

        $nextRun = date('Y-m-d H:i:s', strtotime('+7 days'));
        if ($frequency === 'daily') {
            $nextRun = date('Y-m-d H:i:s', strtotime('+1 day'));
        } elseif ($frequency === 'monthly') {
            $nextRun = date('Y-m-d H:i:s', strtotime('+30 days'));
        }

        $stmtCount = $this->pdo->query("SELECT MAX(id) FROM report_schedules");
        $nextId = ((int)$stmtCount->fetchColumn()) + 1;
        $scheduleCode = 'SCH-' . str_pad($nextId, 4, '0', STR_PAD_LEFT);

        if ($hasTenant) {
            $stmt = $this->pdo->prepare("
                INSERT INTO report_schedules
                    (tenant_id, schedule_code, report_type, title, frequency, filters, export_format, recipients, next_run_at, status, created_by, created_at, updated_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())
            ");
            $stmt->execute([
                $tid, $scheduleCode, $reportType, $title, $frequency, $filtersJson, $exportFormat, $recipients, $nextRun, $status, $userId
            ]);
        } else {
            $stmt = $this->pdo->prepare("
                INSERT INTO report_schedules
                    (schedule_code, report_type, title, frequency, filters, export_format, recipients, next_run_at, status, created_by, created_at, updated_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())
            ");
            $stmt->execute([
                $scheduleCode, $reportType, $title, $frequency, $filtersJson, $exportFormat, $recipients, $nextRun, $status, $userId
            ]);
        }

        return $this->pdo->lastInsertId();
    }

    /**
     * Update existing schedule
     */
    public function updateSchedule($id, $data, $userId = 1, ?int $tenantId = null)
    {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $existing = $this->getScheduleById($id, $tid);
        if (!$existing) {
            throw new \Exception("Report schedule not found.");
        }

        $reportType = trim($data['report_type'] ?? $existing['report_type']);
        $title = trim($data['title'] ?? $existing['title']);
        $frequency = strtolower(trim($data['frequency'] ?? $existing['frequency']));
        $filtersJson = is_array($data['filters'] ?? null) ? json_encode($data['filters']) : ($data['filters'] ?? $existing['filters']);
        $exportFormat = strtolower(trim($data['export_format'] ?? $existing['export_format']));
        $recipients = trim($data['recipients'] ?? $existing['recipients']);
        $status = strtolower(trim($data['status'] ?? $existing['status']));

        $nextRun = $existing['next_run_at'];
        if ($frequency !== $existing['frequency']) {
            if ($frequency === 'daily') {
                $nextRun = date('Y-m-d H:i:s', strtotime('+1 day'));
            } elseif ($frequency === 'weekly') {
                $nextRun = date('Y-m-d H:i:s', strtotime('+7 days'));
            } elseif ($frequency === 'monthly') {
                $nextRun = date('Y-m-d H:i:s', strtotime('+30 days'));
            }
        }

        [$tClause, $tParams] = $this->tenantClause('report_schedules', '', $tid);
        $stmt = $this->pdo->prepare("
            UPDATE report_schedules
            SET report_type = ?,
                title = ?,
                frequency = ?,
                filters = ?,
                export_format = ?,
                recipients = ?,
                next_run_at = ?,
                status = ?,
                updated_at = NOW()
            WHERE id = ? AND deleted_at IS NULL{$tClause}
        ");
        return $stmt->execute(array_merge([
            $reportType, $title, $frequency, $filtersJson, $exportFormat, $recipients, $nextRun, $status, (int)$id
        ], $tParams));
    }

    /**
     * Fetch schedule by ID
     */
    public function getScheduleById($id, ?int $tenantId = null)
    {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        [$tClause, $tParams] = $this->tenantClause('report_schedules', '', $tid);
        $stmt = $this->pdo->prepare("SELECT * FROM report_schedules WHERE id = ? AND deleted_at IS NULL{$tClause} LIMIT 1");
        $stmt->execute(array_merge([(int)$id], $tParams));
        return $stmt->fetch(\PDO::FETCH_ASSOC);
    }

    /**
     * Toggle schedule status (active / paused / disabled)
     */
    public function toggleScheduleStatus($id, $status, $userId = 1, ?int $tenantId = null)
    {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        [$tClause, $tParams] = $this->tenantClause('report_schedules', '', $tid);
        $stmt = $this->pdo->prepare("UPDATE report_schedules SET status = ?, updated_at = NOW() WHERE id = ? AND deleted_at IS NULL{$tClause}");
        return $stmt->execute(array_merge([strtolower($status), (int)$id], $tParams));
    }

    /**
     * Delete schedule
     */
    public function deleteSchedule($id, $userId = 1, ?int $tenantId = null)
    {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        [$tClause, $tParams] = $this->tenantClause('report_schedules', '', $tid);
        $stmt = $this->pdo->prepare("UPDATE report_schedules SET deleted_at = NOW() WHERE id = ?{$tClause}");
        return $stmt->execute(array_merge([(int)$id], $tParams));
    }

    /**
     * Fetch due schedules for cron runner
     */
    public function getDueSchedules()
    {
        $stmt = $this->pdo->query("
            SELECT * FROM report_schedules 
            WHERE status = 'active' AND (next_run_at <= NOW() OR next_run_at IS NULL) AND deleted_at IS NULL
        ");
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    /**
     * Update schedule after execution
     */
    public function updateScheduleAfterRun($id, $frequency)
    {
        $interval = '+7 days';
        if ($frequency === 'daily') $interval = '+1 day';
        if ($frequency === 'monthly') $interval = '+30 days';

        $nextRun = date('Y-m-d H:i:s', strtotime($interval));
        $stmt = $this->pdo->prepare("UPDATE report_schedules SET last_run_at = NOW(), next_run_at = ?, updated_at = NOW() WHERE id = ?");
        $stmt->execute([$nextRun, (int)$id]);
    }

    // Module-specific Report Generators for live database data
    public function getVendorRiskReport(?int $tenantId = null)
    {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        [$vClause, $vParams] = $this->tenantClause('vendors', 'v', $tid);

        $kpiQuery = "
            SELECT
                COUNT(v.id) as total,
                SUM(IF(va.risk_score >= 90, 1, 0)) as critical_risk,
                SUM(IF(va.risk_score >= 80 AND va.risk_score < 90, 1, 0)) as high_risk,
                SUM(IF(va.risk_score >= 50 AND va.risk_score < 80, 1, 0)) as medium_risk,
                SUM(IF(va.risk_score < 50 OR va.risk_score IS NULL, 1, 0)) as low_risk,
                SUM(IF(va.status = 'Compliant', 1, 0)) as compliant_count
            FROM vendors v
            LEFT JOIN vendor_assessments va ON v.id = va.vendor_id
            WHERE v.deleted_at IS NULL{$vClause}
        ";
        $stmtKpi = $this->pdo->prepare($kpiQuery);
        $stmtKpi->execute($vParams);
        $kpis = $stmtKpi->fetch(\PDO::FETCH_ASSOC);

        $listQuery = "
            SELECT v.id, v.name as vendor_name, v.service_type as category, va.status as dpa_status,
                   IF(va.risk_score >= 80, 'Critical', IF(va.risk_score >= 50, 'Medium', 'Low')) as risk_level
            FROM vendors v
            LEFT JOIN vendor_assessments va ON v.id = va.vendor_id
            WHERE v.deleted_at IS NULL{$vClause}
            ORDER BY v.id DESC
        ";
        $stmtList = $this->pdo->prepare($listQuery);
        $stmtList->execute($vParams);
        $vendors = $stmtList->fetchAll(\PDO::FETCH_ASSOC);

        return ['kpis' => $kpis, 'vendors' => $vendors];
    }

    public function getRiskRegisterReport(?int $tenantId = null)
    {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        [$arClause, $arParams] = $this->tenantClause('assessment_risks', 'ar', $tid);
        [$plainClause, $plainParams] = $this->tenantClause('assessment_risks', '', $tid);

        $highQuery = "
            SELECT COUNT(*)
            FROM assessment_risks ar
            JOIN risk_matrix rm ON ar.inherent_risk_matrix_id = rm.id
            WHERE rm.risk_level_name = 'High' AND ar.status != 'mitigated'{$arClause}
        ";
        $sHigh = $this->pdo->prepare($highQuery);
        $sHigh->execute($arParams);
        $highRisks = $sHigh->fetchColumn();

        $sTotal = $this->pdo->prepare("SELECT COUNT(*) FROM assessment_risks WHERE 1=1{$plainClause}");
        $sTotal->execute($plainParams);
        $totalRisks = $sTotal->fetchColumn();

        $sMit = $this->pdo->prepare("SELECT COUNT(*) FROM assessment_risks WHERE status = 'mitigated'{$plainClause}");
        $sMit->execute($plainParams);
        $mitigatedRisks = $sMit->fetchColumn();

        $sNeed = $this->pdo->prepare("SELECT COUNT(*) FROM assessment_risks WHERE status = 'open'{$plainClause}");
        $sNeed->execute($plainParams);
        $needsAction = $sNeed->fetchColumn();

        $listQuery = "
            SELECT
                ar.id,
                ar.description as title,
                rc.category_name as category,
                rm.likelihood_name as likelihood,
                rm.impact_name as impact,
                rm.risk_level_name as risk_level,
                ar.status as status,
                rmit.implementation_details as mitigation
            FROM assessment_risks ar
            LEFT JOIN risk_categories rc ON ar.risk_category_id = rc.id
            LEFT JOIN risk_matrix rm ON ar.inherent_risk_matrix_id = rm.id
            LEFT JOIN risk_mitigations rmit ON ar.id = rmit.risk_id
            WHERE 1=1{$arClause}
            ORDER BY ar.id DESC
        ";
        $sList = $this->pdo->prepare($listQuery);
        $sList->execute($arParams);
        $items = $sList->fetchAll(\PDO::FETCH_ASSOC);

        return [
            'kpis' => [
                'total_risks' => $totalRisks ?? 0,
                'high_risks' => $highRisks ?? 0,
                'mitigated_risks' => $mitigatedRisks ?? 0,
                'needs_action' => $needsAction ?? 0
            ],
            'risks' => $items
        ];
    }

    public function getRopaReport(?int $tenantId = null)
    {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        [$paClause, $paParams] = $this->tenantClause('processing_activities', '', $tid);

        $kpiQuery = "
            SELECT
                COUNT(*) as total_activities,
                SUM(IF(status = 'active', 1, 0)) as active_activities,
                SUM(IF(status = 'inactive', 1, 0)) as inactive_activities
            FROM processing_activities
            WHERE deleted_at IS NULL{$paClause}
        ";
        $stmtKpi = $this->pdo->prepare($kpiQuery);
        $stmtKpi->execute($paParams);
        $kpis = $stmtKpi->fetch(\PDO::FETCH_ASSOC);

        $listQuery = "
            SELECT *
            FROM processing_activities
            WHERE deleted_at IS NULL{$paClause}
            ORDER BY created_at DESC
        ";
        $stmtList = $this->pdo->prepare($listQuery);
        $stmtList->execute($paParams);
        $items = $stmtList->fetchAll(\PDO::FETCH_ASSOC);

        return [
            'kpis' => [
                'total_activities' => $kpis['total_activities'] ?? 0,
                'active_activities' => $kpis['active_activities'] ?? 0,
                'inactive_activities' => $kpis['inactive_activities'] ?? 0
            ],
            'activities' => $items
        ];
    }

    public function getPoliciesReport(?int $tenantId = null)
    {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        [$ppClause, $ppParams] = $this->tenantClause('privacy_policies', '', $tid);

        $scalar = function (string $sql) use ($ppParams) {
            $s = $this->pdo->prepare($sql);
            $s->execute($ppParams);
            return $s->fetchColumn();
        };

        $total = $scalar("SELECT COUNT(*) FROM privacy_policies WHERE deleted_at IS NULL{$ppClause}");
        $active = $scalar("SELECT COUNT(*) FROM privacy_policies WHERE status = 'active' AND deleted_at IS NULL{$ppClause}");
        $draft = $scalar("SELECT COUNT(*) FROM privacy_policies WHERE status = 'draft' AND deleted_at IS NULL{$ppClause}");
        $archived = $scalar("SELECT COUNT(*) FROM privacy_policies WHERE status = 'archived' AND deleted_at IS NULL{$ppClause}");

        $sql = "SELECT * FROM privacy_policies WHERE deleted_at IS NULL{$ppClause} ORDER BY updated_at DESC";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($ppParams);
        $items = $stmt->fetchAll(\PDO::FETCH_ASSOC);

        return [
            'kpis' => [
                'total_policies' => $total ?? 0,
                'active_policies' => $active ?? 0,
                'draft_policies' => $draft ?? 0,
                'archived_policies' => $archived ?? 0
            ],
            'policies' => $items
        ];
    }

    public function getDsrReport(?int $tenantId = null)
    {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        [$drPlainClause, $drPlainParams] = $this->tenantClause('data_requests', '', $tid);
        [$drAliasClause, $drAliasParams] = $this->tenantClause('data_requests', 'dr', $tid);

        $kpiStmt = $this->pdo->prepare("
            SELECT
                COUNT(*) AS total,
                SUM(IF(status IN ('open','assigned','verifying','processing','waiting'), 1, 0)) AS pending,
                SUM(IF(status = 'completed', 1, 0)) AS completed,
                SUM(IF(status IN ('open','assigned','verifying','processing','waiting') AND priority IN ('High','Urgent'), 1, 0)) AS `high_priority`,
                SUM(IF(verification_status = 'verified', 1, 0)) AS verified_count,
                SUM(IF(verification_status = 'pending', 1, 0)) AS pending_ver_count
            FROM data_requests
            WHERE deleted_at IS NULL{$drPlainClause}
        ");
        $kpiStmt->execute($drPlainParams);
        $kpiRow = $kpiStmt->fetch(\PDO::FETCH_ASSOC) ?: [];

        $slaStmt = $this->pdo->prepare("
            SELECT
                AVG(DATEDIFF(COALESCE(resolved_at, updated_at), created_at)) AS avg_days,
                COUNT(*) AS total_completed,
                SUM(IF(DATE(COALESCE(resolved_at, updated_at)) <= due_date, 1, 0)) AS in_sla
            FROM data_requests
            WHERE status = 'completed' AND deleted_at IS NULL{$drPlainClause}
        ");
        $slaStmt->execute($drPlainParams);
        $slaRow = $slaStmt->fetch(\PDO::FETCH_ASSOC) ?: [];
        $avgResolution = isset($slaRow['avg_days']) && $slaRow['avg_days'] !== null
            ? round((float)$slaRow['avg_days'], 1) . ' Days'
            : '0.0 Days';
        $slaCompliance = !empty($slaRow['total_completed'])
            ? round(((int)$slaRow['in_sla'] / (int)$slaRow['total_completed']) * 100) . '%'
            : '100%';

        $distStmt = $this->pdo->prepare("
            SELECT request_type, COUNT(*) AS cnt
            FROM data_requests
            WHERE deleted_at IS NULL{$drPlainClause}
            GROUP BY request_type
        ");
        $distStmt->execute($drPlainParams);
        $typeDist = $distStmt->fetchAll(\PDO::FETCH_KEY_PAIR) ?: [];

        $hasEnc = SchemaHelper::hasColumn($this->pdo, 'data_subjects', 'email_encrypted');
        $encSelect = $hasEnc
            ? ", ds.email AS ds_email, ds.name AS ds_name, ds.phone AS ds_phone, ds.email_encrypted, ds.name_encrypted, ds.phone_encrypted, ds.identifier_hmac, ds.tenant_id AS ds_tenant_id"
            : ", ds.email AS ds_email, ds.name AS ds_name, ds.phone AS ds_phone";

        $sql = "
            SELECT dr.*, ds.identifier_hash as subject_email{$encSelect}
            FROM data_requests dr
            LEFT JOIN data_subjects ds ON dr.data_subject_id = ds.id
            WHERE dr.deleted_at IS NULL{$drAliasClause}
            ORDER BY dr.id DESC
        ";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($drAliasParams);
        $items = $stmt->fetchAll(\PDO::FETCH_ASSOC);

        foreach ($items as &$row) {
            $ctx = [
                'tenant_id' => $row['ds_tenant_id'] ?? $tid,
                'email_encrypted' => $row['email_encrypted'] ?? null,
                'name_encrypted' => $row['name_encrypted'] ?? null,
                'phone_encrypted' => $row['phone_encrypted'] ?? null,
                'identifier_hmac' => $row['identifier_hmac'] ?? null,
                'email' => $row['ds_email'] ?? null,
                'name' => $row['ds_name'] ?? null,
                'phone' => $row['ds_phone'] ?? null,
            ];
            $row['subject_email'] = DataSubject::resolveField($ctx, 'email', 'email_encrypted', (string)($row['subject_email'] ?? ''));
            $row['subject_name'] = DataSubject::resolveField($ctx, 'name', 'name_encrypted', (string)($row['ds_name'] ?? ''));
            $row['subject_phone'] = DataSubject::resolveField($ctx, 'phone', 'phone_encrypted', (string)($row['ds_phone'] ?? ''));
            unset($row['email_encrypted'], $row['name_encrypted'], $row['phone_encrypted'], $row['identifier_hmac'], $row['ds_tenant_id'], $row['ds_email'], $row['ds_name'], $row['ds_phone']);
        }

        return [
            'kpis' => [
                'total' => (int)($kpiRow['total'] ?? 0),
                'pending' => (int)($kpiRow['pending'] ?? 0),
                'completed' => (int)($kpiRow['completed'] ?? 0),
                'sla_compliance' => $slaCompliance,
                'avg_resolution' => $avgResolution,
                'high_priority' => (int)($kpiRow['high_priority'] ?? 0),
                'verification' => [
                    'verified' => (int)($kpiRow['verified_count'] ?? 0),
                    'pending' => (int)($kpiRow['pending_ver_count'] ?? 0),
                ],
            ],
            'distributions' => [
                'type' => $typeDist,
            ],
            'requests' => $items,
        ];
    }

    public function getIncidentReport(?int $tenantId = null)
    {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        [$incClause, $incParams] = $this->tenantClause('incidents', '', $tid);

        $scalar = function (string $sql) use ($incParams) {
            $s = $this->pdo->prepare($sql);
            $s->execute($incParams);
            return $s->fetchColumn();
        };

        $total = $scalar("SELECT COUNT(*) FROM incidents WHERE deleted_at IS NULL{$incClause}");
        $open = $scalar("SELECT COUNT(*) FROM incidents WHERE status = 'Open' AND deleted_at IS NULL{$incClause}");
        $resolved = $scalar("SELECT COUNT(*) FROM incidents WHERE status = 'Resolved' AND deleted_at IS NULL{$incClause}");

        $sql = "SELECT * FROM incidents WHERE deleted_at IS NULL{$incClause} ORDER BY created_at DESC";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($incParams);
        $items = $stmt->fetchAll(\PDO::FETCH_ASSOC);

        return [
            'kpis' => [
                'total' => $total ?? 0,
                'open' => $open ?? 0,
                'resolved' => $resolved ?? 0
            ],
            'incidents' => $items
        ];
    }
}
