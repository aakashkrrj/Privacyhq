<?php
// backend/api/risk-register/controls.php

use Backend\Core\ApiBootstrap;
use Backend\Core\ApiResponse;
use Backend\Core\SchemaHelper;
use Backend\Core\TenantContext;

require_once __DIR__ . '/../../../backend/core/ApiBootstrap.php';

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$tid = TenantContext::getCurrentTenantId();
$hasMitTenant = SchemaHelper::hasColumn($pdo, 'risk_mitigations', 'tenant_id');
$hasRiskTenant = SchemaHelper::hasColumn($pdo, 'assessment_risks', 'tenant_id');

if ($method === 'POST') {
    ApiBootstrap::requireCsrf();
    
    $mitigationId = filter_input(INPUT_POST, 'mitigation_id', FILTER_VALIDATE_INT);
    $status = trim($_POST['status'] ?? '');
    
    if (!$mitigationId || !in_array($status, ['planned', 'in_progress', 'implemented'])) {
        ApiResponse::error("Invalid parameters provided.");
        exit();
    }
    
    try {
        $pdo->beginTransaction();

        // Verify mitigation and parent risk ownership within active tenant
        $verifySql = "SELECT rmit.risk_id FROM risk_mitigations rmit INNER JOIN assessment_risks ar ON rmit.risk_id = ar.id WHERE rmit.id = ? AND ar.deleted_at IS NULL";
        $verifyParams = [$mitigationId];
        if ($hasMitTenant) {
            $verifySql .= " AND rmit.tenant_id = ?";
            $verifyParams[] = $tid;
        }
        if ($hasRiskTenant) {
            $verifySql .= " AND ar.tenant_id = ?";
            $verifyParams[] = $tid;
        }
        $stmtGet = $pdo->prepare($verifySql . " LIMIT 1");
        $stmtGet->execute($verifyParams);
        $riskId = $stmtGet->fetchColumn();
        if (!$riskId) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            ApiResponse::error("Control mitigation record not found.", 404);
            exit();
        }
        
        // Update mitigation status scoped by tenant
        if ($hasMitTenant) {
            $stmt = $pdo->prepare("UPDATE risk_mitigations SET status = ? WHERE id = ? AND tenant_id = ?");
            $stmt->execute([$status, $mitigationId, $tid]);
        } else {
            $stmt = $pdo->prepare("UPDATE risk_mitigations SET status = ? WHERE id = ?");
            $stmt->execute([$status, $mitigationId]);
        }
        
        // Also update parent risk status if mitigation is implemented
        $riskStatus = ($status === 'implemented') ? 'mitigated' : (($status === 'in_progress') ? 'in review' : 'open');
        if ($hasRiskTenant) {
            $stmtRisk = $pdo->prepare("UPDATE assessment_risks SET status = ? WHERE id = ? AND tenant_id = ?");
            $stmtRisk->execute([$riskStatus, $riskId, $tid]);
        } else {
            $stmtRisk = $pdo->prepare("UPDATE assessment_risks SET status = ? WHERE id = ?");
            $stmtRisk->execute([$riskStatus, $riskId]);
        }
        
        if (function_exists('log_audit_event')) {
            $actorId = (int)($_SESSION['user_id'] ?? 1);
            log_audit_event($pdo, 'Risk Register', 'Update Control Status', $actorId, $mitigationId, null, $status);
        }
        
        $pdo->commit();
        ApiResponse::success("Control status updated successfully!");
    } catch (\Exception $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        ApiResponse::error($e->getMessage());
    }
} else {
    // GET request
    try {
        $sql = "
            SELECT 
                rmit.id,
                ar.description as risk_title,
                rmit.implementation_details,
                rmit.status
            FROM risk_mitigations rmit
            JOIN assessment_risks ar ON rmit.risk_id = ar.id
            WHERE ar.deleted_at IS NULL
        ";
        $params = [];
        if ($hasMitTenant) {
            $sql .= " AND rmit.tenant_id = ?";
            $params[] = $tid;
        }
        if ($hasRiskTenant) {
            $sql .= " AND ar.tenant_id = ?";
            $params[] = $tid;
        }
        $sql .= " ORDER BY rmit.id DESC";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $items = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        ApiResponse::success("Success", $items);
    } catch (\Exception $e) {
        ApiResponse::error($e->getMessage());
    }
}
