<?php
namespace Backend\Models;

use Backend\Core\SchemaHelper;
use Backend\Core\TenantContext;

require_once __DIR__ . '/../core/SchemaHelper.php';
require_once __DIR__ . '/../core/TenantContext.php';

class RequestHistory {
    private $pdo;

    public function __construct(\PDO $pdo) {
        $this->pdo = $pdo;
    }

    public function insert($requestId, $userId, $prevStatus, $newStatus, $comments = null, ?int $tenantId = null) {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        if (SchemaHelper::hasColumn($this->pdo, 'request_history', 'tenant_id')) {
            $stmt = $this->pdo->prepare("
                INSERT INTO request_history (tenant_id, data_request_id, changed_by, previous_status, new_status, comments)
                VALUES (?, ?, ?, ?, ?, ?)
            ");
            return $stmt->execute([$tid, $requestId, $userId, $prevStatus, $newStatus, $comments]);
        }
        $stmt = $this->pdo->prepare("
            INSERT INTO request_history (data_request_id, changed_by, previous_status, new_status, comments)
            VALUES (?, ?, ?, ?, ?)
        ");
        return $stmt->execute([$requestId, $userId, $prevStatus, $newStatus, $comments]);
    }
}
