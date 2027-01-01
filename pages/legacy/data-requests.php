<?php
// pages/data-requests.php

// 1. Database Connection & Authorization Setup
if (!isset($conn) && !isset($pdo)) {
    if (file_exists(__DIR__ . '/../../includes/db.php')) {
        require_once __DIR__ . '/../../includes/db.php';
    }
}

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
if (empty($_SESSION['user_id'])) {
    header('Location: ../../login.php');
    exit;
}
if (function_exists('require_permission')) {
    require_permission('manage_dsr');
}

if (!isset($conn) && isset($pdo) && $pdo instanceof mysqli) {
    $conn = $pdo;
}

$tid = \Backend\Core\TenantContext::getCurrentTenantId();
$dsHasTenant = isset($pdo) && \Backend\Core\SchemaHelper::hasColumn($pdo, 'data_subjects', 'tenant_id');
$drHasTenant = isset($pdo) && \Backend\Core\SchemaHelper::hasColumn($pdo, 'data_requests', 'tenant_id');

$message = '';
$error = '';

// 2. Handle New Request Creation
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'create_request') {
    $csrfToken = $_POST['csrf_token'] ?? '';
    if (!function_exists('verify_csrf_token') || !is_string($csrfToken) || !verify_csrf_token($csrfToken)) {
        $error = "CSRF token validation failed.";
    } else {
        $email = trim($_POST['email'] ?? '');
        $request_type_ui = trim($_POST['request_type'] ?? 'Access');
        $priority = trim($_POST['priority'] ?? 'Medium');

        if (!empty($email)) {
            if (isset($pdo) && $pdo instanceof PDO) {
                $identifier_hash = md5($email);
                $request_type = match($request_type_ui) {
                    'Deletion' => 'erasure',
                    'Access' => 'access',
                    'Portability' => 'portability',
                    'Rectification' => 'rectification',
                    default => 'access'
                };

                // Get or create data_subject within tenant
                $stmt_ds = $pdo->prepare("SELECT id FROM data_subjects WHERE identifier_hash = ?" . ($dsHasTenant ? " AND tenant_id = ?" : "") . " LIMIT 1");
                $stmt_ds->execute($dsHasTenant ? [$identifier_hash, $tid] : [$identifier_hash]);
                $subject_id = $stmt_ds->fetchColumn();
                if (!$subject_id) {
                    if ($dsHasTenant) {
                        $stmt_insert = $pdo->prepare("INSERT INTO data_subjects (tenant_id, identifier_hash, type) VALUES (?, ?, 'customer')");
                        $stmt_insert->execute([$tid, $identifier_hash]);
                    } else {
                        $stmt_insert = $pdo->prepare("INSERT INTO data_subjects (identifier_hash, type) VALUES (?, 'customer')");
                        $stmt_insert->execute([$identifier_hash]);
                    }
                    $subject_id = $pdo->lastInsertId();
                }

                $req_code = 'REQ-' . rand(100, 999);
                $due_date = date('Y-m-d', strtotime('+30 days'));
                $progress = 10;
                $status = 'open';

                if ($drHasTenant) {
                    $stmt = $pdo->prepare("INSERT INTO data_requests (tenant_id, request_id_code, data_subject_id, request_type, priority, status, progress_percentage, due_date) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
                    $ok = $stmt->execute([$tid, $req_code, $subject_id, $request_type, $priority, $status, $progress, $due_date]);
                } else {
                    $stmt = $pdo->prepare("INSERT INTO data_requests (request_id_code, data_subject_id, request_type, priority, status, progress_percentage, due_date) VALUES (?, ?, ?, ?, ?, ?, ?)");
                    $ok = $stmt->execute([$req_code, $subject_id, $request_type, $priority, $status, $progress, $due_date]);
                }
                $message = $ok ? "New request $req_code created successfully!" : "Execution Error.";
            }
        } else {
            $error = "Email address is required.";
        }
    }
}

// 3. Handle Status Updates (e.g. Escalate or Archive)
if (isset($_GET['action_type']) && isset($_GET['req_id'])) {
    $req_id = intval($_GET['req_id']);
    $action_type = $_GET['action_type'];

    if (isset($pdo) && $pdo instanceof PDO && $req_id > 0) {
        if ($action_type === 'escalate') {
            $stmt = $pdo->prepare("UPDATE data_requests SET priority = 'Urgent', status = 'processing' WHERE id = ?" . ($drHasTenant ? " AND tenant_id = ?" : ""));
            $stmt->execute($drHasTenant ? [$req_id, $tid] : [$req_id]);
            $message = $stmt->rowCount() > 0 ? "Request escalated to urgent priority!" : "Request not found for active tenant.";
        } elseif ($action_type === 'archive') {
            $stmt = $pdo->prepare("UPDATE data_requests SET status = 'completed', progress_percentage = 100 WHERE id = ?" . ($drHasTenant ? " AND tenant_id = ?" : ""));
            $stmt->execute($drHasTenant ? [$req_id, $tid] : [$req_id]);
            $message = $stmt->rowCount() > 0 ? "Request completed and archived!" : "Request not found for active tenant.";
        }
    }
}

// 4. Fetch Existing Requests (tenant-scoped)
$requests = [];
if (isset($pdo) && $pdo instanceof PDO) {
    $query = "SELECT dr.id, dr.request_id_code AS req_code, ds.identifier_hash AS email, 
                     dr.request_type AS db_type, dr.priority, dr.status AS db_status, 
                     dr.progress_percentage AS progress, dr.due_date 
              FROM data_requests dr 
              JOIN data_subjects ds ON dr.data_subject_id = ds.id 
              WHERE dr.deleted_at IS NULL" . ($drHasTenant ? " AND dr.tenant_id = ?" : "") . "
              ORDER BY dr.created_at DESC";
    $stmtList = $pdo->prepare($query);
    $stmtList->execute($drHasTenant ? [$tid] : []);
    while ($row = $stmtList->fetch(PDO::FETCH_ASSOC)) {
            // Map DB ENUMs back to UI Text
            $row['request_type'] = match($row['db_type']) {
                'erasure' => 'Deletion',
                'access' => 'Access',
                'portability' => 'Portability',
                'rectification' => 'Rectification',
                default => 'Access'
            };
            
            $row['status'] = match($row['db_status']) {
                'open' => 'Pending',
                'verifying' => 'Final Verification',
                'processing' => 'In Progress',
                'completed' => 'Completed',
                default => 'Pending'
            };
            
            // Format due_date to UI expect format 'Oct 24'
            if ($row['due_date']) {
                $row['due_date'] = date('M d', strtotime($row['due_date']));
            }
            
            $requests[] = $row;
        }
}

// Fallback seed data if database table is completely empty
if (empty($requests)) {
    $requests = [
        ['id' => 1, 'req_code' => 'REQ-402', 'email' => 'sarah.j@enterprise.com', 'request_type' => 'Deletion', 'priority' => 'High', 'status' => 'In Progress', 'progress' => 85, 'due_date' => 'Oct 24'],
        ['id' => 2, 'req_code' => 'REQ-405', 'email' => 'marcus.k@global.io', 'request_type' => 'Access', 'priority' => 'Medium', 'status' => 'Pending', 'progress' => 12, 'due_date' => 'Nov 05'],
        ['id' => 3, 'req_code' => 'REQ-398', 'email' => 'linda.v@corp.com', 'request_type' => 'Portability', 'priority' => 'Low', 'status' => 'Completed', 'progress' => 100, 'due_date' => 'Oct 20'],
        ['id' => 4, 'req_code' => 'REQ-410', 'email' => 'robert.chen@tech.net', 'request_type' => 'Access', 'priority' => 'Medium', 'status' => 'Assigned', 'progress' => 5, 'due_date' => 'Nov 19'],
        ['id' => 5, 'req_code' => 'REQ-395', 'email' => 'legal-team@partner.com', 'request_type' => 'Regulatory escalation', 'priority' => 'Urgent', 'status' => 'Final Verification', 'progress' => 94, 'due_date' => 'Today']
    ];
}

$critical_count = count(array_filter($requests, fn($r) => strtolower($r['priority']) === 'urgent' || strtolower($r['priority']) === 'high'));
$active_count = count(array_filter($requests, fn($r) => strtolower($r['status']) !== 'completed'));
?>

<div class="space-y-6">
    <!-- Header -->
    <div class="flex justify-between items-center">
        <div>
            <h1 class="text-2xl font-bold text-gray-800">Data Requests</h1>
            <p class="text-sm text-gray-500">Manage and respond to Subject Access Requests (DSAR)</p>
        </div>
        <div class="flex items-center gap-4 text-xs font-semibold">
            <span class="flex items-center gap-1.5 text-red-600 bg-red-50 px-2.5 py-1 rounded-full border border-red-100">
                <span class="w-2 h-2 rounded-full bg-red-500"></span> <?php echo $critical_count; ?> Critical
            </span>
            <span class="flex items-center gap-1.5 text-blue-600 bg-blue-50 px-2.5 py-1 rounded-full border border-blue-100">
                <span class="w-2 h-2 rounded-full bg-blue-500"></span> <?php echo $active_count; ?> Active
            </span>
        </div>
    </div>

    <!-- Alerts -->
    <?php if ($message): ?>
        <div class="p-4 text-sm text-green-800 rounded-lg bg-green-50 border border-green-200"><?php echo htmlspecialchars($message); ?></div>
    <?php endif; ?>
    <?php if ($error): ?>
        <div class="p-4 text-sm text-red-800 rounded-lg bg-red-50 border border-red-200"><?php echo htmlspecialchars($error); ?></div>
    <?php endif; ?>

    <!-- Controls Row (Search, Filters, New Request) -->
    <div class="flex flex-wrap gap-3 justify-between items-center">
        <div class="flex items-center gap-3 flex-1 min-w-[280px]">
            <div class="relative w-full max-w-md">
                <span class="material-symbols-outlined absolute left-3 top-2.5 text-gray-400 text-lg">search</span>
                <input type="text" id="searchInput" onkeyup="filterCards()" placeholder="Search by ID or email..." class="w-full pl-9 pr-4 py-2 bg-white border border-gray-200 rounded-lg text-sm focus:outline-none focus:border-blue-500">
            </div>

            <select id="typeFilter" onchange="filterCards()" class="px-3 py-2 bg-white border border-gray-200 rounded-lg text-sm focus:outline-none focus:border-blue-500 text-gray-600">
                <option value="All">Type: All</option>
                <option value="Access">Access</option>
                <option value="Deletion">Deletion</option>
                <option value="Portability">Portability</option>
            </select>

            <select id="priorityFilter" onchange="filterCards()" class="px-3 py-2 bg-white border border-gray-200 rounded-lg text-sm focus:outline-none focus:border-blue-500 text-gray-600">
                <option value="All">Priority: All</option>
                <option value="Urgent">Urgent</option>
                <option value="High">High</option>
                <option value="Medium">Medium</option>
                <option value="Low">Low</option>
            </select>
        </div>

        <button onclick="toggleModal(true)" class="bg-blue-600 hover:bg-blue-700 text-white font-medium py-2 px-4 rounded-lg text-sm flex items-center gap-1.5 shadow-sm transition-colors">
            <span class="material-symbols-outlined text-sm">add</span> New Request
        </button>
    </div>

    <!-- Cards Grid -->
    <div class="grid grid-cols-1 md:grid-cols-3 gap-4" id="cardsGrid">
        <?php foreach ($requests as $r): 
            $is_urgent = strtolower($r['priority']) === 'urgent';
            $is_completed = strtolower($r['status']) === 'completed';
        ?>
            <div class="request-card bg-white p-5 rounded-xl border <?php echo $is_urgent ? 'border-red-200 shadow-sm md:col-span-2 bg-red-50/10' : 'border-gray-100 shadow-sm'; ?>"
                 data-code="<?php echo strtolower($r['req_code']); ?>"
                 data-email="<?php echo strtolower($r['email']); ?>"
                 data-type="<?php echo $r['request_type']; ?>"
                 data-priority="<?php echo $r['priority']; ?>">
                
                <?php if ($is_urgent): ?>
                    <!-- Urgent Card Design -->
                    <div class="flex justify-between items-start mb-3">
                        <span class="px-2.5 py-0.5 rounded-full text-xs font-medium bg-red-100 text-red-700">
                            Priority: Urgent
                        </span>
                        <div class="text-right">
                            <span class="text-xs font-semibold text-red-600 block">Today</span>
                            <span class="text-[10px] text-gray-400">Awaiting Legal Clearance</span>
                        </div>
                    </div>

                    <h3 class="text-base font-bold text-gray-800 mb-0.5"><?php echo htmlspecialchars($r['req_code']); ?> (<?php echo htmlspecialchars($r['request_type']); ?>)</h3>
                    <p class="text-xs text-gray-500 mb-4"><?php echo htmlspecialchars($r['email']); ?></p>

                    <div class="space-y-1.5 mb-4">
                        <div class="flex justify-between text-xs font-medium text-gray-600">
                            <span><?php echo htmlspecialchars($r['status']); ?></span>
                            <span><?php echo $r['progress']; ?>%</span>
                        </div>
                        <div class="w-full bg-gray-200 rounded-full h-2 overflow-hidden flex">
                            <div class="bg-red-500 h-2 rounded-full" style="width: <?php echo $r['progress']; ?>%"></div>
                        </div>
                    </div>

                    <div class="flex justify-between items-center pt-2 border-t border-gray-100">
                        <div class="flex items-center gap-1 text-xs text-red-600 font-medium">
                            <span class="material-symbols-outlined text-sm">warning</span>
                            Immediate action required
                        </div>
                        <a href="index.php?page=data-requests&action_type=escalate&req_id=<?php echo $r['id']; ?>" class="bg-red-600 hover:bg-red-700 text-white font-medium text-xs px-4 py-2 rounded-lg transition-colors">
                            Escalate
                        </a>
                    </div>

                <?php else: ?>
                    <!-- Regular Card Design -->
                    <div class="flex justify-between items-start mb-2">
                        <span class="px-2 py-0.5 rounded-full text-[11px] font-medium bg-blue-50 text-blue-700">
                            <?php echo htmlspecialchars($r['request_type']); ?>
                        </span>
                        <?php if ($is_completed): ?>
                            <span class="flex items-center gap-1 text-xs text-green-600 font-medium">
                                <span class="material-symbols-outlined text-base">check_circle</span>
                                Done <?php echo htmlspecialchars($r['due_date']); ?>
                            </span>
                        <?php else: ?>
                            <div class="text-right">
                                <span class="text-xs font-bold text-red-600 block"><?php echo htmlspecialchars($r['due_date']); ?> Left</span>
                                <span class="text-[10px] text-gray-400">Due Date</span>
                            </div>
                        <?php endif; ?>
                    </div>

                    <h3 class="text-base font-bold text-gray-800"><?php echo htmlspecialchars($r['req_code']); ?></h3>
                    <p class="text-xs text-gray-500 mb-4"><?php echo htmlspecialchars($r['email']); ?></p>

                    <div class="space-y-1.5 mb-4">
                        <div class="flex justify-between text-xs font-medium text-gray-600">
                            <span><?php echo htmlspecialchars($r['status']); ?></span>
                            <span><?php echo $r['progress']; ?>%</span>
                        </div>
                        <div class="w-full bg-gray-100 rounded-full h-1.5">
                            <div class="<?php echo $is_completed ? 'bg-blue-600' : ($r['progress'] > 50 ? 'bg-red-500' : 'bg-blue-500'); ?> h-1.5 rounded-full" style="width: <?php echo $r['progress']; ?>%"></div>
                        </div>
                    </div>

                    <div class="flex justify-between items-center pt-2 border-t border-gray-100 text-xs">
                        <span class="w-6 h-6 rounded-full bg-blue-600 text-white flex items-center justify-center font-bold text-[10px]">
                            <?php echo strtoupper(substr($r['email'], 0, 2)); ?>
                        </span>
                        <?php if ($is_completed): ?>
                            <a href="index.php?page=data-requests&action_type=archive&req_id=<?php echo $r['id']; ?>" class="text-gray-500 hover:text-gray-700 flex items-center gap-1 font-medium">
                                Archive <span class="material-symbols-outlined text-sm">archive</span>
                            </a>
                        <?php else: ?>
                            <a href="javascript:void(0)" onclick="alert('Viewing details for <?php echo $r['req_code']; ?>')" class="text-blue-600 hover:underline flex items-center gap-0.5 font-medium">
                                Details <span class="material-symbols-outlined text-sm">chevron_right</span>
                            </a>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>
            </div>
        <?php endforeach; ?>
    </div>
</div>

<!-- New Request Modal -->
<div id="newRequestModal" class="fixed inset-0 bg-black/50 backdrop-blur-sm hidden items-center justify-center z-50">
    <div class="bg-white p-6 rounded-2xl shadow-xl w-full max-w-md border border-gray-100">
        <div class="flex justify-between items-center mb-4">
            <h2 class="text-lg font-bold text-gray-800">Submit New Request</h2>
            <button onclick="toggleModal(false)" class="text-gray-400 hover:text-gray-600">
                <span class="material-symbols-outlined">close</span>
            </button>
        </div>

        <form method="POST" action="index.php?page=data-requests" class="space-y-4">
            <input type="hidden" name="action" value="create_request">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'] ?? '') ?>">

            <div>
                <label class="block text-xs font-semibold text-gray-600 mb-1">Subject Email Address</label>
                <input type="email" name="email" required placeholder="user@domain.com" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:outline-none focus:border-blue-500">
            </div>

            <div>
                <label class="block text-xs font-semibold text-gray-600 mb-1">Request Type</label>
                <select name="request_type" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:outline-none focus:border-blue-500">
                    <option value="Access">Access (DSAR)</option>
                    <option value="Deletion">Deletion (Right to be Forgotten)</option>
                    <option value="Portability">Data Portability</option>
                    <option value="Rectification">Rectification</option>
                </select>
            </div>

            <div>
                <label class="block text-xs font-semibold text-gray-600 mb-1">Priority</label>
                <select name="priority" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:outline-none focus:border-blue-500">
                    <option value="Medium">Medium</option>
                    <option value="High">High</option>
                    <option value="Urgent">Urgent</option>
                    <option value="Low">Low</option>
                </select>
            </div>

            <div class="flex justify-end gap-3 pt-3">
                <button type="button" onclick="toggleModal(false)" class="px-4 py-2 border border-gray-300 rounded-lg text-xs font-medium text-gray-600 hover:bg-gray-50">Cancel</button>
                <button type="submit" class="px-4 py-2 bg-blue-600 hover:bg-blue-700 text-white rounded-lg text-xs font-medium shadow-sm">Submit Request</button>
            </div>
        </form>
    </div>
</div>

<script>
function toggleModal(show) {
    const modal = document.getElementById('newRequestModal');
    if (show) {
        modal.classList.remove('hidden');
        modal.classList.add('flex');
    } else {
        modal.classList.add('hidden');
        modal.classList.remove('flex');
    }
}

function filterCards() {
    const searchVal = document.getElementById('searchInput').value.toLowerCase();
    const typeVal = document.getElementById('typeFilter').value;
    const priorityVal = document.getElementById('priorityFilter').value;
    const cards = document.querySelectorAll('.request-card');

    cards.forEach(card => {
        const code = card.getAttribute('data-code');
        const email = card.getAttribute('data-email');
        const type = card.getAttribute('data-type');
        const priority = card.getAttribute('data-priority');

        const matchesSearch = code.includes(searchVal) || email.includes(searchVal);
        const matchesType = (typeVal === 'All') || (type === typeVal);
        const matchesPriority = (priorityVal === 'All') || (priority === priorityVal);

        if (matchesSearch && matchesType && matchesPriority) {
            card.style.display = 'block';
        } else {
            card.style.display = 'none';
        }
    });
}
</script>