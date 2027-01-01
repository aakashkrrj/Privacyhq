<?php
namespace Backend\Services;

use Backend\Core\CryptoService;
use Backend\Core\SchemaHelper;
use Backend\Core\TenantContext;
use Backend\Models\Consent;
use Backend\Models\ConsentHistory;
use Backend\Models\DataSubject;
use Backend\Services\AgeVerification\AgeVerificationProviderInterface;
use Backend\Services\AgeVerification\DigiLockerAdapter;
use Backend\Services\AgeVerification\SandboxAgeAdapter;
use Backend\Services\AgeVerification\UidaiAgeAdapter;

require_once __DIR__ . '/../core/CryptoService.php';
require_once __DIR__ . '/../core/PublicBootstrap.php';
require_once __DIR__ . '/../core/SchemaHelper.php';
require_once __DIR__ . '/../core/TenantContext.php';
require_once __DIR__ . '/../models/DataSubject.php';
require_once __DIR__ . '/../models/Consent.php';
require_once __DIR__ . '/../models/ConsentHistory.php';
require_once __DIR__ . '/AgeVerification/AgeVerificationProviderInterface.php';
require_once __DIR__ . '/AgeVerification/SandboxAgeAdapter.php';
require_once __DIR__ . '/AgeVerification/DigiLockerAdapter.php';
require_once __DIR__ . '/AgeVerification/UidaiAgeAdapter.php';

class ParentalConsentService
{
    private \PDO $pdo;
    private DataSubject $subjectModel;
    private ConsentHistory $historyModel;

    public function __construct(\PDO $pdo)
    {
        $this->pdo = $pdo;
        $this->subjectModel = new DataSubject($pdo);
        $this->historyModel = new ConsentHistory($pdo);
    }

    public function resolveAdapter(string $provider): AgeVerificationProviderInterface
    {
        return match (strtolower(trim($provider))) {
            'digilocker' => new DigiLockerAdapter(),
            'uidai' => new UidaiAgeAdapter(),
            default => new SandboxAgeAdapter(),
        };
    }

    public function getProviderStatuses(): array
    {
        $out = [];
        foreach (['sandbox', 'digilocker', 'uidai'] as $name) {
            $adapter = $this->resolveAdapter($name);
            $out[] = [
                'provider' => $adapter->getProviderName(),
                'configured' => $adapter->isConfigured(),
                'sandbox_mode' => $adapter->isSandboxMode(),
                'requirements' => $adapter->getConfigurationRequirements(),
            ];
        }
        return $out;
    }

