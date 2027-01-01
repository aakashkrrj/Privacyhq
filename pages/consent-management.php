<?php
// pages/consent-management.php

// 1. Database Connection check (MySQLi Compatible)
if (!isset($conn) && !isset($pdo)) {
    if (file_exists(__DIR__ . '/../includes/db.php')) {
        require_once __DIR__ . '/../includes/db.php';
    }
}

// Ensure $conn is the active MySQLi connection variable
if (!isset($conn) && isset($pdo) && $pdo instanceof mysqli) {
    $conn = $pdo;
}

$csrfToken = htmlspecialchars($_SESSION['csrf_token'] ?? '');

$message = '';
$error = '';

// Legacy fallback handlers have been removed to secure the module against CSRF.
// The modern JS frontend consumes the secured API endpoints instead.
$consents = [];
?>

<div class="space-y-6">
    <!-- Header -->
    <div class="flex flex-wrap items-center justify-between gap-4">
        <div>
            <h1 class="text-2xl font-bold text-gray-800 flex items-center gap-2">
                <span class="material-symbols-outlined text-green-600">check_circle</span>
                Consent Management (DPDP SL-03)
            </h1>
            <p class="text-sm text-gray-500">Capture, audit, localize, and revoke granular consent preferences across digital properties.</p>
        </div>
        <div class="flex flex-wrap gap-2">
            <a href="public/consent-preference.php" target="_blank" class="px-3 py-2 text-xs font-medium bg-indigo-50 text-indigo-700 border border-indigo-200 rounded-lg hover:bg-indigo-100 flex items-center gap-1">
                <span class="material-symbols-outlined text-sm">open_in_new</span> Citizen Consent Portal
            </a>
            <a href="index.php?page=dpo-dashboard" class="px-3 py-2 text-xs font-medium bg-emerald-50 text-emerald-700 border border-emerald-200 rounded-lg hover:bg-emerald-100 flex items-center gap-1">
                <span class="material-symbols-outlined text-sm">monitoring</span> DPO Analytics
            </a>
        </div>
    </div>

    <!-- Alerts -->
    <?php if ($message): ?>
        <div class="p-4 mb-4 text-sm text-green-800 rounded-lg bg-green-50 border border-green-200"><?php echo htmlspecialchars($message); ?></div>
    <?php endif; ?>
    <?php if ($error): ?>
        <div class="p-4 mb-4 text-sm text-red-800 rounded-lg bg-red-50 border border-red-200"><?php echo htmlspecialchars($error); ?></div>
    <?php endif; ?>
    <div id="jsAlertBox" class="hidden p-4 mb-4 text-sm rounded-lg border"></div>

    <!-- ================= KPI CARDS ================= -->
    <div class="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-4 gap-5 mb-6">
        <div class="bg-white rounded-xl shadow-sm border border-gray-100 p-5">
            <p class="text-sm text-gray-500">Total Consents</p>
            <h2 id="kpi-total" class="text-3xl font-bold text-blue-600 mt-2">0</h2>
        </div>

        <div class="bg-white rounded-xl shadow-sm border border-gray-100 p-5">
            <p class="text-sm text-gray-500">Granted</p>
            <h2 id="kpi-granted" class="text-3xl font-bold text-green-600 mt-2">0</h2>
        </div>

        <div class="bg-white rounded-xl shadow-sm border border-gray-100 p-5">
            <p class="text-sm text-gray-500">Revoked</p>
            <h2 id="kpi-revoked" class="text-3xl font-bold text-red-600 mt-2">0</h2>
        </div>

        <div class="bg-white rounded-xl shadow-sm border border-gray-100 p-5">
            <p class="text-sm text-gray-500">Pending / Guardian</p>
            <h2 id="kpi-pending" class="text-3xl font-bold text-amber-500 mt-2">0</h2>
        </div>
    </div>

    <!-- ================= SEARCH & FILTER ================= -->
    <div class="bg-white rounded-xl shadow-sm border border-gray-100 p-6 mb-6">
        <h2 class="text-md font-semibold text-gray-700 mb-5">Search & Filter Consents</h2>
        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-5 gap-4">
            <input
                type="text"
                id="filter-search"
                placeholder="Search User..."
                class="border border-gray-300 rounded-lg px-3 py-2 text-sm focus:border-blue-500 focus:outline-none">

            <select id="filter-category" class="border border-gray-300 rounded-lg px-3 py-2 text-sm">
                <option value="">All Categories</option>
                <option value="Marketing Emails">Marketing Emails</option>
                <option value="Analytics Cookies">Analytics Cookies</option>
                <option value="Third-party Sharing">Third-party Sharing</option>
                <option value="Terms of Service">Terms of Service</option>
            </select>

            <select id="filter-status" class="border border-gray-300 rounded-lg px-3 py-2 text-sm">
                <option value="">All Status</option>
                <option value="opt_in">Granted</option>
                <option value="opt_out">Pending</option>
                <option value="pending_verification">Pending Guardian</option>
                <option value="withdrawn">Revoked</option>
                <option value="expired">Expired</option>
                <option value="rejected">Rejected</option>
            </select>

            <input
                type="date"
                id="filter-date"
                class="border border-gray-300 rounded-lg px-3 py-2 text-sm">

            <button
                id="btn-search"
                class="bg-blue-600 hover:bg-blue-700 text-white rounded-lg px-4 py-2 text-sm font-medium transition">
                Search
            </button>
        </div>
    </div>

    <!-- ================= CONSENT ANALYTICS ================= -->
    <div class="grid grid-cols-1 lg:grid-cols-2 gap-6 mb-6">
        <div class="bg-white rounded-xl shadow-sm border border-gray-100 p-6">
            <h2 class="font-semibold text-gray-700 mb-5">Consent Distribution</h2>
            <div class="space-y-5">
                <div>
                    <div class="flex justify-between text-sm mb-1">
                        <span>Granted</span>
                        <span id="dist-granted-pct">74%</span>
                    </div>
                    <div class="w-full h-2 bg-gray-200 rounded-full">
                        <div id="dist-granted-bar" class="h-2 rounded-full bg-green-500 w-3/4"></div>
                    </div>
                </div>

                <div>
                    <div class="flex justify-between text-sm mb-1">
                        <span>Revoked</span>
                        <span id="dist-revoked-pct">18%</span>
                    </div>
                    <div class="w-full h-2 bg-gray-200 rounded-full">
                        <div id="dist-revoked-bar" class="h-2 rounded-full bg-red-500" style="width:18%"></div>
                    </div>
                </div>

                <div>
                    <div class="flex justify-between text-sm mb-1">
                        <span>Pending</span>
                        <span id="dist-pending-pct">8%</span>
                    </div>
                    <div class="w-full h-2 bg-gray-200 rounded-full">
                        <div id="dist-pending-bar" class="h-2 rounded-full bg-yellow-400" style="width:8%"></div>
                    </div>
                </div>
            </div>
        </div>

        <div class="bg-white rounded-xl shadow-sm border border-gray-100 p-6">
            <h2 class="font-semibold text-gray-700 mb-5">Consent Health</h2>
            <div class="grid grid-cols-2 gap-4">
                <div class="bg-green-50 rounded-lg p-4">
                    <p class="text-sm text-gray-500">Opt-In Rate</p>
                    <h3 id="health-compliance" class="text-2xl font-bold text-green-600 mt-2">0%</h3>
                </div>

                <div class="bg-blue-50 rounded-lg p-4">
                    <p class="text-sm text-gray-500">Active Purposes</p>
                    <h3 id="health-categories" class="text-2xl font-bold text-blue-600 mt-2">0</h3>
                </div>

                <div class="bg-yellow-50 rounded-lg p-4">
                    <p class="text-sm text-gray-500">Pending Verification</p>
                    <h3 id="health-pending" class="text-2xl font-bold text-yellow-600 mt-2">0</h3>
                </div>

                <div class="bg-red-50 rounded-lg p-4">
                    <p class="text-sm text-gray-500">Revoked Today</p>
                    <h3 id="health-revoked" class="text-2xl font-bold text-red-600 mt-2">0</h3>
                </div>
            </div>
        </div>
    </div>

    <!-- Consent Activity Log Table -->
    <div class="bg-white rounded-xl shadow-sm border border-gray-100 overflow-hidden">
        <div class="p-4 border-b border-gray-100">
            <h2 class="text-md font-semibold text-gray-700">Consent Activity Log</h2>
        </div>
        <div class="overflow-x-auto">
            <table class="w-full text-sm text-left text-gray-600">
                <thead class="text-xs text-gray-700 uppercase bg-gray-50 border-b border-gray-100">
                    <tr>
                        <th class="px-6 py-3">User Identifier</th>
                        <th class="px-6 py-3">Category</th>
                        <th class="px-6 py-3">Status</th>
                        <th class="px-6 py-3">Captured At</th>
                        <th class="px-6 py-3 text-right">Action</th>
                    </tr>
                </thead>
                <tbody id="consentTableBody">
                    <?php if (empty($consents)): ?>
                        <tr>
                            <td colspan="5" class="px-6 py-8 text-center text-gray-400">No consent records found.</td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($consents as $c): ?>
                            <tr class="border-b border-gray-50 hover:bg-gray-50/50">
                                <td class="px-6 py-4 font-medium text-gray-900"><?php echo htmlspecialchars($c['user_identifier']); ?></td>
                                <td class="px-6 py-4"><?php echo htmlspecialchars($c['category']); ?></td>
                                <td class="px-6 py-4">
                                    <span class="px-2 py-1 text-xs rounded-full font-medium <?php 
                                        echo $c['status'] === 'Granted' ? 'bg-green-100 text-green-700' : 
                                            ($c['status'] === 'Revoked' ? 'bg-red-100 text-red-700' : 'bg-yellow-100 text-yellow-700'); 
                                    ?>">
                                        <?php echo htmlspecialchars($c['status']); ?>
                                    </span>
                                </td>
                                <td class="px-6 py-4 text-xs text-gray-500"><?php echo htmlspecialchars($c['captured_at']); ?></td>
                                <td class="px-6 py-4 text-right">
                                    <?php if ($c['status'] !== 'Revoked'): ?>
                                        <a href="index.php?page=consent&revoke_id=<?php echo $c['id']; ?>" class="text-xs text-red-600 hover:underline">Revoke</a>
                                    <?php else: ?>
                                        <span class="text-xs text-gray-400">N/A</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
        <div id="consentPagination" class="px-6 py-4 bg-gray-50 border-t border-gray-100 flex items-center justify-between">
            <!-- Dynamic pagination will load here -->
        </div>
    </div>

    <!-- ================= CONSENT CATEGORIES ================= -->
    <div class="bg-white rounded-xl shadow-sm border border-gray-100 p-6 mt-6">
        <h2 class="text-md font-semibold text-gray-700 mb-5">Consent Purposes Overview</h2>
        <div id="purposeBreakdownContainer" class="space-y-4">
            <p class="text-xs text-gray-400">Loading live purpose distribution...</p>
        </div>
    </div>

    <!-- ================= RECENT CONSENT EVENTS ================= -->
    <div class="bg-white rounded-xl shadow-sm border border-gray-100 p-6 mt-6">
        <h2 class="text-md font-semibold text-gray-700 mb-5">Recent Consent Events</h2>
        <div id="recentEventsList" class="space-y-4">
            <p class="text-xs text-gray-400">Loading recent consent activity...</p>
        </div>
    </div>

    <!-- ================= QUICK ACTIONS ================= -->
    <div class="bg-white rounded-xl shadow-sm border border-gray-100 p-6 mt-6">
        <h2 class="text-md font-semibold text-gray-700 mb-5">Quick Actions</h2>
        <div class="grid grid-cols-2 md:grid-cols-5 gap-4">
            <button id="btn-record-consent" class="bg-emerald-600 hover:bg-emerald-700 text-white py-3 rounded-lg font-medium transition">
                + Record Consent
            </button>

            <button id="btn-export-log" class="bg-blue-600 hover:bg-blue-700 text-white py-3 rounded-lg font-medium transition flex items-center justify-center gap-1">
                <span class="material-symbols-outlined text-sm">csv</span> Export CSV
            </button>

            <button id="btn-export-excel" class="bg-teal-600 hover:bg-teal-700 text-white py-3 rounded-lg font-medium transition flex items-center justify-center gap-1">
                <span class="material-symbols-outlined text-sm">table_chart</span> Export Excel
            </button>

            <button id="btn-generate-report" class="bg-purple-600 hover:bg-purple-700 text-white py-3 rounded-lg font-medium transition flex items-center justify-center gap-1">
                <span class="material-symbols-outlined text-sm">description</span> Report
            </button>

            <button id="btn-import-csv" class="bg-orange-500 hover:bg-orange-600 text-white py-3 rounded-lg font-medium transition flex items-center justify-center gap-1">
                <span class="material-symbols-outlined text-sm">upload_file</span> Import CSV
            </button>
        </div>
    </div>

    <!-- ================= SL-03 GOVERNANCE WORKSPACE (PURPOSES, NOTICES, i18n, GUARDIAN, MANAGERS) ================= -->
    <div class="bg-white rounded-xl shadow-sm border border-gray-100 p-6 mt-6">
        <div class="flex flex-wrap items-center justify-between gap-3 border-b border-gray-100 pb-4 mb-4">
            <div>
                <h2 class="text-md font-semibold text-gray-800">SL-03 DPDP Consent Governance Studio</h2>
                <p class="text-xs text-gray-500">Manage granular purposes, versioned notices, 22-language translations, minor guardian verifications & Consent Managers.</p>
            </div>
            <div class="flex flex-wrap gap-2" id="sl03Tabs">
                <button type="button" data-sl03-tab="purposes" class="sl03-tab-btn px-3 py-1.5 text-xs font-medium rounded-lg bg-blue-600 text-white">Purposes</button>
                <button type="button" data-sl03-tab="notices" class="sl03-tab-btn px-3 py-1.5 text-xs font-medium rounded-lg bg-gray-100 text-gray-700 hover:bg-gray-200">Notices (Rule 3)</button>
                <button type="button" data-sl03-tab="translations" class="sl03-tab-btn px-3 py-1.5 text-xs font-medium rounded-lg bg-gray-100 text-gray-700 hover:bg-gray-200">22 Languages</button>
                <button type="button" data-sl03-tab="guardian" class="sl03-tab-btn px-3 py-1.5 text-xs font-medium rounded-lg bg-gray-100 text-gray-700 hover:bg-gray-200">Parental / Guardian</button>
                <button type="button" data-sl03-tab="managers" class="sl03-tab-btn px-3 py-1.5 text-xs font-medium rounded-lg bg-gray-100 text-gray-700 hover:bg-gray-200">Consent Managers</button>
            </div>
        </div>

        <!-- Tab: Purposes -->
        <div id="sl03-panel-purposes" class="sl03-panel space-y-4">
            <form id="createPurposeForm" class="grid grid-cols-1 md:grid-cols-6 gap-3 bg-gray-50 p-4 rounded-lg border">
                <input type="text" name="purpose_name" required placeholder="Purpose Name" class="px-3 py-2 border rounded-lg text-xs">
                <input type="text" name="purpose_code" placeholder="Code (optional)" class="px-3 py-2 border rounded-lg text-xs">
                <input type="text" name="personal_data_categories" placeholder="Data Categories (e.g. Email, Name)" class="px-3 py-2 border rounded-lg text-xs">
                <input type="number" name="retention_days" value="365" min="1" placeholder="Retention Days" class="px-3 py-2 border rounded-lg text-xs">
                <label class="flex items-center gap-2 text-xs text-gray-700 px-2">
                    <input type="checkbox" name="is_essential" value="1"> Essential
                </label>
                <button type="submit" class="bg-blue-600 hover:bg-blue-700 text-white rounded-lg px-3 py-2 text-xs font-medium">+ Add Purpose</button>
                <input type="text" name="processing_description" placeholder="Detailed processing purpose description shown to citizen..." class="md:col-span-6 px-3 py-2 border rounded-lg text-xs">
            </form>
            <div id="purposesListBox" class="overflow-x-auto text-xs text-gray-600">Loading purposes...</div>
        </div>

        <!-- Tab: Notices -->
        <div id="sl03-panel-notices" class="sl03-panel hidden space-y-4">
            <form id="createNoticeForm" class="grid grid-cols-1 md:grid-cols-4 gap-3 bg-gray-50 p-4 rounded-lg border">
                <input type="text" name="notice_code" required placeholder="Notice Code (e.g. DPDP-WEB-01)" class="px-3 py-2 border rounded-lg text-xs">
                <input type="text" name="version" value="1.0" required placeholder="Version (1.0)" class="px-3 py-2 border rounded-lg text-xs">
                <input type="text" name="title" required placeholder="Notice Title" class="px-3 py-2 border rounded-lg text-xs">
                <input type="email" name="dpo_contact_email" value="dpo@privacyhq.local" placeholder="DPO Contact Email" class="px-3 py-2 border rounded-lg text-xs">
                <textarea name="summary_text" rows="2" required placeholder="Rule 3 clear, plain-language consent notice text..." class="md:col-span-3 px-3 py-2 border rounded-lg text-xs"></textarea>
                <div class="flex flex-col gap-2">
                    <select name="status" class="px-3 py-2 border rounded-lg text-xs">
                        <option value="published">Publish Immediately</option>
                        <option value="draft">Save as Draft</option>
                    </select>
                    <button type="submit" class="bg-indigo-600 hover:bg-indigo-700 text-white rounded-lg px-3 py-2 text-xs font-medium">Create Notice</button>
                </div>
                <div class="md:col-span-4 border-t border-gray-200 pt-3">
                    <div class="flex items-center justify-between mb-1.5">
                        <label class="text-xs font-semibold text-gray-700">Linked Active Consent Purposes <span class="text-red-500">*</span></label>
                        <span class="text-[11px] text-gray-500">Required when publishing (at least one active purpose)</span>
                    </div>
                    <div id="noticePurposeChecklist" class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-2 text-xs text-gray-700">
                        <span class="text-gray-400">Loading active purposes...</span>
                    </div>
                </div>
            </form>
            <div id="noticesListBox" class="overflow-x-auto text-xs text-gray-600">Loading notices...</div>
        </div>

        <!-- Tab: 22-Language Translations -->
        <div id="sl03-panel-translations" class="sl03-panel hidden space-y-4">
            <form id="saveTranslationForm" class="grid grid-cols-1 md:grid-cols-5 gap-3 bg-gray-50 p-4 rounded-lg border">
                <select name="entity_type" class="px-3 py-2 border rounded-lg text-xs">
                    <option value="notice">Consent Notice</option>
                    <option value="purpose">Consent Purpose</option>
                </select>
                <input type="number" name="entity_id" min="1" value="1" required placeholder="Entity ID" class="px-3 py-2 border rounded-lg text-xs">
                <select name="language_code" id="translationLanguageSelect" class="px-3 py-2 border rounded-lg text-xs">
                    <option value="hi">Hindi (हिन्दी)</option>
                </select>
                <input type="text" name="version" value="1.0" placeholder="Version" class="px-3 py-2 border rounded-lg text-xs">
                <button type="submit" class="bg-emerald-600 hover:bg-emerald-700 text-white rounded-lg px-3 py-2 text-xs font-medium">Save Pending Translation</button>
                <input type="text" name="title" required placeholder="Localized Title" class="md:col-span-2 px-3 py-2 border rounded-lg text-xs">
                <input type="text" name="summary_text" placeholder="Localized Notice / Purpose Summary" class="md:col-span-3 px-3 py-2 border rounded-lg text-xs">
            </form>
            <div class="flex flex-wrap items-center justify-between gap-2 text-xs">
                <span class="text-gray-500">Unapproved translations remain marked <strong>Pending Review</strong> and will never display as legally approved until explicitly approved.</span>
                <a href="backend/api/consent/translations.php?export=csv&lang=hi" class="px-3 py-1.5 bg-gray-100 hover:bg-gray-200 rounded border text-gray-700 font-medium">Export Hindi CSV</a>
            </div>
            <div id="translationsListBox" class="overflow-x-auto text-xs text-gray-600">Loading translations...</div>
        </div>

        <!-- Tab: Parental / Guardian -->
        <div id="sl03-panel-guardian" class="sl03-panel hidden space-y-4">
            <div class="text-xs text-gray-500"><span class="px-1.5 py-0.5 rounded bg-amber-100 text-amber-800 font-semibold mr-1">DEMO / SANDBOX</span> Verifiable Parental / Guardian Consent Log (UIDAI / DigiLocker fail-closed adapters &amp; local Sandbox Adapter — zero raw Aadhaar stored).</div>
            <div id="guardianVerificationsBox" class="overflow-x-auto text-xs text-gray-600">Loading guardian verifications...</div>
        </div>

        <!-- Tab: Consent Managers -->
        <div id="sl03-panel-managers" class="sl03-panel hidden space-y-4">
            <div class="text-xs text-amber-800 bg-amber-50 border border-amber-200 px-3 py-2 rounded-lg"><strong>DEMO / SANDBOX Interoperability Mode:</strong> Consent Manager onboarding and artefact sync simulate DPBI interoperability locally until external agency credentials are provisioned.</div>
            <form id="registerManagerForm" class="grid grid-cols-1 md:grid-cols-5 gap-3 bg-gray-50 p-4 rounded-lg border">
                <input type="text" name="manager_name" required placeholder="Consent Manager Name" class="px-3 py-2 border rounded-lg text-xs">
                <input type="text" name="registration_id" required placeholder="DPBI Reg ID (e.g. DPBI-CM-001)" class="px-3 py-2 border rounded-lg text-xs">
                <input type="url" name="api_base_url" placeholder="https://cm-gateway.example.in/api" class="px-3 py-2 border rounded-lg text-xs">
                <select name="environment_mode" class="px-3 py-2 border rounded-lg text-xs">
                    <option value="sandbox">Sandbox</option>
                    <option value="production">Production</option>
                </select>
                <button type="submit" class="bg-purple-600 hover:bg-purple-700 text-white rounded-lg px-3 py-2 text-xs font-medium">Register Manager</button>
            </form>
            <div id="consentManagersBox" class="overflow-x-auto text-xs text-gray-600">Loading Consent Managers...</div>
        </div>
    </div>
