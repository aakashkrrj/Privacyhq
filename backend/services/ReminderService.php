<?php
namespace Backend\Services;

use Backend\Core\SchemaHelper;
use Backend\Core\TenantContext;

require_once __DIR__ . '/../core/SchemaHelper.php';
require_once __DIR__ . '/../core/TenantContext.php';

class ReminderService {
    private $pdo;

    public function __construct(\PDO $pdo) {
        $this->pdo = $pdo;
    }

    /**
     * Check and schedule reminders for impending deadlines.
     * This service is designed to be triggered by a scheduler/cron job.
     */
    public function processReminders() {
        $remindersSent = 0;
        $hasAssessTenant = SchemaHelper::hasColumn($this->pdo, 'privacy_assessments', 'tenant_id');
        $hasTaskTenant = SchemaHelper::hasColumn($this->pdo, 'tasks', 'tenant_id');

        // 1. Assessment due tomorrow
        $assSelect = $hasAssessTenant ? "p.tenant_id, p.id, p.title, p.assigned_to, p.due_date" : "p.id, p.title, p.assigned_to, p.due_date";
        $stmtAss = $this->pdo->query("
            SELECT {$assSelect}
            FROM privacy_assessments p
            JOIN assessment_statuses s ON p.status_id = s.id
            WHERE s.status_name NOT IN ('Approved', 'Closed')
              AND p.deleted_at IS NULL
              AND p.due_date = DATE_ADD(CURDATE(), INTERVAL 1 DAY)
        ");
        while ($row = $stmtAss->fetch(\PDO::FETCH_ASSOC)) {
            $rowTenant = $hasAssessTenant ? (int)($row['tenant_id'] ?? TenantContext::DEFAULT_TENANT_ID) : TenantContext::DEFAULT_TENANT_ID;
            $this->triggerReminder($row['assigned_to'], 'Assessment', $row['id'], 'Assessment due tomorrow', "The assessment '{$row['title']}' is due on {$row['due_date']}.", $rowTenant);
            $remindersSent++;
        }

        // 2. Tasks due tomorrow
        $taskSelect = $hasTaskTenant ? "tenant_id, id, title, assigned_to, due_date, module, record_id" : "id, title, assigned_to, due_date, module, record_id";
        $stmtTsk = $this->pdo->query("
            SELECT {$taskSelect}
            FROM tasks 
            WHERE status != 'Completed' 
              AND due_date = DATE_ADD(CURDATE(), INTERVAL 1 DAY)
        ");
        while ($row = $stmtTsk->fetch(\PDO::FETCH_ASSOC)) {
            $rowTenant = $hasTaskTenant ? (int)($row['tenant_id'] ?? TenantContext::DEFAULT_TENANT_ID) : TenantContext::DEFAULT_TENANT_ID;
            $this->triggerReminder($row['assigned_to'], $row['module'], $row['record_id'], 'Task due tomorrow', "The task '{$row['title']}' is due on {$row['due_date']}.", $rowTenant);
            $remindersSent++;
        }

        return $remindersSent;
    }

    private function triggerReminder($userId, $module, $recordId, $title, $message, int $tenantId = TenantContext::DEFAULT_TENANT_ID) {
        if (class_exists('\Backend\Services\WorkflowService')) {
            \Backend\Services\WorkflowService::dispatch('reminder.triggered', [
                'tenant_id' => $tenantId,
                'user_id' => $userId,
                'module' => $module,
                'record_id' => $recordId,
                'title' => $title,
                'message' => $message
            ]);
        }
    }
}
