<?php
namespace Backend\Services;

use Backend\Core\SchemaHelper;
use Backend\Core\TenantContext;

require_once __DIR__ . '/../core/SchemaHelper.php';
require_once __DIR__ . '/../core/TenantContext.php';

class DocumentService {
    private $pdo;

    public function __construct(\PDO $pdo) {
        $this->pdo = $pdo;
    }

    /**
     * Upload and save a document.
     */
    public function uploadDocument($title, $filePath, $uploadedBy, $linkedModule = null, $linkedRecordId = null, $version = '1.0', ?int $tenantId = null) {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        if (SchemaHelper::hasTable($this->pdo, 'document_repository')) {
            $hasTenant = SchemaHelper::hasColumn($this->pdo, 'document_repository', 'tenant_id');
            if ($hasTenant) {
                $stmt = $this->pdo->prepare("
                    INSERT INTO document_repository (tenant_id, title, file_path, version, linked_module, linked_record_id, uploaded_by)
                    VALUES (?, ?, ?, ?, ?, ?, ?)
                ");
                $stmt->execute([$tid, $title, $filePath, $version, $linkedModule, $linkedRecordId, $uploadedBy]);
            } else {
                $stmt = $this->pdo->prepare("
                    INSERT INTO document_repository (title, file_path, version, linked_module, linked_record_id, uploaded_by)
                    VALUES (?, ?, ?, ?, ?, ?)
                ");
                $stmt->execute([$title, $filePath, $version, $linkedModule, $linkedRecordId, $uploadedBy]);
            }
            return $this->pdo->lastInsertId();
        }

        if (SchemaHelper::hasTable($this->pdo, 'compliance_documents')) {
            $hasTenant = SchemaHelper::hasColumn($this->pdo, 'compliance_documents', 'tenant_id');
            $origName = basename((string)$filePath);
            if ($hasTenant) {
                $stmt = $this->pdo->prepare("
                    INSERT INTO compliance_documents (tenant_id, title, category, file_name, original_name, file_path, file_size, mime_type, uploaded_by)
                    VALUES (?, ?, ?, ?, ?, ?, 0, 'application/octet-stream', ?)
                ");
                $stmt->execute([$tid, $title, $linkedModule ?: 'General Compliance', $origName, $origName, $filePath, $uploadedBy]);
            } else {
                $stmt = $this->pdo->prepare("
                    INSERT INTO compliance_documents (title, category, file_name, original_name, file_path, file_size, mime_type, uploaded_by)
                    VALUES (?, ?, ?, ?, ?, 0, 'application/octet-stream', ?)
                ");
                $stmt->execute([$title, $linkedModule ?: 'General Compliance', $origName, $origName, $filePath, $uploadedBy]);
            }
            return $this->pdo->lastInsertId();
        }

        throw new \Exception("Document storage table is not available.");
    }

    /**
     * Get documents linked to a record or general list.
     */
    public function getDocuments($linkedModule = null, $linkedRecordId = null, ?int $tenantId = null) {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        if (SchemaHelper::hasTable($this->pdo, 'document_repository')) {
            $hasTenant = SchemaHelper::hasColumn($this->pdo, 'document_repository', 'tenant_id');
            $where = [];
            $params = [];
            if ($hasTenant) {
                $where[] = "d.tenant_id = ?";
                $params[] = $tid;
            }
            if ($linkedModule !== null) {
                $where[] = "d.linked_module = ?";
                $params[] = $linkedModule;
                if ($linkedRecordId !== null) {
                    $where[] = "d.linked_record_id = ?";
                    $params[] = $linkedRecordId;
                }
            }
            $sql = "SELECT d.*, u.email as uploader_email FROM document_repository d JOIN users u ON d.uploaded_by = u.id"
                . (!empty($where) ? " WHERE " . implode(" AND ", $where) : "")
                . " ORDER BY d.created_at DESC";
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);
            return $stmt->fetchAll(\PDO::FETCH_ASSOC);
        }

        if (SchemaHelper::hasTable($this->pdo, 'compliance_documents')) {
            $hasTenant = SchemaHelper::hasColumn($this->pdo, 'compliance_documents', 'tenant_id');
            $where = ["d.deleted_at IS NULL"];
            $params = [];
            if ($hasTenant) {
                $where[] = "d.tenant_id = ?";
                $params[] = $tid;
            }
            if ($linkedModule !== null) {
                $where[] = "d.category = ?";
                $params[] = $linkedModule;
            }
            $sql = "SELECT d.*, u.email as uploader_email FROM compliance_documents d LEFT JOIN users u ON d.uploaded_by = u.id WHERE "
                . implode(" AND ", $where) . " ORDER BY d.created_at DESC";
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);
            return $stmt->fetchAll(\PDO::FETCH_ASSOC);
        }

        return [];
    }
}
