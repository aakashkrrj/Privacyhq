// assets/js/consent-management.js

let currentPage = 1;

function escapeHtml(text) {
    if (!text) return '';
    const map = { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;' };
    return String(text).replace(/[&<>"']/g, function(m) { return map[m]; });
}

function showAlert(message, type = 'success') {
    const alertBox = document.getElementById('jsAlertBox');
    if (!alertBox) return;
    alertBox.textContent = message;
    alertBox.className = 'p-4 mb-4 text-sm rounded-lg border block';
    if (type === 'success') {
        alertBox.classList.add('text-green-800', 'bg-green-50', 'border-green-200');
    } else {
        alertBox.classList.add('text-red-800', 'bg-red-50', 'border-red-200');
    }
    // Auto-scroll to top to see alert
    window.scrollTo({ top: 0, behavior: 'smooth' });
    setTimeout(() => {
        alertBox.classList.add('hidden');
        alertBox.classList.remove('block');
    }, 5000);
}

// Phase 1: Dynamic Dashboard & Record Consent
async function loadDashboard() {
    try {
        const res = await fetch('backend/api/consent/dashboard.php');
        const data = await res.json();
        if (data.success && data.data) {
            const metrics = data.data;
            document.getElementById('kpi-total').innerText = metrics.total || 0;
            document.getElementById('kpi-granted').innerText = metrics.active_consents || 0;
            document.getElementById('kpi-revoked').innerText = metrics.revoked_consents || 0;
            document.getElementById('kpi-pending').innerText = metrics.opt_outs || 0;

            // Health & live counts
            const pendingCount = (parseInt(metrics.opt_outs) || 0) + (parseInt(metrics.pending_verification) || 0);
            document.getElementById('kpi-pending').innerText = pendingCount;
            document.getElementById('health-compliance').innerText = metrics.opt_in_rate || '0%';
            const catEl = document.getElementById('health-categories');
            if (catEl && metrics.categories_count !== undefined) catEl.innerText = metrics.categories_count;
            const pendEl = document.getElementById('health-pending');
            if (pendEl) pendEl.innerText = pendingCount;
            const revEl = document.getElementById('health-revoked');
            if (revEl && metrics.revoked_today !== undefined) revEl.innerText = metrics.revoked_today;

            // Render dynamic purpose breakdown if available
            const pBox = document.getElementById('purposeBreakdownContainer');
            if (pBox && Array.isArray(metrics.by_purpose)) {
                if (metrics.by_purpose.length === 0) {
                    pBox.innerHTML = '<p class="text-xs text-gray-400">No purpose data available yet.</p>';
                } else {
                    const denom = parseInt(metrics.total) || 1;
                    pBox.innerHTML = metrics.by_purpose.map(p => {
                        const pct = Math.min(100, Math.round((parseInt(p.total || p.cnt || 0) / denom) * 100));
                        return `
                            <div>
                                <div class="flex justify-between text-sm mb-1">
                                    <span>${escapeHtml(p.purpose_name || 'Purpose')}</span>
                                    <span>${pct}% (${parseInt(p.granted || 0)} granted / ${parseInt(p.total || p.cnt || 0)} total)</span>
                                </div>
                                <div class="w-full h-2 bg-gray-200 rounded-full">
                                    <div class="h-2 bg-blue-500 rounded-full" style="width:${pct}%"></div>
                                </div>
                            </div>`;
                    }).join('');
                }
            }
            
            // Distribution percentages
            const total = parseInt(metrics.total) || 1;
            const grantedPct = Math.round((parseInt(metrics.active_consents) || 0) / total * 100);
            const revokedPct = Math.round((parseInt(metrics.revoked_consents) || 0) / total * 100);
            const pendingPct = Math.round((parseInt(metrics.opt_outs) || 0) / total * 100);

            document.getElementById('dist-granted-pct').innerText = grantedPct + '%';
            document.getElementById('dist-granted-bar').style.width = grantedPct + '%';

            document.getElementById('dist-revoked-pct').innerText = revokedPct + '%';
            document.getElementById('dist-revoked-bar').style.width = revokedPct + '%';

            document.getElementById('dist-pending-pct').innerText = pendingPct + '%';
            document.getElementById('dist-pending-bar').style.width = pendingPct + '%';
        }
    } catch (e) {
        console.error('Failed to load dashboard metrics', e);
    }
}

async function loadRecords() {
    const search = document.getElementById('filter-search').value;
    const status = document.getElementById('filter-status').value;
    const category = document.getElementById('filter-category').value;
    const date = document.getElementById('filter-date').value;

    const url = `backend/api/consent/list.php?p=${currentPage}&limit=${pageSize}&search=${encodeURIComponent(search)}&status=${encodeURIComponent(status)}&category=${encodeURIComponent(category)}&date=${encodeURIComponent(date)}`;
    
    try {
        const res = await fetch(url);
        const data = await res.json();
        const tbody = document.getElementById('consentTableBody');
        
        if (data.success && data.data) {
            tbody.innerHTML = '';
            const items = data.data.items || [];
            const total = data.data.total || 0;
            
            if (items.length === 0) {
                tbody.innerHTML = '<tr><td colspan="5" class="px-6 py-8 text-center text-gray-400">No consent records found.</td></tr>';
            } else {
                // Update recent events list dynamically too
                const recentList = document.getElementById('recentEventsList');
                if (recentList) recentList.innerHTML = '';

                    window.loadedConsentsMap = {};
                    let rowsHtml = '';
                    let recentHtml = '';
                    items.forEach((c, idx) => {
                        window.loadedConsentsMap[c.id] = c;
                        let statusLabel = 'Granted';
                        let statusClass = 'bg-green-100 text-green-700';
                        if (c.status === 'withdrawn') {
                            statusLabel = 'Revoked';
                            statusClass = 'bg-red-100 text-red-700';
                        } else if (c.status === 'opt_out') {
                            statusLabel = 'Pending';
                            statusClass = 'bg-yellow-100 text-yellow-700';
                        } else if (c.status === 'pending_verification') {
                            statusLabel = 'Pending Guardian';
                            statusClass = 'bg-amber-100 text-amber-800';
                        } else if (c.status === 'expired') {
                            statusLabel = 'Expired';
                            statusClass = 'bg-gray-100 text-gray-700';
                        } else if (c.status === 'rejected') {
                            statusLabel = 'Rejected';
                            statusClass = 'bg-rose-100 text-rose-700';
                        }

                        rowsHtml += `
                            <tr class="border-b border-gray-50 hover:bg-gray-50/50">
                                <td class="px-6 py-4 font-medium text-gray-900">${escapeHtml(c.subject_email)}</td>
                                <td class="px-6 py-4">${escapeHtml(c.category)}</td>
                                <td class="px-6 py-4">
                                    <span class="px-2 py-1 text-xs rounded-full font-medium ${statusClass}">
                                        ${statusLabel}
                                    </span>
                                </td>
                                <td class="px-6 py-4 text-xs text-gray-500">${escapeHtml(c.created_at)}</td>
                                <td class="px-6 py-4 text-right">
                                    <button type="button" onclick="viewConsentHistory(${c.id})" class="text-xs text-blue-600 hover:underline mr-2">History</button>
                                    <button type="button" onclick="openModifyPreferenceModal(${c.id}, event)" class="text-xs text-purple-600 hover:underline mr-2">Modify</button>
                                    ${c.status !== 'withdrawn' ?
                                        `<button type="button" onclick="revokeConsent(${c.id})" class="text-xs text-red-600 hover:underline">Revoke</button>` :
                                        `<span class="text-xs text-gray-400">Revoked</span>`}
                                </td>
                            </tr>
                        `;

                    // Populate recent events with first 4 items
                    if (recentList && idx < 4) {
                        let actionText = `${escapeHtml(c.subject_email)} granted ${escapeHtml(c.category)}`;
                        if (c.status === 'withdrawn') {
                            actionText = `${escapeHtml(c.subject_email)} revoked ${escapeHtml(c.category)}`;
                        } else if (c.status === 'opt_out') {
                            actionText = `${escapeHtml(c.subject_email)} pending ${escapeHtml(c.category)}`;
                        } else if (c.status === 'expired') {
                            actionText = `${escapeHtml(c.subject_email)} expired ${escapeHtml(c.category)}`;
                        }

                        recentHtml += `
                            <div class="flex flex-wrap sm:flex-nowrap justify-between items-start sm:items-center gap-2 border-b pb-3">
                                <div class="min-w-0 flex-1">
                                    <p class="font-medium text-gray-700 break-words">${actionText}</p>
                                    <p class="text-xs text-gray-500">${escapeHtml(c.created_at)}</p>
                                </div>
                                <span class="px-3 py-1 rounded-full text-xs shrink-0 ${statusClass}">${statusLabel}</span>
                            </div>
                        `;
                    }
                });
                    tbody.innerHTML = rowsHtml;
                    if (recentList) recentList.innerHTML = recentHtml;
            }

            // Pagination
            const totalPages = Math.ceil(total / pageSize) || 1;
            const startItem = total > 0 ? (currentPage - 1) * pageSize + 1 : 0;
            const endItem = Math.min(currentPage * pageSize, total);
            const paginationDiv = document.getElementById('consentPagination');

            if (paginationDiv) {
                let pageButtons = '';
                const maxButtons = 5;
                let startPage = Math.max(1, currentPage - 2);
                let endPage = Math.min(totalPages, startPage + maxButtons - 1);
                if (endPage - startPage < maxButtons - 1) {
                    startPage = Math.max(1, endPage - maxButtons + 1);
                }

                for (let i = startPage; i <= endPage; i++) {
                    const activeClass = i === currentPage ? 'bg-blue-600 text-white font-bold' : 'bg-white text-gray-700 hover:bg-gray-50';
                    pageButtons += `<button onclick="changePage(${i})" class="px-2.5 py-1 text-xs border rounded ${activeClass}">${i}</button>`;
                }

                paginationDiv.innerHTML = `
                    <div class="flex items-center gap-3 text-xs text-gray-500">
                        <span>Showing <b>${startItem}</b> - <b>${endItem}</b> of <b>${total}</b> records</span>
                        <div class="flex items-center gap-1">
                            <span>Per page:</span>
                            <select onchange="changePageSize(this.value)" class="border rounded px-1.5 py-0.5 text-xs bg-white focus:outline-none">
                                <option value="10" ${pageSize === 10 ? 'selected' : ''}>10</option>
                                <option value="25" ${pageSize === 25 ? 'selected' : ''}>25</option>
                                <option value="50" ${pageSize === 50 ? 'selected' : ''}>50</option>
                                <option value="100" ${pageSize === 100 ? 'selected' : ''}>100</option>
                            </select>
                        </div>
                    </div>
                    <div class="flex items-center gap-1.5">
                        <button onclick="changePage(${currentPage - 1})" ${currentPage === 1 ? 'disabled' : ''} class="px-2.5 py-1 text-xs border rounded bg-white text-gray-700 hover:bg-gray-50 disabled:opacity-50">Prev</button>
                        ${pageButtons}
                        <button onclick="changePage(${currentPage + 1})" ${currentPage === totalPages ? 'disabled' : ''} class="px-2.5 py-1 text-xs border rounded bg-white text-gray-700 hover:bg-gray-50 disabled:opacity-50">Next</button>
                    </div>
                `;
            }
        }
    } catch (e) {
        console.error('Failed to load records', e);
    }
}

let pageSize = 10;

function changePageSize(newSize) {
    pageSize = parseInt(newSize) || 10;
    currentPage = 1;
    loadRecords();
}

function changePage(page) {
    if (page < 1) return;
    currentPage = page;
    loadRecords();
}

async function revokeConsent(id) {
    if (!confirm("Are you sure you want to revoke this consent record?")) return;
    const fd = new FormData();
    fd.append('revoke_id', id);
    fd.append('csrf_token', G_CSRF_TOKEN);
    try {
        const res = await fetch('backend/api/consent/revoke.php', { method: 'POST', body: fd });
        const data = await res.json();
        if (data.success) {
            showAlert(data.message || 'Consent revoked successfully.');
            loadRecords();
            loadDashboard();
        } else {
            showAlert(data.message || 'Failed to revoke consent.', 'error');
        }
    } catch (e) {
        showAlert("Network error revoking consent.", 'error');
    }
}

// Modal Toggle Helpers
function openRecordConsentModal() {
    document.getElementById('recordConsentModal').classList.remove('hidden');
}

function closeRecordConsentModal() {
    document.getElementById('recordConsentModal').classList.add('hidden');
    document.getElementById('recordConsentForm').reset();
}

// Event Listeners Setup
document.addEventListener('DOMContentLoaded', () => {
    if (window.__consentManagementInitialized) return;
    window.__consentManagementInitialized = true;

    // Load initial data
    loadDashboard();
    loadRecords();
    initSl03Workspace();

    // Search action
    document.getElementById('btn-search').addEventListener('click', () => {
        currentPage = 1;
        loadRecords();
    });

    // Quick Action button triggers
    document.getElementById('btn-record-consent').addEventListener('click', openRecordConsentModal);
    document.getElementById('closeConsentModalBtn').addEventListener('click', closeRecordConsentModal);
    document.getElementById('cancelConsentModalBtn').addEventListener('click', closeRecordConsentModal);

    // Save Consent form submit
    document.getElementById('recordConsentForm').addEventListener('submit', async function(e) {
        e.preventDefault();
        const fd = new FormData(this);
        try {
            const res = await fetch('backend/api/consent/create.php', { method: 'POST', body: fd });
            const data = await res.json();
            if (data.success) {
                showAlert(data.message || 'Consent recorded successfully.');
                closeRecordConsentModal();
                loadRecords();
                loadDashboard();
            } else {
                alert(data.message || 'Failed to record consent.');
            }
        } catch (e) {
            alert('Network error recording consent.');
        }
    });

    // Phase 2: Export Log (CSV & Excel)
    document.getElementById('btn-export-log').addEventListener('click', () => {
        const search = document.getElementById('filter-search').value;
        const status = document.getElementById('filter-status').value;
        const category = document.getElementById('filter-category').value;
        const date = document.getElementById('filter-date').value;
        const url = `backend/api/consent/export.php?search=${encodeURIComponent(search)}&status=${encodeURIComponent(status)}&category=${encodeURIComponent(category)}&date=${encodeURIComponent(date)}`;
        window.location.href = url;
    });

    const btnExcel = document.getElementById('btn-export-excel');
    if (btnExcel) {
        btnExcel.addEventListener('click', () => {
            const search = document.getElementById('filter-search').value;
            const status = document.getElementById('filter-status').value;
            const category = document.getElementById('filter-category').value;
            const date = document.getElementById('filter-date').value;
            const url = `backend/api/consent/export-excel.php?search=${encodeURIComponent(search)}&status=${encodeURIComponent(status)}&category=${encodeURIComponent(category)}&date=${encodeURIComponent(date)}`;
            window.location.href = url;
        });
    }

    // Phase 3: Generate Report
    document.getElementById('btn-generate-report').addEventListener('click', () => {
        window.open('backend/api/consent/report.php', '_blank');
    });

    // Phase 4: Import CSV
    document.getElementById('btn-import-csv').addEventListener('click', () => {
        document.getElementById('importCsvModal').classList.remove('hidden');
    });
    document.getElementById('closeImportModalBtn').addEventListener('click', () => {
        document.getElementById('importCsvModal').classList.add('hidden');
        document.getElementById('importCsvForm').reset();
        document.getElementById('importResults').classList.add('hidden');
    });
    document.getElementById('cancelImportModalBtn').addEventListener('click', () => {
        document.getElementById('importCsvModal').classList.add('hidden');
        document.getElementById('importCsvForm').reset();
        document.getElementById('importResults').classList.add('hidden');
    });

    document.getElementById('importCsvForm').addEventListener('submit', async function(e) {
        e.preventDefault();
        const fd = new FormData(this);
        const resultsDiv = document.getElementById('importResults');
        resultsDiv.innerHTML = 'Uploading and processing file...';
        resultsDiv.className = 'max-h-40 overflow-y-auto p-3 text-xs bg-gray-50 border rounded-lg space-y-1 block';

        try {
            const res = await fetch('backend/api/consent/import.php', { method: 'POST', body: fd });
            const data = await res.json();
            if (data.success) {
                let reportHtml = `<p class="font-bold text-green-700">Success: ${data.data.success_count} imported successfully.</p>`;
                if (data.data.errors && data.data.errors.length > 0) {
                    reportHtml += `<p class="font-bold text-amber-700 mt-1">Warnings / Skip Reasons (${data.data.errors.length}):</p>`;
                    data.data.errors.forEach(err => {
                        reportHtml += `<p class="text-red-600">${escapeHtml(err)}</p>`;
                    });
                }
                resultsDiv.innerHTML = reportHtml;
                loadRecords();
                loadDashboard();
            } else {
                resultsDiv.innerHTML = `<p class="font-bold text-red-700">Error: ${escapeHtml(data.message)}</p>`;
            }
        } catch (e) {
            resultsDiv.innerHTML = '<p class="font-bold text-red-700">Network error processing import.</p>';
        }
    });

    // History Modal Event Listeners
    document.getElementById('closeHistoryModalBtn').addEventListener('click', () => {
        document.getElementById('consentHistoryModal').classList.add('hidden');
    });
    document.getElementById('cancelHistoryModalBtn').addEventListener('click', () => {
        document.getElementById('consentHistoryModal').classList.add('hidden');
    });

    // Modify Preference Modal Event Listeners
    const closeModifyBtn = document.getElementById('closeModifyModalBtn');
    const cancelModifyBtn = document.getElementById('cancelModifyModalBtn');
    const modifyForm = document.getElementById('modifyPreferenceForm');
    const modifyStatusEl = document.getElementById('modify_status');
    const modifyReasonEl = document.getElementById('modify_reason');

    if (closeModifyBtn && closeModifyBtn.dataset.bound !== 'true') {
        closeModifyBtn.dataset.bound = 'true';
        closeModifyBtn.addEventListener('click', closeModifyPreferenceModal);
    }
    if (cancelModifyBtn && cancelModifyBtn.dataset.bound !== 'true') {
        cancelModifyBtn.dataset.bound = 'true';
        cancelModifyBtn.addEventListener('click', closeModifyPreferenceModal);
    }
    if (modifyStatusEl && modifyStatusEl.dataset.bound !== 'true') {
        modifyStatusEl.dataset.bound = 'true';
        modifyStatusEl.addEventListener('change', clearModifyModalError);
    }
    if (modifyReasonEl && modifyReasonEl.dataset.bound !== 'true') {
        modifyReasonEl.dataset.bound = 'true';
        modifyReasonEl.addEventListener('input', clearModifyModalError);
    }

    if (modifyForm && modifyForm.dataset.bound !== 'true') {
        modifyForm.dataset.bound = 'true';
        modifyForm.addEventListener('submit', async function(e) {
            e.preventDefault();
            e.stopPropagation();

            if (this.dataset.submitting === 'true') {
                return;
            }

            clearModifyModalError();

            const consentId = document.getElementById('modify_consent_id').value;
            const selectedStatus = document.getElementById('modify_status').value;
            const currentStatus = this.dataset.currentStatus || '';
            const reason = document.getElementById('modify_reason').value.trim();

            if (!consentId) {
                showModifyModalError('Unable to identify the selected consent record.');
                return;
            }

            if (currentStatus && selectedStatus === currentStatus) {
                const statusLabel = CONSENT_STATUS_LABELS[currentStatus] || currentStatus;
                showModifyModalError(`Consent status is already set to "${statusLabel}". Please select a different status before submitting.`);
                document.getElementById('modify_status').focus();
                return;
            }

            if (!reason) {
                showModifyModalError('Please provide a reason for modifying this consent preference.');
                document.getElementById('modify_reason').focus();
                return;
            }

            const submitBtn = document.getElementById('submitModifyModalBtn');
            const fd = new FormData(this);
            this.dataset.submitting = 'true';
            if (submitBtn) submitBtn.disabled = true;

            try {
                const res = await fetch('backend/api/consent/update.php', { method: 'POST', body: fd });
                const { ok, data } = await parseJsonResponse(res);
                if (ok && data && data.success === true) {
                    closeModifyPreferenceModal();
                    showAlert(data.message || 'Consent preference updated successfully.');

                    try {
                        await loadRecords();
                    } catch (err) {
                        console.error("Error refreshing records:", err);
                    }

                    try {
                        await loadDashboard();
                    } catch (err) {
                        console.error("Error refreshing dashboard:", err);
                    }

                    try {
                        const historyModal = document.getElementById('consentHistoryModal');
                        if (historyModal && !historyModal.classList.contains('hidden')) {
                            viewConsentHistory(consentId);
                        }
                    } catch (err) {
                        console.error("Error refreshing history timeline:", err);
                    }
                } else {
                    const errMsg = (data && data.message)
                        ? data.message
                        : (!ok ? `Request failed with status ${res.status}.` : 'Failed to update consent preference.');
                    showModifyModalError(errMsg);
                }
            } catch (err) {
                console.error('Network error updating consent preference:', err);
                showModifyModalError('Network error updating consent preference.');
            } finally {
                this.dataset.submitting = 'false';
                if (submitBtn) submitBtn.disabled = false;
            }
        });
    }
});

const CONSENT_STATUS_TO_FORM = {
    opt_in: 'Granted',
    opt_out: 'Pending',
    pending_verification: 'PendingVerification',
    withdrawn: 'Revoked',
    expired: 'Expired',
    rejected: 'Rejected',
    Granted: 'Granted',
    Pending: 'Pending',
    PendingVerification: 'PendingVerification',
    Revoked: 'Revoked',
    Expired: 'Expired',
    Rejected: 'Rejected'
};

const CONSENT_STATUS_LABELS = {
    Granted: 'Granted (Opt-In)',
    Pending: 'Pending (Opt-Out)',
    PendingVerification: 'Pending Guardian Verification',
    Revoked: 'Revoked (Withdrawn)',
    Expired: 'Expired',
    Rejected: 'Rejected'
};

const HISTORY_STATUS_LABELS = {
    opt_in: 'Granted',
    opt_out: 'Pending',
    pending_verification: 'Pending Guardian',
    withdrawn: 'Revoked',
    expired: 'Expired',
    rejected: 'Rejected',
    Granted: 'Granted',
    Pending: 'Pending',
    PendingVerification: 'Pending Guardian',
    Revoked: 'Revoked',
    Expired: 'Expired',
    Rejected: 'Rejected'
};

function formatHistoryStatus(status, fallback = 'Initial') {
    if (!status) return fallback;
    return HISTORY_STATUS_LABELS[status] || status;
}

async function parseJsonResponse(res) {
    const text = await res.text();
    let data = null;
    try {
        data = text ? JSON.parse(text) : null;
    } catch (err) {
        data = null;
    }
    return { ok: Boolean(res.ok), status: res.status || 0, data };
}

function showModifyModalError(message) {
    const errBox = document.getElementById('modifyModalError');
    if (!errBox) return;
    errBox.textContent = message;
    errBox.classList.remove('hidden');
}

function clearModifyModalError() {
    const errBox = document.getElementById('modifyModalError');
    if (!errBox) return;
    errBox.textContent = '';
    errBox.classList.add('hidden');
}

function openModifyPreferenceModal(consentId, event) {
    if (event) {
        event.preventDefault();
        event.stopPropagation();
    }

    const modal = document.getElementById('modifyPreferenceModal');
    const form = document.getElementById('modifyPreferenceForm');
    if (!modal || !form) return;

    const record = (window.loadedConsentsMap && window.loadedConsentsMap[consentId]) || null;
    const knownStatus = record && CONSENT_STATUS_TO_FORM[record.status] ? CONSENT_STATUS_TO_FORM[record.status] : '';
    const currStatus = knownStatus || 'Granted';

    form.reset();
    clearModifyModalError();
    form.dataset.submitting = 'false';
    form.dataset.currentStatus = knownStatus;

    const submitBtn = document.getElementById('submitModifyModalBtn');
    if (submitBtn) submitBtn.disabled = false;

    document.getElementById('modify_consent_id').value = consentId;
    document.getElementById('modifyModalSubtitle').innerText = `Updating consent for ${(record && record.subject_email) || 'User'} (${(record && record.category) || 'Consent'})`;
    document.getElementById('modify_status').value = currStatus;
    document.getElementById('modify_reason').value = '';

    modal.classList.remove('hidden');
}

function closeModifyPreferenceModal(event) {
    if (event) {
        event.preventDefault();
        event.stopPropagation();
    }

    const modal = document.getElementById('modifyPreferenceModal');
    const form = document.getElementById('modifyPreferenceForm');
    const submitBtn = document.getElementById('submitModifyModalBtn');

    if (modal) modal.classList.add('hidden');
    if (form) {
        form.reset();
        delete form.dataset.currentStatus;
        form.dataset.submitting = 'false';
    }
    if (submitBtn) submitBtn.disabled = false;
    clearModifyModalError();
}

window.loadedConsentsMap = window.loadedConsentsMap || {};

async function viewConsentHistory(consentId) {
    const modal = document.getElementById('consentHistoryModal');
    const subtitle = document.getElementById('historyModalSubtitle');
    const container = document.getElementById('historyTimelineContainer');
    
    const record = window.loadedConsentsMap[consentId] || {};
    const email = record.subject_email || 'User';
    const category = record.category || 'Consent';

    subtitle.innerText = `Audit history for ${email} (${category})`;
    container.innerHTML = '<p class="text-xs text-gray-400 p-4 text-center">Loading audit history...</p>';
    modal.classList.remove('hidden');

    try {
        const res = await fetch(`backend/api/consent/history.php?id=${consentId}`);
        const { ok, data } = await parseJsonResponse(res);
        if (!ok || !data || data.success !== true) {
            const errMsg = (data && data.message)
                ? data.message
                : `Failed to load consent history (HTTP ${res.status}).`;
            console.error("History API returned error:", errMsg);
            container.innerHTML = `<p class="text-sm text-red-500 py-4 text-center">${escapeHtml(errMsg)}</p>`;
            return;
        }

        const items = Array.isArray(data.data) ? data.data : [];
        if (items.length === 0) {
            container.innerHTML = '<p class="text-sm text-gray-400 py-8 text-center">No consent history available.</p>';
            return;
        }

        let timelineHtml = '';
        items.forEach((item) => {
            const prevStatus = formatHistoryStatus(item.previous_status, 'Initial');
            const newStatus = formatHistoryStatus(item.new_status, 'Granted');
            const reason = (item.reason !== null && item.reason !== undefined && String(item.reason).trim() !== '')
                ? String(item.reason)
                : 'No details provided';
            const changedBy = (item.user_full_name && String(item.user_full_name).trim() !== '')
                ? item.user_full_name
                : (item.changed_by || 'System / Self');
            const dateStr = item.created_at || item.changed_at || item.timestamp || 'N/A';

            timelineHtml += `
                <div class="relative pl-6 pb-4 border-l-2 border-blue-200 last:border-l-0 last:pb-0">
                    <div class="absolute -left-[9px] top-0 w-4 h-4 rounded-full bg-blue-600 border-2 border-white"></div>
                    <div class="bg-gray-50 rounded-lg p-3 border border-gray-100">
                        <div class="flex justify-between items-start mb-1">
                            <span class="text-xs font-semibold text-gray-800">
                                Status: <span class="text-gray-500">${escapeHtml(prevStatus)}</span> &rarr; <span class="text-blue-700 font-bold">${escapeHtml(newStatus)}</span>
                            </span>
                            <span class="text-[10px] text-gray-400">${escapeHtml(dateStr)}</span>
                        </div>
                        <p class="text-xs text-gray-600 mb-1"><strong>Reason:</strong> ${escapeHtml(reason)}</p>
                        ${item.lawful_basis_override ? `<p class="text-[11px] text-amber-700 mb-1"><strong>Lawful Basis Override:</strong> ${escapeHtml(item.lawful_basis_override)} (${escapeHtml(item.retention_justification || '')})</p>` : ''}
                        <p class="text-[11px] text-gray-400"><strong>Changed By:</strong> ${escapeHtml(changedBy)}${item.channel ? ' &bull; ' + escapeHtml(item.channel) : ''}</p>
                    </div>
                </div>
            `;
        });
        container.innerHTML = timelineHtml;
    } catch (e) {
        console.error("Error fetching consent history:", e);
        container.innerHTML = '<p class="text-sm text-red-500 py-4 text-center">Error loading consent history.</p>';
    }
}


// ================= SL-03 WORKSPACE CONTROLLERS =================
function initSl03Workspace() {
    const tabBtns = document.querySelectorAll('.sl03-tab-btn');
    if (!tabBtns.length) return;

    tabBtns.forEach(btn => {
        btn.addEventListener('click', () => {
            const tab = btn.dataset.sl03Tab;
            tabBtns.forEach(b => {
                b.className = 'sl03-tab-btn px-3 py-1.5 text-xs font-medium rounded-lg ' +
                    (b.dataset.sl03Tab === tab ? 'bg-blue-600 text-white' : 'bg-gray-100 text-gray-700 hover:bg-gray-200');
            });
            document.querySelectorAll('.sl03-panel').forEach(p => {
                p.classList.toggle('hidden', p.id !== 'sl03-panel-' + tab);
            });
            if (tab === 'notices') loadSl03Notices();
            if (tab === 'translations') loadSl03Translations();
            if (tab === 'guardian') loadSl03Guardians();
            if (tab === 'managers') loadSl03Managers();
        });
    });

    loadSl03Purposes();

    const pForm = document.getElementById('createPurposeForm');
    if (pForm) {
        pForm.addEventListener('submit', async (e) => {
            e.preventDefault();
            const fd = new FormData(pForm);
            const body = {
                csrf_token: G_CSRF_TOKEN,
                action: 'create',
                purpose_name: fd.get('purpose_name'),
                purpose_code: fd.get('purpose_code'),
                personal_data_categories: fd.get('personal_data_categories'),
                retention_days: fd.get('retention_days'),
                is_essential: fd.get('is_essential') ? 1 : 0,
                processing_description: fd.get('processing_description'),
                description: fd.get('processing_description')
            };
            const res = await fetch('backend/api/consent/purposes.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': G_CSRF_TOKEN },
                body: JSON.stringify(body)
            });
            const { ok, data } = await parseJsonResponse(res);
            if (ok && data && data.success) {
                showAlert(data.message || 'Purpose created');
                pForm.reset();
                loadSl03Purposes();
                loadDashboard();
            } else {
                showAlert((data && data.message) || 'Failed to create purpose', 'error');
            }
        });
    }

    const nForm = document.getElementById('createNoticeForm');
    if (nForm) {
        nForm.addEventListener('submit', async (e) => {
            e.preventDefault();
            const fd = new FormData(nForm);
            const body = Object.fromEntries(fd.entries());
            delete body['purpose_ids[]'];
            body.purpose_ids = fd.getAll('purpose_ids[]').map(v => parseInt(v, 10)).filter(n => n > 0);
            if (body.status === 'published' && body.purpose_ids.length === 0) {
                showAlert('Select at least one active consent purpose before publishing a Rule 3 notice.', 'error');
                return;
            }
            body.csrf_token = G_CSRF_TOKEN;
            body.action = 'create';
            const res = await fetch('backend/api/consent/notices.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': G_CSRF_TOKEN },
                body: JSON.stringify(body)
            });
            const { ok, data } = await parseJsonResponse(res);
            if (ok && data && data.success) {
                showAlert(data.message || 'Notice created');
                nForm.reset();
                loadSl03Notices();
            } else {
                showAlert((data && data.message) || 'Failed to create notice', 'error');
            }
        });
    }

    const tForm = document.getElementById('saveTranslationForm');
    if (tForm) {
        tForm.addEventListener('submit', async (e) => {
            e.preventDefault();
            const fd = new FormData(tForm);
            const body = Object.fromEntries(fd.entries());
            body.csrf_token = G_CSRF_TOKEN;
            body.action = 'upsert';
            body.approval_status = 'pending';
            const res = await fetch('backend/api/consent/translations.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': G_CSRF_TOKEN },
                body: JSON.stringify(body)
            });
            const { ok, data } = await parseJsonResponse(res);
            if (ok && data && data.success) {
                showAlert('Translation saved in Pending Review queue.');
                tForm.reset();
                loadSl03Translations();
            } else {
                showAlert((data && data.message) || 'Failed to save translation', 'error');
            }
        });
    }

    const mForm = document.getElementById('registerManagerForm');
    if (mForm) {
        mForm.addEventListener('submit', async (e) => {
            e.preventDefault();
            const fd = new FormData(mForm);
            const body = Object.fromEntries(fd.entries());
            body.csrf_token = G_CSRF_TOKEN;
            body.action = 'register';
            const res = await fetch('backend/api/consent/managers.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': G_CSRF_TOKEN },
                body: JSON.stringify(body)
            });
            const { ok, data } = await parseJsonResponse(res);
            if (ok && data && data.success) {
                const creds = data.data ? ` (client_id: ${data.data.client_id}, save secret: ${data.data.client_secret})` : '';
                showAlert('Consent Manager registered' + creds);
                mForm.reset();
                loadSl03Managers();
            } else {
                showAlert((data && data.message) || 'Failed to register Consent Manager', 'error');
            }
        });
    }
}

