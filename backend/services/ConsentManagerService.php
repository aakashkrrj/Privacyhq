<?php
namespace Backend\Services;

use Backend\Core\SchemaHelper;
use Backend\Core\TenantContext;
use Backend\Models\Consent;
use Backend\Models\ConsentHistory;
use Backend\Models\ConsentPurpose;
use Backend\Models\DataSubject;

require_once __DIR__ . '/../core/SchemaHelper.php';
require_once __DIR__ . '/../core/TenantContext.php';
require_once __DIR__ . '/../models/Consent.php';
require_once __DIR__ . '/../models/DataSubject.php';
require_once __DIR__ . '/../models/ConsentPurpose.php';
require_once __DIR__ . '/../models/ConsentHistory.php';
require_once __DIR__ . '/ConsentService.php';

/**
 * Consent Manager Interoperability Service (DPDP Section 6(7) & Rule 4).
 */
class ConsentManagerService
{
    private \PDO $pdo;

    public function __construct(\PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    public function registerManager(array $data, ?int $userId, ?int $tenantId = null): array
    {
        if (!SchemaHelper::hasTable($this->pdo, 'consent_managers')) {
            throw new \RuntimeException("consent_managers table missing. Apply migration 024 first.");
        }
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $entityName = trim((string)($data['entity_name'] ?? ($data['manager_name'] ?? '')));
        $dpbiReg = trim((string)($data['dpbi_registration_id'] ?? ($data['registration_id'] ?? '')));
        $cmCode = trim((string)($data['cm_code'] ?? ''));
        if ($cmCode === '' && $dpbiReg !== '') {
            $cmCode = preg_replace('/[^A-Za-z0-9_-]/', '-', strtoupper($dpbiReg));
        }
        if ($cmCode === '') {
            $cmCode = 'CM-' . strtoupper(bin2hex(random_bytes(3)));
        }
        if ($entityName === '') {
            throw new \InvalidArgumentException("Consent Manager entity name is required.");
        }

        $callbackUrl = trim((string)($data['callback_url'] ?? ($data['api_base_url'] ?? '')));
        $isSandbox = isset($data['environment_mode'])
            ? ($data['environment_mode'] !== 'production' ? 1 : 0)
            : (isset($data['is_sandbox']) ? ((int)!empty($data['is_sandbox'])) : 1);
        $status = in_array($data['status'] ?? 'active', ['pending', 'active', 'suspended', 'revoked'], true)
            ? (string)($data['status'] ?? 'active')
            : 'active';

        $clientId = 'cm_' . bin2hex(random_bytes(10));
        $rawSecret = 'cms_' . bin2hex(random_bytes(24));
        $secretHash = password_hash($rawSecret, PASSWORD_BCRYPT);
        $hasAuthKeysCol = SchemaHelper::hasColumn($this->pdo, 'consent_managers', 'authorized_api_key_ids');
        $authKeyIds = null;
        if (!empty($data['authorized_api_key_ids'])) {
            $arr = is_array($data['authorized_api_key_ids'])
                ? $data['authorized_api_key_ids']
                : array_map('intval', array_filter(explode(',', (string)$data['authorized_api_key_ids'])));
            $authKeyIds = json_encode(array_values(array_unique(array_filter(array_map('intval', $arr)))));
        }

        if ($hasAuthKeysCol) {
            $stmt = $this->pdo->prepare("
                INSERT INTO consent_managers
                (tenant_id, cm_code, entity_name, dpbi_registration_id, jwks_or_public_key, callback_url, client_id, client_secret_hash, authorized_api_key_ids, status, is_sandbox, created_by)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $stmt->execute([
                $tid,
                $cmCode,
                $entityName,
                $dpbiReg ?: null,
                $data['jwks_or_public_key'] ?? null,
                $callbackUrl ?: null,
                $clientId,
                $secretHash,
                $authKeyIds,
                $status,
                $isSandbox,
                $userId ?: null,
            ]);
        } else {
            $stmt = $this->pdo->prepare("
                INSERT INTO consent_managers
                (tenant_id, cm_code, entity_name, dpbi_registration_id, jwks_or_public_key, callback_url, client_id, client_secret_hash, status, is_sandbox, created_by)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $stmt->execute([
                $tid,
                $cmCode,
                $entityName,
                $dpbiReg ?: null,
                $data['jwks_or_public_key'] ?? null,
                $callbackUrl ?: null,
                $clientId,
                $secretHash,
                $status,
                $isSandbox,
                $userId ?: null,
            ]);
        }
        $id = (int)$this->pdo->lastInsertId();

        if (function_exists('log_audit_event')) {
            log_audit_event($this->pdo, 'Consent Managers', 'Register Manager', $userId, $id, null, json_encode([
                'cm_code' => $cmCode,
                'dpbi_registration_id' => $dpbiReg,
                'is_sandbox' => $isSandbox,
            ]));
        }

        return [
            'id' => $id,
            'cm_code' => $cmCode,
            'entity_name' => $entityName,
            'dpbi_registration_id' => $dpbiReg,
            'client_id' => $clientId,
            'client_secret' => $rawSecret,
            'status' => $status,
            'is_sandbox' => (bool)$isSandbox,
        ];
    }

    public function listManagers(?int $tenantId = null): array
    {
        if (!SchemaHelper::hasTable($this->pdo, 'consent_managers')) {
            return [];
        }
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $stmt = $this->pdo->prepare("
            SELECT id, tenant_id, cm_code, entity_name, dpbi_registration_id, callback_url, client_id, status, is_sandbox, last_sync_at, created_at
            FROM consent_managers
            WHERE tenant_id = ?
            ORDER BY id DESC
        ");
        $stmt->execute([$tid]);
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    public function updateStatus(int $managerId, string $status, ?int $userId, ?int $tenantId = null): bool
    {
        if (!in_array($status, ['pending', 'active', 'suspended', 'revoked'], true)) {
            throw new \InvalidArgumentException("Invalid Consent Manager status.");
        }
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $stmt = $this->pdo->prepare("UPDATE consent_managers SET status = ? WHERE id = ? AND tenant_id = ?");
        $stmt->execute([$status, $managerId, $tid]);
        $ok = $stmt->rowCount() > 0;
        if ($ok && function_exists('log_audit_event')) {
            log_audit_event($this->pdo, 'Consent Managers', 'Status Change', $userId, $managerId, null, json_encode(['status' => $status]));
        }
        return $ok;
    }

    public function authenticateClient(string $clientId, string $clientSecret, ?int $tenantId = null): ?array
    {
        if (!SchemaHelper::hasTable($this->pdo, 'consent_managers')) {
            return null;
        }
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $stmt = $this->pdo->prepare("
            SELECT * FROM consent_managers
            WHERE tenant_id = ? AND client_id = ? AND status = 'active'
            LIMIT 1
        ");
        $stmt->execute([$tid, trim($clientId)]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        if (!$row || !password_verify($clientSecret, (string)$row['client_secret_hash'])) {
            return null;
        }
        unset($row['client_secret_hash']);
        return $row;
    }

    /**
     * Authorize an inbound REST API v1 request against a specific Consent Manager:
     * requires matching client_id + client_secret, OR explicit binding in authorized_api_key_ids,
     * preventing arbitrary API keys from impersonating unauthorized Consent Managers.
     */
    public function authorizeApiRequest(int $requestedManagerId, array $apiKeyRow, array $body, int $tid): int
    {
        $clientId = trim((string)($body['client_id'] ?? ''));
        $clientSecret = trim((string)($body['client_secret'] ?? ''));

        if ($clientId !== '' || $clientSecret !== '') {
            $mgr = $this->authenticateClient($clientId, $clientSecret, $tid);
            if (!$mgr) {
                throw new \RuntimeException("Invalid Consent Manager client credentials.", 401);
            }
            if ($requestedManagerId > 0 && (int)$mgr['id'] !== $requestedManagerId) {
                throw new \RuntimeException("Consent Manager credentials do not match requested manager_id.", 403);
            }
            return (int)$mgr['id'];
        }

        if ($requestedManagerId <= 0) {
            throw new \InvalidArgumentException("Provide manager_id or Consent Manager client credentials.", 400);
        }

        $stmt = $this->pdo->prepare("SELECT * FROM consent_managers WHERE id = ? AND tenant_id = ? LIMIT 1");
        $stmt->execute([$requestedManagerId, $tid]);
        $mgr = $stmt->fetch(\PDO::FETCH_ASSOC);
        if (!$mgr) {
            throw new \RuntimeException("Consent Manager not found for active tenant.", 404);
        }

        $keyId = (int)($apiKeyRow['id'] ?? 0);
        $boundRaw = trim((string)($mgr['authorized_api_key_ids'] ?? ''));
        if ($boundRaw !== '') {
            $bound = json_decode($boundRaw, true);
            if (!is_array($bound)) {
                $bound = array_map('intval', array_filter(explode(',', $boundRaw)));
            }
            if (!in_array($keyId, array_map('intval', $bound), true)) {
                throw new \RuntimeException("API key is not authorized to act on behalf of this Consent Manager.", 403);
            }
            return $requestedManagerId;
        }

        // Fail closed unless API key has explicit admin scope AND manager is unrestricted
        $scopes = array_filter(array_map('trim', explode(',', strtolower((string)($apiKeyRow['scopes'] ?? '')))));
        if (!in_array('admin', $scopes, true)) {
            throw new \RuntimeException("Unauthorized: Non-admin API keys must be explicitly bound to the Consent Manager or supply client_id/client_secret.", 403);
        }
        return $requestedManagerId;
    }

    /**
     * Synchronize a Consent Artefact from/to an onboarded Consent Manager.
     */
    public function syncArtefact(int $managerId, array $artefact, ?int $userId = null, ?int $tenantId = null): array
    {
        if (!SchemaHelper::hasTable($this->pdo, 'consent_manager_artefacts')) {
            throw new \RuntimeException("consent_manager_artefacts table missing.");
        }
        $tid = TenantContext::getCurrentTenantId($tenantId);

        $mgrStmt = $this->pdo->prepare("SELECT * FROM consent_managers WHERE id = ? AND tenant_id = ? LIMIT 1");
        $mgrStmt->execute([$managerId, $tid]);
        $manager = $mgrStmt->fetch(\PDO::FETCH_ASSOC);
        if (!$manager) {
            throw new \RuntimeException("Consent Manager not found for active tenant.");
        }
        if ($manager['status'] !== 'active') {
            throw new \RuntimeException("Consent Manager must be active before syncing artefacts.");
        }

        $extId = trim((string)($artefact['external_artefact_id'] ?? ('ART-' . strtoupper(bin2hex(random_bytes(5))))));
        $direction = in_array($artefact['direction'] ?? 'inbound', ['inbound', 'outbound'], true)
            ? (string)($artefact['direction'] ?? 'inbound')
            : 'inbound';
        $artefactStatus = strtoupper(trim((string)($artefact['artefact_status'] ?? ($artefact['status'] ?? 'ACTIVE'))));

        $consentId = !empty($artefact['consent_id']) ? (int)$artefact['consent_id'] : null;

        // If inbound artefact with citizen email & purpose decisions or withdrawal, synchronize with ConsentService
        $consentService = new ConsentService(
            $this->pdo,
            new Consent($this->pdo),
            new DataSubject($this->pdo),
            new ConsentPurpose($this->pdo),
            new ConsentHistory($this->pdo)
        );

        $syncResult = null;
        if ($direction === 'inbound' && !empty($artefact['email'])) {
            if (in_array($artefactStatus, ['REVOKED', 'WITHDRAWN'], true)) {
                $syncResult = $consentService->withdrawOneClick([
                    'email' => (string)$artefact['email'],
                    'purpose_id' => !empty($artefact['purpose_id']) ? (int)$artefact['purpose_id'] : null,
                    'channel' => 'consent_manager:' . $manager['cm_code'],
                    'reason' => "Withdrawn via Consent Manager {$manager['entity_name']} (Artefact {$extId})",
                ], $userId, $tid);
                $consentId = $syncResult['items'][0]['consent_id'] ?? $consentId;
            } elseif (!empty($artefact['decisions']) || !empty($artefact['purposes'])) {
                $syncResult = $consentService->captureGranularConsents([
                    'email' => (string)$artefact['email'],
                    'language' => (string)($artefact['language'] ?? 'en'),
                    'channel' => 'consent_manager',
                    'source' => 'Consent Manager: ' . $manager['entity_name'],
                    'decisions' => $artefact['decisions'] ?? $artefact['purposes'],
                ], $userId, $tid);
                $consentId = $syncResult['consents'][0]['consent_id'] ?? $consentId;
            }
        }

        $payloadJson = json_encode($artefact, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $existingStmt = $this->pdo->prepare("
            SELECT id FROM consent_manager_artefacts
            WHERE tenant_id = ? AND consent_manager_id = ? AND external_artefact_id = ?
            LIMIT 1
        ");
        $existingStmt->execute([$tid, $managerId, $extId]);
        $existingId = $existingStmt->fetchColumn();

        if ($existingId) {
            $upd = $this->pdo->prepare("
                UPDATE consent_manager_artefacts
                SET consent_id = COALESCE(?, consent_id), artefact_status = ?, payload_json = ?, sync_status = 'synced', last_error = NULL
                WHERE id = ? AND tenant_id = ?
            ");
            $upd->execute([$consentId, $artefactStatus, $payloadJson, (int)$existingId, $tid]);
            $artefactRecordId = (int)$existingId;
        } else {
            $ins = $this->pdo->prepare("
                INSERT INTO consent_manager_artefacts
                (tenant_id, consent_manager_id, consent_id, external_artefact_id, direction, artefact_status, payload_json, sync_status)
                VALUES (?, ?, ?, ?, ?, ?, ?, 'synced')
            ");
            $ins->execute([$tid, $managerId, $consentId, $extId, $direction, $artefactStatus, $payloadJson]);
            $artefactRecordId = (int)$this->pdo->lastInsertId();
        }

        $this->pdo->prepare("UPDATE consent_managers SET last_sync_at = NOW() WHERE id = ? AND tenant_id = ?")->execute([$managerId, $tid]);

        return [
            'artefact_record_id' => $artefactRecordId,
            'external_artefact_id' => $extId,
            'consent_id' => $consentId,
            'artefact_status' => $artefactStatus,
            'sync_status' => 'synced',
            'consent_sync' => $syncResult,
        ];
    }

    public function listArtefacts(?int $managerId = null, ?int $tenantId = null): array
    {
        if (!SchemaHelper::hasTable($this->pdo, 'consent_manager_artefacts')) {
            return [];
        }
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $sql = "
            SELECT cma.*, cm.cm_code, cm.entity_name
            FROM consent_manager_artefacts cma
            JOIN consent_managers cm ON cma.consent_manager_id = cm.id
            WHERE cma.tenant_id = ?
        ";
        $params = [$tid];
        if ($managerId !== null && $managerId > 0) {
            $sql .= " AND cma.consent_manager_id = ?";
            $params[] = $managerId;
        }
        $sql .= " ORDER BY cma.id DESC LIMIT 100";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }
}
