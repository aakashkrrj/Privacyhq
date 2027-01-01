<?php
// database/migrations/021_multi_tenant_module_coverage.php
// Follow-up additive multi-tenant migration adding tenant_id, composite tenant indexes,
// and tenant-scoped unique constraints across Governance modules (Assessments, Risk Register,
// Vendors, Incidents, Policies, Processing Activities/Data Mapping, Tasks, Activity Timeline,
// Reports & Schedules, Notifications, and Hybrid Custom Roles).
// Preserves all existing rows on Default Tenant (tenant_id = 1) and keeps global reference
// tables (permissions, assessment_statuses, assessment_types, risk_categories, risk_matrix,
// mitigation_library) shared across tenants.

require_once __DIR__ . '/../../backend/config/db.php';
require_once __DIR__ . '/../../backend/core/SchemaHelper.php';

use Backend\Core\SchemaHelper;

/** @var PDO $pdo */

if (!function_exists('p2AddColumnIfMissing')) {
    function p2AddColumnIfMissing(\PDO $pdo, string $table, string $column, string $definition): void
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

if (!function_exists('p2IndexExists')) {
    function p2IndexExists(\PDO $pdo, string $table, string $indexName): bool
    {
        $stmt = $pdo->prepare(
            "SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = ? AND index_name = ?"
        );
        $stmt->execute([$table, $indexName]);
        return (int)$stmt->fetchColumn() > 0;
    }
}

if (!function_exists('p2AddIndexIfMissing')) {
    function p2AddIndexIfMissing(\PDO $pdo, string $table, string $indexName, string $indexSql): void
    {
        if (!SchemaHelper::hasTable($pdo, $table)) {
            return;
        }
        if (!p2IndexExists($pdo, $table, $indexName)) {
            $pdo->exec("ALTER TABLE `{$table}` ADD {$indexSql}");
        }
    }
}

if (!function_exists('p2DropIndexIfExists')) {
    function p2DropIndexIfExists(\PDO $pdo, string $table, string $indexName): void
    {
        if (!SchemaHelper::hasTable($pdo, $table)) {
            return;
        }
        if (p2IndexExists($pdo, $table, $indexName)) {
            $pdo->exec("ALTER TABLE `{$table}` DROP INDEX `{$indexName}`");
        }
    }
}

echo "Running Migration 021: Multi-Tenant Coverage for Governance Modules...\n";

// 1. Verify Migration 020 foundation (tenants table + default tenant id = 1)
if (!SchemaHelper::hasTable($pdo, 'tenants')) {
    throw new \RuntimeException('Migration 020 must be applied before Migration 021 (tenants table missing).');
}
$pdo->exec("
    INSERT IGNORE INTO `tenants` (`id`, `tenant_code`, `department_name`, `deployment_mode`, `status`)
    VALUES (1, 'default', 'Default Department / Organization', 'shared_saas', 'active')
");

// 2. Add NOT NULL DEFAULT 1 tenant_id + tenant index across tenant-owned business tables
$tenantOwnedTables = [
    // Assessments
    'privacy_assessments',
    'assessment_templates',
    'assessment_sections',
    'assessment_questions',
    'assessment_responses',
    'assessment_notes',
    'assessment_documents',
    'assessment_status_history',
    // Risk Register
    'assessment_risks',
    'risk_register',
    'risk_mitigations',
    'risk_history',
    // Vendor Management
    'vendors',
    'vendor_assessments',
    'vendor_risk_history',
    // Incident Management
    'incidents',
    'incident_timeline',
    // Privacy Policies
    'privacy_policies',
    'policy_versions',
    'policy_approvals',
    // Processing Activities & Data Flows
    'processing_activities',
    'ropa_history',
    'data_flows',
    // Tasks, Activity Timeline & Notifications
    'tasks',
    'activity_timeline',
    'notifications',
    // Reports & Schedules
    'report_executions',
    'report_schedules',
    'report_exports',
];

foreach ($tenantOwnedTables as $tbl) {
    if (SchemaHelper::hasTable($pdo, $tbl)) {
        p2AddColumnIfMissing($pdo, $tbl, 'tenant_id', "bigint(20) unsigned NOT NULL DEFAULT 1");
        p2AddIndexIfMissing($pdo, $tbl, "idx_{$tbl}_tenant_id", "INDEX `idx_{$tbl}_tenant_id` (`tenant_id`)");
    }
}

// 3. Hybrid tenant_id on `roles` (NULL = system baseline roles 1..5; >5 or newly created custom roles belong to a tenant)
if (SchemaHelper::hasTable($pdo, 'roles')) {
    p2AddColumnIfMissing($pdo, 'roles', 'tenant_id', "bigint(20) unsigned DEFAULT NULL");
    $pdo->exec("UPDATE `roles` SET `tenant_id` = 1 WHERE `id` > 5 AND `tenant_id` IS NULL");
    p2AddIndexIfMissing($pdo, 'roles', 'idx_roles_tenant_id', "INDEX `idx_roles_tenant_id` (`tenant_id`)");
    p2AddIndexIfMissing($pdo, 'roles', 'uk_roles_tenant_name', "UNIQUE KEY `uk_roles_tenant_name` (`tenant_id`, `role_name`)");
    p2DropIndexIfExists($pdo, 'roles', 'role_name');
}

// 4. Convert global business unique constraints into tenant-scoped unique keys
if (SchemaHelper::hasTable($pdo, 'assessment_templates')) {
    p2AddIndexIfMissing($pdo, 'assessment_templates', 'uk_at_tenant_template_version', "UNIQUE KEY `uk_at_tenant_template_version` (`tenant_id`, `template_name`, `version_number`)");
    p2DropIndexIfExists($pdo, 'assessment_templates', 'uk_template_version');
}

if (SchemaHelper::hasTable($pdo, 'privacy_policies')) {
    p2AddIndexIfMissing($pdo, 'privacy_policies', 'uk_pp_tenant_policy_version', "UNIQUE KEY `uk_pp_tenant_policy_version` (`tenant_id`, `policy_name`, `version`)");
    p2DropIndexIfExists($pdo, 'privacy_policies', 'uk_policy_version');
}

// 5. Make assessment_risks.assessment_id nullable so standalone Risk Register entries do not need to reference Tenant 1's assessment_id = 1
if (SchemaHelper::hasTable($pdo, 'assessment_risks') && SchemaHelper::hasColumn($pdo, 'assessment_risks', 'assessment_id')) {
    $stmtCol = $pdo->prepare("
        SELECT IS_NULLABLE FROM information_schema.columns
        WHERE table_schema = DATABASE() AND table_name = 'assessment_risks' AND column_name = 'assessment_id'
        LIMIT 1
    ");
    $stmtCol->execute();
    if (strtoupper((string)$stmtCol->fetchColumn()) === 'NO') {
        $pdo->exec("ALTER TABLE `assessment_risks` MODIFY COLUMN `assessment_id` bigint(20) unsigned NULL DEFAULT NULL");
    }
}

// 6. Synchronize child-table tenant_id from parent records where linked
$parentSyncUpdates = [
    "UPDATE `assessment_sections` s JOIN `assessment_templates` t ON s.template_id = t.id SET s.tenant_id = t.tenant_id WHERE s.tenant_id != t.tenant_id",
    "UPDATE `assessment_questions` q JOIN `assessment_sections` s ON q.section_id = s.id SET q.tenant_id = s.tenant_id WHERE q.tenant_id != s.tenant_id",
    "UPDATE `assessment_responses` r JOIN `privacy_assessments` p ON r.assessment_id = p.id SET r.tenant_id = p.tenant_id WHERE r.tenant_id != p.tenant_id",
    "UPDATE `assessment_notes` n JOIN `privacy_assessments` p ON n.assessment_id = p.id SET n.tenant_id = p.tenant_id WHERE n.tenant_id != p.tenant_id",
    "UPDATE `assessment_documents` d JOIN `privacy_assessments` p ON d.assessment_id = p.id SET d.tenant_id = p.tenant_id WHERE d.tenant_id != p.tenant_id",
    "UPDATE `assessment_status_history` h JOIN `privacy_assessments` p ON h.assessment_id = p.id SET h.tenant_id = p.tenant_id WHERE h.tenant_id != p.tenant_id",
    "UPDATE `assessment_risks` r JOIN `privacy_assessments` p ON r.assessment_id = p.id SET r.tenant_id = p.tenant_id WHERE r.assessment_id IS NOT NULL AND r.tenant_id != p.tenant_id",
    "UPDATE `risk_mitigations` m JOIN `assessment_risks` r ON m.risk_id = r.id SET m.tenant_id = r.tenant_id WHERE m.tenant_id != r.tenant_id",
    "UPDATE `risk_history` h JOIN `assessment_risks` r ON h.risk_id = r.id SET h.tenant_id = r.tenant_id WHERE h.tenant_id != r.tenant_id",
    "UPDATE `vendor_assessments` va JOIN `vendors` v ON va.vendor_id = v.id SET va.tenant_id = v.tenant_id WHERE va.tenant_id != v.tenant_id",
    "UPDATE `vendor_risk_history` vh JOIN `vendors` v ON vh.vendor_id = v.id SET vh.tenant_id = v.tenant_id WHERE vh.tenant_id != v.tenant_id",
    "UPDATE `incident_timeline` it JOIN `incidents` i ON it.incident_id = i.id SET it.tenant_id = i.tenant_id WHERE it.tenant_id != i.tenant_id",
    "UPDATE `policy_versions` pv JOIN `privacy_policies` pp ON pv.policy_id = pp.id SET pv.tenant_id = pp.tenant_id WHERE pv.tenant_id != pp.tenant_id",
    "UPDATE `policy_approvals` pa JOIN `privacy_policies` pp ON pa.policy_id = pp.id SET pa.tenant_id = pp.tenant_id WHERE pa.tenant_id != pp.tenant_id",
    "UPDATE `ropa_history` rh JOIN `processing_activities` pa ON rh.ropa_id = pa.id SET rh.tenant_id = pa.tenant_id WHERE rh.tenant_id != pa.tenant_id",
    "UPDATE `data_flows` df JOIN `processing_activities` pa ON df.processing_activity_id = pa.id SET df.tenant_id = pa.tenant_id WHERE df.processing_activity_id IS NOT NULL AND df.tenant_id != pa.tenant_id",
    "UPDATE `notifications` n JOIN `users` u ON n.user_id = u.id SET n.tenant_id = u.tenant_id WHERE n.tenant_id != u.tenant_id",
];
foreach ($parentSyncUpdates as $syncSql) {
    $pdo->exec($syncSql);
}

// 7. Add composite tenant-scoped query indexes
$compositeIndexes = [
    ['privacy_assessments', 'idx_pa_tenant_status', "INDEX `idx_pa_tenant_status` (`tenant_id`, `status_id`, `deleted_at`)"],
    ['privacy_assessments', 'idx_pa_tenant_assignee', "INDEX `idx_pa_tenant_assignee` (`tenant_id`, `assigned_to`, `deleted_at`)"],
    ['assessment_risks', 'idx_arisk_tenant_status', "INDEX `idx_arisk_tenant_status` (`tenant_id`, `status`, `deleted_at`)"],
    ['assessment_risks', 'idx_arisk_tenant_code', "INDEX `idx_arisk_tenant_code` (`tenant_id`, `risk_code`)"],
    ['vendors', 'idx_vendors_tenant_name', "INDEX `idx_vendors_tenant_name` (`tenant_id`, `name`, `deleted_at`)"],
    ['vendors', 'idx_vendors_tenant_status', "INDEX `idx_vendors_tenant_status` (`tenant_id`, `status`, `deleted_at`)"],
    ['incidents', 'idx_incidents_tenant_status', "INDEX `idx_incidents_tenant_status` (`tenant_id`, `status`, `deleted_at`)"],
    ['privacy_policies', 'idx_pp_tenant_status', "INDEX `idx_pp_tenant_status` (`tenant_id`, `status`, `deleted_at`)"],
    ['privacy_policies', 'idx_pp_tenant_code', "INDEX `idx_pp_tenant_code` (`tenant_id`, `policy_code`)"],
    ['processing_activities', 'idx_pact_tenant_status', "INDEX `idx_pact_tenant_status` (`tenant_id`, `status`, `deleted_at`)"],
    ['processing_activities', 'idx_pact_tenant_code', "INDEX `idx_pact_tenant_code` (`tenant_id`, `ropa_code`)"],
    ['tasks', 'idx_tasks_tenant_assignee', "INDEX `idx_tasks_tenant_assignee` (`tenant_id`, `assigned_to`, `status`)"],
    ['activity_timeline', 'idx_at_tenant_created', "INDEX `idx_at_tenant_created` (`tenant_id`, `created_at`)"],
    ['notifications', 'idx_notifications_tenant_user', "INDEX `idx_notifications_tenant_user` (`tenant_id`, `user_id`, `is_read`)"],
    ['report_executions', 'idx_re_tenant_created', "INDEX `idx_re_tenant_created` (`tenant_id`, `created_at`, `deleted_at`)"],
    ['report_executions', 'idx_re_tenant_code', "INDEX `idx_re_tenant_code` (`tenant_id`, `report_code`)"],
    ['report_schedules', 'idx_rs_tenant_status', "INDEX `idx_rs_tenant_status` (`tenant_id`, `status`, `next_run_at`, `deleted_at`)"],
];

foreach ($compositeIndexes as [$tbl, $idxName, $idxSql]) {
    p2AddIndexIfMissing($pdo, $tbl, $idxName, $idxSql);
}

echo "Migration 021 completed successfully.\n";
