<?php
// database/migrations/022_phase1_hardening_coverage.php
// Follow-up additive multi-tenant & schema hardening migration:
// 1. Resolves roles.status schema mismatch while preserving built-in system roles (1..5) and assignments.
// 2. Adds tenant_id, tenant-scoped unique keys, child sync, and composite indexes for Cookie Governance,
//    Data Discovery, Compliance Documents, and DSR child tables.
// 3. Keeps cookie_categories hybrid (system baseline 1..5 NULL; custom categories tenant-owned) and
//    preserves global/infrastructure tables (role_permissions, sessions, settings, notification_preferences).

require_once __DIR__ . '/../../backend/config/db.php';
require_once __DIR__ . '/../../backend/core/SchemaHelper.php';

use Backend\Core\SchemaHelper;

/** @var PDO $pdo */

if (!function_exists('p3AddColumnIfMissing')) {
    function p3AddColumnIfMissing(\PDO $pdo, string $table, string $column, string $definition): void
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

if (!function_exists('p3IndexExists')) {
    function p3IndexExists(\PDO $pdo, string $table, string $indexName): bool
    {
        $stmt = $pdo->prepare(
            "SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = ? AND index_name = ?"
        );
        $stmt->execute([$table, $indexName]);
        return (int)$stmt->fetchColumn() > 0;
    }
}

if (!function_exists('p3AddIndexIfMissing')) {
    function p3AddIndexIfMissing(\PDO $pdo, string $table, string $indexName, string $indexSql): void
    {
        if (!SchemaHelper::hasTable($pdo, $table)) {
            return;
        }
        if (!p3IndexExists($pdo, $table, $indexName)) {
            $pdo->exec("ALTER TABLE `{$table}` ADD {$indexSql}");
        }
    }
}

if (!function_exists('p3DropIndexIfExists')) {
    function p3DropIndexIfExists(\PDO $pdo, string $table, string $indexName): void
    {
        if (!SchemaHelper::hasTable($pdo, $table)) {
            return;
        }
        if (p3IndexExists($pdo, $table, $indexName)) {
            $pdo->exec("ALTER TABLE `{$table}` DROP INDEX `{$indexName}`");
        }
    }
}

echo "Running Migration 022: Phase 1 Hardening & Remaining Module Coverage...\n";

if (!SchemaHelper::hasTable($pdo, 'tenants')) {
    throw new \RuntimeException('Migration 020 must be applied before Migration 022 (tenants table missing).');
}

// 1. Resolve roles.status schema mismatch cleanly without disturbing built-in roles (1..5)
if (SchemaHelper::hasTable($pdo, 'roles')) {
    p3AddColumnIfMissing($pdo, 'roles', 'status', "enum('active','disabled') NOT NULL DEFAULT 'active' AFTER `description`");
}

// 2. Add NOT NULL DEFAULT 1 tenant_id + tenant index across remaining tenant-owned business tables
$tenantOwnedTables = [
    // Cookie Governance & Consent Scripts / Inventory / Scans
    'cookie_domains',
    'cookie_banner_configs',
    'cookie_scans',
    'cookies',
    'cookie_consent_logs',
    // Data Discovery & Classification
    'discovery_sources',
    'discovery_scans',
    'discovery_sensitive_findings',
    // Compliance Documents Vault
    'compliance_documents',
    // DSR Child Tables (defense-in-depth alongside data_requests.tenant_id)
    'dsr_notes',
    'dsr_attachments',
    'request_history',
];

foreach ($tenantOwnedTables as $tbl) {
    if (SchemaHelper::hasTable($pdo, $tbl)) {
        p3AddColumnIfMissing($pdo, $tbl, 'tenant_id', "bigint(20) unsigned NOT NULL DEFAULT 1");
        p3AddIndexIfMissing($pdo, $tbl, "idx_{$tbl}_tenant_id", "INDEX `idx_{$tbl}_tenant_id` (`tenant_id`)");
    }
}

// 3. Hybrid tenant_id on cookie_categories (IDs 1..5 remain NULL shared system baselines)
if (SchemaHelper::hasTable($pdo, 'cookie_categories')) {
    p3AddColumnIfMissing($pdo, 'cookie_categories', 'tenant_id', "bigint(20) unsigned DEFAULT NULL");
    $pdo->exec("UPDATE `cookie_categories` SET `tenant_id` = 1 WHERE `id` > 5 AND `tenant_id` IS NULL");
    p3AddIndexIfMissing($pdo, 'cookie_categories', 'idx_cookie_categories_tenant_id', "INDEX `idx_cookie_categories_tenant_id` (`tenant_id`)");
    p3AddIndexIfMissing($pdo, 'cookie_categories', 'uk_cc_tenant_name', "UNIQUE KEY `uk_cc_tenant_name` (`tenant_id`, `name`)");
    p3DropIndexIfExists($pdo, 'cookie_categories', 'uk_cat_name');
    p3DropIndexIfExists($pdo, 'cookie_categories', 'name');
    p3AddIndexIfMissing($pdo, 'cookie_categories', 'uk_cc_tenant_slug', "UNIQUE KEY `uk_cc_tenant_slug` (`tenant_id`, `slug`)");
    p3DropIndexIfExists($pdo, 'cookie_categories', 'uk_cat_slug');
    p3DropIndexIfExists($pdo, 'cookie_categories', 'slug');
}

// 4. Convert cookie domain & banner global unique keys into tenant-scoped unique constraints
if (SchemaHelper::hasTable($pdo, 'cookie_domains')) {
    p3AddIndexIfMissing($pdo, 'cookie_domains', 'uk_cd_tenant_domain', "UNIQUE KEY `uk_cd_tenant_domain` (`tenant_id`, `domain_name`)");
    p3DropIndexIfExists($pdo, 'cookie_domains', 'uk_cookie_domains_domain');
    p3DropIndexIfExists($pdo, 'cookie_domains', 'domain_name');
}

if (SchemaHelper::hasTable($pdo, 'cookie_banner_configs')) {
    p3AddIndexIfMissing($pdo, 'cookie_banner_configs', 'uk_cbc_tenant_domain', "UNIQUE KEY `uk_cbc_tenant_domain` (`tenant_id`, `domain`)");
    p3DropIndexIfExists($pdo, 'cookie_banner_configs', 'uk_banner_domain');
    p3DropIndexIfExists($pdo, 'cookie_banner_configs', 'domain');
}

if (SchemaHelper::hasTable($pdo, 'cookies')) {
    p3AddIndexIfMissing($pdo, 'cookies', 'uk_cookies_tenant_name_domain', "UNIQUE KEY `uk_cookies_tenant_name_domain` (`tenant_id`, `name`, `domain`)");
    p3DropIndexIfExists($pdo, 'cookies', 'uk_cookie_name_domain');
}

// 5. Synchronize child-table tenant_id from parent records
$parentSyncUpdates = [
    ['discovery_scans', 'discovery_sources', "UPDATE `discovery_scans` s JOIN `discovery_sources` src ON s.source_id = src.id SET s.tenant_id = src.tenant_id WHERE s.tenant_id != src.tenant_id"],
    ['discovery_sensitive_findings', 'discovery_sources', "UPDATE `discovery_sensitive_findings` f JOIN `discovery_sources` src ON f.source_id = src.id SET f.tenant_id = src.tenant_id WHERE f.tenant_id != src.tenant_id"],
    ['dsr_notes', 'data_requests', "UPDATE `dsr_notes` n JOIN `data_requests` dr ON n.data_request_id = dr.id SET n.tenant_id = dr.tenant_id WHERE n.tenant_id != dr.tenant_id"],
    ['dsr_attachments', 'data_requests', "UPDATE `dsr_attachments` a JOIN `data_requests` dr ON a.data_request_id = dr.id SET a.tenant_id = dr.tenant_id WHERE a.tenant_id != dr.tenant_id"],
    ['request_history', 'data_requests', "UPDATE `request_history` rh JOIN `data_requests` dr ON rh.data_request_id = dr.id SET rh.tenant_id = dr.tenant_id WHERE rh.tenant_id != dr.tenant_id"],
    ['compliance_documents', 'users', "UPDATE `compliance_documents` d JOIN `users` u ON d.uploaded_by = u.id SET d.tenant_id = u.tenant_id WHERE d.tenant_id != u.tenant_id"],
];
foreach ($parentSyncUpdates as [$childTbl, $parentTbl, $syncSql]) {
    if (SchemaHelper::hasTable($pdo, $childTbl) && SchemaHelper::hasTable($pdo, $parentTbl) && SchemaHelper::hasColumn($pdo, $parentTbl, 'tenant_id')) {
        $pdo->exec($syncSql);
    }
}

// 6. Composite tenant-scoped query indexes
$compositeIndexes = [
    ['cookies', 'idx_cookies_tenant_domain_status', "INDEX `idx_cookies_tenant_domain_status` (`tenant_id`, `domain`, `deleted_at`, `status`)"],
    ['cookie_scans', 'idx_cscan_tenant_domain', "INDEX `idx_cscan_tenant_domain` (`tenant_id`, `domain`)"],
    ['cookie_consent_logs', 'idx_ccl_tenant_created', "INDEX `idx_ccl_tenant_created` (`tenant_id`, `created_at`)"],
    ['discovery_sources', 'idx_dsrc_tenant_status', "INDEX `idx_dsrc_tenant_status` (`tenant_id`, `status`, `deleted_at`)"],
    ['discovery_scans', 'idx_dscan_tenant_source', "INDEX `idx_dscan_tenant_source` (`tenant_id`, `source_id`, `deleted_at`)"],
    ['discovery_sensitive_findings', 'idx_dfind_tenant_source', "INDEX `idx_dfind_tenant_source` (`tenant_id`, `source_id`, `deleted_at`)"],
    ['compliance_documents', 'idx_cdoc_tenant_created', "INDEX `idx_cdoc_tenant_created` (`tenant_id`, `created_at`, `deleted_at`)"],
];
foreach ($compositeIndexes as [$tbl, $idxName, $idxSql]) {
    p3AddIndexIfMissing($pdo, $tbl, $idxName, $idxSql);
}

echo "Migration 022 completed successfully.\n";
