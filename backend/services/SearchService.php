<?php
namespace Backend\Services;

use Backend\Core\CryptoService;
use Backend\Core\SchemaHelper;
use Backend\Core\TenantContext;

class SearchService {
    private $pdo;

    public function __construct(\PDO $pdo) {
        $this->pdo = $pdo;
    }

    /**
     * Perform tenant-scoped global search across entities without running LIKE
     * against encrypted PII columns or HMAC blind indexes.
     */
    public function search($query, $userId = null, ?int $tenantId = null) {
        $trimmed = trim((string)$query);
        if ($trimmed === '') {
            return [];
        }

        $tid = TenantContext::getCurrentTenantId($tenantId);
        $term = "%" . $trimmed . "%";
        $results = [];

        $roleId = isset($_SESSION['role_id']) ? (int)$_SESSION['role_id'] : 1;

        // 1. Assessments
        $sqlAss = "SELECT id, title as name, 'Assessment' as type, 'assessments' as page
                   FROM privacy_assessments
                   WHERE title LIKE ? AND deleted_at IS NULL";
        $paramsAss = [$term];
        if (SchemaHelper::hasColumn($this->pdo, 'privacy_assessments', 'tenant_id')) {
            $sqlAss .= " AND tenant_id = ?";
            $paramsAss[] = $tid;
        }
        if ($userId !== null && $roleId != 1 && $roleId != 2) {
            $sqlAss .= " AND (assigned_to = ? OR reviewer_id = ?)";
            $paramsAss[] = $userId;
            $paramsAss[] = $userId;
        }
        $stmt = $this->pdo->prepare($sqlAss);
        $stmt->execute($paramsAss);
        $results = array_merge($results, $stmt->fetchAll(\PDO::FETCH_ASSOC));

        // 2. DSRs (exact blind-index lookup for encrypted subjects + LIKE only on legacy plaintext)
        $hasDsrTenant = SchemaHelper::hasColumn($this->pdo, 'data_requests', 'tenant_id');
        $hasDsTenant = SchemaHelper::hasColumn($this->pdo, 'data_subjects', 'tenant_id');
        $hasHmac = SchemaHelper::hasColumn($this->pdo, 'data_subjects', 'identifier_hmac');
        $hasEnc = SchemaHelper::hasColumn($this->pdo, 'data_subjects', 'email_encrypted');

        $dsrConditions = ["dr.request_id_code LIKE ?"];
        $paramsDsr = [$term];

        if ($hasHmac && CryptoService::isConfigured()) {
            $hmac = CryptoService::blindIndex($trimmed, $tid);
            $dsrConditions[] = "ds.identifier_hmac = ?";
            $paramsDsr[] = $hmac;
        }

        if ($hasEnc) {
            $dsrConditions[] = "((ds.email_encrypted IS NULL OR ds.email_encrypted = '') AND (ds.identifier_hash LIKE ? OR ds.email LIKE ?))";
        } else {
            $dsrConditions[] = "(ds.identifier_hash LIKE ? OR ds.email LIKE ?)";
        }
        $paramsDsr[] = $term;
        $paramsDsr[] = $term;

        $sqlDsr = "SELECT dr.id, dr.request_id_code as name, 'DSR' as type, 'dsr-management' as page
                   FROM data_requests dr
                   JOIN data_subjects ds ON dr.data_subject_id = ds.id
                   WHERE dr.deleted_at IS NULL AND (" . implode(' OR ', $dsrConditions) . ")";
        if ($hasDsrTenant) {
            $sqlDsr .= " AND dr.tenant_id = ?";
            $paramsDsr[] = $tid;
        }
        if ($hasDsTenant) {
            $sqlDsr .= " AND ds.tenant_id = ?";
            $paramsDsr[] = $tid;
        }
        if ($userId !== null && $roleId != 1 && $roleId != 2) {
            $sqlDsr .= " AND dr.assigned_to = ?";
            $paramsDsr[] = $userId;
        }
        $stmt = $this->pdo->prepare($sqlDsr);
        $stmt->execute($paramsDsr);
        $results = array_merge($results, $stmt->fetchAll(\PDO::FETCH_ASSOC));

        // 3. Incidents
        $sqlInc = "SELECT id, summary as name, 'Incident' as type, 'incident-management' as page
                   FROM incidents
                   WHERE (summary LIKE ? OR description LIKE ?)";
        $paramsInc = [$term, $term];
        if (SchemaHelper::hasColumn($this->pdo, 'incidents', 'tenant_id')) {
            $sqlInc .= " AND tenant_id = ?";
            $paramsInc[] = $tid;
        }
        if ($userId !== null && $roleId != 1 && $roleId != 2) {
            $sqlInc .= " AND created_by = ?";
            $paramsInc[] = $userId;
        }
        $stmt = $this->pdo->prepare($sqlInc);
        $stmt->execute($paramsInc);
        $results = array_merge($results, $stmt->fetchAll(\PDO::FETCH_ASSOC));

        // 4. Risks
        $sqlRisk = "SELECT id, title as name, 'Risk' as type, 'risk-register' as page
                    FROM risk_register
                    WHERE (title LIKE ? OR mitigation LIKE ?)";
        $paramsRisk = [$term, $term];
        if (SchemaHelper::hasColumn($this->pdo, 'risk_register', 'tenant_id')) {
            $sqlRisk .= " AND tenant_id = ?";
            $paramsRisk[] = $tid;
        }
        $stmt = $this->pdo->prepare($sqlRisk);
        $stmt->execute($paramsRisk);
        $results = array_merge($results, $stmt->fetchAll(\PDO::FETCH_ASSOC));

        // 5. Policies
        $sqlPol = "SELECT id, policy_name as name, 'Policy' as type, 'policies' as page
                   FROM privacy_policies
                   WHERE policy_name LIKE ?";
        $paramsPol = [$term];
        if (SchemaHelper::hasColumn($this->pdo, 'privacy_policies', 'tenant_id')) {
            $sqlPol .= " AND tenant_id = ?";
            $paramsPol[] = $tid;
        }
        $stmt = $this->pdo->prepare($sqlPol);
        $stmt->execute($paramsPol);
        $results = array_merge($results, $stmt->fetchAll(\PDO::FETCH_ASSOC));

        // 6. Vendors
        $sqlVend = "SELECT id, name, 'Vendor' as type, 'vendor-management' as page
                    FROM vendors
                    WHERE (name LIKE ? OR service_type LIKE ?) AND deleted_at IS NULL";
        $paramsVend = [$term, $term];
        if (SchemaHelper::hasColumn($this->pdo, 'vendors', 'tenant_id')) {
            $sqlVend .= " AND tenant_id = ?";
            $paramsVend[] = $tid;
        }
        $stmt = $this->pdo->prepare($sqlVend);
        $stmt->execute($paramsVend);
        $results = array_merge($results, $stmt->fetchAll(\PDO::FETCH_ASSOC));

        // 7. Tasks
        $sqlTask = "SELECT id, title as name, 'Task' as type, 'my-tasks' as page
                    FROM tasks
                    WHERE (title LIKE ? OR description LIKE ?)";
        $paramsTask = [$term, $term];
        if (SchemaHelper::hasColumn($this->pdo, 'tasks', 'tenant_id')) {
            $sqlTask .= " AND tenant_id = ?";
            $paramsTask[] = $tid;
        }
        if ($userId !== null && $roleId != 1) {
            $sqlTask .= " AND assigned_to = ?";
            $paramsTask[] = $userId;
        }
        $stmt = $this->pdo->prepare($sqlTask);
        $stmt->execute($paramsTask);
        $results = array_merge($results, $stmt->fetchAll(\PDO::FETCH_ASSOC));

        return $results;
    }
}
