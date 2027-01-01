// assets/js/public-consent.js
(function () {
    const cfg = window.PUBLIC_PORTAL_CFG || {};
    let currentLang = cfg.initialLang || 'en';
    let currentNotice = null;
    let guardianVerified = false;
    let consentOtpToken = '';

    function esc(v) {
        return String(v || '').replace(/[&<>"']/g, m => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;' }[m]));
    }

    function showPortalAlert(msg, type = 'success') {
        const box = document.getElementById('portalAlert');
        if (!box) return;
        box.textContent = msg;
        box.className = 'p-4 rounded-xl text-sm border ' + (type === 'success'
            ? 'bg-emerald-50 border-emerald-200 text-emerald-900'
            : 'bg-red-50 border-red-200 text-red-900');
        box.classList.remove('hidden');
        window.scrollTo({ top: 0, behavior: 'smooth' });
    }

    async function loadLanguages() {
        const res = await fetch('../backend/api/public/languages.php?lang=' + encodeURIComponent(currentLang));
        const json = await res.json();
        const sel = document.getElementById('langSelect');
        if (sel && json.success && json.data && Array.isArray(json.data.languages)) {
            sel.innerHTML = json.data.languages.map(l =>
                `<option value="${esc(l.code)}" ${l.code === currentLang ? 'selected' : ''}>${esc(l.name)} — ${esc(l.native_name)}${l.pack_status === 'approved' ? '' : ' (Pending Sign-off)'}</option>`
            ).join('');
        }
    }

    function applyUiKeys(pack) {
        const keys = (pack && pack.keys) || {};
        const map = {
            'i18n-portal-title': 'portal_title',
            'i18n-portal-subtitle': 'portal_subtitle',
            'i18n-select-language': 'select_language',
            'i18n-notice-version': 'notice_version',
            'i18n-data-fiduciary': 'data_fiduciary',
            'i18n-dpo-contact': 'dpo_contact',
            'i18n-email-label': 'email_label',
            'i18n-name-label': 'name_label',
            'i18n-age-label': 'age_label',
            'i18n-guardian-title': 'guardian_section_title',
            'i18n-minor-notice': 'age_minor_notice',
            'btnVerifyGuardian': 'guardian_verify_btn',
            'i18n-purposes-heading': 'purposes_heading',
            'i18n-purposes-help': 'purposes_help',
            'btnSubmitConsent': 'submit_consent_btn',
            'i18n-receipt-heading': 'receipt_heading',
            'i18n-receipt-token-notice': 'receipt_token_notice',
            'i18n-withdraw-btn': 'withdraw_one_click_btn',
            'btnOneClickWithdraw': 'withdraw_one_click_btn'
        };
        Object.keys(map).forEach(elId => {
            const el = document.getElementById(elId);
            if (el && keys[map[elId]]) {
                el.textContent = keys[map[elId]];
            }
        });
        document.documentElement.dir = (pack && pack.rtl) ? 'rtl' : 'ltr';
    }

    async function loadNotice(lang) {
        currentLang = lang;
        const tenantQ = cfg.tenantSlug ? '&tenant=' + encodeURIComponent(cfg.tenantSlug) : '';
        const res = await fetch('../backend/api/public/consent-notice.php?lang=' + encodeURIComponent(lang) + tenantQ);
        const json = await res.json();
        if (!json.success || !json.data) {
            showPortalAlert(json.message || 'Unable to load notice.', 'error');
            return;
        }
        const { ui_pack, notice } = json.data;
        currentNotice = notice;
        applyUiKeys(ui_pack);

        const fb = document.getElementById('fallbackBanner');
        if (fb) {
            if (notice.fallback_used || (ui_pack && ui_pack.fallback_used)) {
                fb.textContent = notice.fallback_notice || (ui_pack && ui_pack.keys && ui_pack.keys.fallback_banner) || 'Displaying approved English notice pending official translation approval.';
                fb.classList.remove('hidden');
            } else {
                fb.classList.add('hidden');
            }
        }

        document.getElementById('noticeMetaCode').textContent = (notice.notice_code || 'DPDP-NOTICE') + ' • ' + String(notice.served_language || 'en').toUpperCase();
        document.getElementById('noticeTitle').textContent = notice.title || 'Consent Notice';
        document.getElementById('noticeVersion').textContent = 'v' + (notice.version || '1.0');
        document.getElementById('noticeFiduciary').textContent = notice.data_fiduciary_name || 'PrivacyHQ';
        document.getElementById('noticeDpo').textContent = notice.dpo_contact_email || 'dpo@privacyhq.local';
        document.getElementById('noticeSummary').textContent = notice.summary_text || '';
        document.getElementById('noticeWithdrawalHint').textContent = notice.withdrawal_instructions || '';

        const pContainer = document.getElementById('purposesContainer');
        const grantLabel = (ui_pack && ui_pack.keys && ui_pack.keys.grant_toggle_label) || 'I explicitly consent to processing for this purpose';
        const purposes = notice.purposes || [];
        if (!purposes.length) {
            pContainer.innerHTML = '<p class="text-xs text-slate-400">No active purposes published.</p>';
            return;
        }
        pContainer.innerHTML = purposes.map(p => `
            <div class="p-4 rounded-xl border border-slate-200 hover:border-indigo-300 bg-slate-50/50 space-y-2">
                <div class="flex items-start justify-between gap-4">
                    <div>
                        <div class="flex items-center gap-2">
                            <span class="font-bold text-sm text-slate-900">${esc(p.purpose_name)}</span>
                            ${p.is_essential ? '<span class="px-2 py-0.5 text-[10px] rounded bg-blue-100 text-blue-800 font-semibold">Essential</span>' : '<span class="px-2 py-0.5 text-[10px] rounded bg-slate-200 text-slate-700">Optional</span>'}
                        </div>
                        <p class="text-xs text-slate-600 mt-1">${esc(p.description || '')}</p>
                        <p class="text-[11px] text-slate-500 mt-1">
                            <strong>Data Categories:</strong> ${esc(p.personal_data_categories || 'Contact Data')} &bull;
                            <strong>Retention:</strong> ${esc(p.retention_text || 'Policy Limit')}
                        </p>
                    </div>
                </div>
                <label class="flex items-center gap-2 pt-2 border-t border-slate-200 cursor-pointer">
                    <input type="checkbox" class="purpose-decision-chk w-4 h-4 text-emerald-600 rounded" data-purpose-id="${p.id}" data-purpose-code="${esc(p.purpose_code || '')}">
                    <span class="text-xs font-medium text-slate-800">${esc(grantLabel)}</span>
                </label>
            </div>
        `).join('');
    }

    document.addEventListener('DOMContentLoaded', async () => {
        await loadLanguages();
        await loadNotice(currentLang);

        const langSel = document.getElementById('langSelect');
        if (langSel) {
            langSel.addEventListener('change', (e) => loadNotice(e.target.value));
        }

        const ageInput = document.getElementById('citizenAge');
        const guardianPanel = document.getElementById('guardianPanel');
        if (ageInput && guardianPanel) {
            ageInput.addEventListener('input', () => {
                const age = parseInt(ageInput.value, 10);
                guardianPanel.classList.toggle('hidden', !(age > 0 && age < 18));
            });
        }

        const verifyBtn = document.getElementById('btnVerifyGuardian');
        if (verifyBtn) {
            verifyBtn.addEventListener('click', async () => {
                const childEmail = document.getElementById('citizenEmail').value.trim();
                const guardianName = document.getElementById('guardianName').value.trim();
                const guardianEmail = document.getElementById('guardianEmail').value.trim();
                const relationship = document.getElementById('guardianRelationship').value;
                const provider = document.getElementById('guardianProvider').value;
                if (!childEmail || !guardianName || !guardianEmail) {
                    showPortalAlert('Please enter Child Email, Guardian Name, and Guardian Email before verification.', 'error');
                    return;
                }
                const res = await fetch('../backend/api/public/age-verify.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({
                        child_email: childEmail,
                        declared_age: parseInt(ageInput.value, 10) || 15,
                        guardian_name: guardianName,
                        guardian_email: guardianEmail,
                        relationship,
                        provider,
                        tenant: cfg.tenantSlug || ''
                    })
                });
                const json = await res.json();
                const statusEl = document.getElementById('guardianVerifyStatus');
                if (json.success && json.data && json.data.verification_status === 'verified') {
                    guardianVerified = true;
                    statusEl.textContent = `Verified (${json.data.provider}${json.data.is_sandbox ? ' — SANDBOX' : ''}) Ref: ${json.data.provider_reference}`;
                    statusEl.className = 'text-xs text-emerald-700 font-bold';
                    showPortalAlert('Parental / guardian verification succeeded.', 'success');
                } else {
                    guardianVerified = false;
                    statusEl.textContent = 'Verification Failed / Pending Provider Setup: ' + (json.message || 'Unverified');
                    statusEl.className = 'text-xs text-red-700 font-bold';
                    showPortalAlert(json.message || 'Guardian verification could not complete.', 'error');
                }
            });
        }

        const form = document.getElementById('citizenConsentForm');
        const btnSendOtp = document.getElementById('btnConsentSendOtp');
        const btnVerifyOtp = document.getElementById('btnConsentVerifyOtp');
        if (btnSendOtp) {
            btnSendOtp.addEventListener('click', async () => {
                const email = (document.getElementById('citizenEmail').value || document.getElementById('withdrawEmailInput').value).trim();
                if (!email) return showPortalAlert('Enter your email address first.', 'error');
                const res = await fetch('../backend/api/public/dsar-verify-otp.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ tenant: cfg.tenantSlug || '', action: 'send', email, purpose: 'consent_capture' })
                });
                const json = await res.json();
                if (json.success && json.data) {
                    const prev = json.data.dev_otp_preview ? ` [Preview: ${json.data.dev_otp_preview}]` : '';
                    document.getElementById('consentOtpStatus').textContent = 'OTP sent.' + prev;
                    showPortalAlert('OTP sent to your registered channel.' + prev, 'success');
                } else {
                    showPortalAlert(json.message || 'Failed to send OTP.', 'error');
                }
            });
        }
        if (btnVerifyOtp) {
            btnVerifyOtp.addEventListener('click', async () => {
                const email = (document.getElementById('citizenEmail').value || document.getElementById('withdrawEmailInput').value).trim();
                const otp = document.getElementById('consentOtpInput').value.trim();
                if (!email || !otp) return showPortalAlert('Enter email and 6-digit OTP.', 'error');
                const res = await fetch('../backend/api/public/dsar-verify-otp.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ tenant: cfg.tenantSlug || '', action: 'verify', email, otp, purpose: 'consent_capture' })
                });
                const json = await res.json();
                if (json.success && json.data && json.data.verification_token) {
                    consentOtpToken = json.data.verification_token;
                    document.getElementById('consentOtpStatus').textContent = 'OTP Verified';
                    document.getElementById('consentOtpStatus').className = 'text-emerald-700 font-bold';
                    showPortalAlert('Identity verified for preference changes/withdrawal.', 'success');
                } else {
                    showPortalAlert(json.message || 'OTP verification failed.', 'error');
                }
            });
        }
        if (form) {
            form.addEventListener('submit', async (e) => {
                e.preventDefault();
                const email = document.getElementById('citizenEmail').value.trim();
                const name = document.getElementById('citizenName').value.trim();
                const ageVal = document.getElementById('citizenAge').value.trim();
                const checkboxes = document.querySelectorAll('.purpose-decision-chk');
                const decisions = Array.from(checkboxes).map(chk => ({
                    purpose_id: parseInt(chk.dataset.purposeId, 10),
                    purpose_code: chk.dataset.purposeCode,
                    decision: chk.checked ? 'opt_in' : 'opt_out'
                }));

                const res = await fetch('../backend/api/public/consent-capture.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({
                        tenant: cfg.tenantSlug || '',
                        email,
                        name,
                        declared_age: ageVal ? parseInt(ageVal, 10) : null,
                        language: currentLang,
                        notice_code: currentNotice ? currentNotice.notice_code : null,
                        channel: 'citizen_portal',
                        verification_token: consentOtpToken,
                        decisions
                    })
                });
                const json = await res.json();
                if (!json.success || !json.data) {
                    showPortalAlert(json.message || 'Failed to save consent preferences.', 'error');
                    return;
                }
                const d = json.data;
                document.getElementById('receiptSection').classList.remove('hidden');
                document.getElementById('receiptCodeValue').textContent = d.receipt_code;
                const list = document.getElementById('receiptItemsList');
                list.innerHTML = (d.consents || []).map(item => `
                    <div class="flex flex-wrap items-center justify-between gap-2 bg-white p-3 rounded-lg border border-emerald-200">
                        <div>
                            <strong>${esc(item.purpose_name)}</strong>: <span class="font-mono">${esc(item.status)}</span>
                            <div class="text-[11px] text-slate-500">Token: <code class="font-mono">${esc(item.withdrawal_token)}</code></div>
                        </div>
                        <button type="button" onclick="window.withdrawSingleToken('${esc(item.withdrawal_token)}')" class="px-3 py-1 bg-red-600 hover:bg-red-700 text-white rounded text-xs">Withdraw Now</button>
                    </div>
                `).join('');
                showPortalAlert(d.requires_guardian_verification
                    ? 'Saved as Pending Guardian Verification. Verify a parent/guardian above before processing activates.'
                    : 'Your granular consent preferences have been saved.', 'success');
            });
        }

        const wBtn = document.getElementById('btnOneClickWithdraw');
        if (wBtn) {
            wBtn.addEventListener('click', () => {
                const token = document.getElementById('withdrawTokenInput').value.trim();
                const email = document.getElementById('withdrawEmailInput').value.trim();
                const reason = document.getElementById('withdrawReasonInput').value.trim() || 'One-click withdrawal via Citizen Portal';
                performWithdrawal({ withdrawal_token: token, email, reason });
            });
        }

        if (cfg.initialWithdrawToken) {
            document.getElementById('withdrawTokenInput').value = cfg.initialWithdrawToken;
        }
    });

    async function performWithdrawal(payload) {
        payload.tenant = cfg.tenantSlug || '';
        if (!payload.withdrawal_token && consentOtpToken) {
            payload.verification_token = consentOtpToken;
        }
        const res = await fetch('../backend/api/public/consent-withdraw.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(payload)
        });
        const json = await res.json();
        if (json.success) {
            showPortalAlert(`Consent withdrawn (${json.data.withdrawn_count} record(s), Ref: ${json.data.reference_id}).`, 'success');
        } else {
            showPortalAlert(json.message || 'Withdrawal failed.', 'error');
        }
    }

    window.withdrawSingleToken = function (token) {
        performWithdrawal({ withdrawal_token: token, reason: 'Citizen instant one-click withdrawal from receipt' });
    };
})();
