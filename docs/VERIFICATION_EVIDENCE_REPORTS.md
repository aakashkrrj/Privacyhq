# Verification Evidence Reports (Acceptance Artifacts Summary)

All automated acceptance checks below ran against isolated database `privacyhq_master_qa` (`http://127.0.0.1:8101/governance`), keeping live database `privacyhq` completely untouched. Detailed JSON outputs & Playwright screenshots are retained outside web root in the conversation scratch directory.

## 1. Responsive & Mobile Evidence (`120 / 120` PASS)
- Tested viewports: `360×800`, `390×844`, `768×1024`, `1024×768`, `1366×768`, `1920×1080`.
- Covered all `20` UI routes: Dashboard, Consent Management, Rule 3 Notice Studio, Public Consent Portal, Guardian Consent, Citizen DSAR Portal, DPO Dashboard, Assessments, Risk Register, Vendor Management, Incident Management, Policies, ROPA, Reports, Data Mapping, Role Management, Settings, Edit Profile, Change Password, and Notification Preferences.
- Confirmed zero horizontal overflow (`overflowPx <= 2`, `0` unscrollable wide tables) and verified mobile modal fit (`width=328px`, `right=344px <= 360px`) across `consent`, `risk-register`, `incident-management`, and `ropa`.

## 2. File Upload, Download & Apache Storage Isolation (`6 / 6` PASS)
- **`FILE-01`**: Unauthenticated (`401`) and missing-CSRF (`403`) upload attempts rejected.
- **`FILE-02`**: Spoofed PHP/MIME uploads rejected cleanly in Policies; valid upload stored with randomized name and served with `X-Content-Type-Options: nosniff` and sanitized `Content-Disposition`.
- **`FILE-03`**: Business user blocked (`403`) on compliance documents; spoofed MIME rejected; download & safe physical unlink verified (`postDelDownload=false`).
- **`FILE-04`**: DSR attachment spoofing rejected; valid attachment stored and deleted cleanly.
- **`FILE-05`**: HTML disguised as PNG blocked via `getimagesize`/`finfo_file`; valid PNG persisted with randomized filename (`uploads/profile/avatar_*`).
- **`FILE-06`**: Direct Apache HTTP access to `/uploads/documents/`, `/uploads/dsr/`, and `/uploads/policies/` returns HTTP `403`.

## 3. Webhook E2E & Audit Tampering Verification (`3 / 3` PASS)
- **`WH-01` (SSRF Defense)**: Loopback IPv4 `127.0.0.1`, IPv6 `[::1]`, `localhost`, and cloud metadata `169.254.169.254` rejected with HTTP `422`.
- **`WH-02` (Live Receiver Roundtrip)**: Verified `X-PrivacyHQ-Signature` HMAC-SHA256 verification & timestamp freshness against `127.0.0.1:8102`, `CURLOPT_FOLLOWLOCATION=false` redirect protection, exponential backoff retry scheduling (`120s` delay on attempt 1), and dead-letter transition (`status='failed'`, `attempt=2`).
- **`AUD-01` (Audit Chain & Tamper Test)**: Verified MariaDB `BEFORE UPDATE`/`BEFORE DELETE` triggers on `audit_logs` & `consent_history`, SHA-256 WORM manifest validation (`AuditChainService::buildWormArchiveBundle()`), and chain-break detection (`broken_links: 1`) for altered & deleted rows on temporary isolated clone `privacyhq_tamper_tmp`.

## 4. Backup & Disaster Recovery Drill Evidence
- `mysqldump --single-transaction --routines --triggers privacyhq`: **`262,530` bytes** across **`81` tables** in **`1,271 ms`**.
- Clean restore into `privacyhq_master_qa`: **`3,378 ms`** preserving baseline counts (`users=1`, `consents=9`, `data_requests=7`, `role_permissions=27`, `schema_migrations=27`).

## 5. External Integrations & Multilingual Structure (`5 / 5` PASS)
- **`EXT-01` (UIDAI & DigiLocker)**: Unconfigured adapters fail closed (`verified=false`); local `SandboxAgeAdapter` verified (`verified=true`).
- **`EXT-02` (OTP Gateway)**: Confirmed `OtpProviderInterface`, `30s` resend cooldown enforcement, gateway-failure OTP invalidation, strict preview suppression in `production`, and single-use replay rejection.
- **`EXT-03` (NIC Parichay / SSO)**: Verified OIDC `RS256` JWKS verification, nonce mismatch rejection, and SAML X.509 fail-closed enforcement.
- **`EXT-04` (DPBI Consent Manager)**: Verified registration, `bcrypt` `client_secret` check, and Consent Artefact sync.
- **`I18N-01` (22 Eighth Schedule + English)**: Verified all `23` pack files have all `44` UI keys (`en` & `hi` approved; `21` marked `PENDING LEGAL REVIEW` falling back safely to English with exact `rtl` parity for `ks`, `sd`, `ur`).
