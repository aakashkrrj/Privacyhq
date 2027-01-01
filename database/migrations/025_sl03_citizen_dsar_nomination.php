<?php
// database/migrations/025_sl03_citizen_dsar_nomination.php
// SL-03 Phase F Migration:
// - Extend data_requests.request_type with 'nomination' & 'grievance'
// - Add channel, preferred_language, sla_target_days, closure_reason, fulfilment_summary, retention_exception_reason
// - Create dsr_nominations (secure nominee registry with update/revocation history)
// - Create citizen_verification_otps (OTP verification gate for citizen portal & tracking)

require_once __DIR__ . '/../../backend/config/db.php';
require_once __DIR__ . '/../../backend/core/SchemaHelper.php';

use Backend\Core\SchemaHelper;

/** @var PDO $pdo */

if (!function_exists('s5AddColumnIfMissing')) {
    function s5AddColumnIfMissing(\PDO $pdo, string $table, string $column, string $definition): void
    {
        if (SchemaHelper::hasTable($pdo, $table) && !SchemaHelper::hasColumn($pdo, $table, $column)) {
            $pdo->exec("ALTER TABLE `{$table}` ADD COLUMN `{$column}` {$definition}");
            SchemaHelper::clearCache();
        }
    }
}

echo "Running Migration 025: Citizen DSAR Portal, Nomination & OTP Verification...\n";

if (!SchemaHelper::hasTable($pdo, 'tenants')) {
    throw new \RuntimeException('Migration 020 must be applied before Migration 025 (tenants table missing).');
}

if (SchemaHelper::hasTable($pdo, 'data_requests')) {
    $pdo->exec("ALTER TABLE `data_requests` MODIFY COLUMN `request_type` enum('access','erasure','rectification','portability','objection','nomination','grievance') NOT NULL");
    s5AddColumnIfMissing($pdo, 'data_requests', 'preferred_language', "varchar(10) NOT NULL DEFAULT 'en'");
    s5AddColumnIfMissing($pdo, 'data_requests', 'channel', "enum('admin','citizen_portal','api','consent_manager') NOT NULL DEFAULT 'admin'");
    s5AddColumnIfMissing($pdo, 'data_requests', 'sla_target_days', "int(10) unsigned NOT NULL DEFAULT 30");
    s5AddColumnIfMissing($pdo, 'data_requests', 'closure_reason', "varchar(255) DEFAULT NULL");
    s5AddColumnIfMissing($pdo, 'data_requests', 'fulfilment_summary', "text DEFAULT NULL");
    s5AddColumnIfMissing($pdo, 'data_requests', 'retention_exception_reason', "text DEFAULT NULL");
    s5AddColumnIfMissing($pdo, 'data_requests', 'correction_fields_json', "text DEFAULT NULL");
}

if (SchemaHelper::hasTable($pdo, 'request_history')) {
    $pdo->exec("ALTER TABLE `request_history` MODIFY COLUMN `changed_by` bigint(20) unsigned DEFAULT NULL");
}

$pdo->exec("
    CREATE TABLE IF NOT EXISTS `dsr_nominations` (
        `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
        `tenant_id` bigint(20) unsigned NOT NULL DEFAULT 1,
        `data_request_id` bigint(20) unsigned NOT NULL,
        `data_subject_id` bigint(20) unsigned NOT NULL,
        `nominee_name_encrypted` text NOT NULL,
        `nominee_relationship` varchar(100) NOT NULL,
        `nominee_email_encrypted` text DEFAULT NULL,
        `nominee_phone_encrypted` text DEFAULT NULL,
        `nominee_id_type` varchar(50) DEFAULT NULL,
        `nominee_id_last4` varchar(10) DEFAULT NULL,
        `authorization_notes` text DEFAULT NULL,
        `status` enum('active','revoked','exercised') NOT NULL DEFAULT 'active',
        `revoked_at` timestamp NULL DEFAULT NULL,
        `revocation_reason` text DEFAULT NULL,
        `created_by` bigint(20) unsigned DEFAULT NULL,
        `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
        `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
        PRIMARY KEY (`id`),
        KEY `idx_dsrn_tenant_subject` (`tenant_id`, `data_subject_id`, `status`),
        KEY `idx_dsrn_request` (`data_request_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
");

$pdo->exec("
    CREATE TABLE IF NOT EXISTS `citizen_verification_otps` (
        `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
        `tenant_id` bigint(20) unsigned NOT NULL DEFAULT 1,
        `identifier_hmac` char(64) NOT NULL,
        `channel` enum('email','sms','digilocker') NOT NULL DEFAULT 'email',
        `otp_hash` varchar(255) NOT NULL,
        `purpose` varchar(50) NOT NULL DEFAULT 'dsar',
        `session_token_hash` char(64) DEFAULT NULL,
        `expires_at` datetime NOT NULL,
        `attempts` tinyint(3) unsigned NOT NULL DEFAULT 0,
        `verified_at` timestamp NULL DEFAULT NULL,
        `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
        PRIMARY KEY (`id`),
        KEY `idx_cvo_lookup` (`tenant_id`, `identifier_hmac`, `purpose`, `expires_at`),
        KEY `idx_cvo_token` (`session_token_hash`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
");

echo "Migration 025 completed successfully.\n";
