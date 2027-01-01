<?php
// database/migrations/025_sl03_citizen_dsar_nomination_rollback.php

require_once __DIR__ . '/../../backend/config/db.php';
require_once __DIR__ . '/../../backend/core/SchemaHelper.php';

use Backend\Core\SchemaHelper;

/** @var PDO $pdo */

echo "Rolling back Migration 025...\n";

$pdo->exec("DROP TABLE IF EXISTS `citizen_verification_otps`");
$pdo->exec("DROP TABLE IF EXISTS `dsr_nominations`");

if (SchemaHelper::hasTable($pdo, 'data_requests')) {
    foreach (['correction_fields_json', 'retention_exception_reason', 'fulfilment_summary', 'closure_reason', 'sla_target_days', 'channel', 'preferred_language'] as $col) {
        if (SchemaHelper::hasColumn($pdo, 'data_requests', $col)) {
            $pdo->exec("ALTER TABLE `data_requests` DROP COLUMN `{$col}`");
            SchemaHelper::clearCache();
        }
    }
    $bad = (int)$pdo->query("SELECT COUNT(*) FROM `data_requests` WHERE `request_type` IN ('nomination', 'grievance')")->fetchColumn();
    if ($bad === 0) {
        $pdo->exec("ALTER TABLE `data_requests` MODIFY COLUMN `request_type` enum('access','erasure','rectification','portability','objection') NOT NULL");
    }
}

echo "Rollback of Migration 025 completed.\n";
