<?php
// database/migrations/023_sl03_granular_consent_multilang_guardian_rollback.php
// Safe non-destructive rollback for Migration 023.

require_once __DIR__ . '/../../backend/config/db.php';
require_once __DIR__ . '/../../backend/core/SchemaHelper.php';

use Backend\Core\SchemaHelper;

/** @var PDO $pdo */

if (!function_exists('s3DropCol')) {
    function s3DropCol(\PDO $pdo, string $table, string $column): void
    {
        if (SchemaHelper::hasTable($pdo, $table) && SchemaHelper::hasColumn($pdo, $table, $column)) {
            $pdo->exec("ALTER TABLE `{$table}` DROP COLUMN `{$column}`");
            SchemaHelper::clearCache();
        }
    }
}

if (!function_exists('s3DropIdx')) {
    function s3DropIdx(\PDO $pdo, string $table, string $idx): void
    {
        if (!SchemaHelper::hasTable($pdo, $table)) {
            return;
        }
        $s = $pdo->prepare("SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = ? AND index_name = ?");
        $s->execute([$table, $idx]);
        if ((int)$s->fetchColumn() > 0) {
            $pdo->exec("ALTER TABLE `{$table}` DROP INDEX `{$idx}`");
        }
    }
}

echo "Rolling back Migration 023...\n";

$pdo->exec("DROP TABLE IF EXISTS `parental_consent_verifications`");
$pdo->exec("DROP TABLE IF EXISTS `consent_translations`");
$pdo->exec("DROP TABLE IF EXISTS `consent_notice_purposes`");
$pdo->exec("DROP TABLE IF EXISTS `consent_notices`");

foreach (['consent_receipt_code', 'verification_status', 'guardian_verification_id', 'is_guardian_consent', 'statutory_retention_until', 'retention_justification', 'lawful_basis_override', 'withdrawn_at', 'withdrawal_channel', 'withdrawal_token_hash', 'notice_snapshot_hash', 'notice_language', 'notice_version', 'notice_id'] as $col) {
    s3DropCol($pdo, 'consents', $col);
}
foreach (['idx_consents_withdrawal_token', 'idx_consents_notice', 'idx_consents_receipt'] as $idx) {
    s3DropIdx($pdo, 'consents', $idx);
}
if (SchemaHelper::hasTable($pdo, 'consents')) {
    $bad = (int)$pdo->query("SELECT COUNT(*) FROM `consents` WHERE `status` IN ('pending_verification', 'rejected')")->fetchColumn();
    if ($bad === 0) {
        $pdo->exec("ALTER TABLE `consents` MODIFY COLUMN `status` enum('opt_in','opt_out','withdrawn','expired') NOT NULL");
    }
}

foreach (['reference_id', 'retention_justification', 'lawful_basis_override', 'channel', 'notice_language', 'notice_version'] as $col) {
    s3DropCol($pdo, 'consent_history', $col);
}

foreach (['preferred_language', 'age_verification_status', 'age_verification_provider', 'age_verified_at', 'declared_age', 'is_minor'] as $col) {
    s3DropCol($pdo, 'data_subjects', $col);
}

s3DropIdx($pdo, 'consent_purposes', 'uk_cp_tenant_code');
foreach (['is_active', 'lawful_basis_default', 'personal_data_categories', 'processing_description', 'purpose_code'] as $col) {
    s3DropCol($pdo, 'consent_purposes', $col);
}

echo "Rollback of Migration 023 completed.\n";
