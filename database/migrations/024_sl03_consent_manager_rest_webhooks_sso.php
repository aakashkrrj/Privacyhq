<?php
// database/migrations/024_sl03_consent_manager_rest_webhooks_sso.php
// SL-03 Phase E & H Migration:
// - Consent Manager registry & Consent Artefact interoperability sync
// - API key rate limits, idempotency store, and webhook subscriptions/deliveries
// - Enterprise SSO (OIDC / SAML 2.0) providers & external provider configs (UIDAI/DigiLocker/SDC)

require_once __DIR__ . '/../../backend/config/db.php';
require_once __DIR__ . '/../../backend/core/SchemaHelper.php';

use Backend\Core\SchemaHelper;

/** @var PDO $pdo */

if (!function_exists('s4AddColumnIfMissing')) {
    function s4AddColumnIfMissing(\PDO $pdo, string $table, string $column, string $definition): void
    {
        if (SchemaHelper::hasTable($pdo, $table) && !SchemaHelper::hasColumn($pdo, $table, $column)) {
            $pdo->exec("ALTER TABLE `{$table}` ADD COLUMN `{$column}` {$definition}");
            SchemaHelper::clearCache();
        }
    }
}

echo "Running Migration 024: Consent Managers, REST Rate Limits, Webhooks & SSO Providers...\n";

if (!SchemaHelper::hasTable($pdo, 'tenants')) {
    throw new \RuntimeException('Migration 020 must be applied before Migration 024 (tenants table missing).');
}

