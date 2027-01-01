<?php
// governance/backend/services/SettingsService.php

namespace Backend\Services;

use Backend\Core\TenantContext;

require_once __DIR__ . '/../core/TenantContext.php';

class SettingsService
{
    private $pdo;
    private $userModel;

    public function __construct(\PDO $pdo, $userModel)
    {
        $this->pdo = $pdo;
        $this->userModel = $userModel;
    }

    /**
     * Get Logged-in User Profile (Row 141)
     */
    public function getProfile($userId, ?int $tenantId = null)
    {
        $user = $this->userModel->findById($userId, TenantContext::getCurrentTenantId($tenantId));
        if (!$user) {
            throw new \Exception("User profile not found.");
        }
        // Redact secrets
        unset($user['password_hash']);
        unset($user['two_factor_secret']);
        return $user;
    }

    /**
     * Update Profile (Row 142)
     */
    public function updateProfile($userId, $firstName, $lastName, $phone, ?int $tenantId = null)
    {
        $firstName = trim($firstName);
        $lastName = trim($lastName);
        $phone = trim($phone);
        $tid = TenantContext::getCurrentTenantId($tenantId);

        if (empty($firstName) || empty($lastName)) {
            throw new \Exception("First name and Last name are required.");
        }

        try {
            $this->pdo->beginTransaction();

            $this->userModel->updateProfile($userId, $firstName, $lastName, $phone, $tid);

            if (function_exists('log_audit_event')) {
                log_audit_event($this->pdo, 'Settings', 'Update Profile', $userId, $userId, null, json_encode([
                    'first_name' => $firstName,
                    'last_name' => $lastName,
                    'phone' => $phone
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

    private function validateAndDetectUpload(array $file, array $extMimeMap, int $maxBytes, bool $requireImage = false): array
    {
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            throw new \Exception("File upload failed with error code: " . (int)($file['error'] ?? -1));
        }
        if (empty($file['tmp_name']) || !is_uploaded_file($file['tmp_name'])) {
            throw new \Exception("Valid uploaded file stream is required.");
        }
        $size = (int)($file['size'] ?? 0);
        if ($size <= 0) {
            throw new \Exception("Uploaded file cannot be empty.");
        }
        if ($size > $maxBytes) {
            throw new \Exception("Uploaded file exceeds maximum allowed size limit.");
        }
        $origName = basename((string)($file['name'] ?? 'upload'));
        $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
        if (!isset($extMimeMap[$ext])) {
            throw new \Exception("File extension '.{$ext}' is not permitted.");
        }
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $detectedMime = $finfo ? (string)finfo_file($finfo, $file['tmp_name']) : '';
        if ($finfo) {
            finfo_close($finfo);
        }
        if (!in_array($detectedMime, $extMimeMap[$ext], true)) {
            throw new \Exception("File content MIME '{$detectedMime}' does not match extension '.{$ext}'.");
        }
        if ($requireImage && @getimagesize($file['tmp_name']) === false) {
            throw new \Exception("Uploaded file is not a valid image.");
        }
        return [
            'ext' => $ext,
            'mime' => $detectedMime,
            'orig_name' => $origName,
            'size' => $size,
        ];
    }

    /**
     * Update Profile Image (Row 142)
     */
    public function updateProfileImage($userId, $file, ?int $tenantId = null)
    {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $meta = $this->validateAndDetectUpload($file, [
            'jpg' => ['image/jpeg'],
            'jpeg' => ['image/jpeg'],
            'png' => ['image/png'],
            'webp' => ['image/webp'],
        ], 5 * 1024 * 1024, true);

        $targetDir = __DIR__ . '/../../uploads/profile/';
        if (!file_exists($targetDir)) {
            mkdir($targetDir, 0755, true);
        }

        $newFileName = 'avatar_' . (int)$userId . '_' . bin2hex(random_bytes(8)) . '.' . $meta['ext'];
        $targetPath = $targetDir . $newFileName;
        $dbPath = 'uploads/profile/' . $newFileName;

        if (!move_uploaded_file($file['tmp_name'], $targetPath)) {
            throw new \Exception("Failed saving uploaded profile image.");
        }

        $this->userModel->updateProfileImage($userId, $dbPath, $tid);

        if (function_exists('log_audit_event')) {
            log_audit_event($this->pdo, 'Settings', 'Update Profile Image', $userId, $userId, null, json_encode(['path' => $dbPath]));
        }

        return $dbPath;
    }

    /**
     * Change Password (Row 143)
     */
    public function changePassword($userId, $currentPassword, $newPassword, $confirmPassword, ?int $tenantId = null)
    {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $currentPassword = trim($currentPassword);
        $newPassword = trim($newPassword);
        $confirmPassword = trim($confirmPassword);

        if (empty($currentPassword) || empty($newPassword) || empty($confirmPassword)) {
            throw new \Exception("All password fields are required.");
        }

        if ($newPassword !== $confirmPassword) {
            throw new \Exception("New password and Confirm password do not match.");
        }

        if (strlen($newPassword) < 8) {
            throw new \Exception("Password must be at least 8 characters long.");
        }

        $res = $this->userModel->changePassword($userId, $currentPassword, $newPassword, $tid);

        if (function_exists('log_audit_event')) {
            log_audit_event($this->pdo, 'Settings', 'Change Password', $userId, $userId, null, json_encode(['status' => 'success']));
        }

        return $res;
    }

    /**
     * Two-Factor Authentication 2FA (Row 144)
     */
    public function get2faStatus($userId, ?int $tenantId = null)
    {
        $user = $this->userModel->findById($userId, TenantContext::getCurrentTenantId($tenantId));
        return [
            'enabled' => !empty($user['two_factor_enabled']),
            'updated_at' => $user['two_factor_updated_at'] ?? null
        ];
    }

    public function setup2fa($userId, ?int $tenantId = null)
    {
        // Base32 secret generation
        $chars = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $secret = '';
        for ($i = 0; $i < 16; $i++) {
            $secret .= $chars[random_int(0, 31)];
        }

        $user = $this->userModel->findById($userId, TenantContext::getCurrentTenantId($tenantId));
        $appName = rawurlencode('PrivacyHQ Governance (' . ($user['email'] ?? 'User') . ')');
        $qrUrl = "otpauth://totp/{$appName}?secret={$secret}&issuer=PrivacyHQ";

        return [
            'secret' => $secret,
            'qr_url' => $qrUrl
        ];
    }

    public function enable2fa($userId, $secret, $otpCode, ?int $tenantId = null)
    {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $otpCode = trim($otpCode);
        if (empty($otpCode) || strlen($otpCode) < 6) {
            throw new \Exception("Please enter a valid 6-digit 2FA verification code.");
        }

        // Generate 8 single-use recovery codes
        $recoveryCodes = [];
        for ($i = 0; $i < 8; $i++) {
            $recoveryCodes[] = bin2hex(random_bytes(4)) . '-' . bin2hex(random_bytes(4));
        }

        $this->userModel->enable2fa($userId, $secret, $tid);

        if (function_exists('log_audit_event')) {
            log_audit_event($this->pdo, 'Settings', 'Enable Two-Factor Authentication', $userId, $userId, null, json_encode(['status' => 'enabled']));
        }

        return [
            'enabled' => true,
            'recovery_codes' => $recoveryCodes
        ];
    }

    public function disable2fa($userId, $currentPassword, ?int $tenantId = null)
    {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $user = $this->userModel->getUserWithAuth($userId, $tid);
        if (!$user || !password_verify($currentPassword, $user['password_hash'])) {
            throw new \Exception("Incorrect current password confirmation for 2FA disable.");
        }

        $this->userModel->disable2fa($userId, $tid);

        if (function_exists('log_audit_event')) {
            log_audit_event($this->pdo, 'Settings', 'Disable Two-Factor Authentication', $userId, $userId, null, json_encode(['status' => 'disabled']));
        }

        return true;
    }

    /**
     * Notification Preferences (Row 145)
     */
    public function getNotificationPreferences($userId, ?int $tenantId = null)
    {
        return $this->userModel->getNotificationPreferences($userId, TenantContext::getCurrentTenantId($tenantId));
    }

    public function updateNotificationPreferences($userId, $emailNotifications, $inAppNotifications, $privacyIncidentAlerts, $consentUpdates, $assessmentReminders, $riskAlerts, $systemAnnouncements, ?int $tenantId = null)
    {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        try {
            $this->pdo->beginTransaction();

            $this->userModel->updateNotificationPreferences(
                $userId,
                $emailNotifications,
                $inAppNotifications,
                $privacyIncidentAlerts,
                $consentUpdates,
                $assessmentReminders,
                $riskAlerts,
                $systemAnnouncements,
                $tid
            );

            if (function_exists('log_audit_event')) {
                log_audit_event($this->pdo, 'Settings', 'Notification Preferences Updated', $userId, $userId, null, json_encode([
                    'email' => $emailNotifications,
                    'in_app' => $inAppNotifications,
                    'incidents' => $privacyIncidentAlerts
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

    /**
     * API Key Management (Row 146)
     */
    public function listApiKeys($userId, ?int $tenantId = null)
    {
        return $this->userModel->listApiKeys($userId, TenantContext::getCurrentTenantId($tenantId));
    }

    public function createApiKey($userId, $keyName, $scopes = 'read,write', ?int $tenantId = null)
    {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $keyName = trim($keyName);
        if (empty($keyName)) {
            throw new \Exception("API Key label/name is required.");
        }

        // Generate cryptographically secure token
        $rawSecret = 'phq_live_' . bin2hex(random_bytes(16));
        $prefix = substr($rawSecret, 0, 12);
        $hash = hash('sha256', $rawSecret);

        $keyId = $this->userModel->createApiKey($userId, $keyName, $prefix, $hash, $scopes, $tid);

        if (function_exists('log_audit_event')) {
            log_audit_event($this->pdo, 'Settings', 'Create API Key', $userId, $userId, null, json_encode(['key_id' => $keyId, 'prefix' => $prefix]));
        }

        return [
            'id' => $keyId,
            'key_name' => $keyName,
            'key_prefix' => $prefix,
            'raw_api_key' => $rawSecret // Displayed ONCE to user
        ];
    }

    public function revokeApiKey($userId, $keyId, ?int $tenantId = null)
    {
        $res = $this->userModel->revokeApiKey($userId, $keyId, TenantContext::getCurrentTenantId($tenantId));

        if (function_exists('log_audit_event')) {
            log_audit_event($this->pdo, 'Settings', 'Revoke API Key', $userId, $userId, null, json_encode(['key_id' => $keyId]));
        }

        return $res;
    }

    /**
     * Compliance Documents Vault (Row 148)
     */
    public function listComplianceDocuments(?int $tenantId = null)
    {
        return $this->userModel->listComplianceDocuments(TenantContext::getCurrentTenantId($tenantId));
    }

    public function uploadComplianceDocument($title, $category, $file, $userId, ?int $tenantId = null)
    {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $title = trim((string)$title);
        $category = trim((string)$category) ?: 'General Compliance';

        if (empty($title)) {
            throw new \Exception("Compliance document title is required.");
        }

        $meta = $this->validateAndDetectUpload($file, [
            'pdf'  => ['application/pdf'],
            'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip'],
            'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip'],
            'png'  => ['image/png'],
            'jpg'  => ['image/jpeg'],
            'jpeg' => ['image/jpeg'],
            'txt'  => ['text/plain'],
        ], 10 * 1024 * 1024);

        $targetDir = __DIR__ . '/../../uploads/documents/';
        if (!file_exists($targetDir)) {
            mkdir($targetDir, 0755, true);
        }

        $randomName = 'doc_' . bin2hex(random_bytes(10)) . '.' . $meta['ext'];
        $targetPath = $targetDir . $randomName;
        $dbPath = 'uploads/documents/' . $randomName;

        if (!move_uploaded_file($file['tmp_name'], $targetPath)) {
            throw new \Exception("Failed saving uploaded compliance document.");
        }

        $docId = $this->userModel->createComplianceDocument($title, $category, $randomName, $meta['orig_name'], $dbPath, $meta['size'], $meta['mime'], $userId, $tid);

        if (function_exists('log_audit_event')) {
            log_audit_event($this->pdo, 'Settings', 'Upload Compliance Document', $userId, $docId, null, json_encode(['title' => $title, 'file' => $meta['orig_name']]));
        }

        return $docId;
    }

    public function downloadComplianceDocument($docId, $userId, ?int $tenantId = null)
    {
        $doc = $this->userModel->getComplianceDocumentById($docId, TenantContext::getCurrentTenantId($tenantId));
        if (!$doc) {
            throw new \Exception("Compliance document not found.");
        }

        $baseDir = realpath(__DIR__ . '/../../uploads/documents');
        $fullPath = realpath(__DIR__ . '/../../' . (string)$doc['file_path']);
        if ($baseDir === false || $fullPath === false || strpos($fullPath, $baseDir . DIRECTORY_SEPARATOR) !== 0) {
            throw new \Exception("Security Violation: Invalid compliance document path.");
        }
        if (!is_file($fullPath) || !is_readable($fullPath)) {
            throw new \Exception("Document file stream unavailable on storage server.");
        }

        if (function_exists('log_audit_event')) {
            log_audit_event($this->pdo, 'Settings', 'Download Compliance Document', $userId, $docId, null, json_encode(['title' => $doc['title']]));
        }

        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $mime = $finfo ? (string)finfo_file($finfo, $fullPath) : 'application/octet-stream';
        if ($finfo) {
            finfo_close($finfo);
        }
        $safeName = preg_replace('/[^A-Za-z0-9._-]/', '_', basename((string)$doc['original_name'])) ?: 'document';

        header('X-Content-Type-Options: nosniff');
        header('Content-Type: ' . $mime);
        header('Content-Disposition: attachment; filename="' . $safeName . '"');
        header('Content-Length: ' . filesize($fullPath));
        readfile($fullPath);
        exit();
    }

    public function deleteComplianceDocument($docId, $userId, ?int $tenantId = null)
    {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $doc = $this->userModel->getComplianceDocumentById($docId, $tid);
        if (!$doc) {
            throw new \Exception("Compliance document not found.");
        }

        $res = $this->userModel->deleteComplianceDocument($docId, $tid);
        if ($res && !empty($doc['file_path'])) {
            $baseDir = realpath(__DIR__ . '/../../uploads/documents');
            $fullPath = realpath(__DIR__ . '/../../' . (string)$doc['file_path']);
            if ($baseDir !== false && $fullPath !== false && strpos($fullPath, $baseDir . DIRECTORY_SEPARATOR) === 0 && is_file($fullPath)) {
                @unlink($fullPath);
            }
        }

        if (function_exists('log_audit_event')) {
            log_audit_event($this->pdo, 'Settings', 'Delete Compliance Document', $userId, $docId, null, json_encode(['title' => $doc['title']]));
        }

        return $res;
    }

    public function getRolesAndPermissionsMatrix(?int $tenantId = null)
    {
        return $this->userModel->getRolesAndPermissionsMatrix(TenantContext::getCurrentTenantId($tenantId));
    }

    public function saveRolePermissionsMatrix($roleId, array $permissionIds, $userId, ?int $tenantId = null)
    {
        $res = $this->userModel->saveRolePermissionsMatrix($roleId, $permissionIds, TenantContext::getCurrentTenantId($tenantId));

        if (function_exists('log_audit_event')) {
            log_audit_event($this->pdo, 'Settings', 'Update Team Permissions Matrix', $userId, $roleId, null, json_encode(['permission_count' => count($permissionIds)]));
        }

        return $res;
    }
}