<?php
namespace Backend\Services;

use Backend\Core\SchemaHelper;
use Backend\Core\TenantContext;

class DsrService {
    private $pdo;
    private $dsrModel;
    private $subjectModel;
    private $historyModel;

    public function __construct(\PDO $pdo, $dsrModel, $subjectModel, $historyModel) {
        $this->pdo = $pdo;
        $this->dsrModel = $dsrModel;
        $this->subjectModel = $subjectModel;
        $this->historyModel = $historyModel;
    }

    public function createRequest($name, $email, $phone, $department, $subjectType, $requestType, $priority, $dueDate, $description, $file, $userId, ?int $tenantId = null) {
        if (empty($email) || empty($requestType)) {
            throw new \Exception("Email and Request Type are required.");
        }

        $tid = TenantContext::getCurrentTenantId($tenantId);

        try {
            $this->pdo->beginTransaction();

            // 1. Locate or Create Data Subject (tenant-scoped)
            $subject = $this->subjectModel->findByEmail($email, $tid);
            if ($subject) {
                $subjectId = $subject['id'];
                $this->subjectModel->update($subjectId, $name ?: $subject['name'], $email, $phone ?: $subject['phone'], $department ?: $subject['department'], $subjectType ?: $subject['type'], $tid);
            } else {
                $subjectId = $this->subjectModel->create($email, $name, $phone, $department, $subjectType, $tid);
            }

            // 2. Create Data Request
            $requestId = $this->dsrModel->create($subjectId, $requestType, $priority ?: 'Medium', $dueDate, $description, $userId, $tid);
            $request = $this->dsrModel->findById($requestId, $tid);

            // 3. Handle File Upload Attachment
            if ($file && !empty($file['name']) && $file['error'] === UPLOAD_ERR_OK) {
                $this->handleAttachmentUpload($requestId, $file, $userId, $tid);
            }

            // 4. Log History
            $this->historyModel->insert($requestId, $userId, null, 'open', 'Initial request logged', $tid);

            // 5. Audit Log
            if (function_exists('log_audit_event')) {
                log_audit_event($this->pdo, 'DSR Management', 'Create Request', $userId, $requestId, null, json_encode(['tenant_id' => $tid, 'type' => $requestType, 'code' => $request['request_id_code']]));
            }

            // 6. Send System Notification to Admin
            $this->createNotification($userId, "New DSR Request Created ({$request['request_id_code']})", "A new {$requestType} request was submitted for {$email}.", 'info', $tid);

            $this->pdo->commit();

            // Dispatch workflow event
            if (class_exists('\Backend\Services\WorkflowService')) {
                \Backend\Services\WorkflowService::dispatch('dsr.created', [
                    'tenant_id' => $tid,
                    'module' => 'DSR',
                    'record_id' => $requestId,
                    'subject_email' => $email,
                    'assigned_to' => 11, // DPO user ID
                    'created_by' => $userId,
                    'priority' => $priority
                ]);
            }

            return $requestId;
        } catch (\Exception $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    public function updateRequest($id, $name, $email, $phone, $department, $subjectType, $requestType, $priority, $dueDate, $description, $status, $assignedTo, $userId, ?int $tenantId = null) {
        if (empty($id)) {
            throw new \Exception("Valid Request ID is required.");
        }

        $tid = TenantContext::getCurrentTenantId($tenantId);
        $existing = $this->dsrModel->findById($id, $tid);
        if (!$existing) {
            throw new \Exception("Request not found.");
        }
        TenantContext::assertRecordBelongsToTenant($existing, $tid, 'Data request');

        try {
            $this->pdo->beginTransaction();

            // Update Subject Info if provided
            if (!empty($existing['data_subject_id'])) {
                $this->subjectModel->update($existing['data_subject_id'], $name ?: $existing['subject_name'], $email ?: $existing['subject_email'], $phone ?: $existing['subject_phone'], $department ?: $existing['subject_dept'], $subjectType ?: $existing['subject_type'], $tid);
            }

            // Update Request Info
            $this->dsrModel->update($id, $priority ?: $existing['priority'], $dueDate ?: $existing['due_date'], $description ?: $existing['description'], $status ?: $existing['status'], $assignedTo, $tid);

            // Track Assignment change
            if ($assignedTo && (string)$assignedTo !== (string)$existing['assigned_to']) {
                $this->historyModel->insert($id, $userId, $existing['status'], $status ?: $existing['status'], "Assigned request to officer ID {$assignedTo}", $tid);
                $this->createNotification($assignedTo, "DSR Request Assigned ({$existing['request_id_code']})", "You have been assigned to handle DSR request {$existing['request_id_code']}.", 'warning', $tid);
            }

            // Track Status change
            if ($status && $status !== $existing['status']) {
                $this->historyModel->insert($id, $userId, $existing['status'], $status, "Status updated to {$status}", $tid);
            }

            if (function_exists('log_audit_event')) {
                log_audit_event($this->pdo, 'DSR Management', 'Update Request', $userId, $id, json_encode(['priority' => $existing['priority'], 'status' => $existing['status']]), json_encode(['priority' => $priority, 'status' => $status]));
            }

            $this->pdo->commit();
            return true;
        } catch (\Exception $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    public function changeStatus($id, $newStatus, $comments, $userId, ?int $tenantId = null) {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $existing = $this->dsrModel->findById($id, $tid);
        if (!$existing) {
            throw new \Exception("Request not found.");
        }
        TenantContext::assertRecordBelongsToTenant($existing, $tid, 'Data request');

        if ($existing['status'] === $newStatus) {
            throw new \Exception("Request is already in status '{$newStatus}'.");
        }

        try {
            $this->pdo->beginTransaction();

            $this->dsrModel->updateStatus($id, $newStatus, $tid);
            $this->historyModel->insert($id, $userId, $existing['status'], $newStatus, $comments, $tid);

            if (function_exists('log_audit_event')) {
                log_audit_event($this->pdo, 'DSR Management', 'Change Status', $userId, $id, json_encode(['status' => $existing['status']]), json_encode(['status' => $newStatus, 'comments' => $comments]));
            }

            // Notification to Assigned Officer or Admin
            if (!empty($existing['assigned_to'])) {
                $this->createNotification($existing['assigned_to'], "DSR Status Changed ({$existing['request_id_code']})", "Status updated from {$existing['status']} to {$newStatus}.", 'info', $tid);
            }

            $this->pdo->commit();

            // Dispatch workflow events based on new status
            if (class_exists('\Backend\Services\WorkflowService')) {
                if ($newStatus === 'Verified') {
                    \Backend\Services\WorkflowService::dispatch('dsr.verified', [
                        'tenant_id' => $tid,
                        'module' => 'DSR',
                        'record_id' => $id,
                        'subject_email' => $existing['subject_email'] ?? 'Subject',
                        'assigned_to' => 11,
                        'created_by' => $userId,
                        'priority' => $existing['priority'] ?? 'Medium',
                        'old_status' => $existing['status'],
                        'new_status' => $newStatus
                    ]);
                } elseif ($newStatus === 'Completed') {
                    \Backend\Services\WorkflowService::dispatch('dsr.completed', [
                        'tenant_id' => $tid,
                        'module' => 'DSR',
                        'record_id' => $id,
                        'subject_email' => $existing['subject_email'] ?? 'Subject',
                        'assigned_to' => 11,
                        'created_by' => $userId,
                        'priority' => $existing['priority'] ?? 'Medium',
                        'old_status' => $existing['status'],
                        'new_status' => $newStatus
                    ]);
                }
            }

            return true;
        } catch (\Exception $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    public function deleteRequest($id, $userId, ?int $tenantId = null) {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $existing = $this->dsrModel->findById($id, $tid);
        if (!$existing) {
            throw new \Exception("Request not found.");
        }
        TenantContext::assertRecordBelongsToTenant($existing, $tid, 'Data request');

        try {
            $this->pdo->beginTransaction();

            $this->dsrModel->delete($id, $tid);

            if (function_exists('log_audit_event')) {
                log_audit_event($this->pdo, 'DSR Management', 'Delete Request', $userId, $id, json_encode(['code' => $existing['request_id_code']]), null);
            }

            $this->pdo->commit();
            return true;
        } catch (\Exception $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    public function getList($search = '', $statusFilter = '', $priorityFilter = '', $typeFilter = '', $assignedFilter = '', $deptFilter = '', $fromDate = '', $toDate = '', $sortBy = 'id', $sortOrder = 'DESC', $page = 1, $pageSize = 10, ?int $tenantId = null) {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $offset = ($page - 1) * $pageSize;
        return $this->dsrModel->getList($search, $statusFilter, $priorityFilter, $typeFilter, $assignedFilter, $deptFilter, $fromDate, $toDate, $sortBy, $sortOrder, $pageSize, $offset, $tid);
    }

    public function getDashboardMetrics(?int $tenantId = null) {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        return $this->dsrModel->getDashboardMetrics($tid);
    }

    public function getDetails($id, ?int $tenantId = null) {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $data = $this->dsrModel->findById($id, $tid);
        if (!$data) throw new \Exception("Request not found");
        TenantContext::assertRecordBelongsToTenant($data, $tid, 'Data request');
        return $data;
    }

    public function verifyRequest($id, $status, $userId, ?int $tenantId = null) {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $existing = $this->dsrModel->findById($id, $tid);
        if (!$existing) throw new \Exception("Request not found");
        TenantContext::assertRecordBelongsToTenant($existing, $tid, 'Data request');

        try {
            $this->pdo->beginTransaction();
            $this->dsrModel->updateVerification($id, $status, $tid);

            if ($status === 'verified' && ($existing['status'] === 'open' || $existing['status'] === 'pending')) {
                $this->dsrModel->updateStatus($id, 'verifying', $tid);
            }

            $this->historyModel->insert($id, $userId, $existing['status'], $status === 'verified' ? 'verifying' : $existing['status'], "Identity verification updated to " . $status, $tid);

            if (function_exists('log_audit_event')) {
                log_audit_event($this->pdo, 'DSR Management', 'Verify Subject', $userId, $id, json_encode(['verification_status' => $existing['verification_status']]), json_encode(['verification_status' => $status]));
            }

            $this->pdo->commit();
            return true;
        } catch (\Exception $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    public function assignRequest($id, $assigneeId, $userId, ?int $tenantId = null) {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $existing = $this->dsrModel->findById($id, $tid);
        if (!$existing) throw new \Exception("Request not found");
        TenantContext::assertRecordBelongsToTenant($existing, $tid, 'Data request');

        try {
            $this->pdo->beginTransaction();
            $this->dsrModel->updateAssignment($id, $assigneeId, $tid);

            if ($existing['status'] === 'open' || $existing['status'] === 'verifying') {
                $this->dsrModel->updateStatus($id, 'processing', $tid);
            }

            $this->historyModel->insert($id, $userId, $existing['status'], 'processing', "Assigned request to officer ID {$assigneeId}", $tid);

            if (function_exists('log_audit_event')) {
                log_audit_event($this->pdo, 'DSR Management', 'Assign Request', $userId, $id, json_encode(['assigned_to' => $existing['assigned_to']]), json_encode(['assigned_to' => $assigneeId]));
            }

            if ($assigneeId) {
                $this->createNotification($assigneeId, "DSR Assigned ({$existing['request_id_code']})", "You have been assigned to handle DSR request {$existing['request_id_code']}.", 'warning', $tid);
            }

            $this->pdo->commit();
            return true;
        } catch (\Exception $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    public function getPendingAction(?int $tenantId = null) {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        return $this->dsrModel->getPendingAction($tid);
    }

    // Notes Management
    public function addNote($requestId, $noteText, $isPublic, $userId, ?int $tenantId = null) {
        if (empty($requestId) || empty(trim($noteText))) {
            throw new \Exception("Note text cannot be empty.");
        }
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $existing = $this->dsrModel->findById($requestId, $tid);
        if (!$existing) throw new \Exception("Request not found");
        TenantContext::assertRecordBelongsToTenant($existing, $tid, 'Data request');

        $res = $this->dsrModel->addNote($requestId, $userId, trim($noteText), $isPublic, $tid);
        if (function_exists('log_audit_event')) {
            log_audit_event($this->pdo, 'DSR Management', 'Add Note', $userId, $requestId, null, json_encode(['note_preview' => substr(trim($noteText), 0, 100)]));
        }
        return $res;
    }

    // Attachments Management
    public function handleAttachmentUpload($requestId, $file, $userId, ?int $tenantId = null) {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $existing = $this->dsrModel->findById($requestId, $tid);
        if (!$existing) {
            throw new \Exception("Request not found.");
        }
        TenantContext::assertRecordBelongsToTenant($existing, $tid, 'Data request');

        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || empty($file['tmp_name']) || !is_uploaded_file($file['tmp_name'])) {
            throw new \Exception("Valid uploaded file is required.");
        }

        $extMimeMap = [
            'pdf'  => ['application/pdf'],
            'doc'  => ['application/msword', 'application/octet-stream'],
            'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip'],
            'jpg'  => ['image/jpeg'],
            'jpeg' => ['image/jpeg'],
            'png'  => ['image/png'],
            'zip'  => ['application/zip', 'application/x-zip-compressed'],
            'txt'  => ['text/plain'],
            'csv'  => ['text/plain', 'text/csv', 'application/csv'],
            'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip'],
        ];
        $maxSize = 10 * 1024 * 1024; // 10MB

        $fileName = basename((string)$file['name']);
        $fileSize = (int)($file['size'] ?? 0);
        $ext = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));

        if (!isset($extMimeMap[$ext])) {
            throw new \Exception("Invalid file extension '.{$ext}'. Allowed: " . implode(', ', array_keys($extMimeMap)));
        }
        if ($fileSize <= 0 || $fileSize > $maxSize) {
            throw new \Exception("File size must be between 1 byte and 10MB.");
        }
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $fileType = $finfo ? (string)finfo_file($finfo, $file['tmp_name']) : '';
        if ($finfo) {
            finfo_close($finfo);
        }
        if (!in_array($fileType, $extMimeMap[$ext], true)) {
            throw new \Exception("File content MIME '{$fileType}' does not match extension '.{$ext}'.");
        }

        $uploadDir = __DIR__ . '/../../uploads/dsr/';
        if (!file_exists($uploadDir)) {
            mkdir($uploadDir, 0777, true);
        }

        $uniqueName = 'dsr_' . $requestId . '_' . time() . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
        $targetPath = $uploadDir . $uniqueName;
        $relativePath = 'uploads/dsr/' . $uniqueName;

        if (!move_uploaded_file($file['tmp_name'], $targetPath)) {
            throw new \Exception("Failed to save uploaded file.");
        }

        $res = $this->dsrModel->addAttachment($requestId, $fileName, $relativePath, $fileSize, $fileType, $userId, $tid);
        if (function_exists('log_audit_event')) {
            log_audit_event($this->pdo, 'DSR Management', 'Upload Attachment', $userId, $requestId, null, json_encode(['file_name' => $fileName]));
        }
        return $res;
    }

    public function deleteAttachment($attachmentId, $userId, ?int $tenantId = null) {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $res = $this->dsrModel->deleteAttachment($attachmentId, $tid);
        if (!$res) {
            throw new \Exception("Attachment not found for active tenant.");
        }
        if (function_exists('log_audit_event')) {
            log_audit_event($this->pdo, 'DSR Management', 'Delete Attachment', $userId, $attachmentId, null, null);
        }
        return $res;
    }

    private function createNotification($userId, $title, $message, $type = 'info', ?int $tenantId = null) {
        try {
            $tid = TenantContext::getCurrentTenantId($tenantId);
            if (SchemaHelper::hasColumn($this->pdo, 'notifications', 'tenant_id')) {
                $stmt = $this->pdo->prepare("INSERT INTO notifications (tenant_id, user_id, title, message, type, is_read, created_at) VALUES (?, ?, ?, ?, ?, 0, NOW())");
                $stmt->execute([$tid, $userId, $title, $message, $type]);
            } else {
                $stmt = $this->pdo->prepare("INSERT INTO notifications (user_id, title, message, type, is_read, created_at) VALUES (?, ?, ?, ?, 0, NOW())");
                $stmt->execute([$userId, $title, $message, $type]);
            }
        } catch (\Throwable $e) {}
    }

    /**
     * Self-service Citizen & API v1 DSAR submission supporting Access, Correction, Erasure, Nomination, and Grievance.
     */
    public function submitCitizenRequest(array $input, ?int $actorUserId = null, ?int $tenantId = null, bool $requireOtpToken = true): array {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $email = trim((string)($input['email'] ?? ($input['subject_email'] ?? '')));
        $name = trim((string)($input['name'] ?? ($input['subject_name'] ?? 'Citizen User')));
        $phone = trim((string)($input['phone'] ?? ($input['subject_phone'] ?? '')));
        $rawType = strtolower(trim((string)($input['request_type'] ?? '')));
        $typeAliases = [
            'access' => 'access',
            'correction' => 'rectification',
            'rectification' => 'rectification',
            'erasure' => 'erasure',
            'nomination' => 'nomination',
            'grievance' => 'grievance',
            'portability' => 'portability',
            'objection' => 'objection',
        ];
        $requestType = $typeAliases[$rawType] ?? '';
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new \InvalidArgumentException("A valid citizen email address is required.");
        }
        if ($requestType === '') {
            throw new \InvalidArgumentException("Unsupported DSAR request_type '{$rawType}'.");
        }

        if ($requireOtpToken) {
            require_once __DIR__ . '/OtpService.php';
            $otpSvc = new OtpService($this->pdo);
            $vToken = trim((string)($input['verification_token'] ?? ''));
            if (!$otpSvc->validateVerificationToken($email, $vToken, 'dsar', $tid)) {
                throw new \RuntimeException("Identity OTP verification is required before submitting a DSAR request.");
            }
        }

        $channel = trim((string)($input['channel'] ?? ($requireOtpToken ? 'citizen_portal' : 'api')));
        $lang = strtolower(trim((string)($input['preferred_language'] ?? ($input['language'] ?? 'en'))));
        $description = trim((string)($input['description'] ?? ''));
        $priority = in_array($input['priority'] ?? 'Medium', ['Low', 'Medium', 'High', 'Urgent'], true)
            ? (string)($input['priority'] ?? 'Medium')
            : 'Medium';
        $slaDays = isset($input['sla_target_days']) && (int)$input['sla_target_days'] > 0 ? (int)$input['sla_target_days'] : 30;
        $dueDate = date('Y-m-d', strtotime("+{$slaDays} days"));

        $correctionJson = null;
        if ($requestType === 'rectification' && !empty($input['correction_fields']) && is_array($input['correction_fields'])) {
            $correctionJson = json_encode($input['correction_fields'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($description === '') {
                $description = 'Data correction requested: ' . $correctionJson;
            }
        }

        $nominationId = null;
        try {
            $this->pdo->beginTransaction();

            $subject = $this->subjectModel->findByEmail($email, $tid);
            if ($subject) {
                $subjectId = (int)$subject['id'];
            } else {
                $subjectId = (int)$this->subjectModel->create($email, $name, $phone ?: null, 'Citizen', 'customer', $tid);
            }

            $requestId = (int)$this->dsrModel->create($subjectId, $requestType, $priority, $dueDate, $description, $actorUserId, $tid);
            if (method_exists($this->dsrModel, 'setSl03Metadata')) {
                $this->dsrModel->setSl03Metadata($requestId, [
                    'preferred_language' => $lang,
                    'channel' => in_array($channel, ['admin', 'citizen_portal', 'api', 'consent_manager'], true) ? $channel : 'citizen_portal',
                    'sla_target_days' => $slaDays,
                    'correction_fields_json' => $correctionJson,
                ], $tid);
            }

            if ($requestType === 'nomination') {
                require_once __DIR__ . '/../models/DsrNomination.php';
                $nomModel = new \Backend\Models\DsrNomination($this->pdo);
                $nominationId = $nomModel->create($requestId, $subjectId, [
                    'nominee_name' => $input['nominee_name'] ?? '',
                    'nominee_relationship' => $input['nominee_relationship'] ?? '',
                    'nominee_email' => $input['nominee_email'] ?? '',
                    'nominee_phone' => $input['nominee_phone'] ?? '',
                    'nominee_id_type' => $input['nominee_id_type'] ?? '',
                    'nominee_id_last4' => $input['nominee_id_last4'] ?? '',
                    'authorization_notes' => $input['authorization_notes'] ?? $description,
                ], $actorUserId, $tid);
            }

            $this->historyModel->insert(
                $requestId,
                $actorUserId,
                null,
                'open',
                "Submitted via {$channel} ({$requestType})" . ($requireOtpToken ? ' [OTP Verified]' : ''),
                $tid
            );

            $req = $this->dsrModel->findById($requestId, $tid);

            if (function_exists('log_audit_event')) {
                log_audit_event($this->pdo, 'DSR Management', 'Submit Citizen DSR', $actorUserId, $requestId, null, json_encode([
                    'tenant_id' => $tid,
                    'type' => $requestType,
                    'request_id_code' => $req['request_id_code'],
                    'nomination_id' => $nominationId,
                    'channel' => $channel,
                ]));
            }

            $this->pdo->commit();

            return [
                'request_id' => $requestId,
                'request_id_code' => $req['request_id_code'],
                'request_type' => $requestType,
                'status' => $req['status'],
                'due_date' => $dueDate,
                'nomination_id' => $nominationId,
            ];
        } catch (\Throwable $t) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $t;
        }
    }

    public function fulfilRequest(int $requestId, array $fulfilData, int $userId, ?int $tenantId = null): bool {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $existing = $this->dsrModel->findById($requestId, $tid);
        if (!$existing) {
            throw new \RuntimeException("DSR request not found.");
        }
        $targetStatus = in_array($fulfilData['status'] ?? 'completed', ['completed', 'rejected'], true)
            ? (string)($fulfilData['status'] ?? 'completed')
            : 'completed';
        $closureReason = trim((string)($fulfilData['closure_reason'] ?? 'Fulfilled in accordance with DPDP timeline'));
        $fulfilSummary = trim((string)($fulfilData['fulfilment_summary'] ?? ''));
        $retentionException = trim((string)($fulfilData['retention_exception_reason'] ?? ''));

        if ($targetStatus === 'rejected' && $closureReason === '') {
            throw new \InvalidArgumentException("Closure reason is required when rejecting or asserting a retention exception.");
        }

        try {
            $this->pdo->beginTransaction();
            $this->dsrModel->updateStatus($requestId, $targetStatus, $tid);
            if (method_exists($this->dsrModel, 'setSl03Metadata')) {
                $this->dsrModel->setSl03Metadata($requestId, [
                    'closure_reason' => $closureReason,
                    'fulfilment_summary' => $fulfilSummary ?: $closureReason,
                    'retention_exception_reason' => $retentionException ?: null,
                ], $tid);
            }
            $this->historyModel->insert(
                $requestId,
                $userId,
                $existing['status'],
                $targetStatus,
                $fulfilSummary ?: $closureReason,
                $tid
            );

            if (function_exists('log_audit_event')) {
                log_audit_event($this->pdo, 'DSR Management', 'Fulfil DSR', $userId, $requestId, json_encode(['status' => $existing['status']]), json_encode([
                    'status' => $targetStatus,
                    'closure_reason' => $closureReason,
                    'retention_exception_reason' => $retentionException,
                ]));
            }
            $this->pdo->commit();
            return true;
        } catch (\Throwable $t) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $t;
        }
    }

    public function lookupCitizenStatus(string $requestCode, string $email, string $verificationToken, ?int $tenantId = null): array {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        require_once __DIR__ . '/OtpService.php';
        $otpSvc = new OtpService($this->pdo);
        if (!$otpSvc->validateVerificationToken($email, $verificationToken, 'dsar', $tid)) {
            throw new \RuntimeException("Valid OTP verification token is required to track request status.");
        }
        $req = $this->dsrModel->findByRequestCode($requestCode, $tid);
        if (!$req || strcasecmp((string)$req['subject_email'], trim($email)) !== 0) {
            throw new \RuntimeException("No matching DSAR request found for this code and email.");
        }
        $nomination = null;
        if (SchemaHelper::hasTable($this->pdo, 'dsr_nominations')) {
            require_once __DIR__ . '/../models/DsrNomination.php';
            $nomModel = new \Backend\Models\DsrNomination($this->pdo);
            $nomination = $nomModel->findByRequestId((int)$req['id'], $tid);
        }
        return [
            'request_id' => (int)$req['id'],
            'request_id_code' => $req['request_id_code'],
            'request_type' => $req['request_type'],
            'status' => $req['status'],
            'priority' => $req['priority'],
            'due_date' => $req['due_date'],
            'created_at' => $req['created_at'],
            'resolved_at' => $req['resolved_at'],
            'closure_reason' => $req['closure_reason'] ?? null,
            'fulfilment_summary' => $req['fulfilment_summary'] ?? null,
            'retention_exception_reason' => $req['retention_exception_reason'] ?? null,
            'nomination' => $nomination,
        ];
    }
}