// 1. Consent Manager Registry (DPDP Section 6(7) & Rule 4)
$pdo->exec("
    CREATE TABLE IF NOT EXISTS `consent_managers` (
        `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
        `tenant_id` bigint(20) unsigned NOT NULL DEFAULT 1,
        `cm_code` varchar(80) NOT NULL,
        `entity_name` varchar(255) NOT NULL,
        `dpbi_registration_id` varchar(120) DEFAULT NULL,
        `jwks_or_public_key` text DEFAULT NULL,
        `callback_url` varchar(500) DEFAULT NULL,
        `client_id` varchar(150) NOT NULL,
        `client_secret_hash` varchar(255) NOT NULL,
        `status` enum('pending','active','suspended','revoked') NOT NULL DEFAULT 'pending',
        `is_sandbox` tinyint(1) NOT NULL DEFAULT 1,
        `last_sync_at` timestamp NULL DEFAULT NULL,
        `created_by` bigint(20) unsigned DEFAULT NULL,
        `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
        `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
        PRIMARY KEY (`id`),
        UNIQUE KEY `uk_cm_tenant_code` (`tenant_id`, `cm_code`),
        UNIQUE KEY `uk_cm_client_id` (`client_id`),
        KEY `idx_cm_tenant_status` (`tenant_id`, `status`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
");

// 2. Consent Manager Artefacts & Synchronization Journal
$pdo->exec("
    CREATE TABLE IF NOT EXISTS `consent_manager_artefacts` (
        `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
        `tenant_id` bigint(20) unsigned NOT NULL DEFAULT 1,
        `consent_manager_id` bigint(20) unsigned NOT NULL,
        `consent_id` bigint(20) unsigned DEFAULT NULL,
        `external_artefact_id` varchar(150) NOT NULL,
        `direction` enum('inbound','outbound') NOT NULL DEFAULT 'inbound',
        `artefact_status` varchar(50) NOT NULL DEFAULT 'active',
        `payload_json` longtext DEFAULT NULL,
        `sync_status` enum('synced','pending','failed') NOT NULL DEFAULT 'synced',
        `retry_count` int(10) unsigned NOT NULL DEFAULT 0,
        `last_error` text DEFAULT NULL,
        `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
        `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
        PRIMARY KEY (`id`),
        UNIQUE KEY `uk_cma_tenant_ext` (`tenant_id`, `consent_manager_id`, `external_artefact_id`),
        KEY `idx_cma_consent` (`tenant_id`, `consent_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
");

// 3. REST API Rate Limits & Idempotency
if (SchemaHelper::hasTable($pdo, 'api_keys')) {
    s4AddColumnIfMissing($pdo, 'api_keys', 'rate_limit_per_min', "int(10) unsigned NOT NULL DEFAULT 120");
    s4AddColumnIfMissing($pdo, 'api_keys', 'allowed_ips', "text DEFAULT NULL");
}

$pdo->exec("
    CREATE TABLE IF NOT EXISTS `api_rate_limits` (
        `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
        `key_id` bigint(20) unsigned NOT NULL,
        `window_bucket` int(10) unsigned NOT NULL,
        `request_count` int(10) unsigned NOT NULL DEFAULT 0,
        PRIMARY KEY (`id`),
        UNIQUE KEY `uk_arl_key_window` (`key_id`, `window_bucket`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
");

$pdo->exec("
    CREATE TABLE IF NOT EXISTS `api_idempotency_keys` (
        `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
        `tenant_id` bigint(20) unsigned NOT NULL DEFAULT 1,
        `api_key_id` bigint(20) unsigned NOT NULL,
        `idempotency_key` varchar(120) NOT NULL,
        `endpoint` varchar(120) NOT NULL,
        `request_hash` char(64) NOT NULL,
        `response_code` int(11) NOT NULL DEFAULT 200,
        `response_body` mediumtext DEFAULT NULL,
        `expires_at` datetime NOT NULL,
        `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
        PRIMARY KEY (`id`),
        UNIQUE KEY `uk_idemp_scope` (`tenant_id`, `api_key_id`, `endpoint`, `idempotency_key`),
        KEY `idx_idemp_exp` (`expires_at`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
");

// 4. Webhook Subscriptions & Signed Delivery Queue
$pdo->exec("
    CREATE TABLE IF NOT EXISTS `webhook_subscriptions` (
        `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
        `tenant_id` bigint(20) unsigned NOT NULL DEFAULT 1,
        `name` varchar(150) NOT NULL,
        `target_url` varchar(500) NOT NULL,
        `secret_encrypted` text NOT NULL,
        `events_json` text NOT NULL,
        `is_active` tinyint(1) NOT NULL DEFAULT 1,
        `created_by` bigint(20) unsigned DEFAULT NULL,
        `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
        `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
        PRIMARY KEY (`id`),
        KEY `idx_ws_tenant_active` (`tenant_id`, `is_active`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
");

$pdo->exec("
    CREATE TABLE IF NOT EXISTS `webhook_deliveries` (
        `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
        `tenant_id` bigint(20) unsigned NOT NULL DEFAULT 1,
        `subscription_id` bigint(20) unsigned NOT NULL,
        `event_name` varchar(100) NOT NULL,
        `payload_json` longtext NOT NULL,
        `http_status` int(11) DEFAULT NULL,
        `attempts` int(10) unsigned NOT NULL DEFAULT 0,
        `max_attempts` int(10) unsigned NOT NULL DEFAULT 5,
        `next_retry_at` timestamp NULL DEFAULT NULL,
        `status` enum('pending','delivered','failed') NOT NULL DEFAULT 'pending',
        `last_error` text DEFAULT NULL,
        `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
        `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
        PRIMARY KEY (`id`),
        KEY `idx_wd_tenant_status` (`tenant_id`, `status`, `next_retry_at`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
");

// 5. SSO Providers & Identity Mappings + External Provider Configs
$pdo->exec("
    CREATE TABLE IF NOT EXISTS `sso_providers` (
        `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
        `tenant_id` bigint(20) unsigned NOT NULL DEFAULT 1,
        `provider_code` varchar(80) NOT NULL,
        `protocol` enum('oidc','saml2') NOT NULL DEFAULT 'oidc',
        `provider_name` varchar(150) NOT NULL,
        `issuer_url` varchar(500) DEFAULT NULL,
        `auth_endpoint` varchar(500) DEFAULT NULL,
        `token_endpoint` varchar(500) DEFAULT NULL,
        `userinfo_endpoint` varchar(500) DEFAULT NULL,
        `client_id` varchar(255) DEFAULT NULL,
        `client_secret_encrypted` text DEFAULT NULL,
        `idp_metadata_xml` mediumtext DEFAULT NULL,
        `idp_x509_cert` text DEFAULT NULL,
        `redirect_uri` varchar(500) DEFAULT NULL,
        `role_mapping_json` text DEFAULT NULL,
        `is_sandbox` tinyint(1) NOT NULL DEFAULT 1,
        `is_active` tinyint(1) NOT NULL DEFAULT 0,
        `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
        `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
        PRIMARY KEY (`id`),
        UNIQUE KEY `uk_sso_tenant_code` (`tenant_id`, `provider_code`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
");

$pdo->exec("
    CREATE TABLE IF NOT EXISTS `user_sso_identities` (
        `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
        `tenant_id` bigint(20) unsigned NOT NULL DEFAULT 1,
        `user_id` bigint(20) unsigned NOT NULL,
        `provider_id` bigint(20) unsigned NOT NULL,
        `external_subject_id` varchar(255) NOT NULL,
        `last_sso_login` timestamp NULL DEFAULT NULL,
        `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
        PRIMARY KEY (`id`),
        UNIQUE KEY `uk_usi_provider_sub` (`tenant_id`, `provider_id`, `external_subject_id`),
        KEY `idx_usi_user` (`user_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
");

$pdo->exec("
    CREATE TABLE IF NOT EXISTS `integration_configs` (
        `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
        `tenant_id` bigint(20) unsigned NOT NULL DEFAULT 1,
        `provider_type` varchar(80) NOT NULL,
        `config_json_encrypted` mediumtext DEFAULT NULL,
        `environment` enum('sandbox','production') NOT NULL DEFAULT 'sandbox',
        `is_enabled` tinyint(1) NOT NULL DEFAULT 0,
        `updated_by` bigint(20) unsigned DEFAULT NULL,
        `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
        `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
        PRIMARY KEY (`id`),
        UNIQUE KEY `uk_ic_tenant_provider` (`tenant_id`, `provider_type`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
");

echo "Migration 024 completed successfully.\n";
