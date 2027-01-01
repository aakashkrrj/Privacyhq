# Database Schema & Migration Documentation (Migrations 020–025)

## Migration Order & Summary
Run sequentially via `php database/migrate.php` only after taking a verified backup.

| Migration | Scope | Rollback Script |
|---|---|---|
| `020_sl03_phase1_foundation.php` | `tenants`, `tenant_id` on core tables, `data_subjects` AES-256 + blind index columns, `audit_logs`/`consent_history` SHA-256 hash chain + 7-year retention metadata + append-only triggers | `020_sl03_phase1_foundation_rollback.php` |
| `021_multi_tenant_module_coverage.php` | Tenant coverage across Assessments, Risk Register, Vendors, Incidents, Policies, ROPA, Data Mapping, Tasks, Notifications, Reports, Roles | `021_multi_tenant_module_coverage_rollback.php` |
| `022_phase1_hardening_coverage.php` | `roles.status`, Cookie Governance & Data Discovery tenant scoping, permission/hardening updates | `022_phase1_hardening_coverage_rollback.php` |
| `023_sl03_granular_consent_multilang_guardian.php` | `consent_purposes` metadata, `consent_notices`, `consent_notice_purposes`, `consent_translations`, `consents` notice/withdrawal/guardian/lawful-basis columns, `consent_history` extended statuses & metadata, `data_subjects` minor flags, `parental_consent_verifications` | `023_sl03_granular_consent_multilang_guardian_rollback.php` |
| `024_sl03_consent_manager_rest_webhooks_sso.php` | `consent_managers`, `consent_manager_artefacts`, `api_keys` rate-limit/IP columns, `api_rate_limits`, `api_idempotency_keys`, `webhook_subscriptions`, `webhook_deliveries`, `sso_providers`, `user_sso_identities`, `integration_configs` | `024_sl03_consent_manager_rest_webhooks_sso_rollback.php` |
| `025_sl03_citizen_dsar_nomination.php` | `data_requests` (`nomination`, `grievance`, `channel`, `preferred_language`, `sla_target_days`, `closure_reason`, `fulfilment_summary`, `retention_exception_reason`, `correction_fields_json`), `dsr_nominations`, `citizen_verification_otps` | `025_sl03_citizen_dsar_nomination_rollback.php` |
| `026_sl03_security_hardening.php` | Strict-mode ENUM alignment, `public_rate_limits`, `api_request_logs`, `consent_history.chain_version`, `consent_managers.authorized_api_key_ids`, `sso_providers.jwks_uri` | `026_sl03_security_hardening_rollback.php` |

## Safety & Backward Compatibility
- Application queries use `Backend\Core\SchemaHelper` to inspect table/column availability at runtime so existing screens keep running seamlessly prior to executing migrations `020`–`025`.
- Never execute rollback migrations against production tables containing active encrypted records without first running decryption/export verification.
