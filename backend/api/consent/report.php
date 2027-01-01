<?php
require_once __DIR__ . '/../../../backend/core/ApiBootstrap.php';
require_once __DIR__ . '/../../../backend/models/Consent.php';
require_once __DIR__ . '/../../../backend/models/DataSubject.php';

if (function_exists('require_permission')) {
    require_permission('view_dashboard');
}

// Initialize Model (tenant-scoped)
$tenantId = \Backend\Core\TenantContext::getCurrentTenantId();
$consentModel = new \Backend\Models\Consent($pdo);
$metrics = $consentModel->getDashboardMetrics($tenantId);

// Fetch latest 20 consent records for the report detail (using tenant-scoped model with decryption)
$logsResult = $consentModel->getList('', '', '', '', 20, 0, $tenantId);
$logs = $logsResult['items'] ?? [];

// Fetch Category breakdown counts (tenant-scoped)
$hasTenant = \Backend\Core\SchemaHelper::hasColumn($pdo, 'consents', 'tenant_id');
$catQuery = "SELECT p.purpose_name AS category, COUNT(*) as count
             FROM consents c
             JOIN consent_purposes p ON c.consent_purpose_id = p.id"
             . ($hasTenant ? " WHERE c.tenant_id = ?" : "") . "
             GROUP BY p.purpose_name";
$catStmt = $pdo->prepare($catQuery);
$catStmt->execute($hasTenant ? [$tenantId] : []);
$categories = $catStmt->fetchAll(PDO::FETCH_ASSOC);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Consent Compliance Summary Report</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <style>
        body { font-family: 'Inter', sans-serif; }
        @media print {
            .no-print { display: none; }
            body { background: white; color: black; }
        }
    </style>
</head>
<body class="bg-gray-50 text-gray-800 p-8 min-h-screen">
    <div class="max-w-4xl mx-auto bg-white p-8 rounded-xl shadow border border-gray-100">
        <!-- Report Header -->
        <div class="flex justify-between items-start border-b pb-6 mb-8">
            <div>
                <h1 class="text-2xl font-bold text-gray-900">Consent Compliance Report</h1>
                <p class="text-sm text-gray-500 mt-1">Generated on: <?php echo date('Y-m-d H:i:s'); ?></p>
                <p class="text-sm text-gray-500">Prepared by: DPO Officer (Admin User)</p>
            </div>
            <div class="no-print">
                <button onclick="window.print()" class="bg-blue-600 hover:bg-blue-700 text-white font-medium py-2 px-4 rounded-lg text-sm transition flex items-center gap-1">
                    Print / Save PDF
                </button>
            </div>
        </div>

        <!-- Compliance KPI Metrics -->
        <div class="grid grid-cols-4 gap-4 mb-8">
            <div class="p-4 bg-blue-50 rounded-lg border border-blue-100">
                <span class="text-xs text-blue-800 uppercase font-bold tracking-wider">Total Consents</span>
                <h3 class="text-2xl font-bold text-blue-900 mt-1"><?php echo $metrics['total']; ?></h3>
            </div>
            <div class="p-4 bg-green-50 rounded-lg border border-green-100">
                <span class="text-xs text-green-800 uppercase font-bold tracking-wider">Active (Granted)</span>
                <h3 class="text-2xl font-bold text-green-900 mt-1"><?php echo $metrics['active_consents']; ?></h3>
            </div>
            <div class="p-4 bg-red-50 rounded-lg border border-red-100">
                <span class="text-xs text-red-800 uppercase font-bold tracking-wider">Revoked</span>
                <h3 class="text-2xl font-bold text-red-900 mt-1"><?php echo $metrics['revoked_consents']; ?></h3>
            </div>
            <div class="p-4 bg-yellow-50 rounded-lg border border-yellow-100">
                <span class="text-xs text-yellow-800 uppercase font-bold tracking-wider">Compliance Rate</span>
                <h3 class="text-2xl font-bold text-yellow-900 mt-1"><?php echo $metrics['opt_in_rate']; ?></h3>
            </div>
        </div>

        <!-- Category Breakdown -->
        <div class="mb-8">
            <h2 class="text-lg font-semibold text-gray-800 mb-4">Consent Category breakdown</h2>
            <div class="grid grid-cols-2 gap-4">
                <?php foreach ($categories as $cat): ?>
                    <div class="p-3 bg-gray-50 border rounded-lg flex justify-between items-center">
                        <span class="font-medium text-gray-700"><?php echo htmlspecialchars($cat['category']); ?></span>
                        <span class="text-sm font-bold bg-white px-3 py-1 rounded shadow-sm border"><?php echo $cat['count']; ?> logs</span>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>

        <!-- Consent Logs Section -->
        <div>
            <h2 class="text-lg font-semibold text-gray-800 mb-4">Latest Consent Activity (Up to 20 logs)</h2>
            <table class="w-full text-sm text-left text-gray-600 border rounded-lg overflow-hidden">
                <thead class="bg-gray-50 border-b text-xs text-gray-700 uppercase">
                    <tr>
                        <th class="p-4">User Identifier</th>
                        <th class="p-4">Category</th>
                        <th class="p-4">Status</th>
                        <th class="p-4">Captured At</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($logs as $log):
                        $rawStatus = $log['status'] ?? ($log['db_status'] ?? 'opt_in');
                        $statusLabel = 'Granted';
                        $statusClass = 'bg-green-100 text-green-700';
                        if ($rawStatus === 'withdrawn') {
                            $statusLabel = 'Revoked';
                            $statusClass = 'bg-red-100 text-red-700';
                        } elseif ($rawStatus === 'opt_out') {
                            $statusLabel = 'Pending';
                            $statusClass = 'bg-yellow-100 text-yellow-700';
                        } elseif ($rawStatus === 'expired') {
                            $statusLabel = 'Expired';
                            $statusClass = 'bg-gray-100 text-gray-700';
                        }
                        $userIdent = $log['subject_email'] ?? ($log['user_identifier'] ?? '');
                        $capturedAt = $log['created_at'] ?? ($log['captured_at'] ?? '');
                    ?>
                        <tr class="border-b hover:bg-gray-50/50">
                            <td class="p-4 font-medium text-gray-900"><?php echo htmlspecialchars($userIdent); ?></td>
                            <td class="p-4"><?php echo htmlspecialchars($log['category']); ?></td>
                            <td class="p-4">
                                <span class="px-2 py-1 text-xs rounded-full font-medium <?php echo $statusClass; ?>">
                                    <?php echo $statusLabel; ?>
                                </span>
                            </td>
                            <td class="p-4 text-xs text-gray-500"><?php echo htmlspecialchars($capturedAt); ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>

        <!-- Footer Signoff -->
        <div class="mt-12 pt-8 border-t flex justify-between items-center text-xs text-gray-400">
            <p>PrivacyHQ Governance System</p>
            <p>&copy; <?php echo date('Y'); ?> PrivacyHQ. Confidential.</p>
        </div>
    </div>
</body>
</html>
