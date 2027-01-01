<?php
namespace Backend\Services;

use Backend\Core\AuditChainService;
use Backend\Core\SchemaHelper;
use Backend\Core\TenantContext;

require_once __DIR__ . '/../core/AuditChainService.php';
require_once __DIR__ . '/../core/SchemaHelper.php';
require_once __DIR__ . '/../core/TenantContext.php';

/**
 * Real-time DPO Analytics Service backed exclusively by MariaDB queries.
 * Supports date-range, purpose, and tenant-scoped filtering with zero fabricated metrics.
 */
class DpoAnalyticsService
{
    private \PDO $pdo;

    public function __construct(\PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    public function getAnalytics(array $filters = [], ?int $tenantId = null): array
    {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $fromDate = !empty($filters['from_date']) ? trim((string)$filters['from_date']) : null;
        $toDate = !empty($filters['to_date']) ? trim((string)$filters['to_date']) : null;
        $purposeId = !empty($filters['purpose_id']) ? (int)$filters['purpose_id'] : null;

        // 1. Consent Analytics
        $cWhere = [];
        $cParams = [];
        if (SchemaHelper::hasColumn($this->pdo, 'consents', 'tenant_id')) {
            $cWhere[] = "c.tenant_id = ?";
            $cParams[] = $tid;
        }
        if ($fromDate) {
            $cWhere[] = "DATE(c.created_at) >= ?";
            $cParams[] = $fromDate;
        }
        if ($toDate) {
            $cWhere[] = "DATE(c.created_at) <= ?";
            $cParams[] = $toDate;
        }
        if ($purposeId) {
            $cWhere[] = "c.consent_purpose_id = ?";
            $cParams[] = $purposeId;
        }
        $cWhereSql = $cWhere ? ('WHERE ' . implode(' AND ', $cWhere)) : '';

        $cSummaryStmt = $this->pdo->prepare("
            SELECT
                COUNT(*) AS total,
                SUM(CASE WHEN c.status = 'opt_in' THEN 1 ELSE 0 END) AS active_consents,
                SUM(CASE WHEN c.status = 'withdrawn' THEN 1 ELSE 0 END) AS withdrawn_consents,
                SUM(CASE WHEN c.status = 'opt_out' THEN 1 ELSE 0 END) AS opt_out_consents,
                SUM(CASE WHEN c.status = 'expired' THEN 1 ELSE 0 END) AS expired_consents,
                SUM(CASE WHEN c.status = 'pending_verification' THEN 1 ELSE 0 END) AS pending_verification_consents,
                SUM(CASE WHEN c.status = 'rejected' THEN 1 ELSE 0 END) AS rejected_consents
            FROM consents c
            {$cWhereSql}
        ");
        $cSummaryStmt->execute($cParams);
        $cSum = $cSummaryStmt->fetch(\PDO::FETCH_ASSOC) ?: [];
        $cTotal = (int)($cSum['total'] ?? 0);
        $active = (int)($cSum['active_consents'] ?? 0);
        $withdrawn = (int)($cSum['withdrawn_consents'] ?? 0);

        $byPurposeStmt = $this->pdo->prepare("
            SELECT cp.id AS purpose_id, cp.purpose_name,
                   COUNT(*) AS total,
                   SUM(CASE WHEN c.status = 'opt_in' THEN 1 ELSE 0 END) AS granted,
                   SUM(CASE WHEN c.status = 'withdrawn' THEN 1 ELSE 0 END) AS withdrawn
            FROM consents c
            JOIN consent_purposes cp ON c.consent_purpose_id = cp.id
            {$cWhereSql}
            GROUP BY cp.id, cp.purpose_name
            ORDER BY total DESC
        ");
        $byPurposeStmt->execute($cParams);
        $byPurpose = $byPurposeStmt->fetchAll(\PDO::FETCH_ASSOC);

        $byChannelStmt = $this->pdo->prepare("
            SELECT COALESCE(NULLIF(c.collection_method, ''), 'unspecified') AS channel,
                   COUNT(*) AS total,
                   SUM(CASE WHEN c.status = 'opt_in' THEN 1 ELSE 0 END) AS granted,
                   SUM(CASE WHEN c.status = 'withdrawn' THEN 1 ELSE 0 END) AS withdrawn
            FROM consents c
            {$cWhereSql}
            GROUP BY channel
            ORDER BY total DESC
        ");
        $byChannelStmt->execute($cParams);
        $byChannel = $byChannelStmt->fetchAll(\PDO::FETCH_ASSOC);

        $cTrendStmt = $this->pdo->prepare("
            SELECT DATE(c.created_at) AS day,
                   SUM(CASE WHEN c.status = 'opt_in' THEN 1 ELSE 0 END) AS granted,
                   SUM(CASE WHEN c.status = 'withdrawn' THEN 1 ELSE 0 END) AS withdrawn,
                   COUNT(*) AS total
            FROM consents c
            {$cWhereSql}
            GROUP BY DATE(c.created_at)
            ORDER BY day ASC
            LIMIT 60
        ");
        $cTrendStmt->execute($cParams);
        $cTrend = $cTrendStmt->fetchAll(\PDO::FETCH_ASSOC);

        // 2. DSAR Analytics
        $dWhere = ["dr.deleted_at IS NULL"];
        $dParams = [];
        if (SchemaHelper::hasColumn($this->pdo, 'data_requests', 'tenant_id')) {
            $dWhere[] = "dr.tenant_id = ?";
            $dParams[] = $tid;
        }
        if ($fromDate) {
            $dWhere[] = "DATE(dr.created_at) >= ?";
            $dParams[] = $fromDate;
        }
        if ($toDate) {
            $dWhere[] = "DATE(dr.created_at) <= ?";
            $dParams[] = $toDate;
        }
        $dWhereSql = 'WHERE ' . implode(' AND ', $dWhere);

        $dSumStmt = $this->pdo->prepare("
            SELECT
                COUNT(*) AS total,
                SUM(CASE WHEN dr.status NOT IN ('completed','rejected','cancelled') THEN 1 ELSE 0 END) AS pending_requests,
                SUM(CASE WHEN dr.status = 'completed' THEN 1 ELSE 0 END) AS completed_requests,
                SUM(CASE WHEN dr.status = 'rejected' THEN 1 ELSE 0 END) AS rejected_requests,
                SUM(CASE WHEN dr.status NOT IN ('completed','rejected','cancelled') AND dr.due_date IS NOT NULL AND dr.due_date < CURDATE() THEN 1 ELSE 0 END) AS overdue_requests,
                AVG(CASE WHEN dr.resolved_at IS NOT NULL THEN TIMESTAMPDIFF(HOUR, dr.created_at, dr.resolved_at) / 24.0 ELSE NULL END) AS avg_resolution_days,
                SUM(CASE WHEN dr.status IN ('completed','rejected') AND (dr.due_date IS NULL OR DATE(dr.resolved_at) <= dr.due_date) THEN 1 ELSE 0 END) AS met_sla_closed,
                SUM(CASE WHEN dr.status IN ('completed','rejected') THEN 1 ELSE 0 END) AS total_closed
            FROM data_requests dr
            {$dWhereSql}
        ");
        $dSumStmt->execute($dParams);
        $dSum = $dSumStmt->fetch(\PDO::FETCH_ASSOC) ?: [];
        $totalClosed = (int)($dSum['total_closed'] ?? 0);
        $metSla = (int)($dSum['met_sla_closed'] ?? 0);
        $dTotal = (int)($dSum['total'] ?? 0);
        $overdue = (int)($dSum['overdue_requests'] ?? 0);
        $slaPct = $totalClosed > 0
            ? round(($metSla / $totalClosed) * 100, 1)
            : ($dTotal > 0 ? round((($dTotal - $overdue) / $dTotal) * 100, 1) : 100.0);

        $dByTypeStmt = $this->pdo->prepare("
            SELECT dr.request_type, COUNT(*) AS total
            FROM data_requests dr
            {$dWhereSql}
            GROUP BY dr.request_type
            ORDER BY total DESC
        ");
        $dByTypeStmt->execute($dParams);
        $dByType = $dByTypeStmt->fetchAll(\PDO::FETCH_ASSOC);

        $dByStatusStmt = $this->pdo->prepare("
            SELECT dr.status, COUNT(*) AS total
            FROM data_requests dr
            {$dWhereSql}
            GROUP BY dr.status
            ORDER BY total DESC
        ");
        $dByStatusStmt->execute($dParams);
        $dByStatus = $dByStatusStmt->fetchAll(\PDO::FETCH_ASSOC);

        $dTrendStmt = $this->pdo->prepare("
            SELECT DATE(dr.created_at) AS day, COUNT(*) AS total
            FROM data_requests dr
            {$dWhereSql}
            GROUP BY DATE(dr.created_at)
            ORDER BY day ASC
            LIMIT 60
        ");
        $dTrendStmt->execute($dParams);
        $dTrend = $dTrendStmt->fetchAll(\PDO::FETCH_ASSOC);

        // 3. Operational Analytics (Guardian, Consent Manager Sync, Webhooks, Audit Chain Integrity)
        $guardianStats = ['verified' => 0, 'pending' => 0, 'failed' => 0, 'revoked' => 0];
        if (SchemaHelper::hasTable($this->pdo, 'parental_consent_verifications')) {
            $gStmt = $this->pdo->prepare("
                SELECT verification_status, COUNT(*) AS cnt
                FROM parental_consent_verifications
                WHERE tenant_id = ?
                GROUP BY verification_status
            ");
            $gStmt->execute([$tid]);
            foreach ($gStmt->fetchAll(\PDO::FETCH_ASSOC) as $gRow) {
                $guardianStats[$gRow['verification_status']] = (int)$gRow['cnt'];
            }
        }

        $cmStats = ['managers_total' => 0, 'managers_active' => 0, 'artefacts_synced' => 0, 'artefacts_failed' => 0];
        if (SchemaHelper::hasTable($this->pdo, 'consent_managers')) {
            $cmRow = $this->pdo->prepare("SELECT COUNT(*) AS t, SUM(CASE WHEN status='active' THEN 1 ELSE 0 END) AS a FROM consent_managers WHERE tenant_id = ?");
            $cmRow->execute([$tid]);
            $r = $cmRow->fetch(\PDO::FETCH_ASSOC);
            $cmStats['managers_total'] = (int)($r['t'] ?? 0);
            $cmStats['managers_active'] = (int)($r['a'] ?? 0);
        }
        if (SchemaHelper::hasTable($this->pdo, 'consent_manager_artefacts')) {
            $arRow = $this->pdo->prepare("SELECT SUM(CASE WHEN sync_status='synced' THEN 1 ELSE 0 END) AS s, SUM(CASE WHEN sync_status='failed' THEN 1 ELSE 0 END) AS f FROM consent_manager_artefacts WHERE tenant_id = ?");
            $arRow->execute([$tid]);
            $r = $arRow->fetch(\PDO::FETCH_ASSOC);
            $cmStats['artefacts_synced'] = (int)($r['s'] ?? 0);
            $cmStats['artefacts_failed'] = (int)($r['f'] ?? 0);
        }

        $webhookStats = ['delivered' => 0, 'pending' => 0, 'failed' => 0];
        if (SchemaHelper::hasTable($this->pdo, 'webhook_deliveries')) {
            $wStmt = $this->pdo->prepare("SELECT status, COUNT(*) AS cnt FROM webhook_deliveries WHERE tenant_id = ? GROUP BY status");
            $wStmt->execute([$tid]);
            foreach ($wStmt->fetchAll(\PDO::FETCH_ASSOC) as $wRow) {
                $webhookStats[$wRow['status']] = (int)$wRow['cnt'];
            }
        }

        $auditIntegrity = AuditChainService::verifyTableChain($this->pdo, 'audit_logs', $tid);
        $historyIntegrity = AuditChainService::verifyTableChain($this->pdo, 'consent_history', $tid);

        return [
            'tenant_id' => $tid,
            'filters' => [
                'from_date' => $fromDate,
                'to_date' => $toDate,
                'purpose_id' => $purposeId,
            ],
            'consent' => [
                'total' => $cTotal,
                'active' => $active,
                'withdrawn' => $withdrawn,
                'opt_out' => (int)($cSum['opt_out_consents'] ?? 0),
                'expired' => (int)($cSum['expired_consents'] ?? 0),
                'pending_verification' => (int)($cSum['pending_verification_consents'] ?? 0),
                'rejected' => (int)($cSum['rejected_consents'] ?? 0),
                'grant_rate_pct' => $cTotal > 0 ? round(($active / $cTotal) * 100, 1) : 0.0,
                'withdrawal_rate_pct' => $cTotal > 0 ? round(($withdrawn / $cTotal) * 100, 1) : 0.0,
                'by_purpose' => $byPurpose,
                'by_channel' => $byChannel,
                'trend_daily' => $cTrend,
            ],
            'dsar' => [
                'total' => $dTotal,
                'pending' => (int)($dSum['pending_requests'] ?? 0),
                'completed' => (int)($dSum['completed_requests'] ?? 0),
                'rejected' => (int)($dSum['rejected_requests'] ?? 0),
                'overdue' => $overdue,
                'avg_resolution_days' => $dSum['avg_resolution_days'] !== null ? round((float)$dSum['avg_resolution_days'], 1) : 0.0,
                'sla_compliance_pct' => $slaPct,
                'by_type' => $dByType,
                'by_status' => $dByStatus,
                'trend_daily' => $dTrend,
            ],
            'operational' => [
                'guardian' => $guardianStats,
                'consent_managers' => $cmStats,
                'webhooks' => $webhookStats,
                'audit_integrity' => [
                    'audit_logs_verified' => (bool)$auditIntegrity['verified'],
                    'audit_logs_checked' => (int)$auditIntegrity['checked_count'],
                    'audit_logs_broken' => count($auditIntegrity['broken_links']),
                    'consent_history_verified' => (bool)$historyIntegrity['verified'],
                    'consent_history_checked' => (int)$historyIntegrity['checked_count'],
                    'consent_history_broken' => count($historyIntegrity['broken_links']),
                ],
            ],
        ];
    }

    public function exportCsv(array $filters = [], ?int $tenantId = null): string
    {
        $data = $this->getAnalytics($filters, $tenantId);
        $fh = fopen('php://temp', 'r+');
        fputcsv($fh, ['Section', 'Metric', 'Value']);
        fputcsv($fh, ['Consent', 'Total Consents', $data['consent']['total']]);
        fputcsv($fh, ['Consent', 'Active Opt-In Consents', $data['consent']['active']]);
        fputcsv($fh, ['Consent', 'Withdrawn Consents', $data['consent']['withdrawn']]);
        fputcsv($fh, ['Consent', 'Pending Guardian Verification', $data['consent']['pending_verification']]);
        fputcsv($fh, ['Consent', 'Grant Rate (%)', $data['consent']['grant_rate_pct']]);
        fputcsv($fh, ['Consent', 'Withdrawal Rate (%)', $data['consent']['withdrawal_rate_pct']]);
        foreach ($data['consent']['by_purpose'] as $p) {
            fputcsv($fh, ['Consent Purpose', $p['purpose_name'], "total={$p['total']};granted={$p['granted']};withdrawn={$p['withdrawn']}"]);
        }
        fputcsv($fh, ['DSAR', 'Total Requests', $data['dsar']['total']]);
        fputcsv($fh, ['DSAR', 'Pending Requests', $data['dsar']['pending']]);
        fputcsv($fh, ['DSAR', 'Overdue Requests', $data['dsar']['overdue']]);
        fputcsv($fh, ['DSAR', 'Avg Resolution Days', $data['dsar']['avg_resolution_days']]);
        fputcsv($fh, ['DSAR', 'SLA Compliance (%)', $data['dsar']['sla_compliance_pct']]);
        foreach ($data['dsar']['by_type'] as $t) {
            fputcsv($fh, ['DSAR Type', $t['request_type'], $t['total']]);
        }
        fputcsv($fh, ['Audit Chain', 'audit_logs verified', $data['operational']['audit_integrity']['audit_logs_verified'] ? 'YES' : 'NO']);
        fputcsv($fh, ['Audit Chain', 'consent_history verified', $data['operational']['audit_integrity']['consent_history_verified'] ? 'YES' : 'NO']);
        rewind($fh);
        $csv = (string)stream_get_contents($fh);
        fclose($fh);
        return $csv;
    }
}
