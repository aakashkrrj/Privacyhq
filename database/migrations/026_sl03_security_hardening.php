<?php
// database/migrations/026_sl03_security_hardening.php
// Additive Security Hardening Migration:
// - Ensure strict-mode safe ENUM coverage on consents.verification_status & data_subjects.age_verification_status
// - Persistent DB-backed public rate limiting table (public_rate_limits)
// - PII-redacted REST API request log table (api_request_logs)
// - Consent history hash chain versioning (chain_version)
// - Consent Manager authorized API key binding (authorized_api_key_ids)
// - SSO JWKS URI column (jwks_uri)

require_once __DIR__ . '/../../backend/config/db.php';
require_once __DIR__ . '/../../backend/core/SchemaHelper.php';

use Backend\Core\SchemaHelper;

/** @var PDO $pdo */

if (!function_exists('s6AddColumnIfMissing')) {
    function s6AddColumnIfMissing(\PDO $pdo, string $table, string $column, string $definition): void
    {
        if (SchemaHelper::hasTable($pdo, $table) && !SchemaHelper::hasColumn($pdo, $table, $column)) {
            $pdo->exec("ALTER TABLE `{$table}` ADD COLUMN `{$column}` {$definition}");
            SchemaHelper::clearCache();
        }
    }
}

echo "Running Migration 026: SL-03 Security Hardening...\n";

if (!SchemaHelper::hasTable($pdo, 'tenants')) {
    throw new \RuntimeException('Migration 020 must be applied before Migration 026.');
}

// 1. Align ENUM definitions for strict SQL mode compatibility
if (SchemaHelper::hasTable($pdo, 'consents') && SchemaHelper::hasColumn($pdo, 'consents', 'verification_status')) {
    $pdo->exec("ALTER TABLE `consents` MODIFY COLUMN `verification_status` enum('not_required','pending','pending_guardian','verified','guardian_verified','rejected') NOT NULL DEFAULT 'not_required'");
}
if (SchemaHelper::hasTable($pdo, 'data_subjects')) {
    $pdo->exec("ALTER TABLE `data_subjects` MODIFY COLUMN `type` enum('customer','employee','vendor_contact','citizen','guardian') NOT NULL DEFAULT 'citizen'");
    if (SchemaHelper::hasColumn($pdo, 'data_subjects', 'age_verification_status')) {
        $pdo->exec("ALTER TABLE `data_subjects` MODIFY COLUMN `age_verification_status` enum('unverified','verified','verified_adult','verified_minor','failed') NOT NULL DEFAULT 'unverified'");
    }
}

// 2. Extend citizen_verification_otps purpose length if needed (stays varchar(50)) & ensure public_rate_limits exists
$pdo->exec("
    CREATE TABLE IF NOT EXISTS `public_rate_limits` (
        `bucket_key` char(64) NOT NULL,
        `request_count` int(10) unsigned NOT NULL DEFAULT 1,
        `window_start` datetime NOT NULL,
        `expires_at` datetime NOT NULL,
        PRIMARY KEY (`bucket_key`),
        KEY `idx_prl_expires` (`expires_at`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
");

// 3. PII-redacted REST API request logs
$pdo->exec("
    CREATE TABLE IF NOT EXISTS `api_request_logs` (
        `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
        `tenant_id` bigint(20) unsigned NOT NULL DEFAULT 1,
        `api_key_id` bigint(20) unsigned DEFAULT NULL,
        `method` varchar(10) NOT NULL,
        `endpoint` varchar(120) NOT NULL,
        `http_status` smallint(5) unsigned NOT NULL DEFAULT 200,
        `ip_address` varchar(45) DEFAULT NULL,
        `idempotent_replay` tinyint(1) NOT NULL DEFAULT 0,
        `duration_ms` int(10) unsigned DEFAULT NULL,
        `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
        PRIMARY KEY (`id`),
        KEY `idx_apirl_tenant_created` (`tenant_id`, `created_at`),
        KEY `idx_apirl_key` (`api_key_id`, `created_at`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
");

// 4. consent_history hash chain version marker (1 = 020 core fields; 2 = includes notice/channel/override fields)
if (SchemaHelper::hasTable($pdo, 'consent_history')) {
    s6AddColumnIfMissing($pdo, 'consent_history', 'chain_version', "tinyint(3) unsigned NOT NULL DEFAULT 1 AFTER `entry_hash`");
}

// 5. Consent Manager API key authorization scoping
if (SchemaHelper::hasTable($pdo, 'consent_managers')) {
    s6AddColumnIfMissing($pdo, 'consent_managers', 'authorized_api_key_ids', "text DEFAULT NULL AFTER `client_secret_hash`");
}

// 6. SSO JWKS URI support
if (SchemaHelper::hasTable($pdo, 'sso_providers')) {
    s6AddColumnIfMissing($pdo, 'sso_providers', 'jwks_uri', "varchar(500) DEFAULT NULL AFTER `userinfo_endpoint`");
}

echo "Migration 026 completed successfully.\n";
