<?php
// database/migrations/020_sl03_phase1_foundation_rollback.php
// Safe rollback procedure for Migration 020 without deleting pre-existing records.

require_once __DIR__ . '/../../backend/config/db.php';
require_once __DIR__ . '/../../backend/core/SchemaHelper.php';

use Backend\Core\SchemaHelper;

/** @var PDO $pdo */

function p1DropTriggerIfExists(\PDO $pdo, string $triggerName): void
{
    $pdo->exec("DROP TRIGGER IF EXISTS `{$triggerName}`");
}

function p1DropColumnIfExists(\PDO $pdo, string $table, string $column): void
{
    if (SchemaHelper::hasTable($pdo, $table) && SchemaHelper::hasColumn($pdo, $table, $column)) {
        $pdo->exec("ALTER TABLE `{$table}` DROP COLUMN `{$column}`");
        SchemaHelper::clearCache();
    }
}

function p1DropIndexIfExists(\PDO $pdo, string $table, string $indexName): void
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

echo "Rolling back Migration 020: SL-03 Phase 1 Foundation...\n";

// 1. Drop append-only triggers
p1DropTriggerIfExists($pdo, 'trg_consent_history_no_update');
p1DropTriggerIfExists($pdo, 'trg_consent_history_no_delete');
p1DropTriggerIfExists($pdo, 'trg_audit_logs_no_update');
p1DropTriggerIfExists($pdo, 'trg_audit_logs_no_delete');

// 2. Remove SL-03 seeded permissions
if (SchemaHelper::hasTable($pdo, 'permissions')) {
    $pdo->exec("
        DELETE FROM `permissions`
        WHERE `permission_name` IN (
            'manage_consent_notices',
            'manage_consent_managers',
            'manage_webhooks',
            'view_dpo_analytics'
        )
    ");
}

// 3. Remove audit_retention_settings Phase 1 columns
p1DropColumnIfExists($pdo, 'audit_retention_settings', 'min_compliance_retention_days');
p1DropColumnIfExists($pdo, 'audit_retention_settings', 'worm_archive_path');

// 4. Remove hash-chain & retention columns/indexes on audit_logs and consent_history
p1DropIndexIfExists($pdo, 'audit_logs', 'idx_al_tenant_created');
p1DropIndexIfExists($pdo, 'audit_logs', 'idx_al_retention_until');
p1DropColumnIfExists($pdo, 'audit_logs', 'prev_hash');
p1DropColumnIfExists($pdo, 'audit_logs', 'entry_hash');
p1DropColumnIfExists($pdo, 'audit_logs', 'retention_until');

p1DropIndexIfExists($pdo, 'consent_history', 'idx_ch_retention_until');
p1DropColumnIfExists($pdo, 'consent_history', 'prev_hash');
p1DropColumnIfExists($pdo, 'consent_history', 'entry_hash');
p1DropColumnIfExists($pdo, 'consent_history', 'retention_until');

// 5. Remove AES-256 PII & attachment columns
p1DropIndexIfExists($pdo, 'data_subjects', 'idx_ds_tenant_hmac');
p1DropColumnIfExists($pdo, 'data_subjects', 'identifier_hmac');
p1DropColumnIfExists($pdo, 'data_subjects', 'name_encrypted');
p1DropColumnIfExists($pdo, 'data_subjects', 'email_encrypted');
p1DropColumnIfExists($pdo, 'data_subjects', 'phone_encrypted');
p1DropColumnIfExists($pdo, 'data_subjects', 'encryption_key_version');

p1DropColumnIfExists($pdo, 'dsr_attachments', 'is_encrypted');
p1DropColumnIfExists($pdo, 'dsr_attachments', 'encryption_key_version');

// 6. Restore single-tenant unique keys (if non-conflicting) and remove tenant_id columns & indexes
if (SchemaHelper::hasTable($pdo, 'consent_purposes')) {
    p1DropIndexIfExists($pdo, 'consent_purposes', 'uk_cp_tenant_purpose');
    $dupCheck = (int)$pdo->query("SELECT COUNT(*) FROM (SELECT purpose_name FROM consent_purposes GROUP BY purpose_name HAVING COUNT(*) > 1) d")->fetchColumn();
    if ($dupCheck === 0) {
        $stmtIdx = $pdo->query("SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'consent_purposes' AND index_name = 'purpose_name'");
        if ((int)$stmtIdx->fetchColumn() === 0) {
            $pdo->exec("ALTER TABLE `consent_purposes` ADD UNIQUE KEY `purpose_name` (`purpose_name`)");
        }
    }
}

if (SchemaHelper::hasTable($pdo, 'data_subjects')) {
    p1DropIndexIfExists($pdo, 'data_subjects', 'uk_ds_tenant_identifier');
    $dupCheck = (int)$pdo->query("SELECT COUNT(*) FROM (SELECT identifier_hash FROM data_subjects GROUP BY identifier_hash HAVING COUNT(*) > 1) d")->fetchColumn();
    if ($dupCheck === 0) {
        $stmtIdx = $pdo->query("SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'data_subjects' AND index_name = 'identifier_hash'");
        if ((int)$stmtIdx->fetchColumn() === 0) {
            $pdo->exec("ALTER TABLE `data_subjects` ADD UNIQUE KEY `identifier_hash` (`identifier_hash`)");
        }
    }
}

$tenantTables = [
    'users',
    'data_subjects',
    'consent_purposes',
    'consents',
    'consent_history',
    'data_requests',
    'audit_logs',
    'api_keys',
    'audit_retention_settings',
];
foreach ($tenantTables as $tbl) {
    p1DropIndexIfExists($pdo, $tbl, "idx_{$tbl}_tenant_id");
    p1DropColumnIfExists($pdo, $tbl, 'tenant_id');
}

// 7. Drop tenants table and remove schema_migrations entry if present
$pdo->exec("DROP TABLE IF EXISTS `tenants`");
if (SchemaHelper::hasTable($pdo, 'schema_migrations')) {
    $stmt = $pdo->prepare("DELETE FROM `schema_migrations` WHERE `migration_name` = ?");
    $stmt->execute(['020_sl03_phase1_foundation.php']);
}

echo "Rollback of Migration 020 completed.\n";
