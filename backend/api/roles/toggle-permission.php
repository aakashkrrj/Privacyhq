<?php
// backend/api/roles/toggle-permission.php
header("Content-Type: application/json");
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../core/TenantContext.php';
require_once __DIR__ . '/../../core/SchemaHelper.php';

// Auth Check
if (empty($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode(["success" => false, "message" => "Unauthorized access."]);
    exit;
}

// Super Admin only
require_permission('manage_users');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(["success" => false, "message" => "Method Not Allowed"]);
    exit;
}

$csrfToken = $_POST['csrf_token'] ?? '';
if (!is_string($csrfToken) || !verify_csrf_token($csrfToken)) {
    http_response_code(403);
    echo json_encode(["success" => false, "message" => "CSRF token validation failed."]);
    exit;
}

$roleId = filter_var($_POST['role_id'] ?? null, FILTER_VALIDATE_INT);
$permissionId = filter_var($_POST['permission_id'] ?? null, FILTER_VALIDATE_INT);

if (!$roleId || !$permissionId) {
    http_response_code(400);
    echo json_encode(["success" => false, "message" => "Invalid parameters"]);
    exit;
}

$tid = \Backend\Core\TenantContext::getCurrentTenantId();
$hasRolesTenant = \Backend\Core\SchemaHelper::hasColumn($pdo, 'roles', 'tenant_id');
$hasRolesStatus = \Backend\Core\SchemaHelper::hasColumn($pdo, 'roles', 'status');

// Ensure role exists, belongs to active tenant, is not a protected system baseline role, and is active
$selectCols = ["id"];
if ($hasRolesTenant) {
    $selectCols[] = "tenant_id";
}
if ($hasRolesStatus) {
    $selectCols[] = "status";
}
$stmtRole = $pdo->prepare("SELECT " . implode(", ", $selectCols) . " FROM roles WHERE id = ? LIMIT 1");
$stmtRole->execute([$roleId]);
$roleRow = $stmtRole->fetch(PDO::FETCH_ASSOC);
if (!$roleRow) {
    http_response_code(404);
    echo json_encode(["success" => false, "message" => "Role not found."]);
    exit;
}

if ($hasRolesTenant) {
    $roleTenantId = $roleRow['tenant_id'] !== null ? (int)$roleRow['tenant_id'] : null;
    if ($roleTenantId !== null && $roleTenantId !== $tid) {
        http_response_code(403);
        echo json_encode(["success" => false, "message" => "Access denied for this role."]);
        exit;
    }
    if ($roleTenantId === null && !\Backend\Core\TenantContext::isSingleTenantMode()) {
        http_response_code(403);
        echo json_encode(["success" => false, "message" => "Built-in system baseline roles cannot be modified directly in multi-tenant mode; clone the role first."]);
        exit;
    }
} elseif ($roleId <= 5 && !\Backend\Core\TenantContext::isSingleTenantMode()) {
    http_response_code(403);
    echo json_encode(["success" => false, "message" => "Built-in system baseline roles cannot be modified directly; clone the role first."]);
    exit;
}

if ($roleId == 1) {
    http_response_code(403);
    echo json_encode(["success" => false, "message" => "Super Admin permissions cannot be modified."]);
    exit;
}

$roleStatus = $hasRolesStatus ? ($roleRow['status'] ?? 'active') : 'active';
if ($roleStatus === 'disabled') {
    echo json_encode(["success" => false, "message" => "Permissions cannot be modified on a disabled role."]);
    exit;
}

// Validate permission ID exists
$stmtPermCheck = $pdo->prepare("SELECT COUNT(*) FROM permissions WHERE id = ?");
$stmtPermCheck->execute([$permissionId]);
if ((int)$stmtPermCheck->fetchColumn() === 0) {
    http_response_code(404);
    echo json_encode(["success" => false, "message" => "Permission not found."]);
    exit;
}

try {
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM role_permissions WHERE role_id = ? AND permission_id = ?");
    $stmt->execute([$roleId, $permissionId]);
    $exists = $stmt->fetchColumn() > 0;

    if ($exists) {
        $stmtDel = $pdo->prepare("DELETE FROM role_permissions WHERE role_id = ? AND permission_id = ?");
        $stmtDel->execute([$roleId, $permissionId]);
        log_audit_event($pdo, 'RBAC', 'Revoke Permission', $_SESSION['user_id'], $roleId, "Permission: $permissionId", null);
        echo json_encode(["success" => true, "status" => "removed", "message" => "Permission revoked from role successfully."]);
    } else {
        $stmtIns = $pdo->prepare("INSERT INTO role_permissions (role_id, permission_id) VALUES (?, ?)");
        $stmtIns->execute([$roleId, $permissionId]);
        log_audit_event($pdo, 'RBAC', 'Grant Permission', $_SESSION['user_id'], $roleId, null, "Permission: $permissionId");
        echo json_encode(["success" => true, "status" => "added", "message" => "Permission granted to role successfully."]);
    }
    exit;
} catch (Exception $e) {
    echo json_encode(["success" => false, "message" => "Database error: " . $e->getMessage()]);
    exit;
}
