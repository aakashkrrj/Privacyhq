# RBAC & Least-Privilege Permission Matrix

## 1. Role Definitions & Intended Privileges

| Role ID | Role Name | Permitted Scope | Explicitly Excluded |
|---|---|---|---|
| `1` | **Super Admin** | Full system, user, role, API key, SSO, and tenant administration | — |
| `2` | **DPO / Privacy Officer** | `view_dashboard`, `view_dpo_analytics`, `view_reports`, `view_audit_logs`, `manage_ropa`, `manage_policies`, `manage_assessments`, `manage_incidents`, `manage_vendors`, `manage_dsr`, `manage_consents`, `view_cookie_governance`, `manage_consent_notices`, `manage_consent_managers`, `manage_webhooks` | `manage_users`, system user/SSO administration |
| `3` | **Compliance Assessor** | `view_dashboard`, `manage_assessments`, `manage_vendors` | `manage_users`, `view_audit_logs`, `manage_consents`, `manage_dsr`, settings/API keys |
| `4` | **Audit Specialist** | `view_dashboard`, `view_audit_logs`, `view_reports` | Write/mutating governance modules, `manage_users`, settings |
| `5` | **Business User** | Self-service only (`edit-profile`, `change-password`, `notification-preferences`) | All admin UI routes (`403`), `/backend/api/**` admin endpoints (`403`) |

## 2. Server-Side Enforcement Fixes Applied
- `index.php`: Prevented infinite redirect loop for authenticated users lacking `view_dashboard` (`403 Forbidden` rendered cleanly); opened self-service profile/password/notification routes without admin privileges; mapped `dpo-dashboard` to `view_dpo_analytics`.
- `backend/api/auth/sso-config.php`: Upgraded gate from `manage_settings` to `manage_users`.
- `backend/api/dashboard/executive.php` & `backend/api/search/global.php`: Added missing `require_permission('view_dashboard')`.
- `backend/api/dashboard/dpo-metrics.php`: Tightened gate from `view_dashboard` to `view_dpo_analytics`.
- `backend/api/documents/upload.php`: Added module permission enforcement on document `POST` uploads (`manage_policies`, `manage_assessments`, `manage_vendors`, `manage_incidents`, `manage_ropa`, or `manage_users`).
- Previously hardened controllers (`SettingsController.php`, `api-keys.php`, `documents.php`, `team-permissions.php`, webhooks `manage_webhooks`) preserved and re-verified.

## 3. Live Database Synchronization Proposal
> **Important:** The live `privacyhq` database still holds its original `27` `role_permissions` assignments and has **NOT** been modified automatically.

To synchronize least-privilege assignments onto live `privacyhq` after taking a verified backup:
- Review and run: [`database/rbac_live_sync_proposal.sql`](../database/rbac_live_sync_proposal.sql).
