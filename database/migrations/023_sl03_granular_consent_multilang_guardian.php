<?php
// database/migrations/023_sl03_granular_consent_multilang_guardian.php
// SL-03 Phase C & D Migration:
// - Granular consent purposes & versioned Rule 3 Consent Notices
// - 22 Eighth Schedule language translation storage & approval workflow
// - One-click withdrawal tokens & lawful-basis/statutory retention override metadata
// - Extended consent lifecycle statuses (pending_verification, rejected)
// - Verifiable parental/guardian consent & minimized age-verification evidence

require_once __DIR__ . '/../../backend/config/db.php';
require_once __DIR__ . '/../../backend/core/SchemaHelper.php';

use Backend\Core\SchemaHelper;

/** @var PDO $pdo */

if (!function_exists('s3AddColumnIfMissing')) {
    function s3AddColumnIfMissing(\PDO $pdo, string $table, string $column, string $definition): void
    {
        if (!SchemaHelper::hasTable($pdo, $table)) {
            return;
        }
        if (!SchemaHelper::hasColumn($pdo, $table, $column)) {
            $pdo->exec("ALTER TABLE `{$table}` ADD COLUMN `{$column}` {$definition}");
            SchemaHelper::clearCache();
        }
    }
}

if (!function_exists('s3IndexExists')) {
    function s3IndexExists(\PDO $pdo, string $table, string $indexName): bool
    {
        $stmt = $pdo->prepare(
            "SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = ? AND index_name = ?"
        );
        $stmt->execute([$table, $indexName]);
        return (int)$stmt->fetchColumn() > 0;
    }
}

if (!function_exists('s3AddIndexIfMissing')) {
    function s3AddIndexIfMissing(\PDO $pdo, string $table, string $indexName, string $indexSql): void
    {
        if (!SchemaHelper::hasTable($pdo, $table)) {
            return;
        }
        if (!s3IndexExists($pdo, $table, $indexName)) {
            $pdo->exec("ALTER TABLE `{$table}` ADD {$indexSql}");
        }
    }
}

echo "Running Migration 023: Granular Consent Notices, Multilingual Translations & Guardian Verification...\n";

if (!SchemaHelper::hasTable($pdo, 'tenants')) {
    throw new \RuntimeException('Migration 020 must be applied before Migration 023 (tenants table missing).');
}

