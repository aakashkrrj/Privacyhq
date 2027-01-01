-- PrivacyHQ Manual Live RBAC Least-Privilege Synchronization Script
-- IMPORTANT: DO NOT RUN WITHOUT A VERIFIED BACKUP OF LIVE `privacyhq`.
-- Example backup command:
--   C:\xampp\mysql\bin\mysqldump.exe -u root --single-transaction --routines --triggers privacyhq > privacyhq_pre_rbac_sync_backup.sql
--
-- Scope: Updates `role_permissions` for Roles 2 (DPO / Privacy Officer),
-- 3 (Compliance Assessor), 4 (Audit Specialist), and 5 (Business User)
-- to enforce least-privilege access. Role 1 (Super Admin) retains full permissions.

START TRANSACTION;

DELETE FROM role_permissions WHERE role_id IN (2, 3, 4, 5);

-- Role 2: DPO / Privacy Officer (all privacy governance & analytics permissions; excludes manage_users)
INSERT INTO role_permissions (role_id, permission_id)
SELECT 2, id FROM permissions WHERE permission_name IN (
    'view_dashboard', 'view_dpo_analytics', 'view_reports', 'view_audit_logs',
    'manage_ropa', 'manage_policies', 'manage_assessments', 'manage_incidents',
    'manage_vendors', 'manage_dsr', 'manage_consents', 'view_cookie_governance',
    'manage_consent_notices', 'manage_consent_managers', 'manage_webhooks'
);

-- Role 3: Compliance Assessor (assessment & vendor risk execution only; excludes manage_users & view_audit_logs)
INSERT INTO role_permissions (role_id, permission_id)
SELECT 3, id FROM permissions WHERE permission_name IN (
    'view_dashboard', 'manage_assessments', 'manage_vendors'
);

-- Role 4: Audit Specialist (read-only audit & compliance reporting)
INSERT INTO role_permissions (role_id, permission_id)
SELECT 4, id FROM permissions WHERE permission_name IN (
    'view_dashboard', 'view_audit_logs', 'view_reports'
);

-- Role 5: Business User (zero administrative permissions; self-service profile/password only)

COMMIT;
