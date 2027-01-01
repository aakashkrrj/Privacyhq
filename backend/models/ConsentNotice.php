<?php
namespace Backend\Models;

use Backend\Core\SchemaHelper;
use Backend\Core\TenantContext;

require_once __DIR__ . '/../core/SchemaHelper.php';
require_once __DIR__ . '/../core/TenantContext.php';

class ConsentNotice
{
    private \PDO $pdo;

    public function __construct(\PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    public function isReady(): bool
    {
        return SchemaHelper::hasTable($this->pdo, 'consent_notices');
    }

    public function listAll(?int $tenantId = null, ?string $status = null): array
    {
        if (!$this->isReady()) {
            return [];
        }
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $sql = "SELECT * FROM consent_notices WHERE tenant_id = ?";
        $params = [$tid];
        if ($status !== null && $status !== '') {
            $sql .= " AND status = ?";
            $params[] = $status;
        }
        $sql .= " ORDER BY id DESC";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $notices = $stmt->fetchAll(\PDO::FETCH_ASSOC);

        foreach ($notices as &$n) {
            $n['purposes'] = $this->getNoticePurposes((int)$n['id'], $tid);
        }
        return $notices;
    }

    public function findById(int $id, ?int $tenantId = null)
    {
        if (!$this->isReady()) {
            return false;
        }
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $stmt = $this->pdo->prepare("SELECT * FROM consent_notices WHERE id = ? AND tenant_id = ? LIMIT 1");
        $stmt->execute([$id, $tid]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        if ($row) {
            $row['purposes'] = $this->getNoticePurposes($id, $tid);
        }
        return $row;
    }

    public function findPublished(?string $noticeCode = null, ?int $tenantId = null)
    {
        if (!$this->isReady()) {
            return false;
        }
        $tid = TenantContext::getCurrentTenantId($tenantId);
        if ($noticeCode) {
            $stmt = $this->pdo->prepare("SELECT * FROM consent_notices WHERE tenant_id = ? AND notice_code = ? AND status = 'published' ORDER BY id DESC LIMIT 1");
            $stmt->execute([$tid, $noticeCode]);
        } else {
            $stmt = $this->pdo->prepare("SELECT * FROM consent_notices WHERE tenant_id = ? AND status = 'published' ORDER BY id DESC LIMIT 1");
            $stmt->execute([$tid]);
        }
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        if ($row) {
            $row['purposes'] = $this->getNoticePurposes((int)$row['id'], $tid);
        }
        return $row;
    }

    public function getNoticePurposes(int $noticeId, ?int $tenantId = null): array
    {
        if (!SchemaHelper::hasTable($this->pdo, 'consent_notice_purposes')) {
            return [];
        }
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $stmt = $this->pdo->prepare("
            SELECT cp.*, cnp.is_mandatory, cnp.display_order
            FROM consent_notice_purposes cnp
            INNER JOIN consent_purposes cp ON cnp.consent_purpose_id = cp.id
            WHERE cnp.notice_id = ? AND cnp.tenant_id = ? AND cp.deleted_at IS NULL
            ORDER BY cnp.display_order ASC, cp.id ASC
        ");
        $stmt->execute([$noticeId, $tid]);
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    public function create(array $data, ?int $tenantId = null): int
    {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $stmt = $this->pdo->prepare("
            INSERT INTO consent_notices
                (tenant_id, notice_code, version, title, summary_text, data_fiduciary_name, dpo_contact_email, grievance_url, dpbi_reference, status, default_language, effective_from, created_by)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $stmt->execute([
            $tid,
            trim((string)$data['notice_code']),
            trim((string)($data['version'] ?? '1.0')),
            trim((string)$data['title']),
            trim((string)$data['summary_text']),
            trim((string)($data['data_fiduciary_name'] ?? 'PrivacyHQ Organization')),
            trim((string)($data['dpo_contact_email'] ?? '')) ?: null,
            trim((string)($data['grievance_url'] ?? '/public/dsar-portal.php')),
            trim((string)($data['dpbi_reference'] ?? '')) ?: null,
            $data['status'] ?? 'draft',
            trim((string)($data['default_language'] ?? 'en')),
            !empty($data['effective_from']) ? $data['effective_from'] : date('Y-m-d'),
            $data['created_by'] ?? null,
        ]);
        $id = (int)$this->pdo->lastInsertId();

        if (!empty($data['purpose_ids']) && is_array($data['purpose_ids'])) {
            $this->syncPurposes($id, $data['purpose_ids'], $tid);
        }
        return $id;
    }

    public function syncPurposes(int $noticeId, array $purposeIds, ?int $tenantId = null): void
    {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $this->pdo->prepare("DELETE FROM consent_notice_purposes WHERE notice_id = ? AND tenant_id = ?")->execute([$noticeId, $tid]);
        $ins = $this->pdo->prepare("INSERT IGNORE INTO consent_notice_purposes (tenant_id, notice_id, consent_purpose_id, is_mandatory, display_order) VALUES (?, ?, ?, ?, ?)");
        $order = 1;
        foreach ($purposeIds as $item) {
            $pid = is_array($item) ? (int)($item['id'] ?? 0) : (int)$item;
            $mandatory = is_array($item) && !empty($item['is_mandatory']) ? 1 : 0;
            if ($pid <= 0) {
                continue;
            }
            // Validate purpose belongs to tenant
            $chk = $this->pdo->prepare("SELECT id FROM consent_purposes WHERE id = ? AND tenant_id = ? AND deleted_at IS NULL LIMIT 1");
            $chk->execute([$pid, $tid]);
            if (!$chk->fetchColumn()) {
                throw new \RuntimeException("Purpose ID {$pid} not found for the active tenant.");
            }
            $ins->execute([$tid, $noticeId, $pid, $mandatory, $order++]);
        }
    }

    public function updateStatus(int $id, string $status, ?int $tenantId = null): bool
    {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        if ($status === 'published') {
            $stmt = $this->pdo->prepare("UPDATE consent_notices SET status = 'published', published_at = COALESCE(published_at, NOW()) WHERE id = ? AND tenant_id = ?");
            return $stmt->execute([$id, $tid]);
        }
        $stmt = $this->pdo->prepare("UPDATE consent_notices SET status = ? WHERE id = ? AND tenant_id = ?");
        return $stmt->execute([$status, $id, $tid]);
    }
}
