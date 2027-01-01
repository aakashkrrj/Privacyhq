<?php
namespace Backend\Services;

use Backend\Core\SchemaHelper;
use Backend\Core\TenantContext;

require_once __DIR__ . '/../core/SchemaHelper.php';
require_once __DIR__ . '/../core/TenantContext.php';

class NotificationService {
    private $pdo;

    public function __construct(\PDO $pdo) {
        $this->pdo = $pdo;
    }

    public function createNotification($userId, $module, $recordId, $category, $priority, $title, $message, $type = 'info', ?int $tenantId = null) {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $hasTenant = SchemaHelper::hasColumn($this->pdo, 'notifications', 'tenant_id');
        $hasModule = SchemaHelper::hasColumn($this->pdo, 'notifications', 'module');

        $cols = [];
        $vals = [];
        if ($hasTenant) {
            $cols[] = 'tenant_id';
            $vals[] = $tid;
        }
        $cols[] = 'user_id';
        $vals[] = $userId;
        if ($hasModule) {
            $cols[] = 'module';
            $vals[] = $module;
            $cols[] = 'record_id';
            $vals[] = $recordId;
            $cols[] = 'category';
            $vals[] = $category;
            $cols[] = 'priority';
            $vals[] = $priority;
        }
        $cols[] = 'title';
        $vals[] = $title;
        $cols[] = 'message';
        $vals[] = $message;
        $cols[] = 'type';
        $vals[] = $type;

        $colSql = implode(', ', $cols);
        $phSql = implode(', ', array_fill(0, count($cols), '?'));
        $stmt = $this->pdo->prepare("INSERT INTO notifications ({$colSql}, is_read) VALUES ({$phSql}, 0)");
        $stmt->execute($vals);
        return $this->pdo->lastInsertId();
    }

    /**
     * Get recent notifications.
     */
    public function getNotifications($userId, $unreadOnly = false, $limit = 20, ?int $tenantId = null) {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $hasTenant = SchemaHelper::hasColumn($this->pdo, 'notifications', 'tenant_id');
        $sql = "SELECT * FROM notifications WHERE user_id = ?";
        $params = [$userId];
        if ($hasTenant) {
            $sql .= " AND tenant_id = ?";
            $params[] = $tid;
        }
        if ($unreadOnly) {
            $sql .= " AND is_read = 0";
        }
        $sql .= " ORDER BY created_at DESC LIMIT " . intval($limit);

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    /**
     * Get unread notifications count.
     */
    public function getUnreadCount($userId, ?int $tenantId = null) {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $hasTenant = SchemaHelper::hasColumn($this->pdo, 'notifications', 'tenant_id');
        $stmt = $this->pdo->prepare("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0" . ($hasTenant ? " AND tenant_id = ?" : ""));
        $stmt->execute($hasTenant ? [$userId, $tid] : [$userId]);
        return (int)$stmt->fetchColumn();
    }

    /**
     * Mark a notification as read.
     */
    public function markAsRead($notificationId, $userId, ?int $tenantId = null) {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $hasTenant = SchemaHelper::hasColumn($this->pdo, 'notifications', 'tenant_id');
        $stmt = $this->pdo->prepare("UPDATE notifications SET is_read = 1 WHERE id = ? AND user_id = ?" . ($hasTenant ? " AND tenant_id = ?" : ""));
        $stmt->execute($hasTenant ? [$notificationId, $userId, $tid] : [$notificationId, $userId]);
        return true;
    }

    /**
     * Mark all user notifications as read.
     */
    public function markAllAsRead($userId, ?int $tenantId = null) {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $hasTenant = SchemaHelper::hasColumn($this->pdo, 'notifications', 'tenant_id');
        $stmt = $this->pdo->prepare("UPDATE notifications SET is_read = 1 WHERE user_id = ?" . ($hasTenant ? " AND tenant_id = ?" : ""));
        $stmt->execute($hasTenant ? [$userId, $tid] : [$userId]);
        return true;
    }

    /**
     * Delete a notification.
     */
    public function deleteNotification($notificationId, $userId, ?int $tenantId = null) {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $hasTenant = SchemaHelper::hasColumn($this->pdo, 'notifications', 'tenant_id');
        $stmt = $this->pdo->prepare("DELETE FROM notifications WHERE id = ? AND user_id = ?" . ($hasTenant ? " AND tenant_id = ?" : ""));
        $stmt->execute($hasTenant ? [$notificationId, $userId, $tid] : [$notificationId, $userId]);
        return true;
    }
}
