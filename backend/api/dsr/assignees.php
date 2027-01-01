<?php
// backend/api/dsr/assignees.php

use Backend\Core\ApiBootstrap;
use Backend\Core\SchemaHelper;
use Backend\Core\TenantContext;

require_once __DIR__ . '/../../../backend/core/ApiBootstrap.php';
require_once __DIR__ . '/../../../backend/core/SchemaHelper.php';
require_once __DIR__ . '/../../../backend/core/TenantContext.php';

ApiBootstrap::requireMethod('GET');

try {
    $tenantId = TenantContext::getCurrentTenantId();
    $hasTenant = SchemaHelper::hasColumn($pdo, 'users', 'tenant_id');
    $sql = "SELECT id, email, first_name, last_name FROM users WHERE status = 'active' AND deleted_at IS NULL";
    $params = [];
    if ($hasTenant) {
        $sql .= " AND tenant_id = ?";
        $params[] = $tenantId;
    }
    $sql .= " ORDER BY first_name ASC";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $users = $stmt->fetchAll(PDO::FETCH_ASSOC);
    \Backend\Core\ApiResponse::success('Success', $users);
} catch (\Exception $e) {
    \Backend\Core\ApiResponse::error($e->getMessage());
}
