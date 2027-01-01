<?php
namespace Backend\Controllers;

use Backend\Core\BaseController;
use Backend\Core\ApiResponse;

class NotificationController extends BaseController {
    private $notificationService;

    public function __construct($notificationService) {
        $this->notificationService = $notificationService;
    }

    /**
     * Get recent notifications.
     */
    public function listNotifications() {
        try {
            $userId = $this->getUserId();
            $unreadOnly = filter_input(INPUT_GET, 'unread_only', FILTER_VALIDATE_BOOLEAN) || filter_input(INPUT_GET, 'unread_only', FILTER_VALIDATE_INT);
            $limit = filter_input(INPUT_GET, 'limit', FILTER_VALIDATE_INT) ?: 20;

            $tid = $this->getTenantId();
            $data = $this->notificationService->getNotifications($userId, $unreadOnly, $limit, $tid);
            $unreadCount = $this->notificationService->getUnreadCount($userId, $tid);

            ApiResponse::success('Success', [
                'notifications' => $data,
                'unread_count' => $unreadCount
            ]);
        } catch (\Exception $e) {
            ApiResponse::error($e->getMessage());
        }
    }

    /**
     * Get unread notifications count.
     */
    public function getUnreadCount() {
        try {
            $userId = $this->getUserId();
            $count = $this->notificationService->getUnreadCount($userId, $this->getTenantId());
            ApiResponse::success('Success', ['count' => $count]);
        } catch (\Exception $e) {
            ApiResponse::error($e->getMessage());
        }
    }

    /**
     * Mark a notification as read.
     */
    public function markAsRead() {
        try {
            $id = filter_input(INPUT_POST, 'notification_id', FILTER_VALIDATE_INT);
            if (!$id) {
                throw new \Exception("Invalid notification ID.");
            }

            $userId = $this->getUserId();
            $tid = $this->getTenantId();
            $this->notificationService->markAsRead($id, $userId, $tid);
            $unreadCount = $this->notificationService->getUnreadCount($userId, $tid);
            ApiResponse::success('Notification marked as read.', ['unread_count' => $unreadCount]);
        } catch (\Exception $e) {
            ApiResponse::error($e->getMessage());
        }
    }

    /**
     * Mark all notifications as read.
     */
    public function markAllAsRead() {
        try {
            $userId = $this->getUserId();
            $this->notificationService->markAllAsRead($userId, $this->getTenantId());
            ApiResponse::success('All notifications marked as read.');
        } catch (\Exception $e) {
            ApiResponse::error($e->getMessage());
        }
    }

    /**
     * Delete a notification.
     */
    public function delete() {
        try {
            $id = filter_input(INPUT_POST, 'notification_id', FILTER_VALIDATE_INT);
            if (!$id) {
                throw new \Exception("Invalid notification ID.");
            }

            $userId = $this->getUserId();
            $this->notificationService->deleteNotification($id, $userId, $this->getTenantId());
            ApiResponse::success('Notification deleted.');
        } catch (\Exception $e) {
            ApiResponse::error($e->getMessage());
        }
    }
}