</div>

<!-- Modal: Record Consent -->
<div id="recordConsentModal" class="hidden fixed inset-0 bg-gray-900 bg-opacity-50 flex items-center justify-center z-50 p-4">
    <div class="bg-white rounded-xl p-6 w-full max-w-lg shadow-xl relative">
        <button id="closeConsentModalBtn" class="absolute top-4 right-4 text-gray-400 hover:text-gray-600 font-bold text-xl">&times;</button>
        <h2 class="text-lg font-bold text-gray-800 mb-4">+ Record User Consent</h2>
        
        <form id="recordConsentForm" class="space-y-4">
            <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>">
            
            <div>
                <label class="block text-xs font-medium text-gray-600 mb-1">User Identifier (Email / ID)</label>
                <input type="text" name="user_identifier" required placeholder="user@example.com" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:outline-none focus:border-blue-500">
            </div>

            <div>
                <label class="block text-xs font-medium text-gray-600 mb-1">Consent Category</label>
                <select name="category" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:outline-none focus:border-blue-500">
                    <option value="Marketing Emails">Marketing Emails</option>
                    <option value="Analytics Cookies">Analytics Cookies</option>
                    <option value="Third-party Sharing">Third-party Sharing</option>
                    <option value="Terms of Service">Terms of Service</option>
                </select>
            </div>

            <div>
                <label class="block text-xs font-medium text-gray-600 mb-1">Initial Status</label>
                <select name="status" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:outline-none focus:border-blue-500">
                    <option value="Granted">Granted</option>
                    <option value="Revoked">Revoked</option>
                    <option value="Pending">Pending</option>
                </select>
            </div>

            <div>
                <label class="block text-xs font-medium text-gray-600 mb-1">Collection Method</label>
                <select name="collection_method" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:outline-none focus:border-blue-500">
                    <option value="web_portal">Web Portal</option>
                    <option value="mobile_app">Mobile App</option>
                    <option value="api">API Integration</option>
                    <option value="crm">CRM Platform</option>
                </select>
            </div>

            <div>
                <label class="block text-xs font-medium text-gray-600 mb-1">Expiration Date (Optional)</label>
                <input type="date" name="expires_at" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:outline-none focus:border-blue-500">
            </div>

            <div class="flex justify-end gap-3 pt-4 border-t">
                <button type="button" id="cancelConsentModalBtn" class="px-4 py-2 text-sm font-medium text-gray-700 bg-white border border-gray-300 rounded-lg hover:bg-gray-50">Cancel</button>
                <button type="submit" class="px-4 py-2 text-sm font-medium text-white bg-emerald-600 rounded-lg hover:bg-emerald-700">Save Consent</button>
            </div>
        </form>
    </div>
