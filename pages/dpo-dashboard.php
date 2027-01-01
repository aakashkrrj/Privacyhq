<?php
// pages/dpo-dashboard.php - Dedicated DPDP Data Protection Officer (DPO) Analytics & Operational Monitoring
if (!defined('IN_APP')) {
    header('Location: ../index.php?page=dpo-dashboard');
    exit;
}
?>
<div class="space-y-6 pb-20">
    <div class="flex flex-wrap items-center justify-between gap-4">
        <div>
            <h1 class="text-2xl font-bold text-gray-800 flex items-center gap-2">
                <span class="material-symbols-outlined text-indigo-600">monitoring</span>
                DPO Compliance &amp; Analytics Dashboard
            </h1>
            <p class="text-sm text-gray-500">Live tenant-scoped DPDP consent rates, DSAR SLA compliance, guardian checks, integration sync &amp; cryptographic audit integrity.</p>
        </div>
        <div class="flex flex-wrap gap-2">
            <a id="dpoExportCsvBtn" href="backend/api/dashboard/dpo-metrics.php?export=csv" class="px-3 py-2 text-xs font-semibold bg-emerald-600 hover:bg-emerald-700 text-white rounded-lg flex items-center gap-1">
                <span class="material-symbols-outlined text-sm">download</span> Export CSV
            </a>
            <button type="button" onclick="window.print()" class="px-3 py-2 text-xs font-semibold bg-gray-700 hover:bg-gray-800 text-white rounded-lg flex items-center gap-1">
                <span class="material-symbols-outlined text-sm">print</span> Print / PDF Report
            </button>
        </div>
    </div>

    <!-- Filters -->
    <div class="bg-white rounded-xl border border-gray-200 p-4 grid grid-cols-1 sm:grid-cols-4 gap-3">
        <div>
            <label class="block text-[11px] font-semibold text-gray-500 mb-1">From Date</label>
            <input type="date" id="dpo-from-date" class="w-full border border-gray-300 rounded-lg px-3 py-1.5 text-xs">
        </div>
        <div>
            <label class="block text-[11px] font-semibold text-gray-500 mb-1">To Date</label>
            <input type="date" id="dpo-to-date" class="w-full border border-gray-300 rounded-lg px-3 py-1.5 text-xs">
        </div>
        <div>
            <label class="block text-[11px] font-semibold text-gray-500 mb-1">Purpose Filter</label>
            <select id="dpo-purpose-filter" class="w-full border border-gray-300 rounded-lg px-3 py-1.5 text-xs">
                <option value="">All Purposes</option>
            </select>
        </div>
        <div class="flex items-end gap-2">
            <button type="button" id="btnApplyDpoFilters" class="w-full bg-indigo-600 hover:bg-indigo-700 text-white rounded-lg px-4 py-2 text-xs font-semibold">Apply Filters</button>
        </div>
    </div>

    <!-- Top KPIs -->
    <div class="grid grid-cols-2 md:grid-cols-4 gap-4">
        <div class="bg-white rounded-xl border border-gray-200 p-4">
            <p class="text-xs text-gray-500">Active Consents</p>
            <h2 id="dpo-active-consents" class="text-2xl font-bold text-emerald-600 mt-1">0</h2>
            <p class="text-[11px] text-gray-400 mt-1">Grant Rate: <span id="dpo-grant-rate">0%</span></p>
        </div>
        <div class="bg-white rounded-xl border border-gray-200 p-4">
            <p class="text-xs text-gray-500">Withdrawn Consents</p>
            <h2 id="dpo-withdrawn-consents" class="text-2xl font-bold text-red-600 mt-1">0</h2>
            <p class="text-[11px] text-gray-400 mt-1">Withdrawal Rate: <span id="dpo-withdraw-rate">0%</span></p>
        </div>
        <div class="bg-white rounded-xl border border-gray-200 p-4">
            <p class="text-xs text-gray-500">DSAR SLA Compliance</p>
            <h2 id="dpo-dsar-sla" class="text-2xl font-bold text-indigo-600 mt-1">100%</h2>
            <p class="text-[11px] text-gray-400 mt-1">Pending: <span id="dpo-dsar-pending">0</span> &bull; Overdue: <span id="dpo-dsar-overdue">0</span></p>
        </div>
        <div class="bg-white rounded-xl border border-gray-200 p-4">
            <p class="text-xs text-gray-500">Audit Chain Integrity</p>
            <h2 id="dpo-audit-status" class="text-2xl font-bold text-blue-600 mt-1">Verifying...</h2>
            <p class="text-[11px] text-gray-400 mt-1">Avg DSAR Resolution: <span id="dpo-avg-res">0.0d</span></p>
        </div>
    </div>

    <!-- Purpose & Channel Analytics + DSAR Breakdown -->
    <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
        <div class="bg-white rounded-xl border border-gray-200 p-5">
            <h3 class="text-sm font-bold text-gray-800 mb-3">Consent by Purpose &amp; Channel</h3>
            <div id="dpoPurposeTable" class="text-xs text-gray-600 mb-4">Loading...</div>
            <div id="dpoChannelTable" class="text-xs text-gray-600 border-t pt-3">Loading...</div>
        </div>
        <div class="bg-white rounded-xl border border-gray-200 p-5">
            <h3 class="text-sm font-bold text-gray-800 mb-3">DSAR Volumes by Type &amp; Status</h3>
            <div id="dpoDsarBreakdown" class="text-xs text-gray-600">Loading...</div>
        </div>
    </div>

    <!-- Operational & Integration Health -->
    <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
        <div class="bg-white rounded-xl border border-gray-200 p-5">
            <h3 class="text-sm font-bold text-gray-800 mb-2">Guardian &amp; Age Verifications <span class="px-1.5 py-0.5 text-[10px] rounded bg-amber-100 text-amber-800 font-semibold">DEMO / SANDBOX</span></h3>
            <div id="dpoGuardianBox" class="text-xs text-gray-600 space-y-1">Loading...</div>
        </div>
        <div class="bg-white rounded-xl border border-gray-200 p-5">
            <h3 class="text-sm font-bold text-gray-800 mb-2">Consent Managers &amp; Webhooks <span class="px-1.5 py-0.5 text-[10px] rounded bg-amber-100 text-amber-800 font-semibold">DEMO / SANDBOX</span></h3>
            <div id="dpoIntegrationBox" class="text-xs text-gray-600 space-y-1">Loading...</div>
        </div>
        <div class="bg-white rounded-xl border border-gray-200 p-5">
            <h3 class="text-sm font-bold text-gray-800 mb-2">Audit Log Chain Verification</h3>
            <div id="dpoChainBox" class="text-xs text-gray-600 space-y-1">Loading...</div>
        </div>
    </div>

    <!-- Trends -->
    <div class="bg-white rounded-xl border border-gray-200 p-5">
        <h3 class="text-sm font-bold text-gray-800 mb-3">Consent &amp; DSAR Daily Activity Trends</h3>
        <div id="dpoTrendBox" class="text-xs text-gray-600">Loading trends...</div>
    </div>
</div>
<script src="assets/js/dpo-dashboard.js"></script>
