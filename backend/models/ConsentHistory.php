<?php
namespace Backend\Models;

use Backend\Core\AuditChainService;
use Backend\Core\SchemaHelper;
use Backend\Core\TenantContext;

class ConsentHistory
{
    private $pdo;

    public function __construct(\PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    public function insert($consentId, $prevStatus, $newStatus, $userId, $reason = null, ?int $tenantId = null, array $extra = [])
    {
        $actorId = ((int)$userId > 0) ? (int)$userId : null;
        $tid = TenantContext::getCurrentTenantId($tenantId);

        $hasChain = SchemaHelper::hasColumn($this->pdo, 'consent_history', 'entry_hash');
        $hasTenant = SchemaHelper::hasColumn($this->pdo, 'consent_history', 'tenant_id');

        $extraFields = ['notice_version', 'notice_language', 'channel', 'lawful_basis_override', 'retention_justification', 'reference_id'];
        $cols = [];
        $vals = [];

        if ($hasTenant) {
            $cols[] = 'tenant_id';
            $vals[] = $tid;
        }
        $cols[] = 'consent_id';
        $vals[] = (int)$consentId;
        $cols[] = 'previous_status';
        $vals[] = $prevStatus;
        $cols[] = 'new_status';
        $vals[] = $newStatus;
        $cols[] = 'changed_by';
        $vals[] = $actorId;
        $cols[] = 'reason';
        $vals[] = $reason;

        foreach ($extraFields as $ef) {
            if (array_key_exists($ef, $extra) && SchemaHelper::hasColumn($this->pdo, 'consent_history', $ef)) {
                $cols[] = $ef;
                $vals[] = $extra[$ef];
            }
        }

        if ($hasChain) {
            $changedAt = date('Y-m-d H:i:s');
            $retentionUntil = AuditChainService::computeRetentionUntil('Consent Management', $changedAt);
            $prevHash = AuditChainService::getLastEntryHash($this->pdo, 'consent_history');
            $hasChainVer = SchemaHelper::hasColumn($this->pdo, 'consent_history', 'chain_version');
            $chainVer = $hasChainVer ? 2 : 1;
            $entryHash = AuditChainService::computeConsentHistoryHash(
                $prevHash,
                $tid,
                (int)$consentId,
                $prevStatus,
                (string)$newStatus,
                $actorId,
                $reason,
                $changedAt,
                $chainVer,
                $extra
            );
            $cols[] = 'prev_hash';
            $vals[] = $prevHash;
            $cols[] = 'entry_hash';
            $vals[] = $entryHash;
            if ($hasChainVer) {
                $cols[] = 'chain_version';
                $vals[] = $chainVer;
            }
            $cols[] = 'retention_until';
            $vals[] = $retentionUntil;
            $cols[] = 'changed_at';
            $vals[] = $changedAt;
        }

        $colSql = implode(', ', array_map(static fn($c) => "`{$c}`", $cols));
        $phSql = implode(', ', array_fill(0, count($cols), '?'));
        $stmt = $this->pdo->prepare("INSERT INTO `consent_history` ({$colSql}) VALUES ({$phSql})");
        return $stmt->execute($vals);
    }
}
