<?php
// database/migrations/020_sl03_phase1_foundation.php
// Non-destructive Phase 1 SL-03 migration: multi-tenant foundation, AES-256 PII columns,
// SHA-256 hash-chained append-only audit protections, 7-year retention floor, and SL-03 RBAC permissions.

require_once __DIR__ . '/../../backend/config/db.php';
require_once __DIR__ . '/../../backend/core/SchemaHelper.php';
require_once __DIR__ . '/../../backend/core/AuditChainService.php';

use Backend\Core\SchemaHelper;
use Backend\Core\AuditChainService;

/** @var PDO $pdo */

function p1AddColumnIfMissing(\PDO $pdo, string $table, string $column, string $definition): void
{
    if (!SchemaHelper::hasTable($pdo, $table)) {
        return;
    }
    if (!SchemaHelper::hasColumn($pdo, $table, $column)) {
        $pdo->exec("ALTER TABLE `{$table}` ADD COLUMN `{$column}` {$definition}");
        SchemaHelper::clearCache();
    }
}

function p1AddIndexIfMissing(\PDO $pdo, string $table, string $indexName, string $indexSql): void
{
    if (!SchemaHelper::hasTable($pdo, $table)) {
        return;
    }
    $stmt = $pdo->prepare(
        "SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = ? AND index_name = ?"
    );
    $stmt->execute([$table, $indexName]);
    if ((int)$stmt->fetchColumn() === 0) {
        $pdo->exec("ALTER TABLE `{$table}` ADD {$indexSql}");
    }
}

function p1CreateTriggerIfMissing(\PDO $pdo, string $triggerName, string $createSql): void
{
    $stmt = $pdo->prepare(
        "SELECT COUNT(*) FROM information_schema.triggers WHERE trigger_schema = DATABASE() AND trigger_name = ?"
    );
    $stmt->execute([$triggerName]);
    if ((int)$stmt->fetchColumn() === 0) {
        $pdo->exec($createSql);
    }
}

echo "Running Migration 020: SL-03 Phase 1 Foundation...\n";

