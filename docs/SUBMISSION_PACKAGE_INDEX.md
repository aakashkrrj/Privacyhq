# PrivacyHQ (SL-03 Consent Management Platform) — Local College Submission Package

## 1. Project Overview
**PrivacyHQ** is a local full-stack web implementation of an Enterprise Data Governance & DPDP Act **Service Line 3 (SL-03) Consent Management Platform**, built in **PHP 8.2.12**, **MariaDB 10.4**, and **Tailwind CSS** (`C:\xampp\htdocs\governance`). It demonstrates granular Rule 3 consent notices, cryptographic consent receipts, one-click withdrawal, verifiable parental/guardian consent (sandbox), multilingual packs (English, approved Hindi, and structured placeholders for all 22 Eighth Schedule languages), Citizen DSAR & Section 14 Nomination workflows with Sandbox OTP verification, DPO Analytics, RBAC least-privilege enforcement, AES-256-GCM PII encryption, SHA-256 hash-chained immutable audit logs, REST API v1, and SSRF-hardened webhooks.

> **Important Scope Disclaimer:** External government/regulatory services (**UIDAI AUA/KUA**, **DigiLocker**, **DPBI Consent Manager**, **NIC Parichay SSO**, production **SMS/Email OTP gateways**), **21 Eighth Schedule official legal translations**, and **MeitY/NIC cloud production hosting** remain explicitly **DEMO / SANDBOX** or fail-closed outside this local XAMPP academic submission.

---

## 2. Submission Documentation Index (Complete Technical Package)

| Deliverable | Document |
|---|---|
| **RFP Compliance Matrix & Completion Summary** | [`IMPLEMENTATION_SUMMARY.md`](IMPLEMENTATION_SUMMARY.md) |
| **System & Multi-Tenant Architecture** | [`ARCHITECTURE.md`](ARCHITECTURE.md) |
| **Database Schema & Migrations (`020`–`026`)** | [`DATABASE_MIGRATIONS.md`](DATABASE_MIGRATIONS.md) |
| **Consent, Guardian & DSAR Lifecycle Workflows** | [`WORKFLOWS_CONSENT_GUARDIAN_DSAR.md`](WORKFLOWS_CONSENT_GUARDIAN_DSAR.md) |
| **REST API v1 & OpenAPI 3.0.3 Reference** | [`API_DOCUMENTATION.md`](API_DOCUMENTATION.md) |
| **RBAC Permission Matrix (Roles 1–5)** | [`RBAC_PERMISSION_MATRIX.md`](RBAC_PERMISSION_MATRIX.md) |
| **Security Implementation & Review Report** | [`SECURITY_REVIEW.md`](SECURITY_REVIEW.md) |
| **Encryption & Key Management (`AES-256-GCM`)** | [`ENCRYPTION_KEY_MANAGEMENT.md`](ENCRYPTION_KEY_MANAGEMENT.md) |
| **Audit Retention & WORM Archival** | [`AUDIT_RETENTION_GUIDE.md`](AUDIT_RETENTION_GUIDE.md) |
| **Sandbox Integrations Guide (`DEMO / SANDBOX`)** | [`SANDBOX_INTEGRATION_GUIDE.md`](SANDBOX_INTEGRATION_GUIDE.md) |
| **External SSO & Integration Spec** | [`SSO_EXTERNAL_INTEGRATIONS.md`](SSO_EXTERNAL_INTEGRATIONS.md) |
| **Multilingual Tracker (English + 22 Eighth Schedule)** | [`../assets/i18n/TRANSLATION_TRACKER.md`](../assets/i18n/TRANSLATION_TRACKER.md) |
| **QA Test Report & Evidence Reports** | [`QA_TEST_REPORT.md`](QA_TEST_REPORT.md) & [`VERIFICATION_EVIDENCE_REPORTS.md`](VERIFICATION_EVIDENCE_REPORTS.md) |
| **Known Limitations & External Dependencies** | [`KNOWN_LIMITATIONS_DEPENDENCIES.md`](KNOWN_LIMITATIONS_DEPENDENCIES.md) |
| **Backup, DR & Deployment Guides** | [`BACKUP_DR_GUIDE.md`](BACKUP_DR_GUIDE.md), [`DEPLOYMENT_GUIDE.md`](DEPLOYMENT_GUIDE.md), [`PRODUCTION_DEPLOYMENT_CHECKLIST.md`](PRODUCTION_DEPLOYMENT_CHECKLIST.md) |

---

