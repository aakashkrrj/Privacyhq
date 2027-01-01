<?php
namespace Backend\Models;

use Backend\Core\SchemaHelper;
use Backend\Core\TenantContext;

require_once __DIR__ . '/../core/SchemaHelper.php';
require_once __DIR__ . '/../core/TenantContext.php';

class DataMapping {
    private $pdo;

    public function __construct(\PDO $pdo = null) {
        if ($pdo) {
            $this->pdo = $pdo;
        } else {
            global $pdo;
            $this->pdo = $pdo;
        }
    }

    private function tenantClause(string $table, string $alias = '', ?int $tenantId = null): array {
        if (!$this->pdo || !SchemaHelper::hasColumn($this->pdo, $table, 'tenant_id')) {
            return ['', []];
        }
        $prefix = $alias !== '' ? $alias . '.' : '';
        return [" AND {$prefix}tenant_id = ?", [TenantContext::getCurrentTenantId($tenantId)]];
    }

    /**
     * Get aggregated Dashboard telemetry metrics
     */
    public function getDashboardMetrics(?int $tenantId = null) {
        if (!$this->pdo) {
            return [
                'metrics' => [
                    'total_activities' => 0, 'total_flows' => 0, 'connected_systems' => 0,
                    'high_risk_flows' => 0, 'encrypted_pct' => 100, 'in_transit_pct' => 0,
                    'plaintext_pct' => 0, 'compliance_coverage' => 96
                ],
                'recent_activity' => []
            ];
        }

        $tid = TenantContext::getCurrentTenantId($tenantId);
        [$paClause, $paParams] = $this->tenantClause('processing_activities', '', $tid);
        [$dfClause, $dfParams] = $this->tenantClause('data_flows', '', $tid);
        [$dfAliasClause, $dfAliasParams] = $this->tenantClause('data_flows', 'df', $tid);

        // Total Activities
        $stmtAct = $this->pdo->prepare("SELECT COUNT(*) FROM processing_activities WHERE deleted_at IS NULL{$paClause}");
        $stmtAct->execute($paParams);
        $totalActivities = (int)$stmtAct->fetchColumn();

        // Data Flows Metrics
        $flowSql = "
            SELECT 
                COUNT(*) as total_flows,
                SUM(IF(risk_level = 'High' OR risk_level = 'Critical', 1, 0)) as high_risk_flows,
                SUM(IF(encryption_status LIKE 'Encrypted%', 1, 0)) as encrypted_flows,
                SUM(IF(encryption_status LIKE 'In Transit%', 1, 0)) as in_transit_flows,
                SUM(IF(encryption_status LIKE 'None%' OR encryption_status LIKE 'Plaintext%', 1, 0)) as plaintext_flows
            FROM data_flows
            WHERE deleted_at IS NULL{$dfClause}
        ";
        $stmtFlow = $this->pdo->prepare($flowSql);
        $stmtFlow->execute($dfParams);
        $flowMetrics = $stmtFlow->fetch(\PDO::FETCH_ASSOC) ?: [];
        $totalFlows = (int)($flowMetrics['total_flows'] ?? 0);
        $highRiskFlows = (int)($flowMetrics['high_risk_flows'] ?? 0);
        $encryptedFlows = (int)($flowMetrics['encrypted_flows'] ?? 0);
        $inTransitFlows = (int)($flowMetrics['in_transit_flows'] ?? 0);
        $plaintextFlows = (int)($flowMetrics['plaintext_flows'] ?? 0);

        $encryptedPct = $totalFlows > 0 ? round(($encryptedFlows / $totalFlows) * 100) : 100;
        $inTransitPct = $totalFlows > 0 ? round(($inTransitFlows / $totalFlows) * 100) : 0;
        $plaintextPct = $totalFlows > 0 ? round(($plaintextFlows / $totalFlows) * 100) : 0;

        // Connected Systems (Unique Sources + Targets)
        $sysSql = "
            SELECT COUNT(DISTINCT sys) FROM (
                SELECT source_system AS sys FROM data_flows WHERE deleted_at IS NULL AND source_system IS NOT NULL AND source_system != ''{$dfClause}
                UNION
                SELECT target_system AS sys FROM data_flows WHERE deleted_at IS NULL AND target_system IS NOT NULL AND target_system != ''{$dfClause}
            ) AS combined_systems
        ";
        $stmtSys = $this->pdo->prepare($sysSql);
        $stmtSys->execute(array_merge($dfParams, $dfParams));
        $connectedSystems = (int)$stmtSys->fetchColumn();

        // Recent Mapping Activity
        $recentSql = "
            SELECT df.*, pa.activity_name 
            FROM data_flows df
            LEFT JOIN processing_activities pa ON df.processing_activity_id = pa.id
            WHERE df.deleted_at IS NULL{$dfAliasClause}
            ORDER BY df.id DESC LIMIT 5
        ";
        $stmtRecent = $this->pdo->prepare($recentSql);
        $stmtRecent->execute($dfAliasParams);
        $recentActivity = $stmtRecent->fetchAll(\PDO::FETCH_ASSOC);

        return [
            'metrics' => [
                'total_activities' => $totalActivities,
                'total_flows' => $totalFlows,
                'connected_systems' => $connectedSystems,
                'high_risk_flows' => $highRiskFlows,
                'encrypted_pct' => $encryptedPct,
                'in_transit_pct' => $inTransitPct,
                'plaintext_pct' => $plaintextPct,
                'compliance_coverage' => 96
            ],
            'recent_activity' => $recentActivity
        ];
    }

