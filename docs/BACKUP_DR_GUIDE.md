# Backup & Disaster Recovery Guide (Target RPO <= 1h, RTO <= 4h)

## 1. Verified Backup & Restore Drill Evidence (Isolated Environment)
Tested cleanly against MariaDB 10.4 (`C:\xampp\mysql\bin\mysqldump.exe` & `mysql.exe`):
- **Pre-Test Verified Backup Command**:
  ```powershell
  C:\xampp\mysql\bin\mysqldump.exe -u root --single-transaction --routines --triggers privacyhq > privacyhq_master_backup.sql
  ```
- **Observed Local Dump Metrics**: `262,530` bytes across `81` tables in `1,271 ms`.
- **Observed Isolated Restore Metrics (`privacyhq_master_qa`)**: Full restore completed in `3,378 ms`, restoring exact baseline row counts (`users=1`, `consents=9`, `data_requests=7`, `role_permissions=27`, `schema_migrations=27`).

*Note: Multi-gigabyte production databases must run a timed standby restore drill on the target MeitY/NIC hosting cluster to sign off production RTO <= 4h.*

## 2. Achieving RPO <= 1 Hour & RTO <= 4 Hours (Production Runbook)
- **MariaDB Binary Logging**: Enable `log_bin`, `binlog_format=ROW`, and `sync_binlog=1` with asynchronous shipping/replication to an India-region standby node every 5–15 minutes (**RPO <= 1 hour**).
- **Scheduled Physical Backups**: Run nightly `mariabackup` / `mysqldump --single-transaction --routines --triggers` to encrypted standby storage (**RTO <= 4 hours**).
- **External Key Vault Separation**: Back up `PRIVACYHQ_KEY_FILE` (`/etc/privacyhq/encryption_keys.json`) in an HSM or secrets vault separately from DB dumps; encrypted PII columns cannot be decrypted without matching `v<n>` keys.
- **Upload & WORM Replication**: Replicate `uploads/` and periodic `AuditChainService::buildWormArchiveBundle()` JSONL + SHA-256 manifests to immutable Object Lock storage.

## 3. Rollback Runbook (Live Migration / Incident)
1. Stop write traffic (maintenance mode at reverse proxy).
2. Capture an immediate pre-rollback snapshot.
3. Restore the verified pre-change dump (`mysql privacyhq < pre_change_backup.sql`) or execute numbered rollback scripts (`database/migrations/02X_*_rollback.php`) in strict reverse order (`026 -> 020`).
4. Verify `/backend/api/health.php` returns HTTP `200` before re-enabling traffic.
