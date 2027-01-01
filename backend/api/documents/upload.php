<?php
// backend/api/documents/upload.php
header("Content-Type: application/json");
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../services/DocumentService.php';

// Auth Check
if (empty($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode(["success" => false, "message" => "Unauthorized"]);
    exit;
}
require_permission('view_dashboard');
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_any_permission(['manage_policies', 'manage_assessments', 'manage_vendors', 'manage_incidents', 'manage_ropa', 'manage_users']);
}

/** @var PDO $pdo */
$tenantId = \Backend\Core\TenantContext::getCurrentTenantId();

try {
    $documentService = new \Backend\Services\DocumentService($pdo);

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $csrfToken = $_POST['csrf_token'] ?? '';
        if (!is_string($csrfToken) || !verify_csrf_token($csrfToken)) {
            http_response_code(403);
            echo json_encode(["success" => false, "message" => "CSRF token validation failed."]);
            exit;
        }

        $title = trim($_POST['title'] ?? '');
        $linkedModule = trim($_POST['linked_module'] ?? '');
        $linkedRecordId = filter_input(INPUT_POST, 'linked_record_id', FILTER_VALIDATE_INT);
        $uploadedBy = (int)$_SESSION['user_id'];

        if (empty($title) || !isset($_FILES['file'])) {
            throw new Exception("Title and File are required.");
        }

        $file = $_FILES['file'];
        if ($file['error'] !== UPLOAD_ERR_OK) {
            throw new Exception("File upload failed with error code: " . $file['error']);
        }

        $allowedExts = ['pdf', 'doc', 'docx', 'xlsx', 'png', 'jpg', 'jpeg', 'txt', 'csv'];
        $ext = strtolower(pathinfo(basename($file['name']), PATHINFO_EXTENSION));
        if (!in_array($ext, $allowedExts, true)) {
            throw new Exception("File extension not permitted.");
        }

        // Save file in an uploads folder inside workspace
        $uploadsDir = __DIR__ . '/../../../uploads';
        if (!is_dir($uploadsDir)) {
            mkdir($uploadsDir, 0777, true);
        }

        $filename = time() . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
        $destPath = $uploadsDir . '/' . $filename;

        if (move_uploaded_file($file['tmp_name'], $destPath)) {
            // Store relative path in DB
            $dbPath = 'uploads/' . $filename;
            $docId = $documentService->uploadDocument($title, $dbPath, $uploadedBy, $linkedModule, $linkedRecordId, '1.0', $tenantId);
            echo json_encode(["success" => true, "doc_id" => $docId, "message" => "Document uploaded and linked successfully."]);
        } else {
            throw new Exception("Failed to move uploaded file.");
        }
    } else {
        // GET Request - List documents
        $linkedModule = $_GET['linked_module'] ?? null;
        $linkedRecordId = filter_input(INPUT_GET, 'linked_record_id', FILTER_VALIDATE_INT) ?: null;

        $docs = $documentService->getDocuments($linkedModule, $linkedRecordId, $tenantId);
        echo json_encode(["success" => true, "data" => $docs]);
    }
} catch (Exception $e) {
    echo json_encode(["success" => false, "message" => $e->getMessage()]);
}
