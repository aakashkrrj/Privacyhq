<?php
// governance/backend/models/Incident.php

namespace Backend\Models;

use Backend\Core\SchemaHelper;
use Backend\Core\TenantContext;

require_once __DIR__ . '/../core/SchemaHelper.php';
require_once __DIR__ . '/../core/TenantContext.php';

class Incident
{
    private $pdo;

    public function __construct(\PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    private function tenantClause(string $table, string $alias = '', ?int $tenantId = null): array
    {
        if (!SchemaHelper::hasColumn($this->pdo, $table, 'tenant_id')) {
            return ['', []];
        }
        $prefix = $alias !== '' ? $alias . '.' : '';
        return [" AND {$prefix}tenant_id = ?", [TenantContext::getCurrentTenantId($tenantId)]];
    }

    /**
     * Create a new incident record
     */
    public function create($summary, $description, $incidentType = 'Data Privacy', $severity = 'Medium', $priority = 'Medium', $impactedRecords = 0, $affectedSystem = 'Core System', $dueDate = null, $assignedTo = null, $assignedTeam = 'Response Team', $reportedBy = 1, ?int $tenantId = null)
    {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        if ($assignedTo && SchemaHelper::hasColumn($this->pdo, 'users', 'tenant_id')) {
            $chk = $this->pdo->prepare("SELECT id FROM users WHERE id = ? AND deleted_at IS NULL AND tenant_id = ? LIMIT 1");
            $chk->execute([(int)$assignedTo, $tid]);
            if (!$chk->fetchColumn()) {
                throw new \Exception("Selected assignee does not belong to the active tenant.");
            }
        }

        if (SchemaHelper::hasColumn($this->pdo, 'incidents', 'tenant_id')) {
            $stmt = $this->pdo->prepare("
                INSERT INTO incidents 
                    (tenant_id, summary, description, incident_type, severity, priority, impacted_records, affected_system, status, due_date, assigned_to, assigned_team, reported_by, created_at, updated_at) 
                VALUES 
                    (?, ?, ?, ?, ?, ?, ?, ?, 'Open', ?, ?, ?, ?, NOW(), NOW())
            ");
            $stmt->execute([
                $tid,
                $summary,
                $description,
                $incidentType,
                $severity,
                $priority,
                (int)$impactedRecords,
                $affectedSystem,
                $dueDate ?: null,
                $assignedTo ?: null,
                $assignedTeam,
                $reportedBy
            ]);
        } else {
            $stmt = $this->pdo->prepare("
                INSERT INTO incidents 
                    (summary, description, incident_type, severity, priority, impacted_records, affected_system, status, due_date, assigned_to, assigned_team, reported_by, created_at, updated_at) 
                VALUES 
                    (?, ?, ?, ?, ?, ?, ?, 'Open', ?, ?, ?, ?, NOW(), NOW())
            ");
            $stmt->execute([
                $summary,
                $description,
                $incidentType,
                $severity,
                $priority,
                (int)$impactedRecords,
                $affectedSystem,
                $dueDate ?: null,
                $assignedTo ?: null,
                $assignedTeam,
                $reportedBy
            ]);
        }
        $id = $this->pdo->lastInsertId();

        $this->logTimeline($id, 'Incident Reported', $reportedBy, null, 'Open', 'Incident initialized and logged.', $tid);

        return $id;
    }

    /**
     * Update an existing incident record
     */
    public function update($id, $summary, $description, $incidentType, $severity, $priority, $impactedRecords, $affectedSystem, $dueDate, $status, $userId = 1, ?int $tenantId = null)
    {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $old = $this->findById($id, $tid);
        if (!$old) {
            throw new \Exception("Incident not found.");
        }

        $resolvedAt = null;
        if (in_array($status, ['Resolved', 'Closed']) && !in_array($old['status'], ['Resolved', 'Closed'])) {
            $resolvedAt = date('Y-m-d H:i:s');
        } elseif ($old['resolved_at']) {
            $resolvedAt = $old['resolved_at'];
        }

        [$tClause, $tParams] = $this->tenantClause('incidents', '', $tid);
        $stmt = $this->pdo->prepare("
            UPDATE incidents 
            SET summary = ?, 
                description = ?, 
                incident_type = ?,
                severity = ?, 
                priority = ?,
                impacted_records = ?, 
                affected_system = ?,
                due_date = ?,
                status = ?, 
                resolved_at = ?,
                updated_at = NOW()
            WHERE id = ? AND deleted_at IS NULL{$tClause}
        ");
        $success = $stmt->execute(array_merge([
            $summary,
            $description,
            $incidentType,
            $severity,
            $priority,
            (int)$impactedRecords,
            $affectedSystem,
            $dueDate ?: null,
            $status,
            $resolvedAt,
            (int)$id
        ], $tParams));

        if ($success) {
            if ($old['status'] !== $status) {
                $this->logTimeline($id, 'Status Changed', $userId, $old['status'], $status, "Status updated from {$old['status']} to {$status}.", $tid);
            }
            if ($old['severity'] !== $severity) {
                $this->logTimeline($id, 'Severity Changed', $userId, $old['severity'], $severity, "Severity adjusted to {$severity}.", $tid);
            }
        }

        return $success;
    }

    /**
     * Soft delete incident
     */
    public function delete($id, $userId = 1, ?int $tenantId = null)
    {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        [$tClause, $tParams] = $this->tenantClause('incidents', '', $tid);
        $stmt = $this->pdo->prepare("UPDATE incidents SET deleted_at = NOW() WHERE id = ? AND deleted_at IS NULL{$tClause}");
        $success = $stmt->execute(array_merge([(int)$id], $tParams));
        if ($success && $stmt->rowCount() > 0) {
            $this->logTimeline($id, 'Incident Deleted', $userId, null, 'Deleted', 'Incident moved to trash/soft-deleted.', $tid);
        }
        return $success;
    }

    /**
     * Assign incident to user / team
     */
    public function assign($id, $assignedTo = null, $assignedTeam = 'Response Team', $dueDate = null, $userId = 1, ?int $tenantId = null)
    {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $old = $this->findById($id, $tid);
        if (!$old) {
            throw new \Exception("Incident not found.");
        }
        if ($assignedTo && SchemaHelper::hasColumn($this->pdo, 'users', 'tenant_id')) {
            $chk = $this->pdo->prepare("SELECT id FROM users WHERE id = ? AND deleted_at IS NULL AND tenant_id = ? LIMIT 1");
            $chk->execute([(int)$assignedTo, $tid]);
            if (!$chk->fetchColumn()) {
                throw new \Exception("Selected assignee does not belong to the active tenant.");
            }
        }

        [$tClause, $tParams] = $this->tenantClause('incidents', '', $tid);
        $stmt = $this->pdo->prepare("
            UPDATE incidents 
            SET assigned_to = ?, 
                assigned_team = ?, 
                due_date = ?,
                status = IF(status = 'Open', 'Investigating', status),
                updated_at = NOW()
            WHERE id = ? AND deleted_at IS NULL{$tClause}
        ");
        $success = $stmt->execute(array_merge([$assignedTo ?: null, $assignedTeam, $dueDate ?: null, (int)$id], $tParams));

        if ($success) {
            $details = "Assigned to Team: {$assignedTeam}";
            if ($assignedTo) {
                $details .= " (User ID: {$assignedTo})";
            }
            if ($dueDate) {
                $details .= ", Due Date: {$dueDate}";
            }
            $this->logTimeline($id, 'Incident Assigned', $userId, $old['status'], ($old['status'] === 'Open' ? 'Investigating' : $old['status']), $details, $tid);
        }

        return $success;
    }

    /**
     * Find single incident by ID with user details
     */
    public function findById($id, ?int $tenantId = null)
    {
        [$tClause, $tParams] = $this->tenantClause('incidents', 'i', $tenantId);
        $stmt = $this->pdo->prepare("
            SELECT i.*, 
                   u1.email AS reporter_email, u1.first_name AS reporter_first, u1.last_name AS reporter_last,
                   u2.email AS assignee_email, u2.first_name AS assignee_first, u2.last_name AS assignee_last
            FROM incidents i
            LEFT JOIN users u1 ON i.reported_by = u1.id
            LEFT JOIN users u2 ON i.assigned_to = u2.id
            WHERE i.id = ? AND i.deleted_at IS NULL{$tClause}
            LIMIT 1
        ");
        $stmt->execute(array_merge([(int)$id], $tParams));
        return $stmt->fetch(\PDO::FETCH_ASSOC);
    }

    /**
     * Get paginated incident list
     */
    public function getList($search = null, $statusFilter = null, $severityFilter = null, $typeFilter = null, $assignedTo = null, $limit = 10, $offset = 0, ?int $tenantId = null)
    {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $whereClauses = ["i.deleted_at IS NULL"];
        $params = [];

        if (SchemaHelper::hasColumn($this->pdo, 'incidents', 'tenant_id')) {
            $whereClauses[] = "i.tenant_id = ?";
            $params[] = $tid;
        }

        if (!empty($search)) {
            $whereClauses[] = "(i.summary LIKE ? OR i.description LIKE ? OR i.affected_system LIKE ?)";
            $term = "%" . trim($search) . "%";
            $params[] = $term;
            $params[] = $term;
            $params[] = $term;
        }
        if (!empty($statusFilter)) {
            $whereClauses[] = "i.status = ?";
            $params[] = $statusFilter;
        }
        if (!empty($severityFilter)) {
            $whereClauses[] = "i.severity = ?";
            $params[] = $severityFilter;
        }
        if (!empty($typeFilter)) {
            $whereClauses[] = "i.incident_type = ?";
            $params[] = $typeFilter;
        }
        if (!empty($assignedTo)) {
            $whereClauses[] = "i.assigned_to = ?";
            $params[] = (int)$assignedTo;
        }

        $whereSql = "WHERE " . implode(" AND ", $whereClauses);

        // Count total matching
        $countSql = "SELECT COUNT(*) FROM incidents i $whereSql";
        $stmt = $this->pdo->prepare($countSql);
        $stmt->execute($params);
        $total = (int)$stmt->fetchColumn();

        // Fetch paginated list
        $sql = "
            SELECT i.*, 
                   u1.email AS reporter_email,
                   u2.email AS assignee_email
            FROM incidents i
            LEFT JOIN users u1 ON i.reported_by = u1.id
            LEFT JOIN users u2 ON i.assigned_to = u2.id
            $whereSql
            ORDER BY i.created_at DESC
            LIMIT " . (int)$limit . " OFFSET " . (int)$offset;

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $items = $stmt->fetchAll(\PDO::FETCH_ASSOC);

        return ['total' => $total, 'items' => $items];
    }

    /**
     * Dashboard live database metrics
     */
    public function getDashboardMetrics(?int $tenantId = null)
    {
        [$tClause, $tParams] = $this->tenantClause('incidents', '', $tenantId);
        $kpiQuery = "
            SELECT 
                COUNT(*) as total,
                SUM(IF(status IN ('Open', 'Investigating', 'Contained'), 1, 0)) as active_incidents,
                SUM(IF(severity = 'Critical', 1, 0)) as crit_severity,
                SUM(IF(severity = 'High', 1, 0)) as high_severity,
                SUM(IF(severity = 'Medium', 1, 0)) as med_severity,
                SUM(IF(severity = 'Low', 1, 0)) as low_severity,
                SUM(IF(status IN ('Resolved', 'Closed'), 1, 0)) as resolved_incidents,
                SUM(IF(status = 'Open', 1, 0)) as open_count,
                SUM(IF(status = 'Investigating', 1, 0)) as investigating_count,
                SUM(IF(status = 'Contained', 1, 0)) as contained_count,
                SUM(IF(status = 'Closed', 1, 0)) as closed_count,
                SUM(IF(due_date IS NOT NULL AND due_date < CURDATE() AND status NOT IN ('Resolved', 'Closed'), 1, 0)) as overdue_incidents
            FROM incidents
            WHERE deleted_at IS NULL{$tClause}
        ";
        $stmtKpi = $this->pdo->prepare($kpiQuery);
        $stmtKpi->execute($tParams);
        $kpiRes = $stmtKpi->fetch(\PDO::FETCH_ASSOC);
        $total = (int)($kpiRes['total'] ?? 0);
        $resolved = (int)($kpiRes['resolved_incidents'] ?? 0);

        $resolutionRate = '0%';
        if ($total > 0) {
            $resolutionRate = round(($resolved / $total) * 100, 1) . '%';
        }

        $monthQuery = "
            SELECT COUNT(*) 
            FROM incidents 
            WHERE deleted_at IS NULL AND created_at >= DATE_FORMAT(NOW() ,'%Y-%m-01'){$tClause}
        ";
        $stmtMonth = $this->pdo->prepare($monthQuery);
        $stmtMonth->execute($tParams);
        $newThisMonth = (int)$stmtMonth->fetchColumn();

        // Fetch recent incident activity
        $recentSql = "
            SELECT id, summary, severity, status, created_at 
            FROM incidents 
            WHERE deleted_at IS NULL{$tClause}
            ORDER BY created_at DESC 
            LIMIT 5
        ";
        $stmtRecent = $this->pdo->prepare($recentSql);
        $stmtRecent->execute($tParams);
        $recent = $stmtRecent->fetchAll(\PDO::FETCH_ASSOC);

        return [
            'total' => $total,
            'active_incidents' => (int)($kpiRes['active_incidents'] ?? 0),
            'high_severity' => (int)($kpiRes['high_severity'] ?? 0) + (int)($kpiRes['crit_severity'] ?? 0),
            'resolved' => $resolved,
            'resolution_rate' => $resolutionRate,
            'new_this_month' => $newThisMonth,
            'overdue_incidents' => (int)($kpiRes['overdue_incidents'] ?? 0),
            'distribution' => [
                'critical' => (int)($kpiRes['crit_severity'] ?? 0),
                'high' => (int)($kpiRes['high_severity'] ?? 0),
                'medium' => (int)($kpiRes['med_severity'] ?? 0),
                'low' => (int)($kpiRes['low_severity'] ?? 0)
            ],
            'status_distribution' => [
                'open' => (int)($kpiRes['open_count'] ?? 0),
                'investigating' => (int)($kpiRes['investigating_count'] ?? 0),
                'contained' => (int)($kpiRes['contained_count'] ?? 0),
                'resolved' => $resolved,
                'closed' => (int)($kpiRes['closed_count'] ?? 0)
            ],
            'recent_activity' => $recent
        ];
    }

    /**
     * Update containment and remediation details
     */
    public function updateRemediation($id, $containment, $remediation, $rootCause = null, $preventiveActions = null, $userId = 1, ?int $tenantId = null)
    {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $old = $this->findById($id, $tid);
        if (!$old) {
            throw new \Exception("Incident not found.");
        }

        [$tClause, $tParams] = $this->tenantClause('incidents', '', $tid);
        $stmt = $this->pdo->prepare("
            UPDATE incidents 
            SET containment_actions = ?, 
                remediation_notes = ?,
                root_cause = ?,
                preventive_actions = ?,
                status = IF(status IN ('Open', 'Investigating'), 'Contained', status),
                updated_at = NOW()
            WHERE id = ? AND deleted_at IS NULL{$tClause}
        ");
        $success = $stmt->execute(array_merge([$containment, $remediation, $rootCause, $preventiveActions, (int)$id], $tParams));

        if ($success) {
            $this->logTimeline($id, 'Containment & Remediation Logged', $userId, $old['status'], ($old['status'] === 'Open' ? 'Contained' : $old['status']), "Containment actions and remediation notes updated.", $tid);
        }

        return $success;
    }

    /**
     * Update escalation & regulatory notification settings
     */
    public function updateEscalation($id, $isEscalated, $dpoNotified, $regulatoryStatus, $userId = 1, ?int $tenantId = null)
    {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $old = $this->findById($id, $tid);
        if (!$old) {
            throw new \Exception("Incident not found.");
        }

        [$tClause, $tParams] = $this->tenantClause('incidents', '', $tid);
        $stmt = $this->pdo->prepare("
            UPDATE incidents 
            SET is_escalated = ?, 
                dpo_notified = ?, 
                regulatory_status = ?,
                updated_at = NOW()
            WHERE id = ? AND deleted_at IS NULL{$tClause}
        ");
        $success = $stmt->execute(array_merge([$isEscalated ? 1 : 0, $dpoNotified ? 1 : 0, $regulatoryStatus, (int)$id], $tParams));

        if ($success) {
            $this->logTimeline($id, 'Escalation Updated', $userId, $old['status'], $old['status'], "Escalated: " . ($isEscalated ? 'Yes' : 'No') . ", DPO Notified: " . ($dpoNotified ? 'Yes' : 'No') . ", Regulatory: {$regulatoryStatus}", $tid);
        }

        return $success;
    }

    /**
     * Log timeline action entry
     */
    public function logTimeline($incidentId, $action, $userId = 1, $oldStatus = null, $newStatus = null, $details = null, ?int $tenantId = null)
    {
        try {
            $tid = TenantContext::getCurrentTenantId($tenantId);
            if (SchemaHelper::hasColumn($this->pdo, 'incident_timeline', 'tenant_id')) {
                $stmt = $this->pdo->prepare("
                    INSERT INTO incident_timeline (tenant_id, incident_id, action, performed_by, old_status, new_status, details, created_at)
                    VALUES (?, ?, ?, ?, ?, ?, ?, NOW())
                ");
                $stmt->execute([$tid, $incidentId, $action, $userId, $oldStatus, $newStatus, $details]);
            } else {
                $stmt = $this->pdo->prepare("
                    INSERT INTO incident_timeline (incident_id, action, performed_by, old_status, new_status, details, created_at)
                    VALUES (?, ?, ?, ?, ?, ?, NOW())
                ");
                $stmt->execute([$incidentId, $action, $userId, $oldStatus, $newStatus, $details]);
            }
        } catch (\Throwable $e) {}
    }

    /**
     * Get incident timeline logs
     */
    public function getTimeline($incidentId, ?int $tenantId = null)
    {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        if (!$this->findById($incidentId, $tid)) {
            throw new \Exception("Incident not found.");
        }
        [$tClause, $tParams] = $this->tenantClause('incident_timeline', 't', $tid);
        $stmt = $this->pdo->prepare("
            SELECT t.*, u.email, u.first_name, u.last_name
            FROM incident_timeline t
            LEFT JOIN users u ON t.performed_by = u.id
            WHERE t.incident_id = ?{$tClause}
            ORDER BY t.id DESC
        ");
        $stmt->execute(array_merge([(int)$incidentId], $tParams));
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }
}