    /**
     * Processing Activities CRUD & Search
     */
    public function getActivities($search = '', $department = '', $riskLevel = '', $status = '', $sortBy = 'id', $sortOrder = 'DESC', $limit = 10, $offset = 0, ?int $tenantId = null) {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $where = ["deleted_at IS NULL"];
        $params = [];

        if (SchemaHelper::hasColumn($this->pdo, 'processing_activities', 'tenant_id')) {
            $where[] = "tenant_id = ?";
            $params[] = $tid;
        }

        if (!empty($search)) {
            $where[] = "(activity_name LIKE ? OR purpose LIKE ? OR data_categories LIKE ? OR data_subjects LIKE ? OR data_controller LIKE ?)";
            $s = "%$search%";
            $params = array_merge($params, [$s, $s, $s, $s, $s]);
        }
        if (!empty($department)) {
            $where[] = "department = ?";
            $params[] = $department;
        }
        if (!empty($riskLevel)) {
            $where[] = "risk_level = ?";
            $params[] = $riskLevel;
        }
        if (!empty($status)) {
            $where[] = "status = ?";
            $params[] = $status;
        }

        $whereSql = "WHERE " . implode(" AND ", $where);

        $stmtCount = $this->pdo->prepare("SELECT COUNT(*) FROM processing_activities $whereSql");
        $stmtCount->execute($params);
        $total = (int)$stmtCount->fetchColumn();

        $allowedSort = ['id', 'activity_name', 'department', 'risk_level', 'status', 'created_at'];
        $sortCol = in_array($sortBy, $allowedSort) ? $sortBy : 'id';
        $sortDir = strtoupper($sortOrder) === 'ASC' ? 'ASC' : 'DESC';

        $sql = "SELECT * FROM processing_activities $whereSql ORDER BY $sortCol $sortDir LIMIT " . (int)$limit . " OFFSET " . (int)$offset;
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $items = $stmt->fetchAll(\PDO::FETCH_ASSOC);

        return ['total' => $total, 'items' => $items];
    }

    public function getActivityById($id, ?int $tenantId = null) {
        [$paClause, $paParams] = $this->tenantClause('processing_activities', '', $tenantId);
        $stmt = $this->pdo->prepare("SELECT * FROM processing_activities WHERE id = ? AND deleted_at IS NULL{$paClause} LIMIT 1");
        $stmt->execute(array_merge([(int)$id], $paParams));
        return $stmt->fetch(\PDO::FETCH_ASSOC);
    }

