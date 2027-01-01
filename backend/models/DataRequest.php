<?php
namespace Backend\Models;

use Backend\Core\CryptoService;
use Backend\Core\SchemaHelper;
use Backend\Core\TenantContext;

class DataRequest {
    private $pdo;

    public function __construct(\PDO $pdo) {
        $this->pdo = $pdo;
    }

    private function hydrateSubjectFields(array $row, int $tenantId): array {
        if (!SchemaHelper::hasColumn($this->pdo, 'data_subjects', 'email_encrypted')) {
            return $row;
        }
        $ctx = [
            'tenant_id' => $row['ds_tenant_id'] ?? $tenantId,
            'email_encrypted' => $row['email_encrypted'] ?? null,
            'name_encrypted' => $row['name_encrypted'] ?? null,
            'phone_encrypted' => $row['phone_encrypted'] ?? null,
            'email' => $row['subject_email'] ?? null,
            'name' => $row['subject_name'] ?? null,
            'phone' => $row['subject_phone'] ?? null,
        ];
        $row['subject_email'] = DataSubject::resolveField($ctx, 'email', 'email_encrypted', (string)($row['subject_email'] ?? $row['ds_identifier_hash'] ?? ''));
        $row['subject_name'] = DataSubject::resolveField($ctx, 'name', 'name_encrypted', (string)($row['subject_name'] ?? ''));
        $row['subject_phone'] = DataSubject::resolveField($ctx, 'phone', 'phone_encrypted', (string)($row['subject_phone'] ?? ''));
        unset($row['email_encrypted'], $row['name_encrypted'], $row['phone_encrypted'], $row['ds_identifier_hash'], $row['ds_tenant_id']);
        return $row;
    }

    public function generateRequestIdCode() {
        return 'DSR-' . strtoupper(substr(bin2hex(random_bytes(4)), 0, 8));
    }

