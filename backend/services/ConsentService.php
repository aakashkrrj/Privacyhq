<?php
namespace Backend\Services;

use Backend\Core\SchemaHelper;
use Backend\Core\TenantContext;
use Backend\Models\Consent;

require_once __DIR__ . '/../core/SchemaHelper.php';
require_once __DIR__ . '/../core/TenantContext.php';

class ConsentService
{
    private $pdo;
    private $consentModel;
    private $subjectModel;
    private $purposeModel;
    private $historyModel;

    public function __construct(\PDO $pdo, $consentModel, $subjectModel, $purposeModel, $historyModel)
    {
        $this->pdo = $pdo;
        $this->consentModel = $consentModel;
        $this->subjectModel = $subjectModel;
        $this->purposeModel = $purposeModel;
        $this->historyModel = $historyModel;
    }

    private function normalizeActorId($userId): ?int
    {
        $id = (int)$userId;
        return $id > 0 ? $id : null;
    }

    private function encodeAuditValue(array $payload): string
    {
        $encoded = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        return $encoded !== false ? $encoded : '{}';
    }

    public static function isValidTransition(?string $from, string $to): bool
    {
        $validTargets = Consent::getValidStatuses();
        if (!in_array($to, $validTargets, true)) {
            return false;
        }
        if ($from === null || $from === '') {
            return true;
        }
        $allowed = [
            Consent::STATUS_OPT_IN => [Consent::STATUS_OPT_OUT, Consent::STATUS_WITHDRAWN, Consent::STATUS_EXPIRED, Consent::STATUS_PENDING_VERIFICATION],
            Consent::STATUS_OPT_OUT => [Consent::STATUS_OPT_IN, Consent::STATUS_WITHDRAWN, Consent::STATUS_EXPIRED, Consent::STATUS_PENDING_VERIFICATION, Consent::STATUS_REJECTED],
            Consent::STATUS_PENDING_VERIFICATION => [Consent::STATUS_OPT_IN, Consent::STATUS_REJECTED, Consent::STATUS_WITHDRAWN, Consent::STATUS_EXPIRED, Consent::STATUS_OPT_OUT],
            Consent::STATUS_WITHDRAWN => [Consent::STATUS_OPT_IN, Consent::STATUS_EXPIRED, Consent::STATUS_PENDING_VERIFICATION],
            Consent::STATUS_EXPIRED => [Consent::STATUS_OPT_IN, Consent::STATUS_WITHDRAWN, Consent::STATUS_OPT_OUT, Consent::STATUS_PENDING_VERIFICATION],
            Consent::STATUS_REJECTED => [Consent::STATUS_PENDING_VERIFICATION, Consent::STATUS_OPT_IN, Consent::STATUS_WITHDRAWN],
        ];
        return in_array($to, $allowed[$from] ?? [], true);
    }

