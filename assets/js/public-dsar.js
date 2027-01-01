// assets/js/public-dsar.js
(function () {
    const cfg = window.PUBLIC_DSAR_CFG || {};
    let currentLang = cfg.initialLang || 'en';
    let verificationToken = '';

    function esc(v) {
        return String(v || '').replace(/[&<>"']/g, m => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;' }[m]));
    }

    function showAlert(msg, type = 'success') {
        const box = document.getElementById('dsarPortalAlert');
        if (!box) return;
        box.textContent = msg;
        box.className = 'p-4 rounded-xl text-sm border ' + (type === 'success'
            ? 'bg-emerald-50 border-emerald-200 text-emerald-900'
            : 'bg-red-50 border-red-200 text-red-900');
        box.classList.remove('hidden');
        window.scrollTo({ top: 0, behavior: 'smooth' });
    }

    async function loadLangPack(lang) {
        currentLang = lang;
        const res = await fetch('../backend/api/public/languages.php?lang=' + encodeURIComponent(lang));
        const json = await res.json();
        if (!json.success || !json.data) return;
        const sel = document.getElementById('dsarLangSelect');
        if (sel && Array.isArray(json.data.languages)) {
            sel.innerHTML = json.data.languages.map(l =>
                `<option value="${esc(l.code)}" ${l.code === currentLang ? 'selected' : ''}>${esc(l.name)} — ${esc(l.native_name)}</option>`
            ).join('');
        }
        const keys = (json.data.ui_pack && json.data.ui_pack.keys) || {};
        if (keys.dsar_portal_title) document.getElementById('i18n-dsar-title').textContent = keys.dsar_portal_title;
        if (keys.dsar_portal_subtitle) document.getElementById('i18n-dsar-subtitle').textContent = keys.dsar_portal_subtitle;
    }

    document.addEventListener('DOMContentLoaded', () => {
        loadLangPack(currentLang);

        const langSel = document.getElementById('dsarLangSelect');
        if (langSel) langSel.addEventListener('change', (e) => loadLangPack(e.target.value));

        const typeSel = document.getElementById('dsarTypeSelect');
        if (typeSel) {
            typeSel.addEventListener('change', () => {
                document.getElementById('correctionBox').classList.toggle('hidden', typeSel.value !== 'correction');
                document.getElementById('nominationBox').classList.toggle('hidden', typeSel.value !== 'nomination');
            });
        }

        document.getElementById('btnSendOtp').addEventListener('click', async () => {
            const email = document.getElementById('citizenEmail').value.trim();
            if (!email) return showAlert('Enter your email address first.', 'error');
            const res = await fetch('../backend/api/public/dsar-verify-otp.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ tenant: cfg.tenantSlug || '', action: 'send', email, purpose: 'dsar' })
            });
            const json = await res.json();
            if (json.success && json.data) {
                const preview = json.data.dev_otp_preview ? ` [Sandbox OTP Preview: ${json.data.dev_otp_preview}]` : '';
                document.getElementById('otpStatusMsg').textContent = 'OTP dispatched.' + preview;
                showAlert('Verification OTP dispatched.' + preview, 'success');
            } else {
                showAlert(json.message || 'Failed to send OTP.', 'error');
            }
        });

        document.getElementById('btnVerifyOtp').addEventListener('click', async () => {
            const email = document.getElementById('citizenEmail').value.trim();
            const otp = document.getElementById('otpCodeInput').value.trim();
            if (!email || !otp) return showAlert('Enter both email and OTP code.', 'error');
            const res = await fetch('../backend/api/public/dsar-verify-otp.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ tenant: cfg.tenantSlug || '', action: 'verify', email, otp, purpose: 'dsar' })
            });
            const json = await res.json();
            if (json.success && json.data && json.data.verification_token) {
                verificationToken = json.data.verification_token;
                document.getElementById('otpStatusMsg').textContent = 'Verified! Session active for 30 minutes.';
                document.getElementById('otpStatusMsg').className = 'text-xs text-emerald-700 font-bold';
                showAlert('Identity OTP verified cleanly.', 'success');
            } else {
                showAlert(json.message || 'OTP verification failed.', 'error');
            }
        });

        document.getElementById('citizenDsarForm').addEventListener('submit', async (e) => {
            e.preventDefault();
            const email = document.getElementById('citizenEmail').value.trim();
            if (!verificationToken) return showAlert('Complete OTP verification above before submitting.', 'error');
            const reqType = document.getElementById('dsarTypeSelect').value;
            const payload = {
                tenant: cfg.tenantSlug || '',
                email,
                name: document.getElementById('dsarName').value.trim(),
                phone: document.getElementById('dsarPhone').value.trim(),
                request_type: reqType,
                preferred_language: currentLang,
                verification_token: verificationToken,
                description: document.getElementById('dsarDescription').value.trim()
            };
            if (reqType === 'correction') {
                payload.correction_fields = [{
                    field: document.getElementById('corrFieldName').value.trim(),
                    old_value: document.getElementById('corrOldVal').value.trim(),
                    new_value: document.getElementById('corrNewVal').value.trim()
                }];
            }
            if (reqType === 'nomination') {
                payload.nominee_name = document.getElementById('nomName').value.trim();
                payload.nominee_relationship = document.getElementById('nomRelationship').value.trim();
                payload.nominee_email = document.getElementById('nomEmail').value.trim();
                payload.nominee_phone = document.getElementById('nomPhone').value.trim();
                payload.nominee_id_type = document.getElementById('nomIdType').value.trim();
                payload.nominee_id_last4 = document.getElementById('nomIdLast4').value.trim();
            }

            const res = await fetch('../backend/api/public/dsar-submit.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(payload)
            });
            const json = await res.json();
            if (json.success && json.data) {
                document.getElementById('trackCodeInput').value = json.data.request_id_code;
                showAlert(`Request submitted! Reference Code: ${json.data.request_id_code} (Due: ${json.data.due_date})`, 'success');
                document.getElementById('citizenDsarForm').reset();
            } else {
                showAlert(json.message || 'Submission failed.', 'error');
            }
        });

        document.getElementById('btnTrackRequest').addEventListener('click', async () => {
            const email = document.getElementById('citizenEmail').value.trim();
            const code = document.getElementById('trackCodeInput').value.trim();
            if (!verificationToken || !code) return showAlert('Verify your email OTP and enter Request Code.', 'error');
            const res = await fetch('../backend/api/public/dsar-status.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ tenant: cfg.tenantSlug || '', email, request_id_code: code, verification_token: verificationToken })
            });
            const json = await res.json();
            const box = document.getElementById('trackResultBox');
            if (json.success && json.data) {
                const d = json.data;
                box.innerHTML = `
                    <div><strong>Code:</strong> ${esc(d.request_id_code)} &bull; <strong>Type:</strong> ${esc(d.request_type)}</div>
                    <div><strong>Status:</strong> <span class="font-bold text-indigo-700">${esc(d.status)}</span> &bull; <strong>Due Date:</strong> ${esc(d.due_date)}</div>
                    ${d.closure_reason ? `<div><strong>Closure Reason:</strong> ${esc(d.closure_reason)}</div>` : ''}
                    ${d.fulfilment_summary ? `<div><strong>Summary:</strong> ${esc(d.fulfilment_summary)}</div>` : ''}
                    ${d.retention_exception_reason ? `<div><strong>Statutory Retention Exception:</strong> ${esc(d.retention_exception_reason)}</div>` : ''}
                    ${d.nomination ? `<div><strong>Active Nominee:</strong> ${esc(d.nomination.nominee_name)} (${esc(d.nomination.nominee_relationship)}) — Status: ${esc(d.nomination.status)}</div>` : ''}
                `;
                box.classList.remove('hidden');
            } else {
                box.innerHTML = `<span class="text-red-600">${esc(json.message || 'Not found.')}</span>`;
                box.classList.remove('hidden');
            }
        });
    });
})();