    public function create($dataSubjectId, $requestType, $priority = 'Medium', $dueDate = null, $description = null, $createdBy = null, ?int $tenantId = null) {
        if (!$dueDate) {
            $dueDate = date('Y-m-d', strtotime('+30 days'));
        }
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $hasTenant = SchemaHelper::hasColumn($this->pdo, 'data_requests', 'tenant_id');
        $requestCode = $this->generateRequestIdCode();

        if ($hasTenant) {
            $stmt = $this->pdo->prepare("
                INSERT INTO data_requests (tenant_id, request_id_code, data_subject_id, request_type, status, priority, due_date, description, created_by)
                VALUES (?, ?, ?, ?, 'open', ?, ?, ?, ?)
            ");
            $stmt->execute([$tid, $requestCode, $dataSubjectId, $requestType, $priority, $dueDate, $description, $createdBy]);
        } else {
            $stmt = $this->pdo->prepare("
                INSERT INTO data_requests (request_id_code, data_subject_id, request_type, status, priority, due_date, description, created_by)
                VALUES (?, ?, ?, 'open', ?, ?, ?, ?)
            ");
            $stmt->execute([$requestCode, $dataSubjectId, $requestType, $priority, $dueDate, $description, $createdBy]);
        }

        return $this->pdo->lastInsertId();
    }

    public function setSl03Metadata(int $id, array $meta, ?int $tenantId = null): bool {
        if (!SchemaHelper::hasColumn($this->pdo, 'data_requests', 'channel')) {
            return false;
        }
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $hasTenant = SchemaHelper::hasColumn($this->pdo, 'data_requests', 'tenant_id');
        $sets = [];
        $params = [];
        $allowedCols = ['preferred_language', 'channel', 'sla_target_days', 'closure_reason', 'fulfilment_summary', 'retention_exception_reason', 'correction_fields_json'];
        foreach ($allowedCols as $col) {
            if (array_key_exists($col, $meta) && SchemaHelper::hasColumn($this->pdo, 'data_requests', $col)) {
                $sets[] = "`{$col}` = ?";
                $params[] = $meta[$col];
            }
        }
        if (empty($sets)) {
            return false;
        }
        $params[] = $id;
        $sql = "UPDATE data_requests SET " . implode(', ', $sets) . ", updated_at = NOW() WHERE id = ?" . ($hasTenant ? " AND tenant_id = ?" : "");
        if ($hasTenant) {
            $params[] = $tid;
        }
        return $this->pdo->prepare($sql)->execute($params);
    }

    public function findByRequestCode(string $requestCode, ?int $tenantId = null): ?array {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $hasTenant = SchemaHelper::hasColumn($this->pdo, 'data_requests', 'tenant_id');
        $hasEnc = SchemaHelper::hasColumn($this->pdo, 'data_subjects', 'email_encrypted');
        $encSelect = $hasEnc ? ", ds.email_encrypted, ds.name_encrypted, ds.phone_encrypted, ds.identifier_hash as ds_identifier_hash, ds.tenant_id as ds_tenant_id" : "";

        $stmt = $this->pdo->prepare("
            SELECT dr.*, ds.name as subject_name, ds.email as subject_email, ds.phone as subject_phone{$encSelect}
            FROM data_requests dr
            LEFT JOIN data_subjects ds ON dr.data_subject_id = ds.id
            WHERE dr.request_id_code = ? AND dr.deleted_at IS NULL" . ($hasTenant ? " AND dr.tenant_id = ?" : "") . "
            LIMIT 1
        ");
        $stmt->execute($hasTenant ? [trim($requestCode), $tid] : [trim($requestCode)]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return $row ? $this->hydrateSubjectFields($row, $tid) : null;
    }

    public function update($id, $priority, $dueDate = null, $description = null, $status = null, $assignedTo = null, ?int $tenantId = null) {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $hasTenant = SchemaHelper::hasColumn($this->pdo, 'data_requests', 'tenant_id');

        $fields = ["priority = ?"];
        $params = [$priority];

        if ($dueDate !== null) {
            $fields[] = "due_date = ?";
            $params[] = $dueDate;
        }
        if ($description !== null) {
            $fields[] = "description = ?";
            $params[] = $description;
        }
        if ($status !== null) {
            $fields[] = "status = ?";
            $params[] = $status;
            if ($status === 'completed' || $status === 'rejected') {
                $fields[] = "resolved_at = NOW()";
            }
        }
        if ($assignedTo !== null) {
            $fields[] = "assigned_to = ?";
            $params[] = $assignedTo ?: null;
        }

        $fields[] = "updated_at = NOW()";
        $params[] = $id;
        if ($hasTenant) {
            $params[] = $tid;
        }

        $sql = "UPDATE data_requests SET " . implode(", ", $fields) . " WHERE id = ? AND deleted_at IS NULL" . ($hasTenant ? " AND tenant_id = ?" : "");
        $stmt = $this->pdo->prepare($sql);
        return $stmt->execute($params);
    }

    public function updateStatus($id, $status, ?int $tenantId = null) {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $hasTenant = SchemaHelper::hasColumn($this->pdo, 'data_requests', 'tenant_id');
        $sql = "UPDATE data_requests SET status = ?, updated_at = NOW()";
        if ($status === 'completed' || $status === 'rejected') {
            $sql .= ", resolved_at = NOW()";
        }
        $sql .= " WHERE id = ? AND deleted_at IS NULL" . ($hasTenant ? " AND tenant_id = ?" : "");
        $stmt = $this->pdo->prepare($sql);
        return $stmt->execute($hasTenant ? [$status, $id, $tid] : [$status, $id]);
    }

    public function delete($id, ?int $tenantId = null) {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $hasTenant = SchemaHelper::hasColumn($this->pdo, 'data_requests', 'tenant_id');
        $stmt = $this->pdo->prepare("UPDATE data_requests SET deleted_at = NOW() WHERE id = ?" . ($hasTenant ? " AND tenant_id = ?" : ""));
        return $stmt->execute($hasTenant ? [$id, $tid] : [$id]);
    }

    public function findById($id, ?int $tenantId = null) {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $hasTenant = SchemaHelper::hasColumn($this->pdo, 'data_requests', 'tenant_id');
        $hasEnc = SchemaHelper::hasColumn($this->pdo, 'data_subjects', 'email_encrypted');
        $encSelect = $hasEnc ? ", ds.email_encrypted, ds.name_encrypted, ds.phone_encrypted, ds.identifier_hash as ds_identifier_hash, ds.tenant_id as ds_tenant_id" : "";

        $stmt = $this->pdo->prepare("
            SELECT dr.*,
                   ds.name as subject_name,
                   ds.email as subject_email,
                   ds.phone as subject_phone,
                   ds.department as subject_dept,
                   ds.type as subject_type,
                   CONCAT(COALESCE(u.first_name, ''), ' ', COALESCE(u.last_name, '')) as assigned_user_name,
                   u.email as assigned_user_email,
                   CONCAT(COALESCE(cb.first_name, ''), ' ', COALESCE(cb.last_name, '')) as creator_user_name{$encSelect}
            FROM data_requests dr
            LEFT JOIN data_subjects ds ON dr.data_subject_id = ds.id
            LEFT JOIN users u ON dr.assigned_to = u.id
            LEFT JOIN users cb ON dr.created_by = cb.id
            WHERE dr.id = ? AND dr.deleted_at IS NULL" . ($hasTenant ? " AND dr.tenant_id = ?" : "") . "
            LIMIT 1
        ");
        $stmt->execute($hasTenant ? [$id, $tid] : [$id]);
        $request = $stmt->fetch(\PDO::FETCH_ASSOC);

        if ($request) {
            $request = $this->hydrateSubjectFields($request, $tid);

            // Fetch Status History (tenant-scoped defense-in-depth)
            $hasRhTenant = SchemaHelper::hasColumn($this->pdo, 'request_history', 'tenant_id');
            $stmtHist = $this->pdo->prepare("
                SELECT rh.*, CONCAT(COALESCE(u.first_name, ''), ' ', COALESCE(u.last_name, '')) as changed_by_name
                FROM request_history rh
                LEFT JOIN users u ON rh.changed_by = u.id
                WHERE rh.data_request_id = ?" . ($hasRhTenant ? " AND rh.tenant_id = ?" : "") . "
                ORDER BY rh.id ASC
            ");
            $stmtHist->execute($hasRhTenant ? [$id, $tid] : [$id]);
            $request['history'] = $stmtHist->fetchAll(\PDO::FETCH_ASSOC);

            // Fetch Notes
            $request['notes'] = $this->getNotes($id, $tid);

            // Fetch Attachments
            $request['attachments'] = $this->getAttachments($id, $tid);

            // Fetch Audit Logs
            $hasAuditTenant = SchemaHelper::hasColumn($this->pdo, 'audit_logs', 'tenant_id');
            $stmtAudit = $this->pdo->prepare("
                SELECT al.*, CONCAT(COALESCE(u.first_name, ''), ' ', COALESCE(u.last_name, '')) as user_name
                FROM audit_logs al
                LEFT JOIN users u ON al.user_id = u.id
                WHERE al.module = 'DSR Management' AND al.record_id = ?" . ($hasAuditTenant ? " AND al.tenant_id = ?" : "") . "
                ORDER BY al.id DESC
            ");
            $stmtAudit->execute($hasAuditTenant ? [$id, $tid] : [$id]);
            $request['audit_logs'] = $stmtAudit->fetchAll(\PDO::FETCH_ASSOC);

            if (SchemaHelper::hasTable($this->pdo, 'dsr_nominations')) {
                require_once __DIR__ . '/DsrNomination.php';
                $nomModel = new DsrNomination($this->pdo);
                $request['nomination'] = $nomModel->findByRequestId((int)$id, $tid);
            }
        }

        return $request;
    }

    public function getList($search = '', $statusFilter = '', $priorityFilter = '', $typeFilter = '', $assignedFilter = '', $deptFilter = '', $fromDate = '', $toDate = '', $sortBy = 'id', $sortOrder = 'DESC', $limit = 10, $offset = 0, ?int $tenantId = null) {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $hasTenant = SchemaHelper::hasColumn($this->pdo, 'data_requests', 'tenant_id');
        $whereClauses = ["dr.deleted_at IS NULL"];
        $params = [];

        if ($hasTenant) {
            $whereClauses[] = "dr.tenant_id = ?";
            $params[] = $tid;
        }

        if (!empty($search)) {
            $hasHmac = SchemaHelper::hasColumn($this->pdo, 'data_subjects', 'identifier_hmac');
            $hasEnc = SchemaHelper::hasColumn($this->pdo, 'data_subjects', 'email_encrypted');
            if ($hasHmac && CryptoService::isConfigured()) {
                $hmac = CryptoService::blindIndex((string)$search, $tid);
                if ($hasEnc) {
                    $whereClauses[] = "(ds.identifier_hmac = ? OR dr.request_id_code LIKE ? OR ds.department LIKE ? OR dr.description LIKE ? OR ((ds.email_encrypted IS NULL OR ds.email_encrypted = '') AND (ds.name LIKE ? OR ds.email LIKE ? OR ds.identifier_hash LIKE ?)))";
                    $s = "%$search%";
                    $params = array_merge($params, [$hmac, $s, $s, $s, $s, $s, $s]);
                } else {
                    $whereClauses[] = "(ds.identifier_hmac = ? OR dr.request_id_code LIKE ? OR ds.name LIKE ? OR ds.email LIKE ? OR ds.identifier_hash LIKE ? OR ds.department LIKE ? OR dr.description LIKE ?)";
                    $s = "%$search%";
                    $params = array_merge($params, [$hmac, $s, $s, $s, $s, $s, $s]);
                }
            } else {
                if ($hasEnc) {
                    $whereClauses[] = "(dr.request_id_code LIKE ? OR ds.department LIKE ? OR dr.description LIKE ? OR ((ds.email_encrypted IS NULL OR ds.email_encrypted = '') AND (ds.name LIKE ? OR ds.email LIKE ? OR ds.identifier_hash LIKE ?)))";
                    $s = "%$search%";
                    $params = array_merge($params, [$s, $s, $s, $s, $s, $s]);
                } else {
                    $whereClauses[] = "(dr.request_id_code LIKE ? OR ds.name LIKE ? OR ds.email LIKE ? OR ds.identifier_hash LIKE ? OR ds.department LIKE ? OR dr.description LIKE ?)";
                    $s = "%$search%";
                    $params = array_merge($params, [$s, $s, $s, $s, $s, $s]);
                }
            }
        }
        if (!empty($statusFilter)) {
            $whereClauses[] = "dr.status = ?";
            $params[] = $statusFilter;
        }
        if (!empty($priorityFilter)) {
            $whereClauses[] = "dr.priority = ?";
            $params[] = $priorityFilter;
        }
        if (!empty($typeFilter)) {
            $whereClauses[] = "dr.request_type = ?";
            $params[] = $typeFilter;
        }
        if (!empty($assignedFilter)) {
            $whereClauses[] = "dr.assigned_to = ?";
            $params[] = $assignedFilter;
        }
        if (!empty($deptFilter)) {
            $whereClauses[] = "ds.department = ?";
            $params[] = $deptFilter;
        }
        if (!empty($fromDate)) {
            $whereClauses[] = "DATE(dr.created_at) >= ?";
            $params[] = $fromDate;
        }
        if (!empty($toDate)) {
            $whereClauses[] = "DATE(dr.created_at) <= ?";
            $params[] = $toDate;
        }

        $whereSql = "WHERE " . implode(" AND ", $whereClauses);

        // Count total
        $countSql = "SELECT COUNT(*) FROM data_requests dr LEFT JOIN data_subjects ds ON dr.data_subject_id = ds.id $whereSql";
        $stmt = $this->pdo->prepare($countSql);
        $stmt->execute($params);
        $total = (int)$stmt->fetchColumn();

        $allowedSort = ['id', 'request_id_code', 'status', 'priority', 'due_date', 'created_at'];
        $sortCol = in_array($sortBy, $allowedSort) ? "dr.$sortBy" : "dr.id";
        $sortDir = strtoupper($sortOrder) === 'ASC' ? 'ASC' : 'DESC';

        $hasEnc = SchemaHelper::hasColumn($this->pdo, 'data_subjects', 'email_encrypted');
        $encSelect = $hasEnc ? ", ds.email_encrypted, ds.name_encrypted, ds.phone_encrypted, ds.identifier_hash as ds_identifier_hash, ds.tenant_id as ds_tenant_id" : "";

        $sql = "
            SELECT dr.id, dr.request_id_code, dr.request_type, dr.status, dr.priority, dr.due_date, dr.description, dr.created_at,
                   ds.name as subject_name,
                   ds.email as subject_email,
                   ds.phone as subject_phone,
                   ds.department as subject_dept,
                   ds.type as subject_type,
                   CONCAT(COALESCE(u.first_name, ''), ' ', COALESCE(u.last_name, '')) as assigned_user_name{$encSelect}
            FROM data_requests dr
            LEFT JOIN data_subjects ds ON dr.data_subject_id = ds.id
            LEFT JOIN users u ON dr.assigned_to = u.id
            $whereSql
            ORDER BY $sortCol $sortDir
            LIMIT " . (int)$limit . " OFFSET " . (int)$offset;

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $items = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        foreach ($items as &$item) {
            $item = $this->hydrateSubjectFields($item, $tid);
        }

        return ['total' => $total, 'items' => $items];
    }

    public function getDashboardMetrics(?int $tenantId = null) {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $hasTenant = SchemaHelper::hasColumn($this->pdo, 'data_requests', 'tenant_id');
        $tFilter = $hasTenant ? " AND tenant_id = ?" : "";
        $tParams = $hasTenant ? [$tid] : [];

        $kpiQuery = "
            SELECT
                COUNT(*) as total,
                SUM(IF(status = 'open', 1, 0)) as open_count,
                SUM(IF(status IN ('processing', 'verifying', 'assigned', 'waiting'), 1, 0)) as pending,
                SUM(IF(status = 'completed', 1, 0)) as completed,
                SUM(IF(status = 'rejected', 1, 0)) as rejected,
                SUM(IF(DATE(created_at) = CURDATE() AND status != 'completed', 1, 0)) as pending_today
            FROM data_requests
            WHERE deleted_at IS NULL{$tFilter}
        ";
        $stmtKpi = $this->pdo->prepare($kpiQuery);
        $stmtKpi->execute($tParams);
        $kpiRes = $stmtKpi->fetch(\PDO::FETCH_ASSOC);
        $total = (int)($kpiRes['total'] ?? 0);

        $avgResQuery = "
            SELECT
                AVG(DATEDIFF(COALESCE(resolved_at, updated_at), created_at)) as avg_days,
                COUNT(*) as total_completed,
                SUM(IF(DATE(COALESCE(resolved_at, updated_at)) <= due_date, 1, 0)) as in_sla
            FROM data_requests
            WHERE status = 'completed' AND deleted_at IS NULL{$tFilter}
        ";
        $stmtAvg = $this->pdo->prepare($avgResQuery);
        $stmtAvg->execute($tParams);
        $perfRes = $stmtAvg->fetch(\PDO::FETCH_ASSOC);

        $avgDays = '0.0 Days';
        if ($perfRes['avg_days'] !== null) {
            $avgDays = round((float)$perfRes['avg_days'], 1) . ' Days';
        }

        $slaCompliance = '100%';
        if ($perfRes['total_completed'] > 0) {
            $slaCompliance = round(($perfRes['in_sla'] / $perfRes['total_completed']) * 100) . '%';
        }

        $highPriorityQuery = "
            SELECT COUNT(*)
            FROM data_requests
            WHERE status IN ('open', 'assigned', 'verifying', 'processing', 'waiting') AND priority IN ('High', 'Urgent') AND deleted_at IS NULL{$tFilter}
        ";
        $stmtHp = $this->pdo->prepare($highPriorityQuery);
        $stmtHp->execute($tParams);
        $openHighPriority = (int)$stmtHp->fetchColumn();

        $distQuery = "
            SELECT request_type, COUNT(*) as count
            FROM data_requests
            WHERE deleted_at IS NULL{$tFilter}
            GROUP BY request_type
        ";
        $stmtDist = $this->pdo->prepare($distQuery);
        $stmtDist->execute($tParams);
        $distRes = $stmtDist->fetchAll(\PDO::FETCH_ASSOC);
        $distribution = [];
        foreach ($distRes as $row) {
            $pct = $total > 0 ? round(($row['count'] / $total) * 100) : 0;
            $distribution[$row['request_type']] = $pct;
        }

        $perfQuery = "
            SELECT
                SUM(IF(verification_status = 'verified', 1, 0)) as verified,
                SUM(IF(status = 'completed', 1, 0)) as completed,
                SUM(IF(status IN ('open','assigned','verifying','processing','waiting'), 1, 0)) as pending,
                SUM(IF(priority = 'Urgent', 1, 0)) as escalated
            FROM data_requests
            WHERE deleted_at IS NULL{$tFilter}
        ";
        $stmtPerf = $this->pdo->prepare($perfQuery);
        $stmtPerf->execute($tParams);
        $perfRaw = $stmtPerf->fetch(\PDO::FETCH_ASSOC);

        $performance = [
            'verified' => $total > 0 ? round(($perfRaw['verified'] / $total) * 100) . '%' : '0%',
            'completed' => $total > 0 ? round(($perfRaw['completed'] / $total) * 100) . '%' : '0%',
            'pending' => $total > 0 ? round(($perfRaw['pending'] / $total) * 100) . '%' : '0%',
            'escalated' => $total > 0 ? round(($perfRaw['escalated'] / $total) * 100) . '%' : '0%'
        ];

        return [
            'total' => $total,
            'open' => (int)($kpiRes['open_count'] ?? 0),
            'pending' => (int)($kpiRes['pending'] ?? 0),
            'completed' => (int)($kpiRes['completed'] ?? 0),
            'rejected' => (int)($kpiRes['rejected'] ?? 0),
            'pending_today' => (int)($kpiRes['pending_today'] ?? 0),
            'sla_compliance' => $slaCompliance,
            'avg_resolution' => $avgDays,
            'open_high_priority' => $openHighPriority,
            'distribution' => [
                'access' => $distribution['access'] ?? 0,
                'erasure' => $distribution['erasure'] ?? 0,
                'portability' => $distribution['portability'] ?? 0,
                'rectification' => $distribution['rectification'] ?? 0,
                'objection' => $distribution['objection'] ?? 0
            ],
            'performance' => $performance
        ];
    }

    public function updateVerification($id, $status, ?int $tenantId = null) {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $hasTenant = SchemaHelper::hasColumn($this->pdo, 'data_requests', 'tenant_id');
        $stmt = $this->pdo->prepare("UPDATE data_requests SET verification_status = ?, updated_at = NOW() WHERE id = ? AND deleted_at IS NULL" . ($hasTenant ? " AND tenant_id = ?" : ""));
        return $stmt->execute($hasTenant ? [$status, $id, $tid] : [$status, $id]);
    }

    public function updateAssignment($id, $userId, ?int $tenantId = null) {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $hasTenant = SchemaHelper::hasColumn($this->pdo, 'data_requests', 'tenant_id');
        $stmt = $this->pdo->prepare("UPDATE data_requests SET assigned_to = ?, updated_at = NOW() WHERE id = ? AND deleted_at IS NULL" . ($hasTenant ? " AND tenant_id = ?" : ""));
        return $stmt->execute($hasTenant ? [$userId ?: null, $id, $tid] : [$userId ?: null, $id]);
    }

    public function getPendingAction(?int $tenantId = null) {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $hasTenant = SchemaHelper::hasColumn($this->pdo, 'data_requests', 'tenant_id');
        $hasEnc = SchemaHelper::hasColumn($this->pdo, 'data_subjects', 'email_encrypted');
        $encSelect = $hasEnc ? ", ds.email_encrypted, ds.name_encrypted, ds.phone_encrypted, ds.identifier_hash as ds_identifier_hash, ds.tenant_id as ds_tenant_id" : "";

        $sql = "
            SELECT dr.*,
                   ds.name as subject_name,
                   ds.email as subject_email,
                   ds.type as subject_type{$encSelect}
            FROM data_requests dr
            LEFT JOIN data_subjects ds ON dr.data_subject_id = ds.id
            WHERE dr.deleted_at IS NULL" . ($hasTenant ? " AND dr.tenant_id = ?" : "") . "
              AND (dr.verification_status = 'pending'
                   OR dr.assigned_to IS NULL
                   OR dr.status IN ('open', 'verifying', 'assigned'))
            ORDER BY dr.id DESC
        ";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($hasTenant ? [$tid] : []);
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        foreach ($rows as &$row) {
            $row = $this->hydrateSubjectFields($row, $tid);
        }
        return $rows;
    }

    // Notes
    public function addNote($requestId, $userId, $noteText, $isPublic = 0, ?int $tenantId = null) {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        if (SchemaHelper::hasColumn($this->pdo, 'dsr_notes', 'tenant_id')) {
            $stmt = $this->pdo->prepare("
                INSERT INTO dsr_notes (tenant_id, data_request_id, user_id, note_text, is_public) 
                VALUES (?, ?, ?, ?, ?)
            ");
            return $stmt->execute([$tid, $requestId, $userId, $noteText, $isPublic ? 1 : 0]);
        }
        $stmt = $this->pdo->prepare("
            INSERT INTO dsr_notes (data_request_id, user_id, note_text, is_public) 
            VALUES (?, ?, ?, ?)
        ");
        return $stmt->execute([$requestId, $userId, $noteText, $isPublic ? 1 : 0]);
    }

    public function getNotes($requestId, ?int $tenantId = null) {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $hasNoteTenant = SchemaHelper::hasColumn($this->pdo, 'dsr_notes', 'tenant_id');
        $stmt = $this->pdo->prepare("
            SELECT n.*, CONCAT(COALESCE(u.first_name, ''), ' ', COALESCE(u.last_name, '')) as author_name
            FROM dsr_notes n
            LEFT JOIN users u ON n.user_id = u.id
            WHERE n.data_request_id = ?" . ($hasNoteTenant ? " AND n.tenant_id = ?" : "") . "
            ORDER BY n.id DESC
        ");
        $stmt->execute($hasNoteTenant ? [$requestId, $tid] : [$requestId]);
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    // Attachments
    public function addAttachment($requestId, $fileName, $filePath, $fileSize, $fileType, $userId, ?int $tenantId = null) {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        if (SchemaHelper::hasColumn($this->pdo, 'dsr_attachments', 'tenant_id')) {
            $stmt = $this->pdo->prepare("
                INSERT INTO dsr_attachments (tenant_id, data_request_id, file_name, file_path, file_size, file_type, uploaded_by) 
                VALUES (?, ?, ?, ?, ?, ?, ?)
            ");
            return $stmt->execute([$tid, $requestId, $fileName, $filePath, $fileSize, $fileType, $userId]);
        }
        $stmt = $this->pdo->prepare("
            INSERT INTO dsr_attachments (data_request_id, file_name, file_path, file_size, file_type, uploaded_by) 
            VALUES (?, ?, ?, ?, ?, ?)
        ");
        return $stmt->execute([$requestId, $fileName, $filePath, $fileSize, $fileType, $userId]);
    }

    public function getAttachments($requestId, ?int $tenantId = null) {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $hasAttTenant = SchemaHelper::hasColumn($this->pdo, 'dsr_attachments', 'tenant_id');
        $stmt = $this->pdo->prepare("
            SELECT a.*, CONCAT(COALESCE(u.first_name, ''), ' ', COALESCE(u.last_name, '')) as uploader_name
            FROM dsr_attachments a
            LEFT JOIN users u ON a.uploaded_by = u.id
            WHERE a.data_request_id = ?" . ($hasAttTenant ? " AND a.tenant_id = ?" : "") . "
            ORDER BY a.id DESC
        ");
        $stmt->execute($hasAttTenant ? [$requestId, $tid] : [$requestId]);
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    public function deleteAttachment($attachmentId, ?int $tenantId = null) {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $hasAttTenant = SchemaHelper::hasColumn($this->pdo, 'dsr_attachments', 'tenant_id');
        $hasReqTenant = SchemaHelper::hasColumn($this->pdo, 'data_requests', 'tenant_id');
        $stmt = $this->pdo->prepare("
            SELECT a.*
            FROM dsr_attachments a
            INNER JOIN data_requests dr ON a.data_request_id = dr.id
            WHERE a.id = ? AND dr.deleted_at IS NULL"
            . ($hasAttTenant ? " AND a.tenant_id = ?" : "")
            . ($hasReqTenant ? " AND dr.tenant_id = ?" : "") . "
            LIMIT 1
        ");
        $params = [$attachmentId];
        if ($hasAttTenant) $params[] = $tid;
        if ($hasReqTenant) $params[] = $tid;
        $stmt->execute($params);
        $att = $stmt->fetch(\PDO::FETCH_ASSOC);
        if ($att) {
            if (file_exists(__DIR__ . '/../../' . $att['file_path'])) {
                @unlink(__DIR__ . '/../../' . $att['file_path']);
            }
            $del = $this->pdo->prepare("DELETE FROM dsr_attachments WHERE id = ?" . ($hasAttTenant ? " AND tenant_id = ?" : ""));
            return $del->execute($hasAttTenant ? [$attachmentId, $tid] : [$attachmentId]);
        }
        return false;
    }
}
