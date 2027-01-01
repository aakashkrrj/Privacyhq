<?php
namespace Backend\Core;

/**
 * Provides SHA-256 hash chaining for audit_logs and consent_history, chain
 * integrity verification, and WORM-ready JSONL + SHA-256 manifest export.
 *
 * Security note: Hash chaining detects post-hoc tampering of persisted rows,
 * but is NOT absolute immutability on its own; production deployments must pair
 * it with least-privilege DB permissions (no UPDATE/DELETE grants for app users)
 * and periodic shipping of WORM bundles to external immutable storage.
 */
class AuditChainService
{
    public const GENESIS_HASH = '0000000000000000000000000000000000000000000000000000000000000000';
    public const MIN_COMPLIANCE_RETENTION_DAYS = 2557; // 7 years (including leap days)

    public static function getProtectedComplianceModules(): array
    {
        return [
            'Consent Management',
            'DSR Management',
            'RBAC',
            'Auth',
            'Settings',
            'Audit Logs',
            'Cookie Governance',
        ];
    }

    public static function computeAuditEntryHash(
        string $prevHash,
        int $tenantId,
        ?int $userId,
        string $module,
        string $action,
        ?int $recordId,
        ?string $oldValue,
        ?string $newValue,
        string $timestamp
    ): string {
        $canonical = json_encode([
            'prev' => $prevHash,
            'tenant_id' => $tenantId,
            'user_id' => $userId,
            'module' => $module,
            'action' => $action,
            'record_id' => $recordId,
            'old_value' => $oldValue,
            'new_value' => $newValue,
            'created_at' => $timestamp,
        ], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);

        return hash('sha256', $canonical ?: $prevHash);
    }

    public static function computeConsentHistoryHash(
        string $prevHash,
        int $tenantId,
        int $consentId,
        ?string $previousStatus,
        string $newStatus,
        ?int $changedBy,
        ?string $reason,
        string $changedAt,
        int $chainVersion = 1,
        array $metadata = []
    ): string {
        $payload = [
            'prev' => $prevHash,
            'tenant_id' => $tenantId,
            'consent_id' => $consentId,
            'previous_status' => $previousStatus,
            'new_status' => $newStatus,
            'changed_by' => $changedBy,
            'reason' => $reason,
            'changed_at' => $changedAt,
        ];
        if ($chainVersion >= 2) {
            $payload['notice_version'] = $metadata['notice_version'] ?? null;
            $payload['notice_language'] = $metadata['notice_language'] ?? null;
            $payload['channel'] = $metadata['channel'] ?? null;
            $payload['lawful_basis_override'] = $metadata['lawful_basis_override'] ?? null;
            $payload['retention_justification'] = $metadata['retention_justification'] ?? null;
            $payload['reference_id'] = $metadata['reference_id'] ?? null;
        }
        $canonical = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);

