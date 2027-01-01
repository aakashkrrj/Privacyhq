<?php
// database/migrations/024_sl03_consent_manager_rest_webhooks_sso_rollback.php

require_once __DIR__ . '/../../backend/config/db.php';
require_once __DIR__ . '/../../backend/core/SchemaHelper.php';

use Backend\Core\SchemaHelper;

/** @var PDO $pdo */

echo "Rolling back Migration 024...\n";

$pdo->exec("DROP TABLE IF EXISTS `integration_configs`");
$pdo->exec("DROP TABLE IF EXISTS `user_sso_identities`");
$pdo->exec("DROP TABLE IF EXISTS `sso_providers`");
$pdo->exec("DROP TABLE IF EXISTS `webhook_deliveries`");
$pdo->exec("DROP TABLE IF EXISTS `webhook_subscriptions`");
$pdo->exec("DROP TABLE IF EXISTS `api_idempotency_keys`");
$pdo->exec("DROP TABLE IF EXISTS `api_rate_limits`");
$pdo->exec("DROP TABLE IF EXISTS `consent_manager_artefacts`");
$pdo->exec("DROP TABLE IF EXISTS `consent_managers`");

if (SchemaHelper::hasTable($pdo, 'api_keys')) {
    foreach (['allowed_ips', 'rate_limit_per_min'] as $col) {
        if (SchemaHelper::hasColumn($pdo, 'api_keys', $col)) {
            $pdo->exec("ALTER TABLE `api_keys` DROP COLUMN `{$col}`");
            SchemaHelper::clearCache();
        }
    }
}

echo "Rollback of Migration 024 completed.\n";
