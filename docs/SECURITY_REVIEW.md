# Post-Remediation Security Review & GO / NO-GO Report — PrivacyHQ SL-03

## Final Decision: **GO FOR LOCAL MIGRATION ACTIVATION (`020`–`026`)**
*(External government providers & production hosting infrastructure controls remain cleanly gated as operational dependencies.)*

All **5 Critical**, **5 High**, and **5 Medium** findings identified during the pre-activation review have been fixed and verified on isolated MariaDB 10.4 clones (`privacyhq_remediation_test`, `privacyhq_sl03_test`), under `STRICT_TRANS_TABLES`, and against live Apache endpoints, while keeping the live local `privacyhq` database completely untouched.

---

## Remediations Verified

| ID | Priority | Finding & Fix Implemented | Key Files Changed | Verification Evidence |
|---|---|---|---|---|
| **REM-01** | Critical | Public withdrawal & existing-subject preference modification gated by cryptographic `withdrawal_token` (>=32 chars) or verified OTP `verification_token`; email-only mutation returns `401` | `consent-withdraw.php`, `consent-capture.php`, `public/consent-preference.php`, `public-consent.js` | `REM-01 PASS` (`401 requires_otp` on email-only; `200` on token withdrawal) + Live HTTP `401` |
| **REM-02** | Critical | OTP preview disabled by default (even when `PRIVACYHQ_ENV` is unset or `production`; requires dual opt-in `PRIVACYHQ_ENV=local/dev` + `PRIVACYHQ_OTP_DEV_PREVIEW=true`); enforces single-use `verified_at IS NULL` & invalidates stale OTPs | `OtpService.php` | `REM-02 PASS` (unset/dev-without-flag hid preview; replay rejected cleanly) |
| **REM-03 / 15** | Critical / Medium | Production OIDC authorization-code PKCE POST exchange + pure-PHP JWKS RSA (`RS256/384/512`) JWT signature + `iss`/`aud`/`exp`/`nbf`/`nonce`/`state` validation; SAML 2.0 XML-DSig `C14N` DigestValue + `<ds:Signature>` + X.509 signature + single-ID anti-XSW + `LIBXML_NONET`; sandbox SSO blocked in prod; `session_regenerate_id(true)` on password & SSO login | `SsoService.php`, `sso-callback.php`, `login.php` | `REM-03-15 PASS` (valid RSA JWK & signed SAML2 passed; forged JWT, tampered NameID & prod sandbox rejected) |
| **REM-04** | Critical | Aligned `consents.verification_status`, `data_subjects.age_verification_status`, and `data_subjects.type` ENUMs across Migration `023` & `026` | `023_...php`, `026_sl03_security_hardening.php` | `REM-04 PASS` under `STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION` (`0` truncations) |
| **REM-05** | Critical | Added legacy baseline guard to `migrate.php`: blocks replaying `001`–`019` on existing DBs (`exit 3`), adds `--baseline-legacy`, enforces `020 -> 026` dependencies | `database/migrate.php` | `REM-05 PASS` (`exit 3` block unbaselined -> `--baseline-legacy` -> `020..026` applied) |
| **REM-06 / 08 / 10** | High | DB-backed IP + identifier rate limits (`public_rate_limits`), JSON body `tenant`/`tenant_id` resolution, aligned `PRIVACYHQ_*` & `APP_*` env vars | `PublicBootstrap.php`, `TenantContext.php`, `dsar-*.php`, `age-verify.php`, `026_...php` | `REM-06-08-10 PASS` + Live HTTP `401` / `403` |
| **REM-07** | High | Blocked `sandbox` age-verification adapter whenever `PRIVACYHQ_ENV` is unset or `production` | `PublicBootstrap.php`, `ParentalConsentService.php`, `age-verify.php` | `REM-07 PASS` + Live Apache `POST age-verify.php` -> `HTTP 403` |
| **REM-09** | High | Added `WebhookService::retryPendingDeliveries()` with exponential backoff, max-attempt dead-lettering (`status='failed'`, `Webhooks -> Dead Letter` audit log), IPv4/IPv6 SSRF blocking & DNS pinning (`CURLOPT_RESOLVE`, `CURLOPT_FOLLOWLOCATION=false`) | `WebhookService.php`, `webhooks.php` | `REM-09 PASS` (IPv6 SSRF blocked; attempt 1 retry -> attempt 2 dead-letter `failed`) |
| **REM-11** | Medium | Added `chain_version = 2` on `consent_history` hashing `notice_version`, `notice_language`, `channel`, `lawful_basis_override`, `retention_justification`, `reference_id` while keeping `chain_version = 1` rows verifiable | `AuditChainService.php`, `ConsentHistory.php`, `026_...php` | `REM-11 PASS` (`checked=10`, tamper sensitivity verified) |
| **REM-12 / 13 / 14** | Medium | Added `ConsentManagerService::authorizeApiRequest()` (`client_id`+`client_secret` or `authorized_api_key_ids` or `admin` binding), IPv4/IPv6 CIDR matching (`ipMatchesCidr`), and PII-redacted `api_request_logs` | `ConsentManagerService.php`, `v1/consent-manager.php`, `RestApiBootstrap.php`, `026_...php` | `REM-12-13-14 PASS` (`403` unbound key; CIDR verified; log written) |

---

## Remaining Risks & External / Deployment Dependencies
1. **External Identity & Regulatory Credentials**: Live UIDAI AUA/KUA keys, DigiLocker MeitY credentials, DPBI Consent Manager endpoints, and NIC Parichay / State SSO IdP trust certificates run in explicit fail-closed mode until provisioned.
2. **Database Privilege & WORM Controls**: Pair `AuditChainService` with a non-privileged MariaDB app account (no `UPDATE`/`DELETE`/`DROP`/`TRIGGER`) and off-host WORM storage archival (`AuditChainService::buildWormArchiveBundle()`).
3. **Host Infrastructure Controls**: TLS 1.3 termination, India-region MeitY/NIC hosting, `.env` / `PRIVACYHQ_KEY_FILE` outside web root, and HA/DR backup verification remain deployment-tier tasks.

---

## Additional Hardening Completed (Acceptance & Security Sprint)

- **Baseline HTTP Security Headers (`backend/config/db.php`, `index.php`, `login.php`)**: Added `X-Content-Type-Options: nosniff`, `Referrer-Policy: strict-origin-when-cross-origin`, and `X-Frame-Options: SAMEORIGIN` (admin/login UIs) alongside `HttpOnly` / `SameSite=Lax` / `Secure` session cookie attributes.
- **Upload Storage & Delivery Hardening (`uploads/**/.htaccess`, `SettingsService.php`, `DsrService.php`, `PolicyController.php`)**: Denied script execution and direct web downloads inside `uploads/{documents,dsr,policies,evidence}`, enforced server-side `finfo_file` + `getimagesize` checks, `is_uploaded_file`, `realpath` directory containment, and `Content-Disposition` filename sanitization.
- **Complete RBAC Enforcement (`index.php`, `sso-config.php`, `executive.php`, `global.php`, `dpo-metrics.php`, `documents/upload.php`)**: Eliminated Role 5 infinite redirect loops (`403 Forbidden`), opened self-service routes cleanly, enforced explicit least-privilege permissions across all admin APIs, and documented manual live sync in `database/rbac_live_sync_proposal.sql`.
- **OTP Provider Abstraction (`OtpService.php`, `Backend\Services\Otp\*`)**: Enforced 30s resend cooldown, delivery-failure OTP invalidation, and strict production preview suppression.
