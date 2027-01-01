<?php
// database/migrations/022_phase1_hardening_coverage_rollback.php
// Safe non-destructive rollback for Migration 022.

require_once __DIR__ . '/../../backend/config/db.php';
require_once __DIR__ . '/../../backend/core/SchemaHelper.php';

use Backend\Core\SchemaHelper;

/** @var PDO $pdo */

if (!function_exists('p3DropIndexIfExistsRollback')) {
    function p3DropIndexIfExistsRollback(\PDO $pdo, string $table, string $indexName): void
    {
        if (!SchemaHelper::hasTable($pdo, $table)) {
            return;
        }
        $stmt = $pdo->prepare(
            "SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = ? AND index_name = ?"
        );
        $stmt->execute([$table, $indexName]);
        if ((int)$stmt->fetchColumn() > 0) {
            $pdo->exec("ALTER TABLE `{$table}` DROP INDEX `{$indexName}`");
        }
    }
}

if (!function_exists('p3DropColumnIfExistsRollback')) {
    function p3DropColumnIfExistsRollback(\PDO $pdo, string $table, string $column): void
    {
        if (SchemaHelper::hasTable($pdo, $table) && SchemaHelper::hasColumn($pdo, $table, $column)) {
            $pdo->exec("ALTER TABLE `{$table}` DROP COLUMN `{$column}`");
            SchemaHelper::clearCache();
        }
    }
}

echo "Rolling back Migration 022: Phase 1 Hardening & Remaining Module Coverage...\n";

// 1. Drop composite indexes
$compositeIndexes = [
    ['cookies', 'idx_cookies_tenant_domain_status'],
    ['cookie_scans', 'idx_cscan_tenant_domain'],
    ['cookie_consent_logs', 'idx_ccl_tenant_created'],
    ['discovery_sources', 'idx_dsrc_tenant_status'],
    ['discovery_scans', 'idx_dscan_tenant_source'],
    ['discovery_sensitive_findings', 'idx_dfind_tenant_source'],
    ['compliance_documents', 'idx_cdoc_tenant_created'],
];
foreach ($compositeIndexes as [$tbl, $idxName]) {
    p3DropIndexIfExistsRollback($pdo, $tbl, $idxName);
}

// 2. Restore original unique indexes when non-conflicting
if (SchemaHelper::hasTable($pdo, 'cookie_domains')) {
    p3DropIndexIfExistsRollback($pdo, 'cookie_domains', 'uk_cd_tenant_domain');
    $dupCheck = (int)$pdo->query("SELECT COUNT(*) FROM (SELECT domain_name FROM cookie_domains GROUP BY domain_name HAVING COUNT(*) > 1) d")->fetchColumn();
    if ($dupCheck === 0) {
        $stmtIdx = $pdo->query("SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'cookie_domains' AND index_name = 'uk_cookie_domains_domain'");
        if ((int)$stmtIdx->fetchColumn() === 0) {
            $pdo->exec("ALTER TABLE `cookie_domains` ADD UNIQUE KEY `uk_cookie_domains_domain` (`domain_name`)");
        }
    }
}

if (SchemaHelper::hasTable($pdo, 'cookie_banner_configs')) {
    p3DropIndexIfExistsRollback($pdo, 'cookie_banner_configs', 'uk_cbc_tenant_domain');
    $dupCheck = (int)$pdo->query("SELECT COUNT(*) FROM (SELECT domain FROM cookie_banner_configs GROUP BY domain HAVING COUNT(*) > 1) d")->fetchColumn();
    if ($dupCheck === 0) {
        $stmtIdx = $pdo->query("SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'cookie_banner_configs' AND index_name = 'uk_banner_domain'");
        if ((int)$stmtIdx->fetchColumn() === 0) {
            $pdo->exec("ALTER TABLE `cookie_banner_configs` ADD UNIQUE KEY `uk_banner_domain` (`domain`)");
        }
    }
}

if (SchemaHelper::hasTable($pdo, 'cookies')) {
    p3DropIndexIfExistsRollback($pdo, 'cookies', 'uk_cookies_tenant_name_domain');
    $dupCheck = (int)$pdo->query("SELECT COUNT(*) FROM (SELECT name, domain FROM cookies GROUP BY name, domain HAVING COUNT(*) > 1) d")->fetchColumn();
    if ($dupCheck === 0) {
        $stmtIdx = $pdo->query("SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'cookies' AND index_name = 'uk_cookie_name_domain'");
        if ((int)$stmtIdx->fetchColumn() === 0) {
            $pdo->exec("ALTER TABLE `cookies` ADD UNIQUE KEY `uk_cookie_name_domain` (`name`, `domain`)");
        }
    }
}

if (SchemaHelper::hasTable($pdo, 'cookie_categories')) {
    p3DropIndexIfExistsRollback($pdo, 'cookie_categories', 'uk_cc_tenant_name');
    p3DropIndexIfExistsRollback($pdo, 'cookie_categories', 'uk_cc_tenant_slug');
    $dupName = (int)$pdo->query("SELECT COUNT(*) FROM (SELECT name FROM cookie_categories GROUP BY name HAVING COUNT(*) > 1) d")->fetchColumn();
    if ($dupName === 0) {
        $stmtIdx = $pdo->query("SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'cookie_categories' AND index_name = 'uk_cat_name'");
        if ((int)$stmtIdx->fetchColumn() === 0) {
            $pdo->exec("ALTER TABLE `cookie_categories` ADD UNIQUE KEY `uk_cat_name` (`name`)");
        }
    }
    $dupSlug = (int)$pdo->query("SELECT COUNT(*) FROM (SELECT slug FROM cookie_categories GROUP BY slug HAVING COUNT(*) > 1) d")->fetchColumn();
    if ($dupSlug === 0) {
        $stmtIdx = $pdo->query("SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'cookie_categories' AND index_name = 'uk_cat_slug'");
        if ((int)$stmtIdx->fetchColumn() === 0) {
            $pdo->exec("ALTER TABLE `cookie_categories` ADD UNIQUE KEY `uk_cat_slug` (`slug`)");
        }
    }
    p3DropIndexIfExistsRollback($pdo, 'cookie_categories', 'idx_cookie_categories_tenant_id');
    p3DropColumnIfExistsRollback($pdo, 'cookie_categories', 'tenant_id');
}

// 3. Drop tenant_id indexes and columns across Migration 022 tables
$tenantOwnedTables = [
    'cookie_domains',
    'cookie_banner_configs',
    'cookie_scans',
    'cookies',
    'cookie_consent_logs',
    'discovery_sources',
    'discovery_scans',
    'discovery_sensitive_findings',
    'compliance_documents',
    'dsr_notes',
    'dsr_attachments',
    'request_history',
];
foreach ($tenantOwnedTables as $tbl) {
    p3DropIndexIfExistsRollback($pdo, $tbl, "idx_{$tbl}_tenant_id");
    p3DropColumnIfExistsRollback($pdo, $tbl, 'tenant_id');
}

// 4. Drop roles.status column added by Migration 022
if (SchemaHelper::hasTable($pdo, 'roles')) {
    p3DropColumnIfExistsRollback($pdo, 'roles', 'status');
}

echo "Rollback of Migration 022 completed.\n";