// 1. Tenants table & default tenant
$pdo->exec("
    CREATE TABLE IF NOT EXISTS `tenants` (
        `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
        `tenant_code` varchar(64) NOT NULL,
        `department_name` varchar(255) NOT NULL,
        `deployment_mode` enum('shared_saas','on_premise') NOT NULL DEFAULT 'shared_saas',
        `status` enum('active','inactive') NOT NULL DEFAULT 'active',
        `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
        `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
        PRIMARY KEY (`id`),
        UNIQUE KEY `uk_tenants_code` (`tenant_code`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
");

$pdo->exec("
    INSERT IGNORE INTO `tenants` (`id`, `tenant_code`, `department_name`, `deployment_mode`, `status`)
    VALUES (1, 'default', 'Default Department / Organization', 'shared_saas', 'active')
");

// 2. Additive tenant_id across core tables (preserving all existing rows on tenant_id = 1)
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
    if (SchemaHelper::hasTable($pdo, $tbl)) {
        p1AddColumnIfMissing($pdo, $tbl, 'tenant_id', "bigint(20) unsigned NOT NULL DEFAULT 1");
        p1AddIndexIfMissing($pdo, $tbl, "idx_{$tbl}_tenant_id", "INDEX `idx_{$tbl}_tenant_id` (`tenant_id`)");
    }
}

// Convert global unique constraints on consent_purposes and data_subjects to tenant-scoped unique keys
if (SchemaHelper::hasTable($pdo, 'consent_purposes')) {
    p1AddIndexIfMissing($pdo, 'consent_purposes', 'uk_cp_tenant_purpose', "UNIQUE KEY `uk_cp_tenant_purpose` (`tenant_id`, `purpose_name`)");
    $stmtIdx = $pdo->prepare("SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'consent_purposes' AND index_name = 'purpose_name'");
    $stmtIdx->execute();
    if ((int)$stmtIdx->fetchColumn() > 0) {
        $pdo->exec("ALTER TABLE `consent_purposes` DROP INDEX `purpose_name`");
    }
}

if (SchemaHelper::hasTable($pdo, 'data_subjects')) {
    p1AddIndexIfMissing($pdo, 'data_subjects', 'uk_ds_tenant_identifier', "UNIQUE KEY `uk_ds_tenant_identifier` (`tenant_id`, `identifier_hash`)");
    $stmtIdx = $pdo->prepare("SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'data_subjects' AND index_name = 'identifier_hash'");
    $stmtIdx->execute();
    if ((int)$stmtIdx->fetchColumn() > 0) {
        $pdo->exec("ALTER TABLE `data_subjects` DROP INDEX `identifier_hash`");
    }
}

// 3. Additive AES-256-GCM PII & blind-index columns on data_subjects and dsr_attachments
p1AddColumnIfMissing($pdo, 'data_subjects', 'identifier_hmac', "varchar(64) DEFAULT NULL");
p1AddColumnIfMissing($pdo, 'data_subjects', 'name_encrypted', "text DEFAULT NULL");
p1AddColumnIfMissing($pdo, 'data_subjects', 'email_encrypted', "text DEFAULT NULL");
p1AddColumnIfMissing($pdo, 'data_subjects', 'phone_encrypted', "text DEFAULT NULL");
p1AddColumnIfMissing($pdo, 'data_subjects', 'encryption_key_version', "int(10) unsigned DEFAULT NULL");
p1AddIndexIfMissing($pdo, 'data_subjects', 'idx_ds_tenant_hmac', "INDEX `idx_ds_tenant_hmac` (`tenant_id`, `identifier_hmac`)");

p1AddColumnIfMissing($pdo, 'dsr_attachments', 'is_encrypted', "tinyint(1) NOT NULL DEFAULT 0");
p1AddColumnIfMissing($pdo, 'dsr_attachments', 'encryption_key_version', "int(10) unsigned DEFAULT NULL");

// 4. Hash-chain & 7-year retention columns on audit_logs and consent_history
p1AddColumnIfMissing($pdo, 'audit_logs', 'prev_hash', "char(64) DEFAULT NULL");
p1AddColumnIfMissing($pdo, 'audit_logs', 'entry_hash', "char(64) DEFAULT NULL");
p1AddColumnIfMissing($pdo, 'audit_logs', 'retention_until', "date DEFAULT NULL");
p1AddIndexIfMissing($pdo, 'audit_logs', 'idx_al_tenant_created', "INDEX `idx_al_tenant_created` (`tenant_id`, `created_at`)");
p1AddIndexIfMissing($pdo, 'audit_logs', 'idx_al_retention_until', "INDEX `idx_al_retention_until` (`retention_until`)");

p1AddColumnIfMissing($pdo, 'consent_history', 'prev_hash', "char(64) DEFAULT NULL");
p1AddColumnIfMissing($pdo, 'consent_history', 'entry_hash', "char(64) DEFAULT NULL");
p1AddColumnIfMissing($pdo, 'consent_history', 'retention_until', "date DEFAULT NULL");
p1AddIndexIfMissing($pdo, 'consent_history', 'idx_ch_retention_until', "INDEX `idx_ch_retention_until` (`retention_until`)");

// 5. Initialize retention_until and SHA-256 hash chain for existing unchained rows (prior to triggers)
if (SchemaHelper::hasTable($pdo, 'audit_logs')) {
    $pdo->exec("
        UPDATE `audit_logs`
        SET `retention_until` = DATE_ADD(DATE(`created_at`), INTERVAL 2557 DAY)
        WHERE `retention_until` IS NULL
    ");

    $unchainedAudit = $pdo->query("SELECT * FROM `audit_logs` WHERE `entry_hash` IS NULL ORDER BY `id` ASC")->fetchAll(\PDO::FETCH_ASSOC);
    if (!empty($unchainedAudit)) {
        $prevHash = AuditChainService::getLastEntryHash($pdo, 'audit_logs');
        $updAudit = $pdo->prepare("UPDATE `audit_logs` SET `prev_hash` = ?, `entry_hash` = ? WHERE `id` = ?");
        foreach ($unchainedAudit as $row) {
            $entryHash = AuditChainService::computeAuditEntryHash(
                $prevHash,
                (int)($row['tenant_id'] ?? 1),
                isset($row['user_id']) ? (int)$row['user_id'] : null,
                (string)$row['module'],
                (string)$row['action'],
                isset($row['record_id']) ? (int)$row['record_id'] : null,
                $row['old_value'] ?? null,
                $row['new_value'] ?? null,
                (string)$row['created_at']
            );
            $updAudit->execute([$prevHash, $entryHash, (int)$row['id']]);
            $prevHash = $entryHash;
        }
    }
}

if (SchemaHelper::hasTable($pdo, 'consent_history')) {
    $pdo->exec("
        UPDATE `consent_history`
        SET `retention_until` = DATE_ADD(DATE(`changed_at`), INTERVAL 2557 DAY)
        WHERE `retention_until` IS NULL
    ");

    $unchainedHist = $pdo->query("SELECT * FROM `consent_history` WHERE `entry_hash` IS NULL ORDER BY `id` ASC")->fetchAll(\PDO::FETCH_ASSOC);
    if (!empty($unchainedHist)) {
        $prevHistHash = AuditChainService::getLastEntryHash($pdo, 'consent_history');
        $updHist = $pdo->prepare("UPDATE `consent_history` SET `prev_hash` = ?, `entry_hash` = ? WHERE `id` = ?");
        foreach ($unchainedHist as $row) {
            $entryHash = AuditChainService::computeConsentHistoryHash(
                $prevHistHash,
                (int)($row['tenant_id'] ?? 1),
                (int)$row['consent_id'],
                $row['previous_status'] ?? null,
                (string)$row['new_status'],
                isset($row['changed_by']) ? (int)$row['changed_by'] : null,
                $row['reason'] ?? null,
                (string)$row['changed_at']
            );
            $updHist->execute([$prevHistHash, $entryHash, (int)$row['id']]);
            $prevHistHash = $entryHash;
        }
    }
}

// 6. Append-only database triggers on consent_history & audit_logs
if (SchemaHelper::hasTable($pdo, 'consent_history')) {
    p1CreateTriggerIfMissing($pdo, 'trg_consent_history_no_update', "
        CREATE TRIGGER `trg_consent_history_no_update`
        BEFORE UPDATE ON `consent_history`
        FOR EACH ROW
        BEGIN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'consent_history is append-only; updates are prohibited';
        END
    ");
    p1CreateTriggerIfMissing($pdo, 'trg_consent_history_no_delete', "
        CREATE TRIGGER `trg_consent_history_no_delete`
        BEFORE DELETE ON `consent_history`
        FOR EACH ROW
        BEGIN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'consent_history is append-only; deletions are prohibited';
        END
    ");
}

if (SchemaHelper::hasTable($pdo, 'audit_logs')) {
    p1CreateTriggerIfMissing($pdo, 'trg_audit_logs_no_update', "
        CREATE TRIGGER `trg_audit_logs_no_update`
        BEFORE UPDATE ON `audit_logs`
        FOR EACH ROW
        BEGIN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'audit_logs is append-only; updates are prohibited';
        END
    ");
    p1CreateTriggerIfMissing($pdo, 'trg_audit_logs_no_delete', "
        CREATE TRIGGER `trg_audit_logs_no_delete`
        BEFORE DELETE ON `audit_logs`
        FOR EACH ROW
        BEGIN
            IF OLD.retention_until IS NULL OR OLD.retention_until > CURDATE() OR OLD.created_at >= NOW() - INTERVAL 2557 DAY THEN
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'audit_logs entries are protected under minimum 7-year retention';
            END IF;
        END
    ");
}

// 7. Enforce 7-year minimum retention floor in audit_retention_settings
if (SchemaHelper::hasTable($pdo, 'audit_retention_settings')) {
    p1AddColumnIfMissing($pdo, 'audit_retention_settings', 'min_compliance_retention_days', "int(11) NOT NULL DEFAULT 2557");
    p1AddColumnIfMissing($pdo, 'audit_retention_settings', 'worm_archive_path', "varchar(255) DEFAULT NULL");
    $pdo->exec("
        UPDATE `audit_retention_settings`
        SET `retention_days` = GREATEST(`retention_days`, 2557),
            `min_compliance_retention_days` = 2557,
            `auto_purge_enabled` = 0,
            `archive_before_purge` = 1
    ");
}

// 8. Seed SL-03 RBAC permissions & map to Super Admin / DPO
if (SchemaHelper::hasTable($pdo, 'permissions') && SchemaHelper::hasTable($pdo, 'role_permissions')) {
    $newPerms = [
        ['manage_consent_notices', 'Consent Management', 'Create, translate, and publish granular DPDP consent notices'],
        ['manage_consent_managers', 'Consent Management', 'Onboard and manage DPBI-registered Consent Managers'],
        ['manage_webhooks', 'Settings', 'Configure and rotate outbound webhook subscriptions'],
        ['view_dpo_analytics', 'Dashboard', 'View real-time DPO consent, withdrawal, DSAR, and SLA analytics'],
    ];
    $stmtPerm = $pdo->prepare("INSERT IGNORE INTO `permissions` (`permission_name`, `module`, `description`) VALUES (?, ?, ?)");
    foreach ($newPerms as $p) {
        $stmtPerm->execute($p);
    }

    $stmtRolePerm = $pdo->prepare("
        INSERT IGNORE INTO `role_permissions` (`role_id`, `permission_id`)
        SELECT r.id, p.id
        FROM `roles` r
        JOIN `permissions` p ON p.permission_name = ?
        WHERE r.id IN (1, 2)
    ");
    foreach ($newPerms as $p) {
        $stmtRolePerm->execute([$p[0]]);
    }
}

echo "Migration 020 completed successfully.\n";