async function loadSl03Purposes() {
    const box = document.getElementById('purposesListBox');
    if (!box) return;
    try {
        const res = await fetch('backend/api/consent/purposes.php');
        const { ok, data } = await parseJsonResponse(res);
        if (!ok || !data || !data.success) {
            box.innerHTML = `<p class="text-red-500">Unable to load purposes.</p>`;
            return;
        }
        const items = data.data || [];
        // Keep search filter and record modal selects synced with live DB purposes
        const filterCat = document.getElementById('filter-category');
        const recordCat = document.querySelector('#recordConsentForm select[name="category"]');
        if (filterCat && items.length) {
            const cur = filterCat.value;
            filterCat.innerHTML = '<option value="">All Categories</option>' +
                items.map(p => `<option value="${escapeHtml(p.purpose_name)}">${escapeHtml(p.purpose_name)}</option>`).join('');
            filterCat.value = cur;
        }
        if (recordCat && items.length) {
            recordCat.innerHTML = items.map(p => `<option value="${escapeHtml(p.purpose_name)}">${escapeHtml(p.purpose_name)}</option>`).join('');
        }
        const noticeChecklist = document.getElementById('noticePurposeChecklist');
        if (noticeChecklist) {
            const activeItems = items.filter(p => p.is_active != 0);
            if (!activeItems.length) {
                noticeChecklist.innerHTML = '<span class="text-amber-600">No active purposes available. Add an active purpose first.</span>';
            } else {
                noticeChecklist.innerHTML = activeItems.map(p => `
                    <label class="flex items-center gap-2 bg-white border border-gray-200 rounded-lg px-2.5 py-1.5 cursor-pointer hover:border-indigo-300">
                        <input type="checkbox" name="purpose_ids[]" value="${p.id}" class="notice-purpose-chk rounded text-indigo-600">
                        <span class="truncate">${escapeHtml(p.purpose_name)}${p.is_essential == 1 ? ' (Essential)' : ''}</span>
                    </label>
                `).join('');
            }
        }

        if (!items.length) {
            box.innerHTML = '<p class="text-gray-400">No purposes configured yet.</p>';
            return;
        }
        box.innerHTML = `<table class="w-full text-left border-collapse">
            <thead><tr class="border-b text-gray-500 uppercase text-[11px]">
                <th class="py-2 pr-3">ID / Code</th><th class="py-2 pr-3">Purpose</th><th class="py-2 pr-3">Data Categories</th><th class="py-2 pr-3">Retention</th><th class="py-2">Status</th>
            </tr></thead>
            <tbody>${items.map(p => `<tr class="border-b border-gray-50">
                <td class="py-2 pr-3 font-mono">#${p.id} ${escapeHtml(p.purpose_code || '')}</td>
                <td class="py-2 pr-3 font-medium text-gray-800">${escapeHtml(p.purpose_name)}${p.is_essential == 1 ? ' <span class="text-[10px] px-1.5 py-0.5 bg-blue-50 text-blue-700 rounded">Essential</span>' : ''}</td>
                <td class="py-2 pr-3">${escapeHtml(p.personal_data_categories || p.description || '-')}</td>
                <td class="py-2 pr-3">${p.retention_days ? p.retention_days + 'd' : 'Policy'}</td>
                <td class="py-2">${p.is_active == 0 ? '<span class="text-gray-400">Inactive</span>' : '<span class="text-green-700 font-medium">Active</span>'}</td>
            </tr>`).join('')}</tbody></table>`;
    } catch (e) {
        box.innerHTML = '<p class="text-red-500">Error loading purposes.</p>';
    }
}

