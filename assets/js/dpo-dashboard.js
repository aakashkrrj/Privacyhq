// assets/js/dpo-dashboard.js
(function () {
    function esc(v) {
        return String(v || '').replace(/[&<>"']/g, m => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;' }[m]));
    }

    async function loadDpoMetrics() {
        const fromDate = document.getElementById('dpo-from-date').value;
        const toDate = document.getElementById('dpo-to-date').value;
        const purposeId = document.getElementById('dpo-purpose-filter').value;

        const params = new URLSearchParams();
        if (fromDate) params.set('from_date', fromDate);
        if (toDate) params.set('to_date', toDate);
        if (purposeId) params.set('purpose_id', purposeId);

        const expBtn = document.getElementById('dpoExportCsvBtn');
        if (expBtn) {
            const expParams = new URLSearchParams(params);
            expParams.set('export', 'csv');
            expBtn.href = 'backend/api/dashboard/dpo-metrics.php?' + expParams.toString();
        }

        const res = await fetch('backend/api/dashboard/dpo-metrics.php?' + params.toString());
        const json = await res.json();
        if (!json.success || !json.data) return;

        const d = json.data;
        // Populate purpose filter options once
        const pSel = document.getElementById('dpo-purpose-filter');
        if (pSel && pSel.options.length <= 1 && Array.isArray(d.purposes_catalog)) {
            d.purposes_catalog.forEach(p => {
                const opt = document.createElement('option');
                opt.value = p.id;
                opt.textContent = p.purpose_name;
                pSel.appendChild(opt);
            });
            if (purposeId) pSel.value = purposeId;
        }

        document.getElementById('dpo-active-consents').textContent = d.consent.active;
        document.getElementById('dpo-grant-rate').textContent = d.consent.grant_rate_pct + '%';
        document.getElementById('dpo-withdrawn-consents').textContent = d.consent.withdrawn;
        document.getElementById('dpo-withdraw-rate').textContent = d.consent.withdrawal_rate_pct + '%';
        document.getElementById('dpo-dsar-sla').textContent = d.dsar.sla_compliance_pct + '%';
        document.getElementById('dpo-dsar-pending').textContent = d.dsar.pending;
        document.getElementById('dpo-dsar-overdue').textContent = d.dsar.overdue;
        document.getElementById('dpo-avg-res').textContent = d.dsar.avg_resolution_days + 'd';

        const ai = d.operational.audit_integrity;
        const intact = ai.audit_logs_verified && ai.consent_history_verified;
        const statusEl = document.getElementById('dpo-audit-status');
        statusEl.textContent = intact ? 'VERIFIED' : 'ALERT';
        statusEl.className = 'text-2xl font-bold mt-1 ' + (intact ? 'text-emerald-600' : 'text-red-600');

        const pRows = d.consent.by_purpose || [];
        document.getElementById('dpoPurposeTable').innerHTML = pRows.length
            ? `<table class="w-full text-left"><thead><tr class="border-b text-gray-500"><th>Purpose</th><th>Granted</th><th>Withdrawn</th><th>Total</th></tr></thead><tbody>` +
              pRows.map(r => `<tr class="border-b border-gray-50"><td class="py-1.5 font-medium">${esc(r.purpose_name)}</td><td>${r.granted}</td><td>${r.withdrawn}</td><td>${r.total}</td></tr>`).join('') +
              `</tbody></table>`
            : '<p class="text-gray-400">No consent purpose records in range.</p>';

        const chRows = d.consent.by_channel || [];
        document.getElementById('dpoChannelTable').innerHTML = chRows.length
            ? '<div class="font-semibold text-gray-700 mb-1">By Collection Channel</div>' +
              chRows.map(c => `<div class="flex justify-between py-1"><span>${esc(c.channel)}</span><span>${c.granted} granted / ${c.total} total</span></div>`).join('')
            : '';

        const dt = d.dsar.by_type || [];
        const ds = d.dsar.by_status || [];
        document.getElementById('dpoDsarBreakdown').innerHTML = `
            <div class="mb-3"><strong class="text-gray-700">By Right Type (Total: ${d.dsar.total})</strong>
            ${dt.map(x => `<div class="flex justify-between py-1 border-b border-gray-50"><span>${esc(x.request_type)}</span><span class="font-semibold">${x.total}</span></div>`).join('') || '<p class="text-gray-400">No DSAR records</p>'}
            </div>
            <div><strong class="text-gray-700">By Workflow Status</strong>
            ${ds.map(x => `<div class="flex justify-between py-1 border-b border-gray-50"><span>${esc(x.status)}</span><span class="font-semibold">${x.total}</span></div>`).join('')}
            </div>`;

        const g = d.operational.guardian || {};
        document.getElementById('dpoGuardianBox').innerHTML = `
            <div>Verified: <strong>${g.verified || 0}</strong></div>
            <div>Pending Child Consents: <strong>${d.consent.pending_verification || 0}</strong></div>
            <div>Failed Verifications: <strong>${g.failed || 0}</strong></div>
            <div>Revoked: <strong>${g.revoked || 0}</strong></div>`;

        const cm = d.operational.consent_managers || {};
        const wh = d.operational.webhooks || {};
        document.getElementById('dpoIntegrationBox').innerHTML = `
            <div>Onboarded Managers: <strong>${cm.managers_total || 0}</strong> (${cm.managers_active || 0} active)</div>
            <div>Artefact Syncs: <strong>${cm.artefacts_synced || 0}</strong> synced / <strong class="text-red-600">${cm.artefacts_failed || 0}</strong> failed</div>
            <div>Webhooks: <strong>${wh.delivered || 0}</strong> delivered, <strong>${wh.pending || 0}</strong> pending, <strong class="text-red-600">${wh.failed || 0}</strong> failed</div>`;

        document.getElementById('dpoChainBox').innerHTML = `
            <div><code>audit_logs</code> chain: <strong>${ai.audit_logs_verified ? 'INTACT' : 'BROKEN'}</strong> (${ai.audit_logs_checked} checked, ${ai.audit_logs_broken} broken)</div>
            <div><code>consent_history</code> chain: <strong>${ai.consent_history_verified ? 'INTACT' : 'BROKEN'}</strong> (${ai.consent_history_checked} checked, ${ai.consent_history_broken} broken)</div>`;

        const trends = d.consent.trend_daily || [];
        document.getElementById('dpoTrendBox').innerHTML = trends.length
            ? `<table class="w-full text-left"><thead><tr class="border-b text-gray-500"><th>Date</th><th>Granted</th><th>Withdrawn</th><th>Total</th></tr></thead><tbody>` +
              trends.map(t => `<tr class="border-b border-gray-50"><td class="py-1">${esc(t.day)}</td><td class="text-emerald-700">${t.granted}</td><td class="text-red-600">${t.withdrawn}</td><td>${t.total}</td></tr>`).join('') +
              `</tbody></table>`
            : '<p class="text-gray-400">No trend data in selected window.</p>';
    }

    document.addEventListener('DOMContentLoaded', () => {
        loadDpoMetrics();
        const btn = document.getElementById('btnApplyDpoFilters');
        if (btn) btn.addEventListener('click', loadDpoMetrics);
    });
})();
