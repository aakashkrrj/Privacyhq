<?php
namespace Backend\Models;

use Backend\Core\SchemaHelper;
use Backend\Core\TenantContext;

require_once __DIR__ . '/../core/SchemaHelper.php';
require_once __DIR__ . '/../core/TenantContext.php';

class VendorAssessment {
    private $pdo;

    public function __construct(\PDO $pdo) {
        $this->pdo = $pdo;
    }

    public function create($vendorId, $riskScore, $status, ?int $tenantId = null) {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        if (SchemaHelper::hasColumn($this->pdo, 'vendor_assessments', 'tenant_id')) {
            $stmt = $this->pdo->prepare("INSERT INTO vendor_assessments (tenant_id, vendor_id, risk_score, status) VALUES (?, ?, ?, ?)");
            return $stmt->execute([$tid, $vendorId, $riskScore, $status]);
        }
        $stmt = $this->pdo->prepare("INSERT INTO vendor_assessments (vendor_id, risk_score, status) VALUES (?, ?, ?)");
        return $stmt->execute([$vendorId, $riskScore, $status]);
    }

    public function updateByVendorId($vendorId, $riskScore, $status, ?int $tenantId = null) {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $hasTenant = SchemaHelper::hasColumn($this->pdo, 'vendor_assessments', 'tenant_id');
        $sql = "UPDATE vendor_assessments SET risk_score = ?, status = ? WHERE vendor_id = ?" . ($hasTenant ? " AND tenant_id = ?" : "");
        $params = $hasTenant ? [$riskScore, $status, (int)$vendorId, $tid] : [$riskScore, $status, (int)$vendorId];
        $stmt = $this->pdo->prepare($sql);
        return $stmt->execute($params);
    }
}