    private function hasVerifiedGuardian(int $subjectId, int $tenantId): ?array
    {
        if (!SchemaHelper::hasTable($this->pdo, 'parental_consent_verifications')) {
            return null;
        }
        $stmt = $this->pdo->prepare("
            SELECT id, provider, verification_method, verified_at, expires_at
            FROM parental_consent_verifications
            WHERE tenant_id = ? AND child_subject_id = ?
              AND verification_status = 'verified'
              AND revoked_at IS NULL
              AND (expires_at IS NULL OR expires_at > NOW())
            ORDER BY id DESC
            LIMIT 1
        ");
        $stmt->execute([$tenantId, $subjectId]);
        return $stmt->fetch(\PDO::FETCH_ASSOC) ?: null;
    }

    private function isMinorSubject(int $subjectId, int $tenantId): bool
    {
        if (!SchemaHelper::hasColumn($this->pdo, 'data_subjects', 'is_minor')) {
            return false;
        }
        $stmt = $this->pdo->prepare("SELECT is_minor, declared_age FROM data_subjects WHERE id = ? AND tenant_id = ? LIMIT 1");
        $stmt->execute([$subjectId, $tenantId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        if (!$row) {
            return false;
        }
        if ((int)($row['is_minor'] ?? 0) === 1) {
            return true;
        }
        if ($row['declared_age'] !== null && (int)$row['declared_age'] > 0 && (int)$row['declared_age'] < 18) {
            return true;
        }
        return false;
    }

    private function validateLawfulBasisOptions(array $options): void
    {
        $override = trim((string)($options['lawful_basis_override'] ?? ''));
        $justification = trim((string)($options['retention_justification'] ?? ''));
        if ($override !== '' && $justification === '') {
            throw new \InvalidArgumentException("Retention justification is required when specifying a lawful basis override.");
        }
    }

    private function dispatchWebhookSafe(int $tenantId, string $eventType, array $payload): void
    {
        $webhookFile = __DIR__ . '/WebhookService.php';
        if (!is_file($webhookFile) || !SchemaHelper::hasTable($this->pdo, 'webhook_subscriptions')) {
            return;
        }
        try {
            require_once $webhookFile;
            if (class_exists(__NAMESPACE__ . '\\WebhookService')) {
                $svc = new WebhookService($this->pdo);
                $svc->dispatchEvent($tenantId, $eventType, $payload);
            }
        } catch (\Throwable $e) {
            // Queue errors are recorded internally; never fail a committed consent state change
            error_log('Webhook dispatch warning: ' . $e->getMessage());
        }
    }

    public function createConsent($email, $category, $status, $userId, $collectionMethod = 'web_portal', $source = 'Manual', $ipAddress = null, $userAgent = null, $expiresAt = null, ?int $tenantId = null)
    {
        if (empty($email) || empty($category)) {
            throw new \Exception("Email and Category are required.");
        }

        $tid = TenantContext::getCurrentTenantId($tenantId);
        $actorId = $this->normalizeActorId($userId);
        $statusMap = Consent::getStatusMap();
        $dbStatus = $statusMap[$status] ?? Consent::STATUS_OPT_IN;

        try {
            $this->pdo->beginTransaction();

            $subject = $this->subjectModel->findByEmail($email, $tid);
            if ($subject) {
                $subjectId = (int)$subject['id'];
            } else {
                $subjectId = (int)$this->subjectModel->create($email, null, null, null, 'customer', $tid);
            }

            $purpose = $this->purposeModel->findByName($category, $tid);
            if ($purpose) {
                $purposeId = (int)$purpose['id'];
            } else {
                $purposeId = (int)$this->purposeModel->create($category, $tid);
            }

            // Enforce guardian verification before active opt_in for minors
            if ($dbStatus === Consent::STATUS_OPT_IN && $this->isMinorSubject($subjectId, $tid) && !$this->hasVerifiedGuardian($subjectId, $tid)) {
                $dbStatus = Consent::STATUS_PENDING_VERIFICATION;
            }

            $existing = method_exists($this->consentModel, 'findBySubjectAndPurpose')
                ? $this->consentModel->findBySubjectAndPurpose($subjectId, $purposeId, $tid)
                : null;

            if ($existing) {
                $consentId = (int)$existing['id'];
                $prevStatus = $existing['status'];
                $this->consentModel->updateStatus($consentId, $dbStatus, $tid);
                $historyInserted = $this->historyModel->insert($consentId, $prevStatus, $dbStatus, $actorId, 'Manual re-entry / update', $tid, [
                    'channel' => $collectionMethod,
                ]);
            } else {
                $consentId = (int)$this->consentModel->create($subjectId, $purposeId, 1, $dbStatus, $source, $collectionMethod, $ipAddress, $userAgent, $expiresAt, $tid);
                $historyInserted = $this->historyModel->insert($consentId, null, $dbStatus, $actorId, 'Initial manual entry', $tid, [
                    'channel' => $collectionMethod,
                ]);
            }

            if (!$historyInserted) {
                throw new \Exception("Failed to record initial consent history.");
            }

            if (function_exists('log_audit_event')) {
                log_audit_event(
                    $this->pdo,
                    'Consent Management',
                    'Create',
                    $actorId,
                    $consentId,
                    null,
                    $this->encodeAuditValue(['tenant_id' => $tid, 'category' => $category, 'status' => $dbStatus])
                );
            }

            $this->pdo->commit();
            $this->dispatchWebhookSafe($tid, 'consent.captured', [
                'consent_id' => $consentId,
                'purpose_id' => $purposeId,
                'category' => $category,
                'status' => $dbStatus,
                'channel' => $collectionMethod,
            ]);
            return $consentId;
        } catch (\Throwable $t) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $t;
        }
    }

    /**
     * Granular Rule 3 purpose-by-purpose consent capture for Citizen Portal & API v1.
     */
    public function captureGranularConsents(array $input, ?int $actorUserId = null, ?int $tenantId = null): array
    {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $actorId = $this->normalizeActorId($actorUserId);

        $email = trim((string)($input['email'] ?? ($input['user_identifier'] ?? '')));
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new \InvalidArgumentException("A valid data subject email address is required.");
        }

        $decisions = $input['decisions'] ?? ($input['purposes'] ?? null);
        if (!is_array($decisions) || count($decisions) === 0) {
            throw new \InvalidArgumentException("At least one explicit purpose decision must be submitted.");
        }

        $lang = strtolower(trim((string)($input['language'] ?? 'en')));
        $channel = trim((string)($input['channel'] ?? 'citizen_portal'));
        $source = trim((string)($input['source'] ?? 'Citizen Preference Centre'));
        $ipAddress = $input['ip_address'] ?? ($_SERVER['REMOTE_ADDR'] ?? null);
        $userAgent = $input['user_agent'] ?? (isset($_SERVER['HTTP_USER_AGENT']) ? substr((string)$_SERVER['HTTP_USER_AGENT'], 0, 255) : null);

        // Resolve localized published notice snapshot when notices exist
        $noticeMeta = [
            'notice_id' => !empty($input['notice_id']) ? (int)$input['notice_id'] : null,
            'notice_version' => (string)($input['notice_version'] ?? '1.0'),
            'notice_language' => $lang,
            'notice_snapshot_hash' => null,
        ];
        if (SchemaHelper::hasTable($this->pdo, 'consent_notices')) {
            try {
                require_once __DIR__ . '/ConsentNoticeService.php';
                $noticeService = new ConsentNoticeService($this->pdo);
                $locNotice = $noticeService->getLocalizedPublishedNotice($input['notice_code'] ?? null, $lang, $tid);
                $noticeMeta['notice_id'] = (int)$locNotice['notice_id'];
                $noticeMeta['notice_version'] = (string)$locNotice['version'];
                $noticeMeta['notice_language'] = (string)$locNotice['served_language'];
                $noticeMeta['notice_snapshot_hash'] = (string)$locNotice['snapshot_hash'];
            } catch (\Throwable $e) {
                // Allow capture against legacy purposes if no published notice row exists yet
            }
        }

        $statusMap = Consent::getStatusMap();
        $receiptCode = 'PHQ-CR-' . strtoupper(bin2hex(random_bytes(5)));
        $declaredAge = isset($input['declared_age']) && $input['declared_age'] !== '' ? (int)$input['declared_age'] : null;
        $ageThreshold = isset($input['age_threshold']) && (int)$input['age_threshold'] > 0 ? (int)$input['age_threshold'] : 18;
        $isMinor = !empty($input['is_minor']) || ($declaredAge !== null && $declaredAge > 0 && $declaredAge < $ageThreshold);

        $results = [];
        $requiresGuardian = false;

        try {
            $this->pdo->beginTransaction();

            $subject = $this->subjectModel->findByEmail($email, $tid);
            if ($subject) {
                $subjectId = (int)$subject['id'];
            } else {
                $subjectId = (int)$this->subjectModel->create(
                    $email,
                    $input['name'] ?? null,
                    $input['phone'] ?? null,
                    null,
                    'customer',
                    $tid
                );
            }

            if (SchemaHelper::hasColumn($this->pdo, 'data_subjects', 'is_minor')) {
                $updSub = $this->pdo->prepare("
                    UPDATE data_subjects
                    SET is_minor = ?, declared_age = COALESCE(?, declared_age), preferred_language = ?
                    WHERE id = ? AND tenant_id = ?
                ");
                $updSub->execute([
                    $isMinor ? 1 : 0,
                    $declaredAge,
                    $noticeMeta['notice_language'],
                    $subjectId,
                    $tid,
                ]);
            }

            $activeGuardian = $isMinor ? $this->hasVerifiedGuardian($subjectId, $tid) : null;
            if (!$isMinor) {
                $isMinor = $this->isMinorSubject($subjectId, $tid);
                if ($isMinor && !$activeGuardian) {
                    $activeGuardian = $this->hasVerifiedGuardian($subjectId, $tid);
                }
            }

            foreach ($decisions as $idx => $item) {
                if (!is_array($item)) {
                    throw new \InvalidArgumentException("Invalid purpose decision entry at index {$idx}.");
                }

                $purposeRow = null;
                if (!empty($item['purpose_id']) && method_exists($this->purposeModel, 'findById')) {
                    $purposeRow = $this->purposeModel->findById((int)$item['purpose_id'], $tid);
                } elseif (!empty($item['purpose_code']) && method_exists($this->purposeModel, 'findByCode')) {
                    $purposeRow = $this->purposeModel->findByCode((string)$item['purpose_code'], $tid);
                } elseif (!empty($item['category'])) {
                    $purposeRow = $this->purposeModel->findByName((string)$item['category'], $tid);
                }

                if (!$purposeRow) {
                    throw new \InvalidArgumentException("Unknown processing purpose at index {$idx}.");
                }
                $purposeId = (int)$purposeRow['id'];

                $rawDecision = $item['decision'] ?? ($item['status'] ?? null);
                if (is_bool($rawDecision)) {
                    $targetStatus = $rawDecision ? Consent::STATUS_OPT_IN : Consent::STATUS_OPT_OUT;
                } else {
                    $decStr = trim((string)$rawDecision);
                    if (!isset($statusMap[$decStr])) {
                        throw new \InvalidArgumentException("Invalid consent decision '{$decStr}' for purpose '{$purposeRow['purpose_name']}'.");
                    }
                    $targetStatus = $statusMap[$decStr];
                }

                // Mandatory child protection gate: minor opt_in blocked until verifiable guardian exists
                $verificationStatus = 'not_required';
                if ($isMinor) {
                    if ($activeGuardian) {
                        $verificationStatus = 'guardian_verified';
                    } elseif ($targetStatus === Consent::STATUS_OPT_IN) {
                        $targetStatus = Consent::STATUS_PENDING_VERIFICATION;
                        $verificationStatus = 'pending_guardian';
                        $requiresGuardian = true;
                    }
                }

                $existing = $this->consentModel->findBySubjectAndPurpose($subjectId, $purposeId, $tid);
                $prevStatus = $existing ? $existing['status'] : null;

                $rawWithdrawToken = bin2hex(random_bytes(24));
                $tokenHash = hash('sha256', $rawWithdrawToken);
                $expiresAt = !empty($item['expires_at'])
                    ? $item['expires_at']
                    : (!empty($purposeRow['retention_days']) ? date('Y-m-d H:i:s', strtotime('+' . (int)$purposeRow['retention_days'] . ' days')) : null);

                $upRes = $this->consentModel->upsertGranular($subjectId, $purposeId, [
                    'policy_id' => 1,
                    'status' => $targetStatus,
                    'source' => $source,
                    'collection_method' => $channel,
                    'ip_address' => $ipAddress,
                    'user_agent' => $userAgent,
                    'expires_at' => $expiresAt,
                    'notice_id' => $noticeMeta['notice_id'],
                    'notice_version' => $noticeMeta['notice_version'],
                    'notice_language' => $noticeMeta['notice_language'],
                    'notice_snapshot_hash' => $noticeMeta['notice_snapshot_hash'],
                    'withdrawal_token_hash' => $tokenHash,
                    'is_guardian_consent' => ($isMinor && $activeGuardian) ? 1 : 0,
                    'guardian_verification_id' => $activeGuardian['id'] ?? null,
                    'verification_status' => $verificationStatus,
                    'consent_receipt_code' => $receiptCode,
                ], $tid);
                $consentId = (int)$upRes['consent_id'];

                $reason = $prevStatus === null
                    ? "Granular consent captured via {$channel} (Notice v{$noticeMeta['notice_version']} [{$noticeMeta['notice_language']}])"
                    : "Consent preference updated via {$channel} (Notice v{$noticeMeta['notice_version']} [{$noticeMeta['notice_language']}])";
                if ($verificationStatus === 'pending_guardian') {
                    $reason .= ' — Held pending verifiable parental/guardian consent';
                }

                $historyOk = $this->historyModel->insert($consentId, $prevStatus, $targetStatus, $actorId, $reason, $tid, [
                    'notice_version' => $noticeMeta['notice_version'],
                    'notice_language' => $noticeMeta['notice_language'],
                    'channel' => $channel,
                    'reference_id' => $receiptCode,
                ]);
                if (!$historyOk) {
                    throw new \RuntimeException("Failed to persist immutable consent history entry.");
                }

                $results[] = [
                    'consent_id' => $consentId,
                    'purpose_id' => $purposeId,
                    'purpose_code' => $purposeRow['purpose_code'] ?? '',
                    'purpose_name' => $purposeRow['purpose_name'],
                    'previous_status' => $prevStatus,
                    'status' => $targetStatus,
                    'verification_status' => $verificationStatus,
                    'withdrawal_token' => $rawWithdrawToken,
                ];
            }

            if (function_exists('log_audit_event')) {
                log_audit_event(
                    $this->pdo,
                    'Consent Management',
                    'Granular Capture',
                    $actorId,
                    $subjectId,
                    null,
                    $this->encodeAuditValue([
                        'tenant_id' => $tid,
                        'receipt_code' => $receiptCode,
                        'notice_version' => $noticeMeta['notice_version'],
                        'language' => $noticeMeta['notice_language'],
                        'purpose_count' => count($results),
                        'requires_guardian' => $requiresGuardian,
                    ])
                );
            }

            $this->pdo->commit();
        } catch (\Throwable $t) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $t;
        }

        $this->dispatchWebhookSafe($tid, 'consent.captured', [
            'receipt_code' => $receiptCode,
            'subject_id' => $subjectId,
            'notice_version' => $noticeMeta['notice_version'],
            'language' => $noticeMeta['notice_language'],
            'decisions' => array_map(fn($r) => [
                'consent_id' => $r['consent_id'],
                'purpose_id' => $r['purpose_id'],
                'status' => $r['status'],
            ], $results),
        ]);

        return [
            'receipt_code' => $receiptCode,
            'subject_id' => $subjectId,
            'notice_id' => $noticeMeta['notice_id'],
            'notice_version' => $noticeMeta['notice_version'],
            'notice_language' => $noticeMeta['notice_language'],
            'notice_snapshot_hash' => $noticeMeta['notice_snapshot_hash'],
            'requires_guardian_verification' => $requiresGuardian,
            'is_minor' => $isMinor,
            'captured_at' => date('c'),
            'consents' => $results,
        ];
    }

    public function revokeConsent($id, $userId, $reason = "Manual Revocation", ?int $tenantId = null, array $options = [])
    {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $this->validateLawfulBasisOptions($options);

        $existing = $this->consentModel->findById($id, $tid);
        if (!$existing) {
            throw new \Exception("Consent not found.");
        }
        TenantContext::assertRecordBelongsToTenant($existing, $tid, 'Consent record');

        if ($existing['status'] === Consent::STATUS_WITHDRAWN) {
            throw new \Exception("Consent is already withdrawn.");
        }

        $actorId = $this->normalizeActorId($userId);
        $channel = trim((string)($options['channel'] ?? 'admin_portal'));

        try {
            $this->pdo->beginTransaction();

            $updated = $this->consentModel->updateStatus($id, Consent::STATUS_WITHDRAWN, $tid);
            if (!$updated) {
                throw new \Exception("Failed to update consent status.");
            }

            if (method_exists($this->consentModel, 'applyWithdrawalMetadata')) {
                $this->consentModel->applyWithdrawalMetadata((int)$id, Consent::STATUS_WITHDRAWN, [
                    'withdrawn_at' => date('Y-m-d H:i:s'),
                    'withdrawal_channel' => $channel,
                    'lawful_basis_override' => !empty($options['lawful_basis_override']) ? $options['lawful_basis_override'] : null,
                    'retention_justification' => !empty($options['retention_justification']) ? $options['retention_justification'] : null,
                    'statutory_retention_until' => $options['statutory_retention_until'] ?? null,
                ], $tid);
            }

            $historyInserted = $this->historyModel->insert($id, $existing['status'], Consent::STATUS_WITHDRAWN, $actorId, $reason, $tid, [
                'channel' => $channel,
                'lawful_basis_override' => $options['lawful_basis_override'] ?? null,
                'retention_justification' => $options['retention_justification'] ?? null,
                'reference_id' => $options['reference_id'] ?? null,
            ]);
            if (!$historyInserted) {
                throw new \Exception("Failed to record consent revocation history.");
            }

            if (function_exists('log_audit_event')) {
                log_audit_event(
                    $this->pdo,
                    'Consent Management',
                    'Revoke',
                    $actorId,
                    $id,
                    $this->encodeAuditValue(['status' => $existing['status']]),
                    $this->encodeAuditValue([
                        'status' => Consent::STATUS_WITHDRAWN,
                        'reason' => $reason,
                        'channel' => $channel,
                        'lawful_basis_override' => $options['lawful_basis_override'] ?? null,
                    ])
                );
            }

            $this->pdo->commit();
        } catch (\Throwable $t) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $t;
        }

        $this->dispatchWebhookSafe($tid, 'consent.withdrawn', [
            'consent_id' => (int)$id,
            'purpose_id' => (int)($existing['consent_purpose_id'] ?? ($existing['purpose_id'] ?? 0)),
            'previous_status' => $existing['status'],
            'status' => Consent::STATUS_WITHDRAWN,
            'channel' => $channel,
            'reason' => $reason,
            'lawful_basis_override' => $options['lawful_basis_override'] ?? null,
        ]);

        return true;
    }

