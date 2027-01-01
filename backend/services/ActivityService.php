<?php
namespace Backend\Services;

use Backend\Core\SchemaHelper;
use Backend\Core\TenantContext;

require_once __DIR__ . '/../core/SchemaHelper.php';
require_once __DIR__ . '/../core/TenantContext.php';

class ActivityService {
    private $pdo;

    public function __construct(\PDO $pdo) {
        $this->pdo = $pdo;
    }

    /**
     * Log an activity to the timeline.
     */
    public function logActivity($module, $recordId, $performedBy, $action, $oldStatus = null, $newStatus = null, array $metadata = [], ?int $tenantId = null) {
        try {
            $tid = TenantContext::getCurrentTenantId($tenantId);
            $metadataJson = json_encode($metadata);
            if (SchemaHelper::hasColumn($this->pdo, 'activity_timeline', 'tenant_id')) {
                $stmt = $this->pdo->prepare("
                    INSERT INTO activity_timeline (tenant_id, module, record_id, performed_by, action, old_status, new_status, metadata_json)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?)
                ");
                $stmt->execute([$tid, $module, $recordId, $performedBy, $action, $oldStatus, $newStatus, $metadataJson]);
            } else {
                $stmt = $this->pdo->prepare("
                    INSERT INTO activity_timeline (module, record_id, performed_by, action, old_status, new_status, metadata_json)
                    VALUES (?, ?, ?, ?, ?, ?, ?)
                ");
                $stmt->execute([$module, $recordId, $performedBy, $action, $oldStatus, $newStatus, $metadataJson]);
            }
            return $this->pdo->lastInsertId();
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Get timeline activities for a module or overall.
     */
    public function getTimeline($module = null, $recordId = null, $limit = 30, ?int $tenantId = null) {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $hasAtTenant = SchemaHelper::hasColumn($this->pdo, 'activity_timeline', 'tenant_id');
        $hasUserTenant = SchemaHelper::hasColumn($this->pdo, 'users', 'tenant_id');

        $sql = "SELECT a.*, u.email as user_email 
                FROM activity_timeline a 
                JOIN users u ON a.performed_by = u.id
                WHERE 1=1";
        
        $params = [];
        if ($hasAtTenant) {
            $sql .= " AND a.tenant_id = ?";
            $params[] = $tid;
        } elseif ($hasUserTenant) {
            $sql .= " AND u.tenant_id = ?";
            $params[] = $tid;
        }
        if ($module !== null) {
            $sql .= " AND a.module = ?";
            $params[] = $module;
            if ($recordId !== null) {
                $sql .= " AND a.record_id = ?";
                $params[] = $recordId;
            }
        }
        
        $sql .= " ORDER BY a.created_at DESC LIMIT " . intval($limit);

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }
}