</div>

<!-- Modal: Import CSV -->
<div id="importCsvModal" class="hidden fixed inset-0 bg-gray-900 bg-opacity-50 flex items-center justify-center z-50 p-4">
    <div class="bg-white rounded-xl p-6 w-full max-w-lg shadow-xl relative">
        <button id="closeImportModalBtn" class="absolute top-4 right-4 text-gray-400 hover:text-gray-600 font-bold text-xl">&times;</button>
        <h2 class="text-lg font-bold text-gray-800 mb-4">Import Consent CSV</h2>
        
        <form id="importCsvForm" class="space-y-4" enctype="multipart/form-data">
            <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>">
            
            <div>
                <label class="block text-xs font-medium text-gray-600 mb-2">Select CSV File</label>
                <input type="file" name="csv_file" accept=".csv" required class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:outline-none focus:border-blue-500">
                <p class="text-xs text-gray-400 mt-2">
                    Expected columns: <code>user_identifier</code> (or <code>email</code>), <code>category</code> (or <code>consent_category</code>), <code>status</code>.
                </p>
            </div>

            <div id="importResults" class="hidden max-h-40 overflow-y-auto p-3 text-xs bg-gray-50 border rounded-lg space-y-1"></div>

            <div class="flex justify-end gap-3 pt-4 border-t">
                <button type="button" id="cancelImportModalBtn" class="px-4 py-2 text-sm font-medium text-gray-700 bg-white border border-gray-300 rounded-lg hover:bg-gray-50">Cancel</button>
                <button type="submit" class="px-4 py-2 text-sm font-medium text-white bg-orange-500 hover:bg-orange-600">Upload & Import</button>
            </div>
        </form>
    </div>