    /**
     * One-click withdrawal via opaque token, consent ID, or citizen email (+ optional purpose_id).
     */
    public function withdrawOneClick(array $params, ?int $actorUserId = null, ?int $tenantId = null): array
    {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $this->validateLawfulBasisOptions($params);

        $reason = trim((string)($params['reason'] ?? 'One-click data principal consent withdrawal'));
        $channel = trim((string)($params['channel'] ?? 'citizen_portal'));
        $rawToken = trim((string)($params['withdrawal_token'] ?? ''));
        $consentId = (int)($params['consent_id'] ?? 0);
        $email = trim((string)($params['email'] ?? ''));
        $purposeId = !empty($params['purpose_id']) ? (int)$params['purpose_id'] : null;

        $targets = [];
        if ($rawToken !== '') {
            $row = $this->consentModel->findByWithdrawalTokenHash(hash('sha256', $rawToken), $tid);
            if (!$row) {
                throw new \RuntimeException("Invalid or expired withdrawal token.");
            }
            $targets[] = $row;
        } elseif ($consentId > 0) {
            $row = $this->consentModel->findById($consentId, $tid);
            if (!$row) {
                throw new \RuntimeException("Consent record not found.");
            }
            $targets[] = $row;
        } elseif ($email !== '') {
            $subject = $this->subjectModel->findByEmail($email, $tid);
            if (!$subject) {
                throw new \RuntimeException("No consent records found for this identifier.");
            }
            $all = $this->consentModel->findAllBySubject((int)$subject['id'], $tid);
            foreach ($all as $r) {
                $rPurposeId = (int)($r['consent_purpose_id'] ?? ($r['purpose_id'] ?? 0));
                if ($purposeId !== null && $rPurposeId !== $purposeId) {
                    continue;
                }
                if ($r['status'] !== Consent::STATUS_WITHDRAWN) {
                    $targets[] = $r;
                }
            }
            if (empty($targets)) {
                throw new \RuntimeException("No active consent found matching the specified criteria.");
            }
        } else {
            throw new \InvalidArgumentException("Provide withdrawal_token, consent_id, or email.");
        }

        $withdrawn = [];
        $refId = 'PHQ-WD-' . strtoupper(bin2hex(random_bytes(4)));
        foreach ($targets as $target) {
            if ($target['status'] === Consent::STATUS_WITHDRAWN) {
                continue;
            }
            $this->revokeConsent((int)$target['id'], $actorUserId, $reason, $tid, [
                'channel' => $channel,
                'lawful_basis_override' => $params['lawful_basis_override'] ?? null,
                'retention_justification' => $params['retention_justification'] ?? null,
                'statutory_retention_until' => $params['statutory_retention_until'] ?? null,
                'reference_id' => $refId,
            ]);
            $withdrawn[] = [
                'consent_id' => (int)$target['id'],
                'purpose_id' => (int)($target['consent_purpose_id'] ?? ($target['purpose_id'] ?? 0)),
                'previous_status' => $target['status'],
                'new_status' => Consent::STATUS_WITHDRAWN,
            ];
        }

        if (empty($withdrawn)) {
            throw new \RuntimeException("Matching consent record(s) are already withdrawn.");
        }

        return [
            'reference_id' => $refId,
            'withdrawn_count' => count($withdrawn),
            'withdrawn_at' => date('c'),
            'channel' => $channel,
            'lawful_basis_override' => $params['lawful_basis_override'] ?? null,
            'retention_justification' => $params['retention_justification'] ?? null,
            'items' => $withdrawn,
        ];
    }