    public function verifyAndRecordGuardian(array $input, ?int $actorUserId = null, ?int $tenantId = null): array
    {
        if (!SchemaHelper::hasTable($this->pdo, 'parental_consent_verifications')) {
            throw new \RuntimeException("parental_consent_verifications table missing. Apply migration 023 first.");
        }

        // Security invariant: never store or log raw Aadhaar numbers
        unset($input['aadhaar_number'], $input['aadhaar'], $input['uid']);

        $tid = TenantContext::getCurrentTenantId($tenantId);
        $childEmail = trim((string)($input['child_email'] ?? ''));
        $guardianName = trim((string)($input['guardian_name'] ?? ''));
        $guardianEmail = trim((string)($input['guardian_email'] ?? ''));
        $relationship = trim((string)($input['relationship'] ?? 'parent'));
        $providerName = strtolower(trim((string)($input['provider'] ?? 'sandbox')));
        $declaredAge = isset($input['declared_age']) ? (int)$input['declared_age'] : null;
        $ageThreshold = isset($input['age_threshold']) && (int)$input['age_threshold'] > 0 ? (int)$input['age_threshold'] : 18;

        if ($childEmail === '' || !filter_var($childEmail, FILTER_VALIDATE_EMAIL)) {
            throw new \InvalidArgumentException("A valid minor/child email is required.");
        }
        if ($guardianName === '' || $guardianEmail === '' || !filter_var($guardianEmail, FILTER_VALIDATE_EMAIL)) {
            throw new \InvalidArgumentException("Valid parent/guardian name and email are required.");
        }
        if (!in_array($relationship, ['parent', 'lawful_guardian'], true)) {
            $relationship = 'parent';
        }
        if (strcasecmp($childEmail, $guardianEmail) === 0) {
            throw new \InvalidArgumentException("Parent/guardian identifier must be distinct from the minor's identifier.");
        }

        $adapter = $this->resolveAdapter($providerName);
        if ($adapter->getProviderName() === 'sandbox' && !\Backend\Core\PublicBootstrap::allowSandboxAdapters()) {
            throw new \RuntimeException("Sandbox age-verification adapter is blocked in production mode.");
        }
        $verification = $adapter->verifyGuardian($input);

        $aad = 'tenant:' . $tid;
        $encGuardianName = CryptoService::isConfigured()
            ? CryptoService::encrypt($guardianName, $aad)
            : $guardianName;
        $encGuardianEmail = CryptoService::isConfigured()
            ? CryptoService::encrypt($guardianEmail, $aad)
            : $guardianEmail;
        $guardianHmac = CryptoService::isConfigured()
            ? CryptoService::blindIndex($guardianEmail, $tid)
            : hash('sha256', $tid . '|' . strtolower($guardianEmail));

        $status = !empty($verification['verified']) ? 'verified' : 'failed';
        $expiresAt = !empty($input['expires_at'])
            ? (string)$input['expires_at']
            : ($status === 'verified' ? date('Y-m-d H:i:s', strtotime('+365 days')) : null);

        $activatedConsents = 0;

        try {
            $this->pdo->beginTransaction();

            $child = $this->subjectModel->findByEmail($childEmail, $tid);
            if ($child) {
                $childId = (int)$child['id'];
            } else {
                $childId = (int)$this->subjectModel->create($childEmail, null, null, null, 'customer', $tid);
            }

            if (SchemaHelper::hasColumn($this->pdo, 'data_subjects', 'is_minor')) {
                $updChild = $this->pdo->prepare("
                    UPDATE data_subjects
                    SET is_minor = 1,
                        declared_age = COALESCE(?, declared_age),
                        age_verified_at = ?,
                        age_verification_provider = ?,
                        age_verification_status = ?
                    WHERE id = ? AND tenant_id = ?
                ");
                $updChild->execute([
                    $declaredAge,
                    $status === 'verified' ? date('Y-m-d H:i:s') : null,
                    $verification['provider'],
                    $status,
                    $childId,
                    $tid,
                ]);
            }

            $guardian = $this->subjectModel->findByEmail($guardianEmail, $tid);
            $guardianSubjectId = $guardian
                ? (int)$guardian['id']
                : (int)$this->subjectModel->create($guardianEmail, $guardianName, null, null, 'guardian', $tid);

            $stmt = $this->pdo->prepare("
                INSERT INTO parental_consent_verifications
                (tenant_id, child_subject_id, guardian_subject_id, guardian_name_encrypted, guardian_email_encrypted,
                 guardian_identifier_hmac, relationship, provider, provider_reference, verification_method,
                 verification_status, age_threshold_applied, is_sandbox, evidence_hash, verified_at, expires_at, created_by)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $stmt->execute([
                $tid,
                $childId,
                $guardianSubjectId,
                $encGuardianName,
                $encGuardianEmail,
                $guardianHmac,
                $relationship,
                $verification['provider'],
                $verification['provider_reference'] ?: null,
                $verification['method'],
                $status,
                $ageThreshold,
                !empty($verification['is_sandbox']) ? 1 : 0,
                $verification['evidence_hash'] ?: null,
                $status === 'verified' ? date('Y-m-d H:i:s') : null,
                $expiresAt,
                $actorUserId ?: null,
            ]);
            $verificationId = (int)$this->pdo->lastInsertId();

            // Promote any minor consents awaiting guardian verification
            if ($status === 'verified') {
                $pendingStmt = $this->pdo->prepare("
                    SELECT id, status FROM consents
                    WHERE tenant_id = ? AND data_subject_id = ? AND status = ?
                ");
                $pendingStmt->execute([$tid, $childId, Consent::STATUS_PENDING_VERIFICATION]);
                $pendingRows = $pendingStmt->fetchAll(\PDO::FETCH_ASSOC);

                $promote = $this->pdo->prepare("
                    UPDATE consents
                    SET status = ?, is_guardian_consent = 1, guardian_verification_id = ?, verification_status = 'guardian_verified'
                    WHERE id = ? AND tenant_id = ?
                ");
                foreach ($pendingRows as $cRow) {
                    $promote->execute([Consent::STATUS_OPT_IN, $verificationId, (int)$cRow['id'], $tid]);
                    $this->historyModel->insert(
                        (int)$cRow['id'],
                        Consent::STATUS_PENDING_VERIFICATION,
                        Consent::STATUS_OPT_IN,
                        $actorUserId,
                        "Activated following parental/guardian verification via {$verification['provider']} (Ref: {$verification['provider_reference']})",
                        $tid,
                        ['channel' => $verification['method'], 'reference_id' => $verification['provider_reference']]
                    );
                    $activatedConsents++;
                }
            }

            if (function_exists('log_audit_event')) {
                log_audit_event(
                    $this->pdo,
                    'Parental Consent',
                    'Guardian Verification',
                    $actorUserId,
                    $verificationId,
                    null,
                    json_encode([
                        'child_subject_id' => $childId,
                        'provider' => $verification['provider'],
                        'status' => $status,
                        'is_sandbox' => !empty($verification['is_sandbox']),
                        'activated_consents' => $activatedConsents,
                    ])
                );
            }

            $this->pdo->commit();

            return [
                'verification_id' => $verificationId,
                'child_subject_id' => $childId,
                'guardian_subject_id' => $guardianSubjectId,
                'provider' => $verification['provider'],
                'provider_reference' => $verification['provider_reference'],
                'verification_status' => $status,
                'is_sandbox' => !empty($verification['is_sandbox']),
                'age_threshold_applied' => $ageThreshold,
                'activated_consents' => $activatedConsents,
                'expires_at' => $expiresAt,
                'message' => $verification['message'],
            ];
        } catch (\Throwable $t) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $t;
        }
    }

    public function revokeVerification(int $verificationId, ?int $actorUserId, string $reason = 'Guardian consent revoked', ?int $tenantId = null): int
    {
        if (!SchemaHelper::hasTable($this->pdo, 'parental_consent_verifications')) {
            throw new \RuntimeException("parental_consent_verifications table missing.");
        }
        $tid = TenantContext::getCurrentTenantId($tenantId);

        $stmt = $this->pdo->prepare("SELECT * FROM parental_consent_verifications WHERE id = ? AND tenant_id = ? LIMIT 1");
        $stmt->execute([$verificationId, $tid]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        if (!$row) {
            throw new \RuntimeException("Guardian verification record not found for active tenant.");
        }

        $revokedConsents = 0;
        try {
            $this->pdo->beginTransaction();

            $upd = $this->pdo->prepare("
                UPDATE parental_consent_verifications
                SET verification_status = 'revoked', revoked_at = NOW(), revocation_reason = ?
                WHERE id = ? AND tenant_id = ?
            ");
            $upd->execute([$reason, $verificationId, $tid]);

            // Immediately stop processing dependent minor consents
            $cStmt = $this->pdo->prepare("
                SELECT id, status FROM consents
                WHERE tenant_id = ? AND guardian_verification_id = ? AND status IN (?, ?)
            ");
            $cStmt->execute([$tid, $verificationId, Consent::STATUS_OPT_IN, Consent::STATUS_PENDING_VERIFICATION]);
            $rows = $cStmt->fetchAll(\PDO::FETCH_ASSOC);

            $updConsent = $this->pdo->prepare("
                UPDATE consents SET status = ?, withdrawn_at = NOW(), withdrawal_channel = 'guardian_revocation'
                WHERE id = ? AND tenant_id = ?
            ");
            foreach ($rows as $c) {
                $updConsent->execute([Consent::STATUS_WITHDRAWN, (int)$c['id'], $tid]);
                $this->historyModel->insert(
                    (int)$c['id'],
                    $c['status'],
                    Consent::STATUS_WITHDRAWN,
                    $actorUserId,
                    "Parental/guardian verification revoked: {$reason}",
                    $tid,
                    ['channel' => 'guardian_revocation']
                );
                $revokedConsents++;
            }

            if (function_exists('log_audit_event')) {
                log_audit_event(
                    $this->pdo,
                    'Parental Consent',
                    'Revoke Guardian Verification',
                    $actorUserId,
                    $verificationId,
                    json_encode(['verification_status' => $row['verification_status']]),
                    json_encode(['verification_status' => 'revoked', 'revoked_consents' => $revokedConsents, 'reason' => $reason])
                );
            }

            $this->pdo->commit();
            return $revokedConsents;
        } catch (\Throwable $t) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $t;
        }
    }

    public function listVerifications(?int $tenantId = null): array
    {
        if (!SchemaHelper::hasTable($this->pdo, 'parental_consent_verifications')) {
            return [];
        }
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $stmt = $this->pdo->prepare("
            SELECT pcv.*, ds.email AS child_email, ds.email_encrypted AS child_email_encrypted,
                   ds.identifier_hash AS child_identifier_hash, ds.tenant_id AS ds_tenant_id
            FROM parental_consent_verifications pcv
            JOIN data_subjects ds ON pcv.child_subject_id = ds.id
            WHERE pcv.tenant_id = ?
            ORDER BY pcv.id DESC
            LIMIT 100
        ");
        $stmt->execute([$tid]);
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);

        $aad = 'tenant:' . $tid;
        foreach ($rows as &$r) {
            $r['child_email'] = DataSubject::resolveField([
                'tenant_id' => $r['ds_tenant_id'] ?? $tid,
                'email' => $r['child_email'],
                'email_encrypted' => $r['child_email_encrypted'],
                'identifier_hash' => $r['child_identifier_hash'],
            ], 'email', 'email_encrypted', $r['child_identifier_hash'] ?? '');
            unset($r['child_email_encrypted']);

            $gName = (string)($r['guardian_name_encrypted'] ?? '');
            if ($gName !== '' && CryptoService::isConfigured() && preg_match('/^v\d+:/', $gName)) {
                try {
                    $gName = CryptoService::decrypt($gName, $aad) ?: '[Encrypted]';
                } catch (\Throwable $e) {
                    $gName = '[Encrypted]';
                }
            }
            $r['guardian_name'] = $gName;
            unset($r['guardian_name_encrypted'], $r['guardian_email_encrypted']);
        }
        return $rows;
    }
}
