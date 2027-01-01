<?php
// governance/backend/api/audit-logs/verify-integrity.php
require_once __DIR__ . '/bootstrap.php';
\Backend\Core\ApiBootstrap::requireMethod('GET');
$controller->verifyIntegrity();