async function loadSl03Notices() {
    const box = document.getElementById('noticesListBox');
    if (!box) return;
    const res = await fetch('backend/api/consent/notices.php');
    const { ok, data } = await parseJsonResponse(res);
    if (!ok || !data || !data.success) {
        box.innerHTML = '<p class="text-gray-500">Apply Migration 023 to activate versioned Rule 3 notices.</p>';
        return;
    }
    const items = data.data || [];
    if (!items.length) {
        box.innerHTML = '<p class="text-gray-400">No versioned consent notices created yet.</p>';
        return;
    }
    box.innerHTML = `<table class="w-full text-left border-collapse">
        <thead><tr class="border-b text-gray-500 uppercase text-[11px]">
            <th class="py-2 pr-3">ID / Code</th><th class="py-2 pr-3">Version</th><th class="py-2 pr-3">Title</th><th class="py-2 pr-3">Linked Purposes</th><th class="py-2 pr-3">Status</th><th class="py-2">Action</th>
        </tr></thead>
        <tbody>${items.map(n => {
            const pCount = Array.isArray(n.purposes) ? n.purposes.length : 0;
            return `<tr class="border-b border-gray-50">
            <td class="py-2 pr-3 font-mono">#${n.id} ${escapeHtml(n.notice_code)}</td>
            <td class="py-2 pr-3">v${escapeHtml(n.version)}</td>
            <td class="py-2 pr-3 font-medium text-gray-800">${escapeHtml(n.title)}</td>
            <td class="py-2 pr-3"><span class="px-2 py-0.5 rounded text-[11px] ${pCount > 0 ? 'bg-indigo-50 text-indigo-700' : 'bg-red-50 text-red-700'}">${pCount} linked</span></td>
            <td class="py-2 pr-3"><span class="px-2 py-0.5 rounded-full text-[11px] ${n.status === 'published' ? 'bg-green-100 text-green-700' : 'bg-gray-100 text-gray-600'}">${escapeHtml(n.status)}</span></td>
            <td class="py-2">${n.status !== 'published' ? `<button type="button" onclick="noticeAction('publish', ${n.id})" class="text-blue-600 hover:underline mr-2">Publish</button>` : `<button type="button" onclick="noticeAction('archive', ${n.id})" class="text-amber-600 hover:underline">Archive</button>`}</td>
        </tr>`;
        }).join('')}</tbody></table>`;
}

