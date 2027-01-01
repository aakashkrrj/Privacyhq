<?php
// governance/backend/api/settings/documents.php
require_once __DIR__ . '/bootstrap.php';

$method = $_SERVER['REQUEST_METHOD'];

if ($method === 'GET') {
    require_any_permission(['manage_policies', 'view_reports', 'view_audit_logs', 'manage_users']);
    $action = $_GET['action'] ?? 'list';
    if ($action === 'download') {
        $controller->downloadDocument();
    } else {
        $controller->listDocuments();
    }
} elseif ($method === 'POST') {
    require_any_permission(['manage_policies', 'manage_users']);
    \Backend\Core\ApiBootstrap::requireCsrf();
    $action = $_POST['action'] ?? 'upload';
    if ($action === 'delete') {
        $controller->deleteDocument();
    } else {
        $controller->uploadDocument();
    }
} else {
    http_response_code(405);
    echo json_encode(['status' => 'error', 'message' => 'Method not allowed']);
}