</div>

<!-- Modal: Consent History Timeline -->
<div id="consentHistoryModal" class="hidden fixed inset-0 bg-gray-900 bg-opacity-50 flex items-center justify-center z-50 p-4">
    <div class="bg-white rounded-xl p-6 w-full max-w-lg shadow-xl relative max-h-[85vh] flex flex-col">
        <button id="closeHistoryModalBtn" class="absolute top-4 right-4 text-gray-400 hover:text-gray-600 font-bold text-xl">&times;</button>
        <h2 class="text-lg font-bold text-gray-800 mb-1 flex items-center gap-2">
            <span class="material-symbols-outlined text-blue-600">history</span>
            Consent Audit History
        </h2>
        <p id="historyModalSubtitle" class="text-xs text-gray-500 mb-4">Audit log timeline of status changes.</p>
        
        <div id="historyTimelineContainer" class="overflow-y-auto flex-1 pr-2 space-y-4">
            <!-- Dynamic timeline will load here -->
        </div>

        <div class="flex justify-end pt-4 border-t mt-4">
            <button type="button" id="cancelHistoryModalBtn" class="px-4 py-2 text-sm font-medium text-gray-700 bg-white border border-gray-300 rounded-lg hover:bg-gray-50">Close</button>
        </div>
    </div>
