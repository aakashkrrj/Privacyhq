<?php
namespace Backend\Services;

use Backend\Core\TenantContext;
use Backend\Models\ConsentNotice;

require_once __DIR__ . '/../core/TenantContext.php';
require_once __DIR__ . '/../models/ConsentNotice.php';
require_once __DIR__ . '/TranslationService.php';

class ConsentNoticeService
{
    private \PDO $pdo;
    private ConsentNotice $noticeModel;
    private TranslationService $translationService;

    public function __construct(\PDO $pdo, ?ConsentNotice $noticeModel = null, ?TranslationService $translationService = null)
    {
        $this->pdo = $pdo;
        $this->noticeModel = $noticeModel ?: new ConsentNotice($pdo);
        $this->translationService = $translationService ?: new TranslationService($pdo);
    }

    public function listNotices(?int $tenantId = null, ?string $status = null): array
    {
        return $this->noticeModel->listAll(TenantContext::getCurrentTenantId($tenantId), $status);
    }

    private function normalizePurposeIds(array $raw): array
    {
        $ids = [];
        foreach ($raw as $item) {
            $pid = is_array($item) ? (int)($item['id'] ?? 0) : (int)$item;
            if ($pid > 0) {
                $ids[$pid] = $item;
            }
        }
        return array_values($ids);
    }

    public function createNotice(array $data, int $userId, ?int $tenantId = null): int
    {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        if (empty(trim((string)($data['notice_code'] ?? ''))) || empty(trim((string)($data['title'] ?? ''))) || empty(trim((string)($data['summary_text'] ?? '')))) {
            throw new \InvalidArgumentException("Notice code, title, and summary text are required.");
        }
        $status = $data['status'] ?? 'draft';
        if (!in_array($status, ['draft', 'published'], true)) {
            throw new \InvalidArgumentException("Invalid initial notice status.");
        }

        $purposeIds = $this->normalizePurposeIds(is_array($data['purpose_ids'] ?? null) ? $data['purpose_ids'] : []);
        if ($status === 'published' && empty($purposeIds)) {
            throw new \InvalidArgumentException("At least one active consent purpose must be linked before publishing a Rule 3 consent notice.");
        }
        $data['purpose_ids'] = $purposeIds;

        $data['created_by'] = $userId;
        $noticeId = $this->noticeModel->create($data, $tid);

        if ($status === 'published') {
            $this->noticeModel->updateStatus($noticeId, 'published', $tid);
        }

        // Automatically seed approved English translation matching authoritative source text
        $this->translationService->upsertTranslation([
            'entity_type' => 'notice',
            'entity_id' => $noticeId,
            'language_code' => 'en',
            'version' => (string)($data['version'] ?? '1.0'),
            'title' => (string)$data['title'],
            'summary_text' => (string)$data['summary_text'],
            'data_categories_text' => (string)($data['data_categories_text'] ?? 'As specified per processing purpose'),
            'retention_text' => (string)($data['retention_text'] ?? 'As specified per purpose or statutory obligation'),
            'withdrawal_instructions' => (string)($data['withdrawal_instructions'] ?? 'Use one-click Withdraw in Citizen Consent Portal or contact DPO.'),
            'approval_status' => 'approved',
        ], $userId, $tid);

        if (function_exists('log_audit_event')) {
            log_audit_event($this->pdo, 'Consent Notices', 'Create Notice', $userId, $noticeId, null, json_encode([
                'notice_code' => $data['notice_code'],
                'version' => $data['version'] ?? '1.0',
                'status' => $status,
            ]));
        }

        return $noticeId;
    }

    public function syncPurposes(int $noticeId, array $purposeIds, int $userId, ?int $tenantId = null): void
    {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $existing = $this->noticeModel->findById($noticeId, $tid);
        if (!$existing) {
            throw new \RuntimeException("Consent notice not found for active tenant.");
        }
        $normalized = $this->normalizePurposeIds($purposeIds);
        if ($existing['status'] === 'published' && empty($normalized)) {
            throw new \InvalidArgumentException("A published Rule 3 consent notice must remain linked to at least one active consent purpose.");
        }
        $this->noticeModel->syncPurposes($noticeId, $normalized, $tid);
        if (function_exists('log_audit_event')) {
            log_audit_event($this->pdo, 'Consent Notices', 'Sync Notice Purposes', $userId, $noticeId, null, json_encode(['purpose_count' => count($normalized)]));
        }
    }

    public function publishNotice(int $noticeId, int $userId, ?int $tenantId = null): bool
    {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $existing = $this->noticeModel->findById($noticeId, $tid);
        if (!$existing) {
            throw new \RuntimeException("Consent notice not found for active tenant.");
        }
        if (empty($existing['purposes'])) {
            throw new \InvalidArgumentException("Cannot publish Rule 3 consent notice without linking at least one active consent purpose.");
        }
        $ok = $this->noticeModel->updateStatus($noticeId, 'published', $tid);
        if ($ok && function_exists('log_audit_event')) {
            log_audit_event($this->pdo, 'Consent Notices', 'Publish Notice', $userId, $noticeId, json_encode(['status' => $existing['status']]), json_encode(['status' => 'published', 'version' => $existing['version']]));
        }
        return $ok;
    }