    public function getSubjectPreferences(string $email, ?int $tenantId = null): array
    {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $subject = $this->subjectModel->findByEmail($email, $tid);
        if (!$subject) {
            return ['subject_found' => false, 'consents' => []];
        }
        $rows = $this->consentModel->findAllBySubject((int)$subject['id'], $tid);
        return [
            'subject_found' => true,
            'is_minor' => !empty($subject['is_minor']),
            'preferred_language' => $subject['preferred_language'] ?? 'en',
            'consents' => $rows,
        ];
    }

    public function getList($search, $statusFilter, $categoryFilter, $dateFilter, $page, $pageSize = 10, ?int $tenantId = null)
    {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $offset = ($page - 1) * $pageSize;
        return $this->consentModel->getList($search, $statusFilter, $categoryFilter, $dateFilter, $pageSize, $offset, $tid);
    }

    public function getExportList($search, $statusFilter, $categoryFilter, $dateFilter, ?int $tenantId = null)
    {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        return $this->consentModel->getExportList($search, $statusFilter, $categoryFilter, $dateFilter, $tid);
    }

    public function getDashboardMetrics(?int $tenantId = null)
    {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        return $this->consentModel->getDashboardMetrics($tid);
    }

    public function getConsentHistory($consentId, ?int $tenantId = null)
    {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $existing = $this->consentModel->findById($consentId, $tid);
        if (!$existing) {
            throw new \Exception("Consent record not found.");
        }
        TenantContext::assertRecordBelongsToTenant($existing, $tid, 'Consent record');
        return $this->consentModel->getHistory($consentId, $tid);
    }

