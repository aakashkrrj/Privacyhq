# Audit Retention & WORM Archival Guide

## 1. Seven-Year Statutory Compliance Retention (`AuditChainService`)
- `AuditChainService::MIN_COMPLIANCE_RETENTION_DAYS = 2557` sets `retention_until` to 7+ years on compliance audit entries across `Consent Management`, `DSR Management`, `RBAC`, `Auth`, `Settings`, `Audit Logs`, and `Cookie Governance`, as well as `consent_history`.

## 2. Cryptographic Hash Chaining & Database Immutability Triggers
- `audit_logs` and `consent_history` rows chain via `prev_hash` and `entry_hash` (`SHA-256` over tenant ID, actor, module/status, payload, and timestamp; `consent_history.chain_version = 2` covers `notice_version`, `notice_language`, `channel`, `lawful_basis_override`, `retention_justification`, `reference_id`).
- MariaDB append-only triggers enforced by Migration `020`:
  - `trg_audit_logs_no_update`
  - `trg_audit_logs_no_delete`
  - `trg_consent_history_no_update`
  - `trg_consent_history_no_delete`
- Verified against an isolated tampering clone: altering or deleting rows triggers trigger-level rejection and causes `AuditChainService::verifyChain()` to report `broken_links >= 1`.

## 3. Least-Privilege DB User & Off-Host WORM Storage
Database triggers protect against application-level mutations, not a DBA holding `SUPER` or `DROP TRIGGER`. For production compliance:
1. Create a restricted MariaDB runtime account without `UPDATE`, `DELETE`, `DROP`, `TRIGGER`, or `SUPER` on `audit_logs` and `consent_history`:
   ```sql
   REVOKE UPDATE, DELETE, DROP, TRIGGER ON privacyhq.audit_logs FROM 'privacyhq_app'@'%';
   REVOKE UPDATE, DELETE, DROP, TRIGGER ON privacyhq.consent_history FROM 'privacyhq_app'@'%';
   FLUSH PRIVILEGES;
   ```
2. Export periodic immutable bundles via `AuditChainService::buildWormArchiveBundle($pdo)` (`manifest` + `records_jsonl` SHA-256 verified) to off-host WORM / Object Lock Compliance storage (`PRIVACYHQ_WORM_ARCHIVE_DIR`).
