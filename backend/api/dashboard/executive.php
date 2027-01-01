<?php
// backend/api/dashboard/executive.php
header("Content-Type: application/json");
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../services/DashboardService.php';

// Auth & RBAC Check
if (!isset($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode(["success" => false, "message" => "Unauthorized"]);
    exit;
}
require_permission('view_dashboard');

/** @var PDO $pdo */

use Backend\Core\SchemaHelper;
use Backend\Core\TenantContext;

require_once __DIR__ . '/../../core/SchemaHelper.php';
require_once __DIR__ . '/../../core/TenantContext.php';

try {
    $tenantId = TenantContext::getCurrentTenantId();
    $dashboardService = new \Backend\Services\DashboardService($pdo);
    $kpis = $dashboardService->getKPIs(null, $tenantId);

    // Fetch recent timeline activities
    $recentActivities = [];
    if (SchemaHelper::hasTable($pdo, 'activity_timeline')) {
        $actSql = "
            SELECT a.*, u.email as user_email 
            FROM activity_timeline a 
            JOIN users u ON a.performed_by = u.id 
            WHERE 1=1
        ";
        $actParams = [];
        if (SchemaHelper::hasColumn($pdo, 'activity_timeline', 'tenant_id')) {
            $actSql .= " AND a.tenant_id = ?";
            $actParams[] = $tenantId;
        } elseif (SchemaHelper::hasColumn($pdo, 'users', 'tenant_id')) {
            $actSql .= " AND u.tenant_id = ?";
            $actParams[] = $tenantId;
        }
        $actSql .= " ORDER BY a.created_at DESC LIMIT 6";
        $stmtAct = $pdo->prepare($actSql);
        $stmtAct->execute($actParams);
        $recentActivities = $stmtAct->fetchAll(PDO::FETCH_ASSOC);
    }

    // Fetch upcoming deadlines (tasks and assessments due in the next 14 days)
    $upcomingDeadlines = [];
    $pendingApprovals = [];
    if (SchemaHelper::hasTable($pdo, 'tasks')) {
        $tasksHasTenant = SchemaHelper::hasColumn($pdo, 'tasks', 'tenant_id');
        $deadSql = "
            SELECT id, title, due_date, module, priority 
            FROM tasks 
            WHERE status != 'Completed' AND due_date >= CURDATE()
        ";
        $deadParams = [];
        if ($tasksHasTenant) {
            $deadSql .= " AND tenant_id = ?";
            $deadParams[] = $tenantId;
        }
        $deadSql .= " ORDER BY due_date ASC LIMIT 6";
        $stmtDead = $pdo->prepare($deadSql);
        $stmtDead->execute($deadParams);
        $upcomingDeadlines = $stmtDead->fetchAll(PDO::FETCH_ASSOC);

        // Fetch pending approvals (tasks of type 'Review' or 'Approve' or status 'Submitted')
        $appSql = "
            SELECT id, title, assigned_to, module, priority 
            FROM tasks 
            WHERE status != 'Completed' AND (task_type LIKE '%Review%' OR task_type LIKE '%Approve%')
        ";
        $appParams = [];
        if ($tasksHasTenant) {
            $appSql .= " AND tenant_id = ?";
            $appParams[] = $tenantId;
        }
        $appSql .= " ORDER BY created_at DESC LIMIT 6";
        $stmtApp = $pdo->prepare($appSql);
        $stmtApp->execute($appParams);
        $pendingApprovals = $stmtApp->fetchAll(PDO::FETCH_ASSOC);
    }

    // Fetch incident severity distribution for Chart.js
    $incidentChart = [];
    if (SchemaHelper::hasTable($pdo, 'incidents')) {
        $incSql = "SELECT severity, COUNT(*) as count FROM incidents WHERE 1=1";
        $incParams = [];
        if (SchemaHelper::hasColumn($pdo, 'incidents', 'deleted_at')) {
            $incSql .= " AND deleted_at IS NULL";
        }
        if (SchemaHelper::hasColumn($pdo, 'incidents', 'tenant_id')) {
            $incSql .= " AND tenant_id = ?";
            $incParams[] = $tenantId;
        }
        $incSql .= " GROUP BY severity";
        $stmtIncChart = $pdo->prepare($incSql);
        $stmtIncChart->execute($incParams);
        $incidentChart = $stmtIncChart->fetchAll(PDO::FETCH_ASSOC);
    }

    echo json_encode([
        "success" => true,
        "data" => [
            "kpis" => $kpis,
            "recent_activities" => $recentActivities,
            "upcoming_deadlines" => $upcomingDeadlines,
            "pending_approvals" => $pendingApprovals,
            "incident_chart" => $incidentChart
        ]
    ]);
} catch (Exception $e) {
    echo json_encode(["success" => false, "message" => $e->getMessage()]);
}