## 3. Core Platform Module Descriptions
1. **Consent Management & Rule 3 Studio (`pages/consent-management.php`, `public/consent-preference.php`)**: Purpose registry, Rule 3 notice builder enforcing active-purpose linking, SHA-256 notice snapshots, opt-in receipts (`PHQ-CR-*`), one-click token/OTP withdrawal (`PHQ-WD-*`), statutory lawful-basis retention justification, and 23-language fallback UI.
2. **Parental / Guardian Consent (`ParentalConsentService`, `AgeVerification/*`)**: Automatically holds under-18 consents (`pending_verification`), activates child consents upon `DEMO / SANDBOX` guardian verification, enforces fail-closed adapters (`UidaiAgeAdapter`, `DigiLockerAdapter`), and cascades withdrawals when revoked.
3. **Citizen DSAR & Section 14 Nomination Portal (`public/dsar-portal.php`, `pages/dsr-management.php`)**: Supports Access, Correction (field diffs), Erasure, Nomination (`dsr_nominations` encrypted), and Grievance requests gated by single-use OTP tokens (`OtpService`).
4. **DPO Analytics & Regulatory Reporting (`pages/dpo-dashboard.php`, `pages/reports.php`)**: Live KPIs, purpose/channel/status breakdowns, SLA overdue tracking, guardian & webhook telemetry, audit chain verification banner, CSV export, and PDF/XLSX generators.
5. **Security, RBAC & Compliance Core (`Role Management`, `Audit Logs`, `Risk Register`, `Vendors`, `Incidents`, `Policies`, `ROPA`, `Settings`)**: Least-privilege Roles `1`–`5`, system role protection (`role_id <= 5` immutable metadata, Role `1` protected matrix), CSRF tokens, `HttpOnly`/`SameSite=Lax` sessions with ID regeneration, `finfo_file` + `.htaccess` upload isolation, `AES-256-GCM` PII + HMAC blind indexes, and append-only trigger-protected audit trails.

---

## 4. Local XAMPP Installation & Safe Demo Setup Guide

### Prerequisites
- Windows + **XAMPP** (**Apache 2.4**, **PHP 8.2+**, **MariaDB 10.4+**)
- Project placed in `C:\xampp\htdocs\governance`
- External encryption key file initialized outside web root (`C:\privacyhq_keys\encryption_keys.json`; set `PRIVACYHQ_KEY_FILE`)

### Running Locally
1. Start **Apache** and **MySQL (MariaDB)** from XAMPP Control Panel.
2. Set Apache environment variables (for local demo mode only):
   - `PRIVACYHQ_ENV=local`
   - `PRIVACYHQ_OTP_DEV_PREVIEW=true`
   - `PRIVACYHQ_KEY_FILE=C:/privacyhq_keys/encryption_keys.json`
3. Verify health readiness: open `http://localhost/governance/backend/api/health.php` (expects HTTP `200`, `"status": "healthy"`).
4. Optional DB Preparation (requires explicit operator approval & backup first):
   - Always take a backup before modifying `privacyhq`:
     ```powershell
     C:\xampp\mysql\bin\mysqldump.exe -u root --single-transaction --routines --triggers --result-file="privacyhq_pre_demo_backup.sql" privacyhq
     ```
   - Review [`../database/rbac_live_sync_proposal.sql`](../database/rbac_live_sync_proposal.sql) and [`../database/college_demo_setup_proposal.sql`](../database/college_demo_setup_proposal.sql) before applying.

### Safe Test-Only Demo Account Structure (No Hardcoded Secrets)
For live classroom/viva walkthroughs on an isolated local database copy, provision test-only accounts mapped to the 5 least-privilege system roles using PHP `password_hash()` locally:

| Role ID | Role Name | Recommended Local Demo Email | Expected Portal Permissions |
|---|---|---|---|
| `1` | Super Admin | `demo.admin@college.local` | Full platform, Users, Roles, API Keys, SSO Config |
| `2` | DPO / Privacy Officer | `demo.dpo@college.local` | DPO Analytics, Consent/Notices, DSAR Fulfilment, Reports, Audit Logs (no User/Role Admin) |
| `3` | Compliance Assessor | `demo.assessor@college.local` | Dashboard, Assessments, Vendor Risk (`403` on Users, Audit Logs, DPO Analytics) |
| `4` | Audit Specialist | `demo.auditor@college.local` | Read-only Dashboard, Audit Logs, Reports |
| `5` | Business User | `demo.user@college.local` | Self-service Profile, Password, Notification Preferences (`403` on Admin Console) |

Generate a local password hash safely without storing plaintext secrets in source files:
```powershell
C:\xampp\php\php.exe -r "echo password_hash(readline('Enter local demo password: '), PASSWORD_DEFAULT);"
```

---

## 5. End-to-End 15-Step Local Demonstration Walkthrough

