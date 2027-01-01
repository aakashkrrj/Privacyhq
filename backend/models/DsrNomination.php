<?php
namespace Backend\Models;

use Backend\Core\CryptoService;
use Backend\Core\SchemaHelper;
use Backend\Core\TenantContext;

require_once __DIR__ . '/../core/CryptoService.php';
require_once __DIR__ . '/../core/SchemaHelper.php';
require_once __DIR__ . '/../core/TenantContext.php';

/**
 * DPDP Section 14 Right to Nominate Representative Model.
 * Encrypts nominee PII (name, email, phone) at rest using AES-256-GCM.
 */
class DsrNomination
{
    private \PDO $pdo;

    public function __construct(\PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    private function encryptField(?string $val, int $tid): ?string
    {
        if ($val === null || trim($val) === '') {
            return null;
        }
        $clean = trim($val);
        return CryptoService::isConfigured() ? CryptoService::encrypt($clean, 'tenant:' . $tid) : $clean;
    }

    private function decryptField(?string $stored, int $tid): string
    {
        if ($stored === null || $stored === '') {
            return '';
        }
        if (CryptoService::isConfigured() && preg_match('/^v\d+:/', $stored)) {
            try {
                return (string)(CryptoService::decrypt($stored, 'tenant:' . $tid) ?: '[Encrypted]');
            } catch (\Throwable $e) {
                return '[Encrypted]';
            }
        }
        return $stored;
    }

    private function hydrateRow(?array $row, int $tid): ?array
    {
        if (!$row) {
            return null;
        }
        $row['nominee_name'] = $this->decryptField($row['nominee_name_encrypted'] ?? null, $tid);
        $row['nominee_email'] = $this->decryptField($row['nominee_email_encrypted'] ?? null, $tid);
        $row['nominee_phone'] = $this->decryptField($row['nominee_phone_encrypted'] ?? null, $tid);
        unset($row['nominee_name_encrypted'], $row['nominee_email_encrypted'], $row['nominee_phone_encrypted']);
        return $row;
    }

    public function create(int $dataRequestId, int $dataSubjectId, array $data, ?int $createdBy = null, ?int $tenantId = null): int
    {
        if (!SchemaHelper::hasTable($this->pdo, 'dsr_nominations')) {
            throw new \RuntimeException("dsr_nominations table missing. Apply migration 025 first.");
        }
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $nomineeName = trim((string)($data['nominee_name'] ?? ''));
        $relationship = trim((string)($data['nominee_relationship'] ?? ''));
        if ($nomineeName === '' || $relationship === '') {
            throw new \InvalidArgumentException("Nominee name and relationship are required.");
        }

        $idLast4 = null;
        if (!empty($data['nominee_id_last4'])) {
            $digits = preg_replace('/[^A-Za-z0-9]/', '', (string)$data['nominee_id_last4']);
            $idLast4 = substr($digits, -4) ?: null;
        }

        $stmt = $this->pdo->prepare("
            INSERT INTO dsr_nominations
            (tenant_id, data_request_id, data_subject_id, nominee_name_encrypted, nominee_relationship,
             nominee_email_encrypted, nominee_phone_encrypted, nominee_id_type, nominee_id_last4, authorization_notes, status, created_by)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'active', ?)
        ");
        $stmt->execute([
            $tid,
            $dataRequestId,
            $dataSubjectId,
            $this->encryptField($nomineeName, $tid),
            $relationship,
            $this->encryptField($data['nominee_email'] ?? null, $tid),
            $this->encryptField($data['nominee_phone'] ?? null, $tid),
            !empty($data['nominee_id_type']) ? trim((string)$data['nominee_id_type']) : null,
            $idLast4,
            !empty($data['authorization_notes']) ? trim((string)$data['authorization_notes']) : null,
            $createdBy ?: null,
        ]);
        return (int)$this->pdo->lastInsertId();
    }

    public function listBySubject(int $subjectId, ?int $tenantId = null): array
    {
        if (!SchemaHelper::hasTable($this->pdo, 'dsr_nominations')) {
            return [];
        }
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $stmt = $this->pdo->prepare("SELECT * FROM dsr_nominations WHERE tenant_id = ? AND data_subject_id = ? ORDER BY id DESC");
        $stmt->execute([$tid, $subjectId]);
        $out = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $r) {
            $out[] = $this->hydrateRow($r, $tid);
        }
        return $out;
    }

    public function findByRequestId(int $requestId, ?int $tenantId = null): ?array
    {
        if (!SchemaHelper::hasTable($this->pdo, 'dsr_nominations')) {
            return null;
        }
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $stmt = $this->pdo->prepare("SELECT * FROM dsr_nominations WHERE tenant_id = ? AND data_request_id = ? ORDER BY id DESC LIMIT 1");
        $stmt->execute([$tid, $requestId]);
        return $this->hydrateRow($stmt->fetch(\PDO::FETCH_ASSOC) ?: null, $tid);
    }

    public function revoke(int $nominationId, string $reason, ?int $tenantId = null): bool
    {
        if (!SchemaHelper::hasTable($this->pdo, 'dsr_nominations')) {
            return false;
        }
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $stmt = $this->pdo->prepare("
            UPDATE dsr_nominations
            SET status = 'revoked', revoked_at = NOW(), revocation_reason = ?
            WHERE id = ? AND tenant_id = ? AND status = 'active'
        ");
        $stmt->execute([trim($reason) ?: 'Revoked by Data Principal', $nominationId, $tid]);
        return $stmt->rowCount() > 0;
    }
}