async function noticeAction(action, id) {
    const res = await fetch('backend/api/consent/notices.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': G_CSRF_TOKEN },
        body: JSON.stringify({ csrf_token: G_CSRF_TOKEN, action, id })
    });
    const { ok, data } = await parseJsonResponse(res);
    if (ok && data && data.success) {
        showAlert(data.message || 'Notice updated');
        loadSl03Notices();
    } else {
        showAlert((data && data.message) || 'Action failed', 'error');
    }
}

async function loadSl03Translations() {
    const box = document.getElementById('translationsListBox');
    const langSel = document.getElementById('translationLanguageSelect');
    if (!box) return;
    const res = await fetch('backend/api/consent/translations.php');
    const { ok, data } = await parseJsonResponse(res);
    if (!ok || !data || !data.success) {
        box.innerHTML = '<p class="text-red-500">Unable to load translations.</p>';
        return;
    }
    const langs = (data.data && data.data.languages) || [];
    if (langSel && langs.length) {
        langSel.innerHTML = langs.map(l => `<option value="${escapeHtml(l.code)}">${escapeHtml(l.name)} (${escapeHtml(l.native_name)})</option>`).join('');
    }
    const items = (data.data && data.data.translations) || [];
    if (!items.length) {
        box.innerHTML = '<p class="text-gray-400">No entity translations stored yet. Add one above or import CSV.</p>';
        return;
    }
    box.innerHTML = `<table class="w-full text-left border-collapse">
        <thead><tr class="border-b text-gray-500 uppercase text-[11px]">
            <th class="py-2 pr-3">Entity</th><th class="py-2 pr-3">Lang</th><th class="py-2 pr-3">Title</th><th class="py-2 pr-3">Approval</th><th class="py-2">Action</th>
        </tr></thead>
        <tbody>${items.map(t => `<tr class="border-b border-gray-50">
            <td class="py-2 pr-3">${escapeHtml(t.entity_type)} #${t.entity_id} (v${escapeHtml(t.version)})</td>
            <td class="py-2 pr-3 font-mono">${escapeHtml(t.language_code)}</td>
            <td class="py-2 pr-3">${escapeHtml(t.title || '')}</td>
            <td class="py-2 pr-3"><span class="px-2 py-0.5 rounded-full text-[11px] ${t.approval_status === 'approved' ? 'bg-green-100 text-green-700' : (t.approval_status === 'rejected' ? 'bg-red-100 text-red-700' : 'bg-yellow-100 text-yellow-700')}">${escapeHtml(t.approval_status)}</span></td>
            <td class="py-2">${t.approval_status !== 'approved' ? `<button type="button" onclick="translationAction('approve', ${t.id})" class="text-green-600 hover:underline mr-2">Approve</button>` : ''}${t.approval_status !== 'rejected' ? `<button type="button" onclick="translationAction('reject', ${t.id})" class="text-red-600 hover:underline">Reject</button>` : ''}</td>
        </tr>`).join('')}</tbody></table>`;
}

