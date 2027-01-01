<?php
// database/migrations/021_multi_tenant_module_coverage_rollback.php
// Safe non-destructive rollback for Migration 021.

require_once __DIR__ . '/../../backend/config/db.php';
require_once __DIR__ . '/../../backend/core/SchemaHelper.php';

use Backend\Core\SchemaHelper;

/** @var PDO $pdo */

if (!function_exists('p2DropIndexIfExistsRollback')) {
    function p2DropIndexIfExistsRollback(\PDO $pdo, string $table, string $indexName): void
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

if (!function_exists('p2DropColumnIfExistsRollback')) {
    function p2DropColumnIfExistsRollback(\PDO $pdo, string $table, string $column): void
    {
        if (SchemaHelper::hasTable($pdo, $table) && SchemaHelper::hasColumn($pdo, $table, $column)) {
            $pdo->exec("ALTER TABLE `{$table}` DROP COLUMN `{$column}`");
            SchemaHelper::clearCache();
        }
    }
}

echo "Rolling back Migration 021: Multi-Tenant Coverage for Governance Modules...\n";

// 1. Drop composite tenant indexes
$compositeIndexes = [
    ['privacy_assessments', 'idx_pa_tenant_status'],
    ['privacy_assessments', 'idx_pa_tenant_assignee'],
    ['assessment_risks', 'idx_arisk_tenant_status'],
    ['assessment_risks', 'idx_arisk_tenant_code'],
    ['vendors', 'idx_vendors_tenant_name'],
    ['vendors', 'idx_vendors_tenant_status'],
    ['incidents', 'idx_incidents_tenant_status'],
    ['privacy_policies', 'idx_pp_tenant_status'],
    ['privacy_policies', 'idx_pp_tenant_code'],
    ['processing_activities', 'idx_pact_tenant_status'],
    ['processing_activities', 'idx_pact_tenant_code'],
    ['tasks', 'idx_tasks_tenant_assignee'],
    ['activity_timeline', 'idx_at_tenant_created'],
    ['notifications', 'idx_notifications_tenant_user'],
    ['report_executions', 'idx_re_tenant_created'],
    ['report_executions', 'idx_re_tenant_code'],
    ['report_schedules', 'idx_rs_tenant_status'],
];
foreach ($compositeIndexes as [$tbl, $idxName]) {
    p2DropIndexIfExistsRollback($pdo, $tbl, $idxName);
}

// 2. Restore original global unique indexes where non-conflicting
if (SchemaHelper::hasTable($pdo, 'assessment_templates')) {
    p2DropIndexIfExistsRollback($pdo, 'assessment_templates', 'uk_at_tenant_template_version');
    $dupCheck = (int)$pdo->query("SELECT COUNT(*) FROM (SELECT template_name, version_number FROM assessment_templates GROUP BY template_name, version_number HAVING COUNT(*) > 1) d")->fetchColumn();
    if ($dupCheck === 0) {
        $stmtIdx = $pdo->query("SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'assessment_templates' AND index_name = 'uk_template_version'");
        if ((int)$stmtIdx->fetchColumn() === 0) {
            $pdo->exec("ALTER TABLE `assessment_templates` ADD UNIQUE KEY `uk_template_version` (`template_name`, `version_number`)");
        }
    }
}

if (SchemaHelper::hasTable($pdo, 'privacy_policies')) {
    p2DropIndexIfExistsRollback($pdo, 'privacy_policies', 'uk_pp_tenant_policy_version');
    $dupCheck = (int)$pdo->query("SELECT COUNT(*) FROM (SELECT policy_name, version FROM privacy_policies GROUP BY policy_name, version HAVING COUNT(*) > 1) d")->fetchColumn();
    if ($dupCheck === 0) {
        $stmtIdx = $pdo->query("SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'privacy_policies' AND index_name = 'uk_policy_version'");
        if ((int)$stmtIdx->fetchColumn() === 0) {
            $pdo->exec("ALTER TABLE `privacy_policies` ADD UNIQUE KEY `uk_policy_version` (`policy_name`, `version`)");
        }
    }
}

if (SchemaHelper::hasTable($pdo, 'roles')) {
    p2DropIndexIfExistsRollback($pdo, 'roles', 'uk_roles_tenant_name');
    $dupCheck = (int)$pdo->query("SELECT COUNT(*) FROM (SELECT role_name FROM roles GROUP BY role_name HAVING COUNT(*) > 1) d")->fetchColumn();
    if ($dupCheck === 0) {
        $stmtIdx = $pdo->query("SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'roles' AND index_name = 'role_name'");
        if ((int)$stmtIdx->fetchColumn() === 0) {
            $pdo->exec("ALTER TABLE `roles` ADD UNIQUE KEY `role_name` (`role_name`)");
        }
    }
    p2DropIndexIfExistsRollback($pdo, 'roles', 'idx_roles_tenant_id');
    p2DropColumnIfExistsRollback($pdo, 'roles', 'tenant_id');
}

// 3. Restore assessment_risks.assessment_id NOT NULL only when no NULL values exist
if (SchemaHelper::hasTable($pdo, 'assessment_risks') && SchemaHelper::hasColumn($pdo, 'assessment_risks', 'assessment_id')) {
    $nullCount = (int)$pdo->query("SELECT COUNT(*) FROM `assessment_risks` WHERE `assessment_id` IS NULL")->fetchColumn();
    if ($nullCount === 0) {
        $pdo->exec("ALTER TABLE `assessment_risks` MODIFY COLUMN `assessment_id` bigint(20) unsigned NOT NULL");
    }
}

// 4. Drop tenant_id indexes and columns across Migration 021 tables
$tenantOwnedTables = [
    'privacy_assessments',
    'assessment_templates',
    'assessment_sections',
    'assessment_questions',
    'assessment_responses',
    'assessment_notes',
    'assessment_documents',
    'assessment_status_history',
    'assessment_risks',
    'risk_register',
    'risk_mitigations',
    'risk_history',
    'vendors',
    'vendor_assessments',
    'vendor_risk_history',
    'incidents',
    'incident_timeline',
    'privacy_policies',
    'policy_versions',
    'policy_approvals',
    'processing_activities',
    'ropa_history',
    'data_flows',
    'tasks',
    'activity_timeline',
    'notifications',
    'report_executions',
    'report_schedules',
    'report_exports',
];
foreach ($tenantOwnedTables as $tbl) {
    p2DropIndexIfExistsRollback($pdo, $tbl, "idx_{$tbl}_tenant_id");
    p2DropColumnIfExistsRollback($pdo, $tbl, 'tenant_id');
}

echo "Rollback of Migration 021 completed.\n";
