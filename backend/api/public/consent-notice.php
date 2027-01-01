<?php
use Backend\Core\PublicBootstrap;
use Backend\Core\ApiResponse;
use Backend\Models\Consent;
use Backend\Models\ConsentPurpose;
use Backend\Services\ConsentNoticeService;
use Backend\Services\TranslationService;

require_once __DIR__ . '/../../../backend/core/PublicBootstrap.php';
require_once __DIR__ . '/../../../backend/models/Consent.php';
require_once __DIR__ . '/../../../backend/models/ConsentPurpose.php';
require_once __DIR__ . '/../../../backend/services/TranslationService.php';
require_once __DIR__ . '/../../../backend/services/ConsentNoticeService.php';

PublicBootstrap::requireMethod('GET');
PublicBootstrap::enforceRateLimit('public_notice', 120, 60);

try {
    $tid = PublicBootstrap::resolveTenantId($pdo);
    $lang = trim((string)($_GET['lang'] ?? 'en'));
    $noticeCode = !empty($_GET['notice_code']) ? trim((string)$_GET['notice_code']) : null;

    $translationSvc = new TranslationService($pdo);
    $uiPack = $translationSvc->loadUiPack($lang);
    $noticeSvc = new ConsentNoticeService($pdo, null, $translationSvc);

    $notice = null;
    try {
        $notice = $noticeSvc->getLocalizedPublishedNotice($noticeCode, $lang, $tid);
    } catch (\Throwable $e) {
        // Fallback dynamically to active DB purposes if no consent_notices row published yet
        $purposeModel = new ConsentPurpose($pdo);
        $purposes = $purposeModel->listAll($tid, true);
        $mapped = [];
        foreach ($purposes as $p) {
            $mapped[] = [
                'id' => (int)$p['id'],
                'purpose_code' => $p['purpose_code'] ?? strtolower(str_replace(' ', '_', (string)$p['purpose_name'])),
                'purpose_name' => $p['purpose_name'],
                'description' => $p['processing_description'] ?? ($p['description'] ?? ''),
                'personal_data_categories' => $p['personal_data_categories'] ?? 'Contact & Identifier Data',
                'retention_days' => $p['retention_days'] ?? null,
                'retention_text' => !empty($p['retention_days']) ? ((int)$p['retention_days'] . ' days') : 'Until consent withdrawal / policy limit',
                'is_essential' => !empty($p['is_essential']),
                'is_mandatory' => !empty($p['is_essential']),
                'lawful_basis_default' => $p['lawful_basis_default'] ?? 'Consent',
                'language_served' => 'en',
                'is_approved_translation' => ($lang === 'en'),
                'fallback_used' => ($lang !== 'en'),
            ];
        }
        $notice = [
            'notice_id' => null,
            'notice_code' => 'DEFAULT-DPDP-NOTICE',
            'version' => '1.0',
            'requested_language' => $lang,
            'served_language' => 'en',
            'is_approved_translation' => ($lang === 'en'),
            'fallback_used' => ($lang !== 'en'),
            'fallback_notice' => ($lang !== 'en') ? "Approved legal notice translation for '{$lang}' is pending verification. Displaying approved English notice." : null,
            'title' => 'Personal Data Processing Notice (DPDP Act)',
            'summary_text' => 'We process your personal data strictly for the explicit purpose(s) you consent to below.',
            'data_categories_text' => 'As described per purpose below',
            'retention_text' => 'Retained until consent withdrawal or applicable statutory retention period',
            'withdrawal_instructions' => 'Use the One-Click Withdraw option below anytime.',
            'data_fiduciary_name' => 'PrivacyHQ Data Fiduciary',
            'dpo_contact_email' => 'dpo@privacyhq.local',
            'grievance_url' => 'public/dsar-portal.php',
            'snapshot_hash' => hash('sha256', json_encode($mapped)),
            'purposes' => $mapped,
        ];
    }

    ApiResponse::success('Published consent notice loaded', [
        'tenant_id' => $tid,
        'ui_pack' => $uiPack,
        'notice' => $notice,
    ]);
} catch (\Throwable $e) {
    ApiResponse::error($e->getMessage(), [], 500);
}
