<?php
namespace Backend\Models;

use Backend\Core\CryptoService;
use Backend\Core\SchemaHelper;
use Backend\Core\TenantContext;

class Consent
{
    public const STATUS_OPT_IN = 'opt_in';
    public const STATUS_OPT_OUT = 'opt_out';
    public const STATUS_WITHDRAWN = 'withdrawn';
    public const STATUS_EXPIRED = 'expired';
    public const STATUS_PENDING_VERIFICATION = 'pending_verification';
    public const STATUS_REJECTED = 'rejected';

    public static function getValidStatuses(): array
    {
        return [
            self::STATUS_OPT_IN,
            self::STATUS_OPT_OUT,
            self::STATUS_WITHDRAWN,
            self::STATUS_EXPIRED,
            self::STATUS_PENDING_VERIFICATION,
            self::STATUS_REJECTED,
        ];
    }

    public static function getStatusMap(): array
    {
        return [
            'Granted' => self::STATUS_OPT_IN,
            'Pending' => self::STATUS_OPT_OUT,
            'Pending Verification' => self::STATUS_PENDING_VERIFICATION,
            'Revoked' => self::STATUS_WITHDRAWN,
            'Withdrawn' => self::STATUS_WITHDRAWN,
            'Expired' => self::STATUS_EXPIRED,
            'Rejected' => self::STATUS_REJECTED,
            self::STATUS_OPT_IN => self::STATUS_OPT_IN,
            self::STATUS_OPT_OUT => self::STATUS_OPT_OUT,
            self::STATUS_WITHDRAWN => self::STATUS_WITHDRAWN,
            self::STATUS_EXPIRED => self::STATUS_EXPIRED,
            self::STATUS_PENDING_VERIFICATION => self::STATUS_PENDING_VERIFICATION,
            self::STATUS_REJECTED => self::STATUS_REJECTED,
        ];
    }

    private $pdo;