    public function createActivity($data, ?int $tenantId = null) {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        if (SchemaHelper::hasColumn($this->pdo, 'processing_activities', 'tenant_id')) {
            $stmt = $this->pdo->prepare("
                INSERT INTO processing_activities 
                (tenant_id, activity_name, purpose, department, data_controller, processor, data_categories, data_subjects, recipients, legal_basis, retention_period, storage_location, safeguards, risk_level, status, created_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
            ");
            $stmt->execute([
                $tid,
                trim($data['activity_name'] ?? ''),
                trim($data['purpose'] ?? ''),
                trim($data['department'] ?? 'Engineering'),
                trim($data['data_controller'] ?? 'PrivacyHQ Core'),
                trim($data['processor'] ?? ''),
                trim($data['data_categories'] ?? ''),
                trim($data['data_subjects'] ?? ''),
                trim($data['recipients'] ?? ''),
                trim($data['legal_basis'] ?? 'Legitimate Interest'),
                trim($data['retention_period'] ?? '3 Years'),
                trim($data['storage_location'] ?? 'AWS Cloud'),
                trim($data['safeguards'] ?? 'AES-256 Encryption'),
                trim($data['risk_level'] ?? 'Medium'),
                trim($data['status'] ?? 'active')
            ]);
        } else {
            $stmt = $this->pdo->prepare("
                INSERT INTO processing_activities 
                (activity_name, purpose, department, data_controller, processor, data_categories, data_subjects, recipients, legal_basis, retention_period, storage_location, safeguards, risk_level, status, created_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
            ");
            $stmt->execute([
                trim($data['activity_name'] ?? ''),
                trim($data['purpose'] ?? ''),
                trim($data['department'] ?? 'Engineering'),
                trim($data['data_controller'] ?? 'PrivacyHQ Core'),
                trim($data['processor'] ?? ''),
                trim($data['data_categories'] ?? ''),
                trim($data['data_subjects'] ?? ''),
                trim($data['recipients'] ?? ''),
                trim($data['legal_basis'] ?? 'Legitimate Interest'),
                trim($data['retention_period'] ?? '3 Years'),
                trim($data['storage_location'] ?? 'AWS Cloud'),
                trim($data['safeguards'] ?? 'AES-256 Encryption'),
                trim($data['risk_level'] ?? 'Medium'),
                trim($data['status'] ?? 'active')
            ]);
        }
        return $this->pdo->lastInsertId();
    }

    public function updateActivity($id, $data, ?int $tenantId = null) {
        [$paClause, $paParams] = $this->tenantClause('processing_activities', '', $tenantId);
        $stmt = $this->pdo->prepare("
            UPDATE processing_activities 
            SET activity_name = ?, purpose = ?, department = ?, data_controller = ?, processor = ?, data_categories = ?, data_subjects = ?, recipients = ?, legal_basis = ?, retention_period = ?, storage_location = ?, safeguards = ?, risk_level = ?, status = ?, updated_at = NOW()
            WHERE id = ? AND deleted_at IS NULL{$paClause}
        ");
        return $stmt->execute(array_merge([
            trim($data['activity_name'] ?? ''),
            trim($data['purpose'] ?? ''),
            trim($data['department'] ?? 'Engineering'),
            trim($data['data_controller'] ?? 'PrivacyHQ Core'),
            trim($data['processor'] ?? ''),
            trim($data['data_categories'] ?? ''),
            trim($data['data_subjects'] ?? ''),
            trim($data['recipients'] ?? ''),
            trim($data['legal_basis'] ?? 'Legitimate Interest'),
            trim($data['retention_period'] ?? '3 Years'),
            trim($data['storage_location'] ?? 'AWS Cloud'),
            trim($data['safeguards'] ?? 'AES-256 Encryption'),
            trim($data['risk_level'] ?? 'Medium'),
            trim($data['status'] ?? 'active'),
            (int)$id
        ], $paParams));
    }

    public function deleteActivity($id, ?int $tenantId = null) {
        [$paClause, $paParams] = $this->tenantClause('processing_activities', '', $tenantId);
        $stmt = $this->pdo->prepare("UPDATE processing_activities SET deleted_at = NOW() WHERE id = ? AND deleted_at IS NULL{$paClause}");
        return $stmt->execute(array_merge([(int)$id], $paParams));
    }

    /**
     * Data Flows CRUD & Search
     */
    public function getFlows($search = '', $source = '', $risk = '', $encryption = '', $sortBy = 'id', $sortOrder = 'DESC', $limit = 20, $offset = 0, ?int $tenantId = null) {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $where = ["df.deleted_at IS NULL"];
        $params = [];

        if (SchemaHelper::hasColumn($this->pdo, 'data_flows', 'tenant_id')) {
            $where[] = "df.tenant_id = ?";
            $params[] = $tid;
        }

        if (!empty($search)) {
            $where[] = "(df.source_system LIKE ? OR df.target_system LIKE ? OR df.data_type LIKE ? OR df.flow_name LIKE ?)";
            $s = "%$search%";
            $params = array_merge($params, [$s, $s, $s, $s]);
        }
        if (!empty($source)) {
            $where[] = "df.source_system = ?";
            $params[] = $source;
        }
        if (!empty($risk)) {
            $where[] = "df.risk_level = ?";
            $params[] = $risk;
        }
        if (!empty($encryption)) {
            $where[] = "df.encryption_status LIKE ?";
            $params[] = "%$encryption%";
        }

        $whereSql = "WHERE " . implode(" AND ", $where);

        $stmtCount = $this->pdo->prepare("SELECT COUNT(*) FROM data_flows df $whereSql");
        $stmtCount->execute($params);
        $total = (int)$stmtCount->fetchColumn();

        $allowedSort = ['id', 'source_system', 'target_system', 'risk_level', 'created_at'];
        $sortCol = in_array($sortBy, $allowedSort) ? "df.$sortBy" : 'df.id';
        $sortDir = strtoupper($sortOrder) === 'ASC' ? 'ASC' : 'DESC';

        $sql = "
            SELECT df.*, pa.activity_name 
            FROM data_flows df
            LEFT JOIN processing_activities pa ON df.processing_activity_id = pa.id
            $whereSql 
            ORDER BY $sortCol $sortDir 
            LIMIT " . (int)$limit . " OFFSET " . (int)$offset;

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $items = $stmt->fetchAll(\PDO::FETCH_ASSOC);

        return ['total' => $total, 'items' => $items];
    }

    public function createFlow($data, ?int $tenantId = null) {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $paId = !empty($data['processing_activity_id']) ? (int)$data['processing_activity_id'] : null;
        if ($paId !== null && SchemaHelper::hasColumn($this->pdo, 'processing_activities', 'tenant_id')) {
            if (!$this->getActivityById($paId, $tid)) {
                throw new \Exception("Referenced processing activity not found for the active tenant.");
            }
        }

        if (SchemaHelper::hasColumn($this->pdo, 'data_flows', 'tenant_id')) {
            $stmt = $this->pdo->prepare("
                INSERT INTO data_flows 
                (tenant_id, processing_activity_id, flow_name, source_system, target_system, data_type, data_subject_category, transfer_method, encryption_status, risk_level, description, created_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
            ");
            $stmt->execute([
                $tid,
                $paId,
                trim($data['flow_name'] ?? ''),
                trim($data['source_system'] ?? ''),
                trim($data['target_system'] ?? ''),
                trim($data['data_type'] ?? ''),
                trim($data['data_subject_category'] ?? 'Customers'),
                trim($data['transfer_method'] ?? 'REST API (HTTPS)'),
                trim($data['encryption_status'] ?? 'Encrypted in Transit & Rest'),
                trim($data['risk_level'] ?? 'Low'),
                trim($data['description'] ?? '')
            ]);
        } else {
            $stmt = $this->pdo->prepare("
                INSERT INTO data_flows 
                (processing_activity_id, flow_name, source_system, target_system, data_type, data_subject_category, transfer_method, encryption_status, risk_level, description, created_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
            ");
            $stmt->execute([
                $paId,
                trim($data['flow_name'] ?? ''),
                trim($data['source_system'] ?? ''),
                trim($data['target_system'] ?? ''),
                trim($data['data_type'] ?? ''),
                trim($data['data_subject_category'] ?? 'Customers'),
                trim($data['transfer_method'] ?? 'REST API (HTTPS)'),
                trim($data['encryption_status'] ?? 'Encrypted in Transit & Rest'),
                trim($data['risk_level'] ?? 'Low'),
                trim($data['description'] ?? '')
            ]);
        }
        return $this->pdo->lastInsertId();
    }

    public function deleteFlow($id, ?int $tenantId = null) {
        [$dfClause, $dfParams] = $this->tenantClause('data_flows', '', $tenantId);
        $stmt = $this->pdo->prepare("UPDATE data_flows SET deleted_at = NOW() WHERE id = ? AND deleted_at IS NULL{$dfClause}");
        return $stmt->execute(array_merge([(int)$id], $dfParams));
    }

    /**
     * Topology Nodes & Connections for Flow Diagram
     */
    public function getFlowTopology(?int $tenantId = null) {
        if (!$this->pdo) {
            return [];
        }
        [$dfAliasClause, $dfAliasParams] = $this->tenantClause('data_flows', 'df', $tenantId);
        $sql = "
            SELECT df.id, df.source_system, df.target_system, df.data_type, df.transfer_method, df.encryption_status, df.risk_level, pa.activity_name
            FROM data_flows df
            LEFT JOIN processing_activities pa ON df.processing_activity_id = pa.id
            WHERE df.deleted_at IS NULL{$dfAliasClause}
            ORDER BY df.id ASC
        ";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($dfAliasParams);
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }
}