        return hash('sha256', $canonical ?: $prevHash);
    }

    public static function getLastEntryHash(\PDO $pdo, string $table): string
    {
        if (!in_array($table, ['audit_logs', 'consent_history'], true)) {
            throw new \InvalidArgumentException('Unsupported chained audit table.');
        }
        if (!SchemaHelper::hasColumn($pdo, $table, 'entry_hash')) {
            return self::GENESIS_HASH;
        }
        $stmt = $pdo->query("SELECT entry_hash FROM `{$table}` WHERE entry_hash IS NOT NULL ORDER BY id DESC LIMIT 1");
        $last = $stmt ? $stmt->fetchColumn() : false;
        return ($last && strlen((string)$last) === 64) ? (string)$last : self::GENESIS_HASH;
    }

    public static function computeRetentionUntil(string $module, ?string $baseTimestamp = null): string
    {
        $ts = $baseTimestamp ? strtotime($baseTimestamp) : time();
        $days = self::MIN_COMPLIANCE_RETENTION_DAYS;
        if (!in_array($module, self::getProtectedComplianceModules(), true)) {
            $days = self::MIN_COMPLIANCE_RETENTION_DAYS;
        }
        return date('Y-m-d', strtotime("+{$days} days", $ts));
    }

    public static function verifyTableChain(\PDO $pdo, string $table, ?int $tenantId = null): array
    {
        if (!in_array($table, ['audit_logs', 'consent_history'], true)) {
            throw new \InvalidArgumentException('Unsupported chained audit table.');
        }
        if (!SchemaHelper::hasColumn($pdo, $table, 'entry_hash') || !SchemaHelper::hasColumn($pdo, $table, 'prev_hash')) {
            return [
                'table' => $table,
                'chain_enabled' => false,
                'verified' => false,
                'checked_count' => 0,
                'broken_links' => [],
                'note' => 'Hash-chain columns are not yet present on this table; run Phase 1 migration.',
            ];
        }

        $sql = "SELECT * FROM `{$table}` WHERE entry_hash IS NOT NULL ORDER BY id ASC";
        $stmt = $pdo->query($sql);
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);

        $expectedPrev = self::GENESIS_HASH;
        $broken = [];
        $checked = 0;

        foreach ($rows as $row) {
            $checked++;
            $rowPrev = (string)($row['prev_hash'] ?? '');
            $rowTenant = (int)($row['tenant_id'] ?? 1);

            if ($table === 'audit_logs') {
                $expectedHash = self::computeAuditEntryHash(
                    $rowPrev,
                    $rowTenant,
                    isset($row['user_id']) ? (int)$row['user_id'] : null,
                    (string)$row['module'],
                    (string)$row['action'],
                    isset($row['record_id']) ? (int)$row['record_id'] : null,
                    $row['old_value'] ?? null,
                    $row['new_value'] ?? null,
                    (string)$row['created_at']
                );
            } else {
                $ver = isset($row['chain_version']) ? (int)$row['chain_version'] : 1;
                $expectedHash = self::computeConsentHistoryHash(
                    $rowPrev,
                    $rowTenant,
                    (int)$row['consent_id'],
                    $row['previous_status'] ?? null,
                    (string)$row['new_status'],
                    isset($row['changed_by']) ? (int)$row['changed_by'] : null,
                    $row['reason'] ?? null,
                    (string)$row['changed_at'],
                    $ver,
                    $ver >= 2 ? [
                        'notice_version' => $row['notice_version'] ?? null,
                        'notice_language' => $row['notice_language'] ?? null,
                        'channel' => $row['channel'] ?? null,
                        'lawful_basis_override' => $row['lawful_basis_override'] ?? null,
                        'retention_justification' => $row['retention_justification'] ?? null,
                        'reference_id' => $row['reference_id'] ?? null,
                    ] : []
                );
            }

            if (!hash_equals($expectedPrev, $rowPrev) || !hash_equals($expectedHash, (string)$row['entry_hash'])) {
                $broken[] = [
                    'id' => (int)$row['id'],
                    'expected_prev' => $expectedPrev,
                    'actual_prev' => $rowPrev,
                    'expected_hash' => $expectedHash,
                    'actual_hash' => (string)$row['entry_hash'],
                ];
            }

            $expectedPrev = (string)$row['entry_hash'];
        }

        return [
            'table' => $table,
            'chain_enabled' => true,
            'verified' => count($broken) === 0,
            'checked_count' => $checked,
            'broken_links' => $broken,
            'tamper_detection_scope' => 'Cryptographic hash chaining detects DB modification; pair with restricted DB privileges and external WORM backups for full immutability.',
        ];
    }

    /**
     * Build a WORM-ready JSONL bundle and SHA-256 manifest for external immutable archiving.
     */
    public static function buildWormArchiveBundle(\PDO $pdo, ?int $tenantId = null, ?string $since = null): array
    {
        $hasTenant = SchemaHelper::hasColumn($pdo, 'audit_logs', 'tenant_id');
        $where = [];
        $params = [];
        if ($tenantId !== null && $hasTenant) {
            $where[] = "tenant_id = ?";
            $params[] = $tenantId;
        }
        if ($since !== null && $since !== '') {
            $where[] = "created_at >= ?";
            $params[] = $since;
        }
        $whereSql = $where ? ('WHERE ' . implode(' AND ', $where)) : '';

        $stmt = $pdo->prepare("SELECT * FROM audit_logs {$whereSql} ORDER BY id ASC");
        $stmt->execute($params);
        $auditRows = $stmt->fetchAll(\PDO::FETCH_ASSOC);

        $hasHistoryTenant = SchemaHelper::hasColumn($pdo, 'consent_history', 'tenant_id');
        $histWhere = [];
        $histParams = [];
        if ($tenantId !== null && $hasHistoryTenant) {
            $histWhere[] = "tenant_id = ?";
            $histParams[] = $tenantId;
        }
        if ($since !== null && $since !== '') {
            $histWhere[] = "changed_at >= ?";
            $histParams[] = $since;
        }
        $histWhereSql = $histWhere ? ('WHERE ' . implode(' AND ', $histWhere)) : '';

        $stmtHist = $pdo->prepare("SELECT * FROM consent_history {$histWhereSql} ORDER BY id ASC");
        $stmtHist->execute($histParams);
        $historyRows = $stmtHist->fetchAll(\PDO::FETCH_ASSOC);

        $lines = [];
        foreach ($auditRows as $r) {
            $lines[] = json_encode(['stream' => 'audit_logs', 'record' => $r], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        }
        foreach ($historyRows as $r) {
            $lines[] = json_encode(['stream' => 'consent_history', 'record' => $r], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        }

        $jsonl = implode("\n", $lines) . (count($lines) ? "\n" : '');
        $bundleSha256 = hash('sha256', $jsonl);

        $manifest = [
            'generated_at_utc' => gmdate('Y-m-d\TH:i:s\Z'),
            'tenant_id' => $tenantId,
            'since' => $since,
            'audit_logs_count' => count($auditRows),
            'consent_history_count' => count($historyRows),
            'bundle_sha256' => $bundleSha256,
            'retention_policy' => 'Minimum 7 years (2557 days) per DPDP Rules Schedule I-B',
        ];

        return [
            'manifest' => $manifest,
            'jsonl' => $jsonl,
        ];
    }
}