    public function archiveNotice(int $noticeId, int $userId, ?int $tenantId = null): bool
    {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $existing = $this->noticeModel->findById($noticeId, $tid);
        if (!$existing) {
            throw new \RuntimeException("Consent notice not found for active tenant.");
        }
        $ok = $this->noticeModel->updateStatus($noticeId, 'archived', $tid);
        if ($ok && function_exists('log_audit_event')) {
            log_audit_event($this->pdo, 'Consent Notices', 'Archive Notice', $userId, $noticeId, json_encode(['status' => $existing['status']]), json_encode(['status' => 'archived']));
        }
        return $ok;
    }

    /**
     * Resolve published Rule 3 Consent Notice in requested Eighth Schedule language.
     * Never silently presents unapproved machine-translated notice text as legally approved.
     */
    public function getLocalizedPublishedNotice(?string $noticeCode = null, string $lang = 'en', ?int $tenantId = null): array
    {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        if (!$this->translationService->isSupportedLanguage($lang)) {
            $lang = 'en';
        }
        $notice = $this->noticeModel->findPublished($noticeCode, $tid);
        if (!$notice) {
            throw new \RuntimeException("No published consent notice found for active tenant.");
        }

        $noticeLoc = $this->translationService->resolveEntityTranslation(
            'notice',
            (int)$notice['id'],
            $lang,
            (string)$notice['version'],
            [
                'title' => $notice['title'],
                'summary_text' => $notice['summary_text'],
                'data_categories_text' => 'Specified per purpose below',
                'retention_text' => 'Per purpose or statutory requirement',
                'withdrawal_instructions' => 'Withdraw anytime via the Citizen Consent Portal with one click.',
            ],
            $tid
        );

        $localizedPurposes = [];
        foreach (($notice['purposes'] ?? []) as $p) {
            $pLoc = $this->translationService->resolveEntityTranslation(
                'purpose',
                (int)$p['id'],
                $lang,
                (string)$notice['version'],
                [
                    'title' => $p['purpose_name'],
                    'summary_text' => $p['description'] ?? '',
                    'purpose_description' => $p['processing_description'] ?? ($p['description'] ?? ''),
                    'data_categories_text' => $p['personal_data_categories'] ?? 'Contact & Identifier Data',
                    'retention_text' => !empty($p['retention_days']) ? ((int)$p['retention_days'] . ' days') : 'Until consent withdrawal / policy limit',
                ],
                $tid
            );
            $localizedPurposes[] = [
                'id' => (int)$p['id'],
                'purpose_code' => $p['purpose_code'] ?? strtolower(str_replace(' ', '_', (string)$p['purpose_name'])),
                'purpose_name' => $pLoc['title'],
                'source_purpose_name' => $p['purpose_name'],
                'description' => $pLoc['purpose_description'] ?: $pLoc['summary_text'],
                'personal_data_categories' => $pLoc['data_categories_text'],
                'retention_text' => $pLoc['retention_text'],
                'retention_days' => $p['retention_days'] ?? null,
                'is_essential' => !empty($p['is_essential']),
                'is_mandatory' => !empty($p['is_mandatory']),
                'lawful_basis_default' => $p['lawful_basis_default'] ?? 'Consent',
                'language_served' => $pLoc['served_language'],
                'is_approved_translation' => $pLoc['is_approved_translation'],
                'fallback_used' => $pLoc['fallback_used'],
            ];
        }

        $snapshotPayload = json_encode([
            'notice_id' => (int)$notice['id'],
            'notice_code' => $notice['notice_code'],
            'version' => $notice['version'],
            'language' => $noticeLoc['served_language'],
            'title' => $noticeLoc['title'],
            'summary' => $noticeLoc['summary_text'],
            'purposes' => $localizedPurposes,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return [
            'notice_id' => (int)$notice['id'],
            'notice_code' => $notice['notice_code'],
            'version' => $notice['version'],
            'requested_language' => $lang,
            'served_language' => $noticeLoc['served_language'],
            'is_approved_translation' => $noticeLoc['is_approved_translation'],
            'fallback_used' => $noticeLoc['fallback_used'],
            'fallback_notice' => $noticeLoc['fallback_used']
                ? "Approved legal notice translation for language '{$lang}' is pending verification. Displaying approved English notice."
                : null,
            'title' => $noticeLoc['title'],
            'summary_text' => $noticeLoc['summary_text'],
            'data_categories_text' => $noticeLoc['data_categories_text'],
            'retention_text' => $noticeLoc['retention_text'],
            'withdrawal_instructions' => $noticeLoc['withdrawal_instructions'],
            'data_fiduciary_name' => $notice['data_fiduciary_name'],
            'dpo_contact_email' => $notice['dpo_contact_email'],
            'grievance_url' => $notice['grievance_url'],
            'snapshot_hash' => hash('sha256', (string)$snapshotPayload),
            'purposes' => $localizedPurposes,
        ];
    }
}