Tested end-to-end (**15 / 15 PASS**, zero console or HTTP 5xx errors) against isolated `privacyhq_college_demo`:
1. **Create Consent Purpose** -> Log in as Admin (`index.php?page=consent` -> SL-03 Studio -> **Purposes**) and add a clearly labelled purpose (`DEMO College Learning Analytics`).
2. **Publish Linked Rule 3 Notice** -> Switch to **Notices (Rule 3)**, link the purpose (unlinked publish is rejected with `400`), and publish `DEMO-NTC-*`.
3. **Open Public Consent Portal** -> Open `public/consent-preference.php`, confirm visible **`DEMO / SANDBOX`** badge, test approved **Hindi (`hi`)** translation and **Tamil (`ta`)** (`[PENDING LEGAL REVIEW]` -> English fallback banner).
4. **Grant Granular Consent** -> Enter citizen email, name, adult age (`22`), explicitly opt in, and submit.
5. **Inspect Receipt** -> Verify generated `PHQ-CR-*` receipt code and per-purpose withdrawal token.
6. **One-Click Withdraw** -> Click **Withdraw Now** in the receipt panel -> receive `PHQ-WD-*` confirmation.
7. **Verify Consent Audit History** -> Inspect `consent_history` showing `opt_in -> withdrawn` with SHA-256 `entry_hash`.
8. **Trigger Minor Guardian Hold** -> Submit consent with `age=14` -> consent persists strictly in `pending_verification`.
9. **Complete Sandbox Guardian Verification** -> Fill guardian details, choose **DEMO / SANDBOX — Local Age Adapter**, click **Verify Guardian & Age** -> receives `SBX-AGE-*` reference and transitions consent to `opt_in`.
10. **Verify Identity via Sandbox OTP** -> Open `public/dsar-portal.php`, click **Send Verification OTP**, note `[Sandbox OTP Preview: ...]`, and verify single-use OTP.
11. **Submit Citizen DSAR Access Request** -> Submit `Right to Access Personal Data` -> receive `DSR-*` tracking code.
12. **DPO Reviews & Completes DSAR** -> Log in as **Role 2 (DPO)**, open `index.php?page=dsr-management`, click **Status**, transition request to `completed` with audit comments.
13. **Submit Section 14 Nomination** -> On `public/dsar-portal.php`, verify fresh citizen OTP, choose `Right to Nominate Representative`, enter minimized `last 4` ID digits (`4321`) and submit.
14. **Inspect DPO Analytics & Reporting** -> Open `index.php?page=dpo-dashboard` (view live metrics, guardian/integration boxes, Export CSV/PDF) and `index.php?page=reports`.
15. **Verify Audit Integrity & WORM Bundle** -> Confirm `AuditChainService::verifyTableChain()` reports `verified: true, broken_links: 0` on both `audit_logs` & `consent_history` and `bundle_sha256` manifest matches.

---

## 6. Module Screenshot Gallery (`docs/screenshots/`)

| # | Module / Screen | Capture |
|---|---|---|
| 01 | **Login & Sandbox OIDC / SAML 2.0 SSO Options** | ![Login SSO](screenshots/01-login-sso-sandbox.png) |
| 02 | **Admin Governance Dashboard** | ![Admin Dashboard](screenshots/02-admin-dashboard.png) |
| 03 | **SL-03 Consent & Rule 3 Notice Studio** | ![Consent Studio](screenshots/03-consent-studio-purposes-notices.png) |
| 04 | **Public Consent Portal (`hi` Multilingual View)** | ![Public Consent Hindi](screenshots/04-public-consent-portal-multilingual.png) |
| 05 | **Consent Receipt & One-Click Withdrawal** | ![Consent Receipt](screenshots/05-consent-receipt-and-withdrawal.png) |
| 06 | **Guardian Verification (`DEMO / SANDBOX` Minor Flow)** | ![Guardian Sandbox](screenshots/06-guardian-consent-sandbox.png) |
| 07 | **Citizen DSAR Portal (Sandbox OTP & Section 14 Nomination)** | ![Citizen DSAR](screenshots/07-citizen-dsar-portal-otp-nomination.png) |
| 08 | **DPO DSAR Request Processing (`Role 2`)** | ![DPO DSAR](screenshots/08-dpo-dsar-processing.png) |
| 09 | **DPO Compliance & Analytics Dashboard** | ![DPO Analytics](screenshots/09-dpo-analytics-dashboard.png) |
| 10 | **RBAC Role & Permission Policies Matrix** | ![RBAC Matrix](screenshots/10-rbac-role-matrix.png) |
| 11 | **Immutable Audit Logs & WORM View** | ![Audit Logs](screenshots/11-audit-logs-worm.png) |
| 12 | **Responsive Mobile Layout (`360×800`)** | ![Mobile 360](screenshots/12-mobile-360-public-consent.png) |
