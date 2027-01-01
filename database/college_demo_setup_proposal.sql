-- PrivacyHQ Local College Demonstration Setup Proposal
-- IMPORTANT: DO NOT RUN AGAINST LIVE `privacyhq` WITHOUT AN APPROVED BACKUP.
-- Backup command:
--   C:\xampp\mysql\bin\mysqldump.exe -u root --single-transaction --routines --triggers --result-file="privacyhq_pre_demo_backup.sql" privacyhq
--
-- Scope:
-- 1. Synchronizes least-privilege `role_permissions` for Roles 2-5 (matching `rbac_live_sync_proposal.sql`).
-- 2. Inserts clearly labelled DEMO / SANDBOX records (SSO OIDC Sandbox Provider & Sandbox Consent Manager).
--    (Demo user passwords should be provisioned separately via PHP `password_hash()` CLI rather than hardcoded SQL strings.)

START TRANSACTION;

-- 1. Synchronize Least-Privilege RBAC Matrix (Roles 2-5)
DELETE FROM role_permissions WHERE role_id IN (2, 3, 4, 5);

INSERT INTO role_permissions (role_id, permission_id)
SELECT 2, id FROM permissions WHERE permission_name IN (
    'view_dashboard', 'view_dpo_analytics', 'view_reports', 'view_audit_logs',
    'manage_ropa', 'manage_policies', 'manage_assessments', 'manage_incidents',
    'manage_vendors', 'manage_dsr', 'manage_consents', 'view_cookie_governance',
    'manage_consent_notices', 'manage_consent_managers', 'manage_webhooks'
);

INSERT INTO role_permissions (role_id, permission_id)
SELECT 3, id FROM permissions WHERE permission_name IN (
    'view_dashboard', 'manage_assessments', 'manage_vendors'
);

INSERT INTO role_permissions (role_id, permission_id)
SELECT 4, id FROM permissions WHERE permission_name IN (
    'view_dashboard', 'view_audit_logs', 'view_reports'
);

-- Role 5 (Business User) holds zero administrative permissions.

-- 2. Register Clearly Labelled Local DEMO / SANDBOX SSO Provider (visible on login.php)
INSERT INTO sso_providers (tenant_id, provider_code, protocol, provider_name, issuer_url, client_id, redirect_uri, is_sandbox, is_active)
SELECT 1, 'parichay_demo_oidc', 'oidc', 'NIC Parichay Demo', 'https://sandbox-parichay.demo.local', 'college-demo-client', 'http://localhost/governance/backend/api/auth/sso-callback.php', 1, 1
WHERE NOT EXISTS (SELECT 1 FROM sso_providers WHERE tenant_id = 1 AND provider_code = 'parichay_demo_oidc');

-- 3. Register Clearly Labelled Local DEMO / SANDBOX Consent Manager
INSERT INTO consent_managers (tenant_id, cm_code, entity_name, dpbi_registration_id, callback_url, client_id, client_secret_hash, status, is_sandbox)
SELECT 1, 'DEMO-CM-001', 'DEMO Sandbox Consent Manager', 'DPBI-SANDBOX-CM-2026', 'https://sandbox-cm.demo.local/callback', 'demo_cm_client_001', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'active', 1
WHERE NOT EXISTS (SELECT 1 FROM consent_managers WHERE cm_code = 'DEMO-CM-001');

COMMIT;