async function translationAction(action, id) {
    const res = await fetch('backend/api/consent/translations.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': G_CSRF_TOKEN },
        body: JSON.stringify({ csrf_token: G_CSRF_TOKEN, action, id })
    });
    const { ok, data } = await parseJsonResponse(res);
    if (ok && data && data.success) {
        showAlert(data.message || 'Translation updated');
        loadSl03Translations();
    } else {
        showAlert((data && data.message) || 'Action failed', 'error');
    }
}

async function loadSl03Guardians() {
    const box = document.getElementById('guardianVerificationsBox');
    if (!box) return;
    const res = await fetch('backend/api/consent/guardian.php');
    const { ok, data } = await parseJsonResponse(res);
    if (!ok || !data || !data.success) {
        box.innerHTML = '<p class="text-gray-500">Guardian verification module awaiting Migration 023.</p>';
        return;
    }
    const items = data.data || [];
    if (!items.length) {
        box.innerHTML = '<p class="text-gray-400">No parental/guardian verifications recorded yet.</p>';
        return;
    }
    box.innerHTML = `<table class="w-full text-left border-collapse">
        <thead><tr class="border-b text-gray-500 uppercase text-[11px]">
            <th class="py-2 pr-3">ID</th><th class="py-2 pr-3">Child Subject</th><th class="py-2 pr-3">Guardian</th><th class="py-2 pr-3">Provider</th><th class="py-2 pr-3">Status</th><th class="py-2">Action</th>
        </tr></thead>
        <tbody>${items.map(g => `<tr class="border-b border-gray-50">
            <td class="py-2 pr-3 font-mono">#${g.id}</td>
            <td class="py-2 pr-3">${escapeHtml(g.child_email || ('Subject #' + g.child_subject_id))}</td>
            <td class="py-2 pr-3">${escapeHtml(g.guardian_name || 'Verified Guardian')} (${escapeHtml(g.relationship)})</td>
            <td class="py-2 pr-3">${escapeHtml(g.provider)}${g.is_sandbox ? ' <span class="text-[10px] px-1 bg-amber-100 text-amber-800 rounded">SANDBOX</span>' : ''}</td>
            <td class="py-2 pr-3">${escapeHtml(g.verification_status)}</td>
            <td class="py-2">${g.verification_status === 'verified' ? `<button type="button" onclick="revokeGuardian(${g.id})" class="text-red-600 hover:underline">Revoke</button>` : '-'}</td>
        </tr>`).join('')}</tbody></table>`;
}

