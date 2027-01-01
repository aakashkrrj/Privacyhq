<?php
// public/consent-preference.php - Citizen-Facing DPDP Consent & Preference Centre (Multilingual, Granular, 1-Click Withdrawal, Guardian Gate)
require_once __DIR__ . '/../backend/config/db.php';
$tenantSlug = htmlspecialchars((string)($_GET['tenant'] ?? ''), ENT_QUOTES, 'UTF-8');
$initialToken = htmlspecialchars((string)($_GET['withdraw_token'] ?? ''), ENT_QUOTES, 'UTF-8');
$initialLang = htmlspecialchars((string)($_GET['lang'] ?? 'en'), ENT_QUOTES, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Citizen Consent & Preference Centre — PrivacyHQ</title>
    <link rel="stylesheet" href="../assets/css/sdc-fallback.css">
    <script src="https://cdn.tailwindcss.com"></script>
</head>
<body class="bg-slate-50 text-slate-800 min-h-screen">
    <header class="bg-slate-900 text-white shadow">
        <div class="max-w-4xl mx-auto px-4 py-4 flex flex-wrap items-center justify-between gap-4">
            <div>
                <h1 id="i18n-portal-title" class="text-xl font-bold inline-flex flex-wrap items-center gap-2">Citizen Consent &amp; Preference Centre <span class="px-2 py-0.5 text-[10px] font-semibold uppercase tracking-wide rounded bg-amber-500/20 text-amber-200 border border-amber-400/40">DEMO / SANDBOX</span></h1>
                <p id="i18n-portal-subtitle" class="text-xs text-slate-300 mt-0.5">Review processing purposes, manage your personal data preferences, and exercise DPDP Act rights.</p>
            </div>
            <div class="flex flex-wrap items-center gap-2 sm:gap-3 w-full sm:w-auto">
                <label for="langSelect" id="i18n-select-language" class="text-xs text-slate-300">Notice Language</label>
                <select id="langSelect" class="bg-slate-800 border border-slate-600 text-white text-xs rounded-lg px-3 py-1.5 max-w-full min-w-0"></select>
                <a href="dsar-portal.php" class="text-xs bg-indigo-600 hover:bg-indigo-700 px-3 py-1.5 rounded-lg font-medium whitespace-nowrap">Citizen DSAR Portal</a>
            </div>
        </div>
    </header>

    <main class="max-w-4xl mx-auto px-4 py-8 space-y-6">
        <div id="fallbackBanner" class="hidden p-4 rounded-xl bg-amber-50 border border-amber-300 text-amber-900 text-xs font-medium"></div>
        <div id="portalAlert" class="hidden p-4 rounded-xl text-sm border"></div>

        <!-- Published Rule 3 Notice Summary -->
        <section class="bg-white rounded-2xl shadow-sm border border-slate-200 p-6">
            <div class="flex flex-wrap items-start justify-between gap-4 border-b border-slate-100 pb-4 mb-4">
                <div>
                    <span class="text-[11px] uppercase tracking-wider font-semibold text-indigo-600" id="noticeMetaCode">RULE 3 CONSENT NOTICE</span>
                    <h2 id="noticeTitle" class="text-lg font-bold text-slate-900 mt-1">Loading notice...</h2>
                </div>
                <div class="text-right text-xs text-slate-500">
                    <div><strong id="i18n-notice-version">Notice Version</strong>: <span id="noticeVersion" class="font-mono">v1.0</span></div>
                    <div><strong id="i18n-data-fiduciary">Data Fiduciary</strong>: <span id="noticeFiduciary">PrivacyHQ</span></div>
                    <div><strong id="i18n-dpo-contact">DPO</strong>: <span id="noticeDpo">dpo@privacyhq.local</span></div>
                </div>
            </div>
            <p id="noticeSummary" class="text-sm text-slate-700 leading-relaxed"></p>
            <p id="noticeWithdrawalHint" class="text-xs text-slate-500 mt-3"></p>
        </section>

        <!-- Consent Capture Form -->
        <form id="citizenConsentForm" class="bg-white rounded-2xl shadow-sm border border-slate-200 p-6 space-y-6">
            <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
                <div>
                    <label for="citizenEmail" id="i18n-email-label" class="block text-xs font-semibold text-slate-700 mb-1">Email Address <span class="text-red-500">*</span></label>
                    <input type="email" id="citizenEmail" required placeholder="citizen@example.in" class="w-full px-3 py-2 border border-slate-300 rounded-lg text-sm">
                </div>
                <div>
                    <label for="citizenName" id="i18n-name-label" class="block text-xs font-semibold text-slate-700 mb-1">Full Name</label>
                    <input type="text" id="citizenName" placeholder="Optional" class="w-full px-3 py-2 border border-slate-300 rounded-lg text-sm">
                </div>
                <div>
                    <label for="citizenAge" id="i18n-age-label" class="block text-xs font-semibold text-slate-700 mb-1">Age (Years)</label>
                    <input type="number" id="citizenAge" min="1" max="120" placeholder="e.g. 25" class="w-full px-3 py-2 border border-slate-300 rounded-lg text-sm">
                </div>
            </div>

            <!-- OTP Verification Bar (Required to modify/withdraw existing registered email preferences without token) -->
            <div class="p-3 rounded-xl bg-slate-50 border border-slate-200 flex flex-wrap items-center gap-2 text-xs">
                <span class="font-semibold text-slate-700">Identity OTP <span class="px-1.5 py-0.5 text-[10px] rounded bg-amber-100 text-amber-800 font-bold">DEMO / SANDBOX</span> (required if updating/withdrawing an existing email):</span>
                <button type="button" id="btnConsentSendOtp" class="px-3 py-1.5 bg-indigo-600 hover:bg-indigo-700 text-white rounded-lg font-medium">Send OTP</button>
                <input type="text" id="consentOtpInput" maxlength="6" placeholder="6-digit OTP" class="px-2.5 py-1.5 border rounded-lg w-28 bg-white">
                <button type="button" id="btnConsentVerifyOtp" class="px-3 py-1.5 bg-emerald-600 hover:bg-emerald-700 text-white rounded-lg font-medium">Verify OTP</button>
                <span id="consentOtpStatus" class="text-slate-500"></span>
            </div>

            <!-- Minor / Verifiable Parental Guardian Panel -->
            <div id="guardianPanel" class="hidden p-4 rounded-xl bg-amber-50 border border-amber-200 space-y-4">
                <div>
                    <h3 id="i18n-guardian-title" class="text-sm font-bold text-amber-900">Verifiable Parental / Lawful Guardian Consent <span class="ml-1 px-1.5 py-0.5 text-[10px] rounded bg-amber-200 text-amber-900 font-bold">DEMO / SANDBOX</span></h3>
                    <p id="i18n-minor-notice" class="text-xs text-amber-800 mt-1">As the Data Principal is under 18 years of age, verifiable parental or lawful guardian consent is required before processing. Simulated verification only — not live UIDAI / DigiLocker.</p>
                </div>
                <div class="grid grid-cols-1 md:grid-cols-4 gap-3">
                    <input type="text" id="guardianName" placeholder="Parent / Guardian Name" class="px-3 py-2 border border-amber-300 rounded-lg text-xs bg-white">
                    <input type="email" id="guardianEmail" placeholder="Parent / Guardian Email" class="px-3 py-2 border border-amber-300 rounded-lg text-xs bg-white">
                    <select id="guardianRelationship" class="px-3 py-2 border border-amber-300 rounded-lg text-xs bg-white">
                        <option value="parent">Parent</option>
                        <option value="lawful_guardian">Lawful Guardian</option>
                    </select>
                    <select id="guardianProvider" class="px-3 py-2 border border-amber-300 rounded-lg text-xs bg-white">
                        <option value="sandbox">DEMO / SANDBOX — Local Age Adapter</option>
                        <option value="digilocker">DEMO / SANDBOX — DigiLocker Adapter (Offline Fail-Closed)</option>
                        <option value="uidai">DEMO / SANDBOX — UIDAI / Aadhaar VID Adapter (Offline Fail-Closed)</option>
                    </select>
                </div>
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <span id="guardianVerifyStatus" class="text-xs text-amber-900 font-medium">Status: Pending Guardian Verification</span>
                    <button type="button" id="btnVerifyGuardian" class="px-4 py-2 bg-amber-600 hover:bg-amber-700 text-white rounded-lg text-xs font-semibold">Verify Guardian &amp; Age</button>
                </div>
            </div>

            <div>
                <h3 id="i18n-purposes-heading" class="text-md font-bold text-slate-900">Granular Processing Purposes</h3>
                <p id="i18n-purposes-help" class="text-xs text-slate-500 mt-0.5 mb-4">Each purpose requires your explicit affirmative choice. No optional purpose is pre-selected.</p>
                <div id="purposesContainer" class="space-y-3"></div>
            </div>

            <div class="flex justify-end border-t border-slate-100 pt-4">
                <button type="submit" id="btnSubmitConsent" class="px-6 py-2.5 bg-emerald-600 hover:bg-emerald-700 text-white rounded-xl text-sm font-semibold shadow-sm">
                    Save &amp; Confirm Consent Preferences
                </button>
            </div>
        </form>

        <!-- Consent Receipt Card -->
        <section id="receiptSection" class="hidden bg-emerald-50 rounded-2xl border border-emerald-200 p-6 space-y-3">
            <h3 id="i18n-receipt-heading" class="text-base font-bold text-emerald-900">Consent Receipt &amp; Confirmation</h3>
            <p class="text-xs text-emerald-800">Receipt Code: <strong id="receiptCodeValue" class="font-mono"></strong></p>
            <p id="i18n-receipt-token-notice" class="text-xs text-emerald-700"></p>
            <div id="receiptItemsList" class="space-y-2 text-xs"></div>
        </section>

        <!-- One-Click Consent Withdrawal -->
        <section class="bg-white rounded-2xl shadow-sm border border-slate-200 p-6 space-y-4">
            <div>
                <h3 id="i18n-withdraw-btn" class="text-md font-bold text-red-700">One-Click Consent Withdrawal</h3>
                <p class="text-xs text-slate-500">Withdraw consent for any single purpose via your withdrawal token, or withdraw all active consents by email.</p>
            </div>
            <div class="grid grid-cols-1 md:grid-cols-3 gap-3">
                <input type="text" id="withdrawTokenInput" value="<?= $initialToken ?>" placeholder="Withdrawal Token (one-click)" class="px-3 py-2 border border-slate-300 rounded-lg text-xs">
                <input type="email" id="withdrawEmailInput" placeholder="Or your email address" class="px-3 py-2 border border-slate-300 rounded-lg text-xs">
                <input type="text" id="withdrawReasonInput" placeholder="Reason (Optional)" class="px-3 py-2 border border-slate-300 rounded-lg text-xs">
            </div>
            <div class="flex flex-wrap gap-3">
                <button type="button" id="btnOneClickWithdraw" class="px-4 py-2 bg-red-600 hover:bg-red-700 text-white rounded-lg text-xs font-semibold">One-Click Withdraw Consent</button>
            </div>
        </section>
    </main>

    <script>
        window.PUBLIC_PORTAL_CFG = {
            tenantSlug: <?= json_encode($tenantSlug) ?>,
            initialLang: <?= json_encode($initialLang) ?>,
            initialWithdrawToken: <?= json_encode($initialToken) ?>
        };
    </script>
    <script src="../assets/js/public-consent.js"></script>
</body>
</html>
