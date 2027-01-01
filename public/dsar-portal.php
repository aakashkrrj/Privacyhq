<?php
// public/dsar-portal.php - Citizen-Facing DPDP Data Rights (DSAR) Portal
require_once __DIR__ . '/../backend/config/db.php';
$tenantSlug = htmlspecialchars((string)($_GET['tenant'] ?? ''), ENT_QUOTES, 'UTF-8');
$initialLang = htmlspecialchars((string)($_GET['lang'] ?? 'en'), ENT_QUOTES, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Citizen DSAR Portal — PrivacyHQ</title>
    <link rel="stylesheet" href="../assets/css/sdc-fallback.css">
    <script src="https://cdn.tailwindcss.com"></script>
</head>
<body class="bg-slate-50 text-slate-800 min-h-screen">
    <header class="bg-slate-900 text-white shadow">
        <div class="max-w-4xl mx-auto px-4 py-4 flex flex-wrap items-center justify-between gap-4">
            <div>
                <div class="flex flex-wrap items-center gap-2">
                    <h1 id="i18n-dsar-title" class="text-xl font-bold">Citizen Data Rights (DSAR) Portal</h1>
                    <span class="px-2 py-0.5 text-[10px] font-semibold uppercase tracking-wide rounded bg-amber-500/20 text-amber-200 border border-amber-400/40 whitespace-nowrap">DEMO / SANDBOX</span>
                </div>
                <p id="i18n-dsar-subtitle" class="text-xs text-slate-300 mt-0.5">Submit requests for Access, Correction, Erasure, Nomination, or Grievance under the DPDP Act.</p>
            </div>
            <div class="flex flex-wrap items-center gap-2 sm:gap-3 w-full sm:w-auto">
                <select id="dsarLangSelect" class="bg-slate-800 border border-slate-600 text-white text-xs rounded-lg px-3 py-1.5 max-w-full min-w-0"></select>
                <a href="consent-preference.php" class="text-xs bg-emerald-600 hover:bg-emerald-700 px-3 py-1.5 rounded-lg font-medium whitespace-nowrap">Consent Portal</a>
            </div>
        </div>
    </header>

    <main class="max-w-4xl mx-auto px-4 py-8 space-y-6">
        <div id="dsarPortalAlert" class="hidden p-4 rounded-xl text-sm border"></div>

        <!-- Step 1: Identity Verification via OTP -->
        <section class="bg-white rounded-2xl shadow-sm border border-slate-200 p-6 space-y-4">
            <h2 class="text-base font-bold text-slate-900">1. Identity Verification (OTP) <span class="ml-1 px-2 py-0.5 text-[10px] rounded bg-amber-100 text-amber-800 font-bold uppercase">DEMO / SANDBOX Provider</span></h2>
            <div class="grid grid-cols-1 md:grid-cols-4 gap-3">
                <input type="email" id="citizenEmail" required placeholder="Your registered email" class="px-3 py-2 border rounded-lg text-sm md:col-span-2">
                <button type="button" id="btnSendOtp" class="px-4 py-2 bg-indigo-600 hover:bg-indigo-700 text-white rounded-lg text-xs font-semibold">Send Verification OTP</button>
                <div class="flex gap-2">
                    <input type="text" id="otpCodeInput" placeholder="6-digit OTP" class="px-3 py-2 border rounded-lg text-sm w-28">
                    <button type="button" id="btnVerifyOtp" class="px-3 py-2 bg-emerald-600 hover:bg-emerald-700 text-white rounded-lg text-xs font-semibold">Verify</button>
                </div>
            </div>
            <p id="otpStatusMsg" class="text-xs text-slate-500">Verify your email via OTP before submitting or tracking requests.</p>
        </section>

        <!-- Step 2: Submit DSAR -->
        <form id="citizenDsarForm" class="bg-white rounded-2xl shadow-sm border border-slate-200 p-6 space-y-4">
            <h2 class="text-base font-bold text-slate-900">2. Submit Data Principal Right Request</h2>
            <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
                <div>
                    <label class="block text-xs font-semibold text-slate-700 mb-1">Full Name</label>
                    <input type="text" id="dsarName" required placeholder="Your Name" class="w-full px-3 py-2 border rounded-lg text-sm">
                </div>
                <div>
                    <label class="block text-xs font-semibold text-slate-700 mb-1">Phone (Optional)</label>
                    <input type="text" id="dsarPhone" placeholder="+91..." class="w-full px-3 py-2 border rounded-lg text-sm">
                </div>
                <div>
                    <label class="block text-xs font-semibold text-slate-700 mb-1">Request Type</label>
                    <select id="dsarTypeSelect" class="w-full px-3 py-2 border rounded-lg text-sm">
                        <option value="access">Right to Access Personal Data</option>
                        <option value="correction">Right to Correction / Updating</option>
                        <option value="erasure">Right to Erasure</option>
                        <option value="nomination">Right to Nominate Representative</option>
                        <option value="grievance">Grievance Redressal</option>
                    </select>
                </div>
            </div>

            <!-- Correction Fields (Conditional) -->
            <div id="correctionBox" class="hidden p-4 rounded-xl bg-blue-50 border border-blue-200 space-y-2">
                <h3 class="text-xs font-bold text-blue-900">Data Correction Details (Before &rarr; After)</h3>
                <div class="grid grid-cols-1 md:grid-cols-3 gap-2">
                    <input type="text" id="corrFieldName" placeholder="Field (e.g. Address / Phone)" class="px-3 py-2 border rounded-lg text-xs bg-white">
                    <input type="text" id="corrOldVal" placeholder="Current Value" class="px-3 py-2 border rounded-lg text-xs bg-white">
                    <input type="text" id="corrNewVal" placeholder="Requested Corrected Value" class="px-3 py-2 border rounded-lg text-xs bg-white">
                </div>
            </div>

            <!-- Nomination Fields (Conditional) -->
            <div id="nominationBox" class="hidden p-4 rounded-xl bg-purple-50 border border-purple-200 space-y-3">
                <h3 class="text-xs font-bold text-purple-900">Authorized Nominee Details (DPDP Section 14)</h3>
                <div class="grid grid-cols-1 md:grid-cols-3 gap-3">
                    <input type="text" id="nomName" placeholder="Nominee Full Name *" class="px-3 py-2 border rounded-lg text-xs bg-white">
                    <input type="text" id="nomRelationship" placeholder="Relationship (e.g. Spouse / Sibling) *" class="px-3 py-2 border rounded-lg text-xs bg-white">
                    <input type="email" id="nomEmail" placeholder="Nominee Email" class="px-3 py-2 border rounded-lg text-xs bg-white">
                    <input type="text" id="nomPhone" placeholder="Nominee Phone" class="px-3 py-2 border rounded-lg text-xs bg-white">
                    <input type="text" id="nomIdType" placeholder="ID Type (PAN / Passport / Voter ID)" class="px-3 py-2 border rounded-lg text-xs bg-white">
                    <input type="text" id="nomIdLast4" maxlength="4" placeholder="Last 4 digits only (minimized)" class="px-3 py-2 border rounded-lg text-xs bg-white">
                </div>
            </div>

            <div>
                <label class="block text-xs font-semibold text-slate-700 mb-1">Request Description</label>
                <textarea id="dsarDescription" rows="3" required placeholder="Describe your request clearly..." class="w-full px-3 py-2 border rounded-lg text-sm"></textarea>
            </div>

            <div class="flex justify-end">
                <button type="submit" class="px-6 py-2.5 bg-indigo-600 hover:bg-indigo-700 text-white rounded-xl text-sm font-semibold">Submit Data Request</button>
            </div>
        </form>

        <!-- Step 3: Track Status -->
        <section class="bg-white rounded-2xl shadow-sm border border-slate-200 p-6 space-y-4">
            <h2 class="text-base font-bold text-slate-900">3. Track Existing Request Status</h2>
            <div class="flex flex-wrap gap-3">
                <input type="text" id="trackCodeInput" placeholder="Request Code (e.g. DSR-1A2B3C4D)" class="px-3 py-2 border rounded-lg text-sm flex-1">
                <button type="button" id="btnTrackRequest" class="px-5 py-2 bg-slate-800 hover:bg-slate-900 text-white rounded-lg text-xs font-semibold">Track Request</button>
            </div>
            <div id="trackResultBox" class="hidden p-4 rounded-xl bg-slate-50 border border-slate-200 text-xs space-y-1"></div>
        </section>
    </main>

    <script>
        window.PUBLIC_DSAR_CFG = {
            tenantSlug: <?= json_encode($tenantSlug) ?>,
            initialLang: <?= json_encode($initialLang) ?>
        };
    </script>
    <script src="../assets/js/public-dsar.js"></script>
</body>
</html>