</div>

<!-- Modal: Modify Preference -->
<div id="modifyPreferenceModal" class="hidden fixed inset-0 bg-gray-900 bg-opacity-50 flex items-center justify-center z-50 p-4">
    <div class="bg-white rounded-xl p-6 w-full max-w-lg shadow-xl relative">
        <button type="button" id="closeModifyModalBtn" class="absolute top-4 right-4 text-gray-400 hover:text-gray-600 font-bold text-xl">&times;</button>
        <h2 class="text-lg font-bold text-gray-800 mb-1 flex items-center gap-2">
            <span class="material-symbols-outlined text-purple-600">edit_note</span>
            Modify Consent Preference
        </h2>
        <p id="modifyModalSubtitle" class="text-xs text-gray-500 mb-4">Update consent status with mandatory audit reason.</p>

        <form id="modifyPreferenceForm" class="space-y-4" novalidate>
            <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>">
            <input type="hidden" name="consent_id" id="modify_consent_id">

            <div id="modifyModalError" role="alert" class="hidden p-3 text-xs text-red-700 bg-red-50 border border-red-200 rounded-lg"></div>

            <div>
                <label class="block text-xs font-medium text-gray-600 mb-1">New Consent Status</label>
                <select name="status" id="modify_status" required class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:outline-none focus:border-blue-500">
                    <option value="Granted">Granted (Opt-In)</option>
                    <option value="Pending">Pending (Opt-Out)</option>
                    <option value="PendingVerification">Pending Guardian Verification</option>
                    <option value="Revoked">Revoked (Withdrawn)</option>
                    <option value="Expired">Expired</option>
                    <option value="Rejected">Rejected</option>
                </select>
            </div>

            <div>
                <label class="block text-xs font-medium text-gray-600 mb-1">Lawful Basis Retention Override (Optional on Withdrawal)</label>
                <input type="text" name="lawful_basis_override" id="modify_lawful_basis_override" placeholder="e.g., Statutory Tax / Audit Obligation" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-xs focus:outline-none focus:border-blue-500">
                <input type="text" name="retention_justification" id="modify_retention_justification" placeholder="Required justification if statutory retention continues after withdrawal..." class="w-full px-3 py-2 border border-gray-300 rounded-lg text-xs focus:outline-none focus:border-blue-500 mt-2">

            </div>

            <div>
                <label class="block text-xs font-medium text-gray-600 mb-1">Reason for Modification <span class="text-red-500">*</span></label>
                <textarea name="reason" id="modify_reason" required rows="3" placeholder="Specify why the consent preference is being updated..." class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:outline-none focus:border-blue-500"></textarea>
            </div>

            <div class="flex justify-end gap-3 pt-4 border-t">
                <button type="button" id="cancelModifyModalBtn" class="px-4 py-2 text-sm font-medium text-gray-700 bg-white border border-gray-300 rounded-lg hover:bg-gray-50">Cancel</button>
                <button type="submit" id="submitModifyModalBtn" class="px-4 py-2 text-sm font-medium text-white bg-purple-600 rounded-lg hover:bg-purple-700 disabled:opacity-50 disabled:cursor-not-allowed">Update Preference</button>
            </div>
        </form>
    </div>
</div>

<script>
    const G_CSRF_TOKEN = '<?= $csrfToken ?>';
</script>
<script src="assets/js/consent-management.js"></script>
