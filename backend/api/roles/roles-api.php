<?php
// backend/api/roles/roles-api.php
header("Content-Type: application/json");
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../core/SchemaHelper.php';
require_once __DIR__ . '/../../core/TenantContext.php';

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

$action = trim($_POST['action'] ?? '');
$tenantId = \Backend\Core\TenantContext::getCurrentTenantId();
$rolesHasTenant = \Backend\Core\SchemaHelper::hasColumn($pdo, 'roles', 'tenant_id');
$rolesHasStatus = \Backend\Core\SchemaHelper::hasColumn($pdo, 'roles', 'status');
$usersHasTenant = \Backend\Core\SchemaHelper::hasColumn($pdo, 'users', 'tenant_id');

try {
    if ($action === 'create') {
        $name = trim($_POST['role_name'] ?? '');
        $description = trim($_POST['description'] ?? '');

        if (empty($name)) {
            echo json_encode(["success" => false, "message" => "Role name is required."]);
            exit;
        }

        // Check duplicates within active tenant (or globally if roles is shared)
        if ($rolesHasTenant) {
            $stmtCheck = $pdo->prepare("SELECT COUNT(*) FROM roles WHERE role_name = ? AND (tenant_id = ? OR tenant_id IS NULL)");
            $stmtCheck->execute([$name, $tenantId]);
        } else {
            $stmtCheck = $pdo->prepare("SELECT COUNT(*) FROM roles WHERE role_name = ?");
            $stmtCheck->execute([$name]);
        }
        if ($stmtCheck->fetchColumn() > 0) {
            echo json_encode(["success" => false, "message" => "A role with this name already exists."]);
            exit;
        }

        if ($rolesHasTenant && $rolesHasStatus) {
            $stmt = $pdo->prepare("INSERT INTO roles (tenant_id, role_name, description, status) VALUES (?, ?, ?, 'active')");
            $stmt->execute([$tenantId, $name, $description]);
        } elseif ($rolesHasTenant) {
            $stmt = $pdo->prepare("INSERT INTO roles (tenant_id, role_name, description) VALUES (?, ?, ?)");
            $stmt->execute([$tenantId, $name, $description]);
        } elseif ($rolesHasStatus) {
            $stmt = $pdo->prepare("INSERT INTO roles (role_name, description, status) VALUES (?, ?, 'active')");
            $stmt->execute([$name, $description]);
        } else {
            $stmt = $pdo->prepare("INSERT INTO roles (role_name, description) VALUES (?, ?)");
            $stmt->execute([$name, $description]);
        }
        $newId = $pdo->lastInsertId();

        log_audit_event($pdo, 'RBAC', 'Create Role', $_SESSION['user_id'], $newId, null, json_encode(['role_name' => $name]));
        echo json_encode(["success" => true, "message" => "Role created successfully!"]);
        exit;

    } elseif ($action === 'update') {
        $roleId = filter_var($_POST['role_id'] ?? null, FILTER_VALIDATE_INT);
        $name = trim($_POST['role_name'] ?? '');
        $description = trim($_POST['description'] ?? '');

        if (!$roleId || empty($name)) {
            echo json_encode(["success" => false, "message" => "Invalid parameters."]);
            exit;
        }

        // Prevent modification of built-in system baseline roles (1..5 or tenant_id IS NULL)
        if ($roleId <= 5) {
            http_response_code(403);
            echo json_encode(["success" => false, "message" => "System baseline roles cannot be modified."]);
            exit;
        }

        if ($rolesHasTenant) {
            $stmtOld = $pdo->prepare("SELECT role_name FROM roles WHERE id = ? AND tenant_id = ?");
            $stmtOld->execute([$roleId, $tenantId]);
        } else {
            $stmtOld = $pdo->prepare("SELECT role_name FROM roles WHERE id = ?");
            $stmtOld->execute([$roleId]);
        }
        $oldName = $stmtOld->fetchColumn();
        if ($oldName === false) {
            echo json_encode(["success" => false, "message" => "Role not found for the active tenant."]);
            exit;
        }

        if (!$rolesHasTenant && $usersHasTenant && !\Backend\Core\TenantContext::isSingleTenantMode()) {
            $stmtOther = $pdo->prepare("SELECT COUNT(*) FROM users WHERE role_id = ? AND deleted_at IS NULL AND tenant_id != ?");
            $stmtOther->execute([$roleId, $tenantId]);
            if ($stmtOther->fetchColumn() > 0) {
                echo json_encode(["success" => false, "message" => "Cannot modify a shared role that is assigned to users in another tenant."]);
                exit;
            }
        }

        if ($rolesHasTenant) {
            $stmtDup = $pdo->prepare("SELECT COUNT(*) FROM roles WHERE role_name = ? AND id != ? AND (tenant_id = ? OR tenant_id IS NULL)");
            $stmtDup->execute([$name, $roleId, $tenantId]);
            if ($stmtDup->fetchColumn() > 0) {
                echo json_encode(["success" => false, "message" => "A role with this name already exists."]);
                exit;
            }
            $stmt = $pdo->prepare("UPDATE roles SET role_name = ?, description = ?, updated_at = NOW() WHERE id = ? AND tenant_id = ?");
            $stmt->execute([$name, $description, $roleId, $tenantId]);
        } else {
            $stmt = $pdo->prepare("UPDATE roles SET role_name = ?, description = ?, updated_at = NOW() WHERE id = ?");
            $stmt->execute([$name, $description, $roleId]);
        }

        log_audit_event($pdo, 'RBAC', 'Update Role', $_SESSION['user_id'], $roleId, json_encode(['role_name' => $oldName]), json_encode(['role_name' => $name]));
        echo json_encode(["success" => true, "message" => "Role metadata updated successfully!"]);
        exit;

    } elseif ($action === 'delete') {
        $roleId = filter_var($_POST['role_id'] ?? null, FILTER_VALIDATE_INT);

        if (!$roleId) {
            echo json_encode(["success" => false, "message" => "Invalid role ID."]);
            exit;
        }

        if ($roleId <= 5) {
            http_response_code(403);
            echo json_encode(["success" => false, "message" => "Default system baseline roles cannot be deleted."]);
            exit;
        }

        if ($rolesHasTenant) {
            $stmtName = $pdo->prepare("SELECT role_name FROM roles WHERE id = ? AND tenant_id = ?");
            $stmtName->execute([$roleId, $tenantId]);
        } else {
            $stmtName = $pdo->prepare("SELECT role_name FROM roles WHERE id = ?");
            $stmtName->execute([$roleId]);
        }
        $roleName = $stmtName->fetchColumn();
        if ($roleName === false) {
            echo json_encode(["success" => false, "message" => "Role not found for the active tenant."]);
            exit;
        }

        // Check if users are assigned to this role (scoped when roles are tenant-owned; global safety check otherwise)
        if ($rolesHasTenant && $usersHasTenant) {
            $stmtUsers = $pdo->prepare("SELECT COUNT(*) FROM users WHERE role_id = ? AND deleted_at IS NULL AND tenant_id = ?");
            $stmtUsers->execute([$roleId, $tenantId]);
        } else {
            $stmtUsers = $pdo->prepare("SELECT COUNT(*) FROM users WHERE role_id = ? AND deleted_at IS NULL");
            $stmtUsers->execute([$roleId]);
        }
        if ($stmtUsers->fetchColumn() > 0) {
            echo json_encode(["success" => false, "message" => "Cannot delete role: active users are assigned to it."]);
            exit;
        }

        // Delete permissions mapping first
        $stmtDelPerms = $pdo->prepare("DELETE FROM role_permissions WHERE role_id = ?");
        $stmtDelPerms->execute([$roleId]);

        // Delete role
        if ($rolesHasTenant) {
            $stmtDelRole = $pdo->prepare("DELETE FROM roles WHERE id = ? AND tenant_id = ?");
            $stmtDelRole->execute([$roleId, $tenantId]);
        } else {
            $stmtDelRole = $pdo->prepare("DELETE FROM roles WHERE id = ?");
            $stmtDelRole->execute([$roleId]);
        }

        log_audit_event($pdo, 'RBAC', 'Delete Role', $_SESSION['user_id'], $roleId, json_encode(['role_name' => $roleName]), null);
        echo json_encode(["success" => true, "message" => "Role deleted successfully."]);
        exit;

    } elseif ($action === 'clone') {
        $sourceRoleId = filter_var($_POST['source_role_id'] ?? null, FILTER_VALIDATE_INT);
        $name = trim($_POST['role_name'] ?? '');
        $description = trim($_POST['description'] ?? '');

        if (!$sourceRoleId || empty($name)) {
            echo json_encode(["success" => false, "message" => "Invalid parameters."]);
            exit;
        }

        // Verify source role is visible to the current tenant (own tenant or shared system baseline)
        if ($rolesHasTenant) {
            $stmtSrc = $pdo->prepare("SELECT id FROM roles WHERE id = ? AND (tenant_id = ? OR tenant_id IS NULL)");
            $stmtSrc->execute([$sourceRoleId, $tenantId]);
            if (!$stmtSrc->fetchColumn()) {
                http_response_code(403);
                echo json_encode(["success" => false, "message" => "Source role not found for the active tenant."]);
                exit;
            }
            $stmtCheck = $pdo->prepare("SELECT COUNT(*) FROM roles WHERE role_name = ? AND (tenant_id = ? OR tenant_id IS NULL)");
            $stmtCheck->execute([$name, $tenantId]);
        } else {
            $stmtSrc = $pdo->prepare("SELECT id FROM roles WHERE id = ?");
            $stmtSrc->execute([$sourceRoleId]);
            if (!$stmtSrc->fetchColumn()) {
                http_response_code(404);
                echo json_encode(["success" => false, "message" => "Source role not found."]);
                exit;
            }
            $stmtCheck = $pdo->prepare("SELECT COUNT(*) FROM roles WHERE role_name = ?");
            $stmtCheck->execute([$name]);
        }
        if ($stmtCheck->fetchColumn() > 0) {
            echo json_encode(["success" => false, "message" => "A role with this name already exists."]);
            exit;
        }

        // Create new role
        if ($rolesHasTenant && $rolesHasStatus) {
            $stmt = $pdo->prepare("INSERT INTO roles (tenant_id, role_name, description, status) VALUES (?, ?, ?, 'active')");
            $stmt->execute([$tenantId, $name, $description]);
        } elseif ($rolesHasTenant) {
            $stmt = $pdo->prepare("INSERT INTO roles (tenant_id, role_name, description) VALUES (?, ?, ?)");
            $stmt->execute([$tenantId, $name, $description]);
        } elseif ($rolesHasStatus) {
            $stmt = $pdo->prepare("INSERT INTO roles (role_name, description, status) VALUES (?, ?, 'active')");
            $stmt->execute([$name, $description]);
        } else {
            $stmt = $pdo->prepare("INSERT INTO roles (role_name, description) VALUES (?, ?)");
            $stmt->execute([$name, $description]);
        }
        $newRoleId = $pdo->lastInsertId();

        // Clone permissions mapping
        $stmtPerms = $pdo->prepare("SELECT permission_id FROM role_permissions WHERE role_id = ?");
        $stmtPerms->execute([$sourceRoleId]);
        $perms = $stmtPerms->fetchAll(PDO::FETCH_COLUMN);

        if (!empty($perms)) {
            $stmtInsert = $pdo->prepare("INSERT INTO role_permissions (role_id, permission_id) VALUES (?, ?)");
            foreach ($perms as $pid) {
                $stmtInsert->execute([$newRoleId, $pid]);
            }
        }

        log_audit_event($pdo, 'RBAC', 'Clone Role', $_SESSION['user_id'], $newRoleId, json_encode(['source_role_id' => $sourceRoleId]), json_encode(['role_name' => $name]));
        echo json_encode(["success" => true, "message" => "Role cloned successfully!"]);
        exit;

    } elseif ($action === 'toggle_status') {
        if (!$rolesHasStatus) {
            http_response_code(400);
            echo json_encode(["success" => false, "message" => "Role status column is not available until Migration 022 is applied."]);
            exit;
        }

        $roleId = filter_var($_POST['role_id'] ?? null, FILTER_VALIDATE_INT);

        if (!$roleId) {
            echo json_encode(["success" => false, "message" => "Invalid role ID."]);
            exit;
        }

        if ($roleId <= 5) {
            http_response_code(403);
            echo json_encode(["success" => false, "message" => "Default system baseline roles status cannot be modified."]);
            exit;
        }

        if ($rolesHasTenant) {
            $stmt = $pdo->prepare("SELECT status, role_name FROM roles WHERE id = ? AND tenant_id = ?");
            $stmt->execute([$roleId, $tenantId]);
        } else {
            $stmt = $pdo->prepare("SELECT status, role_name FROM roles WHERE id = ?");
            $stmt->execute([$roleId]);
        }
        $role = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$role) {
            echo json_encode(["success" => false, "message" => "Role not found for the active tenant."]);
            exit;
        }

        // Check if users are assigned to this role
        if ($rolesHasTenant && $usersHasTenant) {
            $stmtUsers = $pdo->prepare("SELECT COUNT(*) FROM users WHERE role_id = ? AND status = 'active' AND deleted_at IS NULL AND tenant_id = ?");
            $stmtUsers->execute([$roleId, $tenantId]);
        } else {
            $stmtUsers = $pdo->prepare("SELECT COUNT(*) FROM users WHERE role_id = ? AND status = 'active' AND deleted_at IS NULL");
            $stmtUsers->execute([$roleId]);
        }
        if ($stmtUsers->fetchColumn() > 0) {
            echo json_encode(["success" => false, "message" => "Cannot disable role: active users are assigned to it."]);
            exit;
        }

        $newStatus = ($role['status'] === 'active') ? 'disabled' : 'active';
        if ($rolesHasTenant) {
            $stmtUpdate = $pdo->prepare("UPDATE roles SET status = ?, updated_at = NOW() WHERE id = ? AND tenant_id = ?");
            $stmtUpdate->execute([$newStatus, $roleId, $tenantId]);
        } else {
            $stmtUpdate = $pdo->prepare("UPDATE roles SET status = ?, updated_at = NOW() WHERE id = ?");
            $stmtUpdate->execute([$newStatus, $roleId]);
        }

        log_audit_event($pdo, 'RBAC', 'Toggle Role Status', $_SESSION['user_id'], $roleId, json_encode(['status' => $role['status']]), json_encode(['status' => $newStatus]));
        echo json_encode(["success" => true, "message" => "Role status updated to " . $newStatus . " successfully."]);
        exit;

    } else {
        http_response_code(400);
        echo json_encode(["success" => false, "message" => "Invalid action."]);
        exit;
    }
} catch (Exception $e) {
    echo json_encode(["success" => false, "message" => "Database error: " . $e->getMessage()]);
    exit;
}
