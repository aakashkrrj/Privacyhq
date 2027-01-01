# PrivacyHQ SL-03 Architecture Documentation

## 1. Layered Application Architecture
All new and enhanced SL-03 features preserve the existing application stack and boundaries:
- **Presentation (`pages/*.php`, `public/*.php`, `assets/js/*.js`)**:
  - Admin SPA fragments loaded via `index.php?page=...` protected by PHP session auth + RBAC `require_permission()`.
  - Standalone public Citizen portals (`public/consent-preference.php`, `public/dsar-portal.php`) bootstrap through `PublicBootstrap` without admin privileges, protected by rate limits, OTP tokens (`OtpService`), or cryptographic withdrawal tokens.
- **API Edge (`backend/api/**`)**:
  - Internal admin JSON APIs guarded by `ApiBootstrap` (session + CSRF token via form/header/JSON).
  - External REST API v1 (`backend/api/v1/*`) guarded by `RestApiBootstrap` (SHA-256 `Authorization: Bearer` / `X-API-Key`, scope check, sliding-window rate limits, `Idempotency-Key` store).
- **Controllers (`backend/controllers/*.php`)** -> **Services (`backend/services/*.php`)** -> **Models (`backend/models/*.php`)** -> **MariaDB (`PDO`)**.

## 2. Multi-Tenancy Model
- **Shared Database with Discriminator (`tenant_id`)**: Implemented across all business tables via Migrations `020`–`025`, defaulting cleanly to `TenantContext::DEFAULT_TENANT_ID = 1`.
- **On-Premise Single-Tenant Mode**: Controlled via `PRIVACYHQ_DEPLOYMENT_MODE=single_tenant`.
- **Tenant Isolation**: Enforced at query filters (`WHERE tenant_id = ?`), write inserts, and AAD cryptographic binding (`tenant:<tenant_id>` in `CryptoService::encrypt`/`decrypt` and `CryptoService::blindIndex`).

## 3. Multilingual i18n Architecture
- `assets/i18n/languages.json`: Registry for English + all 22 Eighth Schedule languages including RTL flags (`ur`, `ks`, `sd`).
- `assets/i18n/packs/*.json`: Approved English (`en.json`) & Hindi (`hi.json`) packs plus explicit `pending_official_translation` packs for the remaining 21 Eighth Schedule languages.
- `consent_translations`: Tenant-scoped entity-level translations requiring explicit `approval_status = 'approved'` before being served as legal notice text.
