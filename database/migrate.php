<?php
// database/migrate.php
// Safe, idempotent CLI migration runner with explicit legacy baseline protection.

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI access only.\n");
}

require_once __DIR__ . '/../backend/config/db.php';
require_once __DIR__ . '/../backend/core/SchemaHelper.php';

use Backend\Core\SchemaHelper;

/** @var PDO $pdo */

$args = array_slice($argv, 1);
$statusOnly = in_array('--status', $args, true);
$baselineLegacy = in_array('--baseline-legacy', $args, true);
$allowFresh = in_array('--allow-fresh-install', $args, true);
$targetOnly = null;
foreach ($args as $arg) {
    if (str_starts_with($arg, '--only=')) {
        $targetOnly = substr($arg, 7);
    }
}

$pdo->exec("
    CREATE TABLE IF NOT EXISTS `schema_migrations` (
        `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
        `migration_name` varchar(255) NOT NULL,
        `applied_at` timestamp NOT NULL DEFAULT current_timestamp(),
        PRIMARY KEY (`id`),
        UNIQUE KEY `uk_schema_migrations_name` (`migration_name`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
");

$files = glob(__DIR__ . '/migrations/*.php');
sort($files);

$existingCoreTables = 0;
foreach (['users', 'roles', 'consents', 'consent_purposes', 'data_requests'] as $coreTbl) {
    if (SchemaHelper::hasTable($pdo, $coreTbl)) {
        $existingCoreTables++;
    }
}

$applied = $pdo->query("SELECT `migration_name` FROM `schema_migrations`")->fetchAll(\PDO::FETCH_COLUMN);
$appliedSet = array_flip($applied);

// Handle explicit legacy baselining of 001..019 on pre-existing PrivacyHQ databases
if ($baselineLegacy) {
    if ($existingCoreTables < 5) {
        fwrite(STDERR, "[ABORT] Cannot baseline 001-019: expected core tables missing ({$existingCoreTables}/5 found).\n");
        exit(2);
    }
    $ins = $pdo->prepare("INSERT IGNORE INTO `schema_migrations` (`migration_name`) VALUES (?)");
    $count = 0;
    foreach ($files as $f) {
        $name = basename($f);
        if (str_ends_with($name, '_rollback.php')) {
            continue;
        }
        if (preg_match('/^0(0[1-9]|1[0-9])_/', $name)) {
            $ins->execute([$name]);
            $count++;
        }
    }
    echo "[BASELINE] Recorded {$count} legacy migration(s) (001-019) cleanly in schema_migrations.\n";
    if ($statusOnly) {
        $applied = $pdo->query("SELECT `migration_name` FROM `schema_migrations`")->fetchAll(\PDO::FETCH_COLUMN);
        $appliedSet = array_flip($applied);
    } else {
        exit(0);
    }
}

// Fail safe if existing populated DB has no baseline for 001..019 and user did not pass --baseline-legacy
if (!$statusOnly && $existingCoreTables > 0 && empty($appliedSet) && !$allowFresh) {
    fwrite(STDERR, "[SAFETY BLOCK] Core tables already exist ({$existingCoreTables}/5) but schema_migrations is empty.\n");
    fwrite(STDERR, "Replaying 001-019 on an existing database is blocked.\n");
    fwrite(STDERR, "First verify baseline schema and run: php database/migrate.php --baseline-legacy\n");
    exit(3);
}

foreach ($files as $file) {
    $name = basename($file);
    if (str_ends_with($name, '_rollback.php')) {
        continue;
    }
    if ($targetOnly !== null && $name !== $targetOnly) {
        continue;
    }

    $isApplied = isset($appliedSet[$name]);
    if ($statusOnly) {
        echo ($isApplied ? '[APPLIED] ' : '[PENDING] ') . $name . "\n";
        continue;
    }

    if ($isApplied) {
        echo "[SKIP] {$name} (already recorded)\n";
        continue;
    }

    // Never replay 001..019 against an existing schema unless --allow-fresh-install on an empty DB
    if (preg_match('/^0(0[1-9]|1[0-9])_/', $name) && $existingCoreTables > 0 && !$allowFresh) {
        fwrite(STDERR, "[SAFETY BLOCK] Refusing to replay legacy migration {$name} over existing tables. Run --baseline-legacy first.\n");
        exit(3);
    }

    // Dependency validation for 021..026
    if (preg_match('/^02[1-6]_/', $name) && !isset($appliedSet['020_sl03_phase1_foundation.php']) && !SchemaHelper::hasTable($pdo, 'tenants')) {
        fwrite(STDERR, "[DEPENDENCY BLOCK] 020_sl03_phase1_foundation.php must be applied before {$name}.\n");
        exit(4);
    }
    if (preg_match('/^026_/', $name) && !SchemaHelper::hasTable($pdo, 'consent_notices')) {
        fwrite(STDERR, "[DEPENDENCY BLOCK] 023-025 SL-03 migrations must be applied before {$name}.\n");
        exit(4);
    }

    echo "[RUN ] {$name}\n";
    require $file;

    $stmt = $pdo->prepare("INSERT IGNORE INTO `schema_migrations` (`migration_name`) VALUES (?)");
    $stmt->execute([$name]);
    $appliedSet[$name] = true;
}

echo "Migration runner finished.\n";