    public function __construct(\PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    public function create($subjectId, $purposeId, $policyId, $status, $source, $collectionMethod = 'web_portal', $ipAddress = null, $userAgent = null, $expiresAt = null, ?int $tenantId = null)
    {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $hasTenant = SchemaHelper::hasColumn($this->pdo, 'consents', 'tenant_id');

        if ($hasTenant) {
            $stmt = $this->pdo->prepare("
                INSERT INTO consents (tenant_id, data_subject_id, consent_purpose_id, policy_id, status, source, collection_method, ip_address, user_agent, expires_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $stmt->execute([$tid, $subjectId, $purposeId, $policyId, $status, $source, $collectionMethod, $ipAddress, $userAgent, $expiresAt]);
        } else {
            $stmt = $this->pdo->prepare("
                INSERT INTO consents (data_subject_id, consent_purpose_id, policy_id, status, source, collection_method, ip_address, user_agent, expires_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $stmt->execute([$subjectId, $purposeId, $policyId, $status, $source, $collectionMethod, $ipAddress, $userAgent, $expiresAt]);
        }
        return $this->pdo->lastInsertId();
    }

    public function updateStatus($id, $status, ?int $tenantId = null)
    {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $hasTenant = SchemaHelper::hasColumn($this->pdo, 'consents', 'tenant_id');

        if ($hasTenant) {
            $stmt = $this->pdo->prepare("UPDATE consents SET status = ? WHERE id = ? AND tenant_id = ?");
            return $stmt->execute([$status, $id, $tid]);
        }
        $stmt = $this->pdo->prepare("UPDATE consents SET status = ? WHERE id = ?");
        return $stmt->execute([$status, $id]);
    }

    public function findBySubjectAndPurpose($subjectId, $purposeId, ?int $tenantId = null)
    {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $hasTenant = SchemaHelper::hasColumn($this->pdo, 'consents', 'tenant_id');
        $stmt = $this->pdo->prepare(
            "SELECT * FROM consents WHERE data_subject_id = ? AND consent_purpose_id = ?"
            . ($hasTenant ? " AND tenant_id = ?" : "") . " LIMIT 1"
        );
        $stmt->execute($hasTenant ? [(int)$subjectId, (int)$purposeId, $tid] : [(int)$subjectId, (int)$purposeId]);
        return $stmt->fetch(\PDO::FETCH_ASSOC);
    }

    public function findByWithdrawalTokenHash(string $tokenHash, ?int $tenantId = null)
    {
        if (!SchemaHelper::hasColumn($this->pdo, 'consents', 'withdrawal_token_hash')) {
            return false;
        }
        $hasTenant = SchemaHelper::hasColumn($this->pdo, 'consents', 'tenant_id');
        $sql = "
            SELECT c.*, cp.purpose_name as category, cp.purpose_code
            FROM consents c
            LEFT JOIN consent_purposes cp ON c.consent_purpose_id = cp.id
            WHERE c.withdrawal_token_hash = ?
        " . ($tenantId !== null && $hasTenant ? " AND c.tenant_id = ?" : "") . " LIMIT 1";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute(($tenantId !== null && $hasTenant) ? [$tokenHash, $tenantId] : [$tokenHash]);
        return $stmt->fetch(\PDO::FETCH_ASSOC);
    }

    public function findAllBySubject($subjectId, ?int $tenantId = null): array
    {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $hasTenant = SchemaHelper::hasColumn($this->pdo, 'consents', 'tenant_id');
        $stmt = $this->pdo->prepare("
            SELECT c.*, cp.purpose_name, cp.description as purpose_description, cp.is_essential, cp.retention_days
            FROM consents c
            LEFT JOIN consent_purposes cp ON c.consent_purpose_id = cp.id
            WHERE c.data_subject_id = ?" . ($hasTenant ? " AND c.tenant_id = ?" : "") . "
            ORDER BY c.id ASC
        ");
        $stmt->execute($hasTenant ? [(int)$subjectId, $tid] : [(int)$subjectId]);
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    public function upsertGranular(int $subjectId, int $purposeId, array $fields, ?int $tenantId = null): array
    {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $existing = $this->findBySubjectAndPurpose($subjectId, $purposeId, $tid);

        $candidateCols = [
            'policy_id' => $fields['policy_id'] ?? 1,
            'status' => $fields['status'] ?? self::STATUS_OPT_IN,
            'source' => $fields['source'] ?? 'Citizen Portal',
            'collection_method' => $fields['collection_method'] ?? 'web_portal',
            'ip_address' => $fields['ip_address'] ?? null,
            'user_agent' => $fields['user_agent'] ?? null,
            'expires_at' => $fields['expires_at'] ?? null,
            'granted_at' => ($fields['status'] ?? '') === self::STATUS_OPT_IN ? date('Y-m-d H:i:s') : ($fields['granted_at'] ?? null),
            'notice_id' => $fields['notice_id'] ?? null,
            'notice_version' => $fields['notice_version'] ?? null,
            'notice_language' => $fields['notice_language'] ?? 'en',
            'notice_snapshot_hash' => $fields['notice_snapshot_hash'] ?? null,
            'withdrawal_token_hash' => $fields['withdrawal_token_hash'] ?? null,
            'withdrawal_channel' => $fields['withdrawal_channel'] ?? null,
            'withdrawn_at' => $fields['withdrawn_at'] ?? null,
            'lawful_basis_override' => $fields['lawful_basis_override'] ?? null,
            'retention_justification' => $fields['retention_justification'] ?? null,
            'statutory_retention_until' => $fields['statutory_retention_until'] ?? null,
            'is_guardian_consent' => !empty($fields['is_guardian_consent']) ? 1 : 0,
            'guardian_verification_id' => $fields['guardian_verification_id'] ?? null,
            'verification_status' => $fields['verification_status'] ?? 'not_required',
            'consent_receipt_code' => $fields['consent_receipt_code'] ?? null,
        ];

        $hasTenant = SchemaHelper::hasColumn($this->pdo, 'consents', 'tenant_id');
        if ($existing) {
            $sets = [];
            $params = [];
            foreach ($candidateCols as $col => $val) {
                if (SchemaHelper::hasColumn($this->pdo, 'consents', $col)) {
                    $sets[] = "`{$col}` = ?";
                    $params[] = $val;
                }
            }
            $params[] = (int)$existing['id'];
            if ($hasTenant) {
                $params[] = $tid;
            }
            $sql = "UPDATE `consents` SET " . implode(', ', $sets) . " WHERE `id` = ?" . ($hasTenant ? " AND `tenant_id` = ?" : "");
            $this->pdo->prepare($sql)->execute($params);
            return ['consent_id' => (int)$existing['id'], 'previous_status' => $existing['status'], 'is_new' => false];
        }

        $cols = [];
        $vals = [];
        if ($hasTenant) {
            $cols[] = '`tenant_id`';
            $vals[] = $tid;
        }
        $cols[] = '`data_subject_id`';
        $vals[] = $subjectId;
        $cols[] = '`consent_purpose_id`';
        $vals[] = $purposeId;

        foreach ($candidateCols as $col => $val) {
            if (SchemaHelper::hasColumn($this->pdo, 'consents', $col)) {
                $cols[] = "`{$col}`";
                $vals[] = $val;
            }
        }
        $ph = implode(', ', array_fill(0, count($cols), '?'));
        $sql = "INSERT INTO `consents` (" . implode(', ', $cols) . ") VALUES ({$ph})";
        $this->pdo->prepare($sql)->execute($vals);
        return ['consent_id' => (int)$this->pdo->lastInsertId(), 'previous_status' => null, 'is_new' => true];
    }

    public function applyWithdrawalMetadata(int $consentId, string $status, array $meta, ?int $tenantId = null): bool
    {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $hasTenant = SchemaHelper::hasColumn($this->pdo, 'consents', 'tenant_id');
        $sets = ["`status` = ?"];
        $params = [$status];
        $optionalCols = ['withdrawn_at', 'withdrawal_channel', 'lawful_basis_override', 'retention_justification', 'statutory_retention_until'];
        foreach ($optionalCols as $col) {
            if (array_key_exists($col, $meta) && SchemaHelper::hasColumn($this->pdo, 'consents', $col)) {
                $sets[] = "`{$col}` = ?";
                $params[] = $meta[$col];
            }
        }
        $params[] = $consentId;
        if ($hasTenant) {
            $params[] = $tid;
        }
        $sql = "UPDATE `consents` SET " . implode(', ', $sets) . " WHERE `id` = ?" . ($hasTenant ? " AND `tenant_id` = ?" : "");
        return $this->pdo->prepare($sql)->execute($params);
    }

    public function findById($id, ?int $tenantId = null)
    {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $hasTenant = SchemaHelper::hasColumn($this->pdo, 'consents', 'tenant_id');
        $hasEnc = SchemaHelper::hasColumn($this->pdo, 'data_subjects', 'email_encrypted');
        $encSelect = $hasEnc ? ", ds.email_encrypted, ds.email as ds_email, ds.identifier_hash as ds_identifier_hash, ds.tenant_id as ds_tenant_id" : "";

        $sql = "
            SELECT c.*, ds.identifier_hash as subject_email, cp.purpose_name as category{$encSelect}
            FROM consents c
            LEFT JOIN data_subjects ds ON c.data_subject_id = ds.id
            LEFT JOIN consent_purposes cp ON c.consent_purpose_id = cp.id
            WHERE c.id = ?
        " . ($hasTenant ? " AND c.tenant_id = ?" : "");

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($hasTenant ? [$id, $tid] : [$id]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        if ($row && $hasEnc) {
            $row['subject_email'] = DataSubject::resolveField(
                [
                    'tenant_id' => $row['ds_tenant_id'] ?? $tid,
                    'email_encrypted' => $row['email_encrypted'] ?? null,
                    'email' => $row['ds_email'] ?? null,
                ],
                'email',
                'email_encrypted',
                (string)($row['subject_email'] ?? '')
            );
            unset($row['email_encrypted'], $row['ds_email'], $row['ds_identifier_hash'], $row['ds_tenant_id']);
        }
        return $row;
    }

    private function buildFilterWhere($search, $statusFilter, $categoryFilter, $dateFilter, int $tenantId): array
    {
        $whereClauses = ["1=1"];
        $params = [];

        if (SchemaHelper::hasColumn($this->pdo, 'consents', 'tenant_id')) {
            $whereClauses[] = "c.tenant_id = ?";
            $params[] = $tenantId;
        }

        if ($search) {
            $hasHmac = SchemaHelper::hasColumn($this->pdo, 'data_subjects', 'identifier_hmac');
            $hasEnc = SchemaHelper::hasColumn($this->pdo, 'data_subjects', 'email_encrypted');
            if ($hasHmac && CryptoService::isConfigured()) {
                $hmac = CryptoService::blindIndex((string)$search, $tenantId);
                if ($hasEnc) {
                    $whereClauses[] = "(ds.identifier_hmac = ? OR ((ds.email_encrypted IS NULL OR ds.email_encrypted = '') AND (ds.identifier_hash LIKE ? OR ds.email LIKE ?)))";
                } else {
                    $whereClauses[] = "(ds.identifier_hmac = ? OR ds.identifier_hash LIKE ? OR ds.email LIKE ?)";
                }
                $params[] = $hmac;
                $params[] = "%$search%";
                $params[] = "%$search%";
            } else {
                if ($hasEnc) {
                    $whereClauses[] = "((ds.email_encrypted IS NULL OR ds.email_encrypted = '') AND (ds.identifier_hash LIKE ? OR ds.email LIKE ?))";
                } else {
                    $whereClauses[] = "(ds.identifier_hash LIKE ? OR ds.email LIKE ?)";
                }
                $params[] = "%$search%";
                $params[] = "%$search%";
            }
        }
        if ($statusFilter) {
            $whereClauses[] = "c.status = ?";
            $params[] = $statusFilter;
        }
        if ($categoryFilter) {
            $whereClauses[] = "cp.purpose_name = ?";
            $params[] = $categoryFilter;
        }
        if ($dateFilter) {
            $dateStr = trim($dateFilter);
            $parsedDate = null;
            $formats = ['Y-m-d', 'd-m-Y', 'm/d/Y', 'Y/m/d'];
            foreach ($formats as $fmt) {
                $d = \DateTime::createFromFormat($fmt, $dateStr);
                if ($d && $d->format($fmt) === $dateStr) {
                    $parsedDate = $d->format('Y-m-d');
                    break;
                }
            }
            if (!$parsedDate) {
                $ts = strtotime($dateStr);
                if ($ts !== false) {
                    $parsedDate = date('Y-m-d', $ts);
                }
            }
            if ($parsedDate) {
                $whereClauses[] = "DATE(c.created_at) = ?";
                $params[] = $parsedDate;
            }
        }

        return ["WHERE " . implode(" AND ", $whereClauses), $params];
    }

    private function hydrateSubjectEmail(array $items, int $tenantId): array
    {
        $hasEnc = SchemaHelper::hasColumn($this->pdo, 'data_subjects', 'email_encrypted');
        if (!$hasEnc) {
            return $items;
        }
        foreach ($items as &$row) {
            $row['subject_email'] = DataSubject::resolveField(
                [
                    'tenant_id' => $row['ds_tenant_id'] ?? $tenantId,
                    'email_encrypted' => $row['email_encrypted'] ?? null,
                    'email' => $row['subject_email'] ?? null,
                ],
                'email',
                'email_encrypted',
                (string)($row['subject_email'] ?? '')
            );
            unset($row['email_encrypted'], $row['ds_tenant_id']);
        }
        return $items;
    }

    public function getList($search, $statusFilter, $categoryFilter, $dateFilter, $limit, $offset, ?int $tenantId = null)
    {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        [$whereSql, $params] = $this->buildFilterWhere($search, $statusFilter, $categoryFilter, $dateFilter, $tid);

        $countSql = "
            SELECT COUNT(*)
            FROM consents c
            LEFT JOIN data_subjects ds ON c.data_subject_id = ds.id
            LEFT JOIN consent_purposes cp ON c.consent_purpose_id = cp.id
            $whereSql
        ";
        $stmt = $this->pdo->prepare($countSql);
        $stmt->execute($params);
        $total = $stmt->fetchColumn();

        $hasEnc = SchemaHelper::hasColumn($this->pdo, 'data_subjects', 'email_encrypted');
        $encSelect = $hasEnc ? ", ds.email_encrypted, ds.tenant_id as ds_tenant_id" : "";

        $hasRichCols = SchemaHelper::hasColumn($this->pdo, 'consents', 'notice_version');
        $richSelect = $hasRichCols
            ? ", c.notice_id, c.notice_version, c.notice_language, c.withdrawal_channel, c.withdrawn_at, c.lawful_basis_override, c.retention_justification, c.statutory_retention_until, c.is_guardian_consent, c.verification_status, c.consent_receipt_code"
            : "";

        $sql = "
            SELECT c.id, c.status, c.source, c.collection_method, c.ip_address, c.user_agent, c.created_at, c.granted_at, c.expires_at, c.updated_at,
                   COALESCE(NULLIF(ds.email, ''), ds.identifier_hash) as subject_email, cp.purpose_name as category{$richSelect}{$encSelect}
            FROM consents c
            LEFT JOIN data_subjects ds ON c.data_subject_id = ds.id
            LEFT JOIN consent_purposes cp ON c.consent_purpose_id = cp.id
            $whereSql
            ORDER BY c.id DESC
            LIMIT " . (int)$limit . " OFFSET " . (int)$offset;

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $items = $this->hydrateSubjectEmail($stmt->fetchAll(\PDO::FETCH_ASSOC), $tid);

        return ['total' => $total, 'items' => $items];
    }

    public function getExportList($search, $statusFilter, $categoryFilter, $dateFilter, ?int $tenantId = null)
    {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        [$whereSql, $params] = $this->buildFilterWhere($search, $statusFilter, $categoryFilter, $dateFilter, $tid);

        $hasEnc = SchemaHelper::hasColumn($this->pdo, 'data_subjects', 'email_encrypted');
        $encSelect = $hasEnc ? ", ds.email_encrypted, ds.tenant_id as ds_tenant_id" : "";

        $sql = "
            SELECT c.id, c.status, c.source, c.collection_method, c.ip_address, c.user_agent, c.created_at, c.granted_at, c.expires_at, c.updated_at,
                   COALESCE(NULLIF(ds.email, ''), ds.identifier_hash) as subject_email, cp.purpose_name as category{$encSelect}
            FROM consents c
            LEFT JOIN data_subjects ds ON c.data_subject_id = ds.id
            LEFT JOIN consent_purposes cp ON c.consent_purpose_id = cp.id
            $whereSql
            ORDER BY c.id DESC
        ";

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $this->hydrateSubjectEmail($stmt->fetchAll(\PDO::FETCH_ASSOC), $tid);
    }

    public function getDashboardMetrics(?int $tenantId = null)
    {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $hasTenant = SchemaHelper::hasColumn($this->pdo, 'consents', 'tenant_id');
        $where = $hasTenant ? " WHERE tenant_id = ?" : "";
        $monthWhere = $hasTenant
            ? " WHERE tenant_id = ? AND created_at >= DATE_FORMAT(NOW(), '%Y-%m-01')"
            : " WHERE created_at >= DATE_FORMAT(NOW(), '%Y-%m-01')";

        $kpiQuery = "
            SELECT
                COUNT(*) as total,
                SUM(IF(status = 'opt_in', 1, 0)) as active_consents,
                SUM(IF(status = 'withdrawn', 1, 0)) as revoked_consents,
                SUM(IF(status = 'opt_out', 1, 0)) as opt_outs,
                SUM(IF(status = 'expired', 1, 0)) as expired_consents,
                SUM(IF(status = 'pending_verification', 1, 0)) as pending_verification,
                SUM(IF(status = 'rejected', 1, 0)) as rejected_consents,
                SUM(IF(status = 'withdrawn' AND DATE(updated_at) = CURDATE(), 1, 0)) as revoked_today
            FROM consents{$where}
        ";
        $stmt = $this->pdo->prepare($kpiQuery);
        $stmt->execute($hasTenant ? [$tid] : []);
        $kpiRes = $stmt->fetch(\PDO::FETCH_ASSOC);
        $total = (int)($kpiRes['total'] ?? 0);

        $optInRate = '0%';
        $withdrawalRate = '0%';
        if ($total > 0) {
            $optInRate = round(((int)$kpiRes['active_consents'] / $total) * 100, 1) . '%';
            $withdrawalRate = round(((int)$kpiRes['revoked_consents'] / $total) * 100, 1) . '%';
        }

        $hasPurpTenant = SchemaHelper::hasColumn($this->pdo, 'consent_purposes', 'tenant_id');
        $purpStmt = $this->pdo->prepare("SELECT COUNT(*) FROM consent_purposes WHERE deleted_at IS NULL" . ($hasPurpTenant ? " AND tenant_id = ?" : ""));
        $purpStmt->execute($hasPurpTenant ? [$tid] : []);
        $categoriesCount = (int)$purpStmt->fetchColumn();

        $monthQuery = "SELECT COUNT(*) FROM consents{$monthWhere}";
        $mStmt = $this->pdo->prepare($monthQuery);
        $mStmt->execute($hasTenant ? [$tid] : []);
        $newThisMonth = $mStmt->fetchColumn();

        return [
            'total' => $total,
            'active_consents' => (int)($kpiRes['active_consents'] ?? 0),
            'revoked_consents' => (int)($kpiRes['revoked_consents'] ?? 0),
            'opt_outs' => (int)($kpiRes['opt_outs'] ?? 0),
            'expired_consents' => (int)($kpiRes['expired_consents'] ?? 0),
            'pending_verification' => (int)($kpiRes['pending_verification'] ?? 0),
            'rejected_consents' => (int)($kpiRes['rejected_consents'] ?? 0),
            'revoked_today' => (int)($kpiRes['revoked_today'] ?? 0),
            'categories_count' => $categoriesCount,
            'opt_in_rate' => $optInRate,
            'withdrawal_rate' => $withdrawalRate,
            'new_this_month' => (int)($newThisMonth ?? 0),
        ];
    }

    public function getHistory($consentId, ?int $tenantId = null)
    {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $hasTenant = SchemaHelper::hasColumn($this->pdo, 'consent_history', 'tenant_id');

        $sql = "
            SELECT ch.*,
                   COALESCE(
                       NULLIF(TRIM(CONCAT(COALESCE(u.first_name, ''), ' ', COALESCE(u.last_name, ''))), ''),
                       NULLIF(TRIM(COALESCE(u.email, '')), ''),
                       'System / Self'
                   ) AS user_full_name
            FROM consent_history ch
            LEFT JOIN users u ON ch.changed_by = u.id
            WHERE ch.consent_id = ?" . ($hasTenant ? " AND ch.tenant_id = ?" : "") . "
            ORDER BY ch.id DESC
        ";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($hasTenant ? [$consentId, $tid] : [$consentId]);
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }
}