async function revokeGuardian(id) {
    const res = await fetch('backend/api/consent/guardian.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': G_CSRF_TOKEN },
        body: JSON.stringify({ csrf_token: G_CSRF_TOKEN, action: 'revoke', id, reason: 'Revoked by admin / DPO' })
    });
    const { ok, data } = await parseJsonResponse(res);
    if (ok && data && data.success) {
        showAlert('Guardian verification revoked');
        loadSl03Guardians();
    } else {
        showAlert((data && data.message) || 'Failed to revoke guardian verification', 'error');
    }
}

async function loadSl03Managers() {
    const box = document.getElementById('consentManagersBox');
    if (!box) return;
    const res = await fetch('backend/api/consent/managers.php');
    const { ok, data } = await parseJsonResponse(res);
    if (!ok || !data || !data.success) {
        box.innerHTML = '<p class="text-gray-500">Consent Manager registry awaiting Migration 024.</p>';
        return;
    }
    const items = data.data || [];
    if (!items.length) {
        box.innerHTML = '<p class="text-gray-400">No Consent Managers onboarded yet.</p>';
        return;
    }
    box.innerHTML = `<table class="w-full text-left border-collapse">
        <thead><tr class="border-b text-gray-500 uppercase text-[11px]">
            <th class="py-2 pr-3">Code / Reg ID</th><th class="py-2 pr-3">Entity Name</th><th class="py-2 pr-3">Mode</th><th class="py-2 pr-3">Status</th><th class="py-2">Client ID</th>
        </tr></thead>
        <tbody>${items.map(m => `<tr class="border-b border-gray-50">
            <td class="py-2 pr-3 font-mono">${escapeHtml(m.cm_code)} / ${escapeHtml(m.dpbi_registration_id || '-')}</td>
            <td class="py-2 pr-3 font-medium">${escapeHtml(m.entity_name)}</td>
            <td class="py-2 pr-3">${m.is_sandbox == 1 ? 'Sandbox' : 'Production'}</td>
            <td class="py-2 pr-3">${escapeHtml(m.status)}</td>
            <td class="py-2 font-mono text-[11px]">${escapeHtml(m.client_id || '-')}</td>
        </tr>`).join('')}</tbody></table>`;
}
