<?php
// database/migrations/026_sl03_security_hardening_rollback.php

require_once __DIR__ . '/../../backend/config/db.php';
require_once __DIR__ . '/../../backend/core/SchemaHelper.php';

use Backend\Core\SchemaHelper;

/** @var PDO $pdo */

echo "Rolling back Migration 026...\n";

$pdo->exec("DROP TABLE IF EXISTS `api_request_logs`");
$pdo->exec("DROP TABLE IF EXISTS `public_rate_limits`");

if (SchemaHelper::hasTable($pdo, 'sso_providers') && SchemaHelper::hasColumn($pdo, 'sso_providers', 'jwks_uri')) {
    $pdo->exec("ALTER TABLE `sso_providers` DROP COLUMN `jwks_uri`");
}
if (SchemaHelper::hasTable($pdo, 'consent_managers') && SchemaHelper::hasColumn($pdo, 'consent_managers', 'authorized_api_key_ids')) {
    $pdo->exec("ALTER TABLE `consent_managers` DROP COLUMN `authorized_api_key_ids`");
}
if (SchemaHelper::hasTable($pdo, 'consent_history') && SchemaHelper::hasColumn($pdo, 'consent_history', 'chain_version')) {
    $pdo->exec("ALTER TABLE `consent_history` DROP COLUMN `chain_version`");
}
SchemaHelper::clearCache();

echo "Rollback of Migration 026 completed.\n";