    public function updatePreference($id, $status, $userId, $reason, ?int $tenantId = null, array $options = [])
    {
        $reason = trim($reason ?? '');
        if (empty($reason)) {
            throw new \Exception("A valid reason is required for status modification.");
        }
        $this->validateLawfulBasisOptions($options);

        $tid = TenantContext::getCurrentTenantId($tenantId);
        $existing = $this->consentModel->findById($id, $tid);
        if (!$existing) {
            throw new \Exception("Consent record not found.");
        }
        TenantContext::assertRecordBelongsToTenant($existing, $tid, 'Consent record');

        $statusMap = Consent::getStatusMap();

        if (!isset($statusMap[$status])) {
            throw new \Exception("Invalid consent status provided.");
        }

        $targetStatus = $statusMap[$status];
        $prevStatus = $existing['status'];

        if ($prevStatus === $targetStatus) {
            throw new \Exception("Consent record is already set to status '{$targetStatus}'.");
        }

        if (!self::isValidTransition($prevStatus, $targetStatus)) {
            throw new \Exception("Transition from '{$prevStatus}' to '{$targetStatus}' is not permitted.");
        }

        // Prevent granting opt_in for minors without verified guardian
        $subjectIdForGuard = (int)($existing['data_subject_id'] ?? ($existing['subject_id'] ?? 0));
        if ($targetStatus === Consent::STATUS_OPT_IN && $subjectIdForGuard > 0 && $this->isMinorSubject($subjectIdForGuard, $tid) && !$this->hasVerifiedGuardian($subjectIdForGuard, $tid)) {
            throw new \Exception("Cannot grant active consent for a minor without verifiable parental/guardian verification.");
        }

        $actorId = $this->normalizeActorId($userId);
        $channel = trim((string)($options['channel'] ?? 'admin_portal'));

        try {
            $this->pdo->beginTransaction();

            $updated = $this->consentModel->updateStatus($id, $targetStatus, $tid);
            if (!$updated) {
                throw new \Exception("Failed to update consent status.");
            }

            if ($targetStatus === Consent::STATUS_WITHDRAWN && method_exists($this->consentModel, 'applyWithdrawalMetadata')) {
                $this->consentModel->applyWithdrawalMetadata((int)$id, Consent::STATUS_WITHDRAWN, [
                    'withdrawn_at' => date('Y-m-d H:i:s'),
                    'withdrawal_channel' => $channel,
                    'lawful_basis_override' => !empty($options['lawful_basis_override']) ? $options['lawful_basis_override'] : null,
                    'retention_justification' => !empty($options['retention_justification']) ? $options['retention_justification'] : null,
                    'statutory_retention_until' => $options['statutory_retention_until'] ?? null,
                ], $tid);
            }

            $historyInserted = $this->historyModel->insert($id, $prevStatus, $targetStatus, $actorId, $reason, $tid, [
                'channel' => $channel,
                'lawful_basis_override' => $options['lawful_basis_override'] ?? null,
                'retention_justification' => $options['retention_justification'] ?? null,
                'reference_id' => $options['reference_id'] ?? null,
            ]);
            if (!$historyInserted) {
                throw new \Exception("Failed to record consent modification history.");
            }

            if (function_exists('log_audit_event')) {
                log_audit_event(
                    $this->pdo,
                    'Consent Management',
                    'Update Preference',
                    $actorId,
                    $id,
                    $this->encodeAuditValue(['status' => $prevStatus]),
                    $this->encodeAuditValue([
                        'status' => $targetStatus,
                        'reason' => $reason,
                        'lawful_basis_override' => $options['lawful_basis_override'] ?? null,
                    ])
                );
            }

            $this->pdo->commit();
        } catch (\Throwable $t) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw new \Exception("Failed to update consent preference: " . $t->getMessage());
        }

        $this->dispatchWebhookSafe($tid, $targetStatus === Consent::STATUS_WITHDRAWN ? 'consent.withdrawn' : 'consent.updated', [
            'consent_id' => (int)$id,
            'previous_status' => $prevStatus,
            'status' => $targetStatus,
            'reason' => $reason,
        ]);

        return true;
    }
}
