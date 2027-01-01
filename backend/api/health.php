<?php
// backend/api/health.php - Load Balancer / State Data Centre Readiness & Liveness Probe
header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../core/CryptoService.php';
require_once __DIR__ . '/../core/SchemaHelper.php';
require_once __DIR__ . '/../core/TenantContext.php';

use Backend\Core\CryptoService;
use Backend\Core\SchemaHelper;
use Backend\Core\TenantContext;

$checks = [
    'database' => false,
    'migrations_tracked' => false,
    'latest_migration' => null,
    'uploads_writable' => is_writable(__DIR__ . '/../../uploads') || is_writable(__DIR__ . '/../..'),
    'encryption_configured' => CryptoService::isConfigured(),
    'deployment_mode' => TenantContext::isSingleTenantMode() ? 'single_tenant_onprem' : 'multi_tenant_saas',
    'data_residency_region' => getenv('PRIVACYHQ_DATA_RESIDENCY') ?: ($_SERVER['PRIVACYHQ_DATA_RESIDENCY'] ?? 'IN (Configurable - India)'),
];

$healthy = true;
try {
    if (isset($pdo) && $pdo instanceof PDO) {
        $pdo->query('SELECT 1');
        $checks['database'] = true;
        if (SchemaHelper::hasTable($pdo, 'schema_migrations')) {
            $checks['migrations_tracked'] = true;
            $checks['latest_migration'] = $pdo->query('SELECT migration_name FROM schema_migrations ORDER BY id DESC LIMIT 1')->fetchColumn() ?: null;
        }
    } else {
        $healthy = false;
    }
} catch (\Throwable $e) {
    $healthy = false;
}

http_response_code($healthy ? 200 : 503);
echo json_encode([
    'status' => $healthy ? 'healthy' : 'degraded',
    'timestamp_utc' => gmdate('c'),
    'checks' => $checks,
], JSON_UNESCAPED_SLASHES);