// 1. Enhance consent_purposes for granular DPDP metadata
if (SchemaHelper::hasTable($pdo, 'consent_purposes')) {
    s3AddColumnIfMissing($pdo, 'consent_purposes', 'purpose_code', "varchar(80) DEFAULT NULL AFTER `purpose_name`");
    s3AddColumnIfMissing($pdo, 'consent_purposes', 'processing_description', "text DEFAULT NULL AFTER `description`");
    s3AddColumnIfMissing($pdo, 'consent_purposes', 'personal_data_categories', "text DEFAULT NULL AFTER `processing_description`");
    s3AddColumnIfMissing($pdo, 'consent_purposes', 'lawful_basis_default', "varchar(120) DEFAULT 'Consent' AFTER `retention_days`");
    s3AddColumnIfMissing($pdo, 'consent_purposes', 'is_active', "tinyint(1) NOT NULL DEFAULT 1");

    // Backfill deterministic purpose_code on existing rows if null
    $pdo->exec("
        UPDATE `consent_purposes`
        SET `purpose_code` = LOWER(REPLACE(TRIM(`purpose_name`), ' ', '_'))
        WHERE `purpose_code` IS NULL OR `purpose_code` = ''
    ");
    s3AddIndexIfMissing($pdo, 'consent_purposes', 'uk_cp_tenant_code', "UNIQUE KEY `uk_cp_tenant_code` (`tenant_id`, `purpose_code`)");
}

// 2. Versioned Consent Notices & Purpose Mapping
$pdo->exec("
    CREATE TABLE IF NOT EXISTS `consent_notices` (
        `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
        `tenant_id` bigint(20) unsigned NOT NULL DEFAULT 1,
        `notice_code` varchar(80) NOT NULL,
        `version` varchar(32) NOT NULL DEFAULT '1.0',
        `title` varchar(255) NOT NULL,
        `summary_text` text NOT NULL,
        `data_fiduciary_name` varchar(255) NOT NULL DEFAULT 'PrivacyHQ Enterprise',
        `dpo_contact_email` varchar(255) DEFAULT NULL,
        `grievance_url` varchar(255) DEFAULT NULL,
        `dpbi_reference` varchar(120) DEFAULT NULL,
        `status` enum('draft','published','archived') NOT NULL DEFAULT 'draft',
        `default_language` varchar(10) NOT NULL DEFAULT 'en',
        `effective_from` date DEFAULT NULL,
        `published_at` timestamp NULL DEFAULT NULL,
        `created_by` bigint(20) unsigned DEFAULT NULL,
        `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
        `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
        PRIMARY KEY (`id`),
        UNIQUE KEY `uk_cn_tenant_code_ver` (`tenant_id`, `notice_code`, `version`),
        KEY `idx_cn_tenant_status` (`tenant_id`, `status`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
");

$pdo->exec("
    CREATE TABLE IF NOT EXISTS `consent_notice_purposes` (
        `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
        `tenant_id` bigint(20) unsigned NOT NULL DEFAULT 1,
        `notice_id` bigint(20) unsigned NOT NULL,
        `consent_purpose_id` bigint(20) unsigned NOT NULL,
        `is_mandatory` tinyint(1) NOT NULL DEFAULT 0,
        `display_order` int(11) NOT NULL DEFAULT 0,
        `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
        PRIMARY KEY (`id`),
        UNIQUE KEY `uk_cnp_notice_purpose` (`notice_id`, `consent_purpose_id`),
        KEY `idx_cnp_tenant` (`tenant_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
");

// 3. Multilingual Notice & Purpose Translation Registry (with formal approval status)
$pdo->exec("
    CREATE TABLE IF NOT EXISTS `consent_translations` (
        `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
        `tenant_id` bigint(20) unsigned NOT NULL DEFAULT 1,
        `entity_type` enum('notice','purpose','ui') NOT NULL,
        `entity_id` bigint(20) unsigned NOT NULL,
        `language_code` varchar(10) NOT NULL,
        `version` varchar(32) NOT NULL DEFAULT '1.0',
        `title` varchar(255) DEFAULT NULL,
        `summary_text` text DEFAULT NULL,
        `purpose_description` text DEFAULT NULL,
        `data_categories_text` text DEFAULT NULL,
        `retention_text` varchar(255) DEFAULT NULL,
        `withdrawal_instructions` text DEFAULT NULL,
        `approval_status` enum('pending','approved','rejected') NOT NULL DEFAULT 'pending',
        `translated_by` bigint(20) unsigned DEFAULT NULL,
        `approved_by` bigint(20) unsigned DEFAULT NULL,
        `approved_at` timestamp NULL DEFAULT NULL,
        `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
        `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
        PRIMARY KEY (`id`),
        UNIQUE KEY `uk_ct_scope` (`tenant_id`, `entity_type`, `entity_id`, `language_code`, `version`),
        KEY `idx_ct_lookup` (`tenant_id`, `entity_type`, `language_code`, `approval_status`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
");

// 4. Enhance consents table (Notice snapshots, one-click withdrawal, lawful retention override, guardian gate)
if (SchemaHelper::hasTable($pdo, 'consents')) {
    $pdo->exec("ALTER TABLE `consents` MODIFY COLUMN `status` enum('opt_in','opt_out','withdrawn','expired','pending_verification','rejected') NOT NULL DEFAULT 'opt_out'");
    s3AddColumnIfMissing($pdo, 'consents', 'notice_id', "bigint(20) unsigned DEFAULT NULL AFTER `policy_id`");
    s3AddColumnIfMissing($pdo, 'consents', 'notice_version', "varchar(32) DEFAULT NULL AFTER `notice_id`");
    s3AddColumnIfMissing($pdo, 'consents', 'notice_language', "varchar(10) NOT NULL DEFAULT 'en' AFTER `notice_version`");
    s3AddColumnIfMissing($pdo, 'consents', 'notice_snapshot_hash', "char(64) DEFAULT NULL AFTER `notice_language`");
    s3AddColumnIfMissing($pdo, 'consents', 'withdrawal_token_hash', "char(64) DEFAULT NULL");
    s3AddColumnIfMissing($pdo, 'consents', 'withdrawal_channel', "varchar(50) DEFAULT NULL");
    s3AddColumnIfMissing($pdo, 'consents', 'withdrawn_at', "timestamp NULL DEFAULT NULL");
    s3AddColumnIfMissing($pdo, 'consents', 'lawful_basis_override', "varchar(150) DEFAULT NULL");
    s3AddColumnIfMissing($pdo, 'consents', 'retention_justification', "text DEFAULT NULL");
    s3AddColumnIfMissing($pdo, 'consents', 'statutory_retention_until', "date DEFAULT NULL");
    s3AddColumnIfMissing($pdo, 'consents', 'is_guardian_consent', "tinyint(1) NOT NULL DEFAULT 0");
    s3AddColumnIfMissing($pdo, 'consents', 'guardian_verification_id', "bigint(20) unsigned DEFAULT NULL");
    s3AddColumnIfMissing($pdo, 'consents', 'verification_status', "enum('not_required','pending','pending_guardian','verified','guardian_verified','rejected') NOT NULL DEFAULT 'not_required'");
    $pdo->exec("ALTER TABLE `consents` MODIFY COLUMN `verification_status` enum('not_required','pending','pending_guardian','verified','guardian_verified','rejected') NOT NULL DEFAULT 'not_required'");
    s3AddColumnIfMissing($pdo, 'consents', 'consent_receipt_code', "varchar(64) DEFAULT NULL");

    s3AddIndexIfMissing($pdo, 'consents', 'idx_consents_withdrawal_token', "INDEX `idx_consents_withdrawal_token` (`withdrawal_token_hash`)");
    s3AddIndexIfMissing($pdo, 'consents', 'idx_consents_notice', "INDEX `idx_consents_notice` (`tenant_id`, `notice_id`)");
    s3AddIndexIfMissing($pdo, 'consents', 'idx_consents_receipt', "INDEX `idx_consents_receipt` (`tenant_id`, `consent_receipt_code`)");
}

// 5. Enhance consent_history table (lifecycle enums + notice/channel/override audit metadata)
if (SchemaHelper::hasTable($pdo, 'consent_history')) {
    $pdo->exec("ALTER TABLE `consent_history` MODIFY COLUMN `previous_status` enum('opt_in','opt_out','withdrawn','expired','pending_verification','rejected') DEFAULT NULL");
    $pdo->exec("ALTER TABLE `consent_history` MODIFY COLUMN `new_status` enum('opt_in','opt_out','withdrawn','expired','pending_verification','rejected') NOT NULL");
    s3AddColumnIfMissing($pdo, 'consent_history', 'notice_version', "varchar(32) DEFAULT NULL");
    s3AddColumnIfMissing($pdo, 'consent_history', 'notice_language', "varchar(10) DEFAULT NULL");
    s3AddColumnIfMissing($pdo, 'consent_history', 'channel', "varchar(50) DEFAULT NULL");
    s3AddColumnIfMissing($pdo, 'consent_history', 'lawful_basis_override', "varchar(150) DEFAULT NULL");
    s3AddColumnIfMissing($pdo, 'consent_history', 'retention_justification', "text DEFAULT NULL");
    s3AddColumnIfMissing($pdo, 'consent_history', 'reference_id', "varchar(100) DEFAULT NULL");
}

// 6. Data subject minor/age verification metadata & guardian subject type (data minimization: zero raw Aadhaar stored)
if (SchemaHelper::hasTable($pdo, 'data_subjects')) {
    $pdo->exec("ALTER TABLE `data_subjects` MODIFY COLUMN `type` enum('customer','employee','vendor_contact','citizen','guardian') NOT NULL DEFAULT 'citizen'");
    s3AddColumnIfMissing($pdo, 'data_subjects', 'is_minor', "tinyint(1) NOT NULL DEFAULT 0");
    s3AddColumnIfMissing($pdo, 'data_subjects', 'declared_age', "tinyint(3) unsigned DEFAULT NULL");
    s3AddColumnIfMissing($pdo, 'data_subjects', 'age_verified_at', "timestamp NULL DEFAULT NULL");
    s3AddColumnIfMissing($pdo, 'data_subjects', 'age_verification_provider', "varchar(50) DEFAULT NULL");
    s3AddColumnIfMissing($pdo, 'data_subjects', 'age_verification_status', "enum('unverified','verified','verified_adult','verified_minor','failed') NOT NULL DEFAULT 'unverified'");
    $pdo->exec("ALTER TABLE `data_subjects` MODIFY COLUMN `age_verification_status` enum('unverified','verified','verified_adult','verified_minor','failed') NOT NULL DEFAULT 'unverified'");
    s3AddColumnIfMissing($pdo, 'data_subjects', 'preferred_language', "varchar(10) NOT NULL DEFAULT 'en'");
}

// 7. Verifiable parental/guardian consent table
$pdo->exec("
    CREATE TABLE IF NOT EXISTS `parental_consent_verifications` (
        `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
        `tenant_id` bigint(20) unsigned NOT NULL DEFAULT 1,
        `child_subject_id` bigint(20) unsigned NOT NULL,
        `guardian_subject_id` bigint(20) unsigned DEFAULT NULL,
        `guardian_name_encrypted` text DEFAULT NULL,
        `guardian_email_encrypted` text DEFAULT NULL,
        `guardian_identifier_hmac` varchar(64) DEFAULT NULL,
        `relationship` varchar(50) NOT NULL DEFAULT 'parent',
        `provider` varchar(50) NOT NULL DEFAULT 'sandbox',
        `provider_reference` varchar(120) DEFAULT NULL,
        `verification_method` varchar(80) NOT NULL DEFAULT 'sandbox_attestation',
        `verification_status` enum('pending','verified','rejected','revoked','expired') NOT NULL DEFAULT 'pending',
        `age_threshold_applied` tinyint(3) unsigned NOT NULL DEFAULT 18,
        `is_sandbox` tinyint(1) NOT NULL DEFAULT 1,
        `evidence_hash` char(64) DEFAULT NULL,
        `verified_at` timestamp NULL DEFAULT NULL,
        `expires_at` timestamp NULL DEFAULT NULL,
        `revoked_at` timestamp NULL DEFAULT NULL,
        `revocation_reason` text DEFAULT NULL,
        `created_by` bigint(20) unsigned DEFAULT NULL,
        `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
        `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
        PRIMARY KEY (`id`),
        KEY `idx_pcv_tenant_child` (`tenant_id`, `child_subject_id`, `verification_status`),
        KEY `idx_pcv_hmac` (`tenant_id`, `guardian_identifier_hmac`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
");

// 8. Seed initial published Rule 3 Consent Notice & link existing purposes safely (non-destructive)
$existingNoticeId = (int)$pdo->query("SELECT id FROM `consent_notices` WHERE `tenant_id` = 1 AND `notice_code` = 'NOTICE-DEFAULT-001' LIMIT 1")->fetchColumn();
if (!$existingNoticeId) {
    $stmtNotice = $pdo->prepare("
        INSERT INTO `consent_notices`
            (tenant_id, notice_code, version, title, summary_text, data_fiduciary_name, dpo_contact_email, grievance_url, status, default_language, effective_from, published_at, created_by)
        VALUES
            (1, 'NOTICE-DEFAULT-001', '1.0', 'Standard DPDP Personal Data Consent Notice', 'We process your personal data strictly for the specified purposes described below. You may grant or withdraw consent for each purpose independently at any time.', 'PrivacyHQ Organization', 'dpo@privacyhq.local', '/public/dsar-portal.php', 'published', 'en', CURDATE(), NOW(), 1)
    ");
    $stmtNotice->execute();
    $existingNoticeId = (int)$pdo->lastInsertId();

    // Link existing tenant 1 purposes to default notice
    $purposeRows = $pdo->query("SELECT id, purpose_name, description FROM `consent_purposes` WHERE `tenant_id` = 1 AND `deleted_at` IS NULL ORDER BY id ASC")->fetchAll(\PDO::FETCH_ASSOC);
    $insMap = $pdo->prepare("INSERT IGNORE INTO `consent_notice_purposes` (tenant_id, notice_id, consent_purpose_id, is_mandatory, display_order) VALUES (1, ?, ?, 0, ?)");
    $insTrans = $pdo->prepare("
        INSERT IGNORE INTO `consent_translations`
            (tenant_id, entity_type, entity_id, language_code, version, title, summary_text, purpose_description, data_categories_text, retention_text, withdrawal_instructions, approval_status, approved_at)
        VALUES
            (1, ?, ?, ?, '1.0', ?, ?, ?, ?, ?, ?, 'approved', NOW())
    ");

    // Approved EN & HI translations for default notice
    $insTrans->execute([
        'notice', $existingNoticeId, 'en',
        'Standard DPDP Personal Data Consent Notice',
        'We process your personal data strictly for the specified purposes described below. You may grant or withdraw consent for each purpose independently at any time.',
        null, 'Contact and identifier details as required per purpose', 'As specified per purpose or statutory requirement',
        'Click Withdraw on any purpose in the Citizen Consent Portal at any time.',
    ]);
    $insTrans->execute([
        'notice', $existingNoticeId, 'hi',
        'मानक डीपीडीपी व्यक्तिगत डेटा सहमति सूचना',
        'हम आपका व्यक्तिगत डेटा केवल नीचे निर्दिष्ट उद्देश्यों के लिए ही संसाधित करते हैं। आप किसी भी समय प्रत्येक उद्देश्य के लिए अलग-अलग सहमति दे सकते हैं या वापस ले सकते हैं।',
        null, 'उद्देश्य के अनुसार आवश्यक संपर्क एवं पहचान विवरण', 'उद्देश्य या विधिक आवश्यकता के अनुसार निर्धारित अवधि',
        'आप किसी भी समय नागरिक सहमति पोर्टल में वापस लें बटन दबाकर अपनी सहमति वापस ले सकते हैं।',
    ]);

    $order = 1;
    foreach ($purposeRows as $pr) {
        $insMap->execute([$existingNoticeId, (int)$pr['id'], $order++]);
        $pName = (string)$pr['purpose_name'];
        $pDesc = (string)($pr['description'] ?: ('Processing for ' . $pName));
        $insTrans->execute(['purpose', (int)$pr['id'], 'en', $pName, $pDesc, $pDesc, 'Email, Identifier', 'Per organizational policy', 'Withdraw anytime via Consent Portal']);
    }
}

echo "Migration 023 completed successfully.\n";
