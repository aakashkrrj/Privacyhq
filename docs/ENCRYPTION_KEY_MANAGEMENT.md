# Encryption & Key Management Guide

## 1. Cryptographic Design (`Backend\Core\CryptoService`)
- **Cipher**: `AES-256-GCM` with 12-byte random IV and 16-byte authentication tag.
- **Additional Authenticated Data (AAD)**: Bound to `tenant:<tenant_id>` to prevent cross-tenant ciphertext transplantation.
- **Ciphertext Envelope**: `v<key_version>:<base64(iv || tag || ciphertext)>`.
- **Blind Indexing**: Deterministic tenant-scoped `HMAC-SHA256("<tenant_id>|<lowercase_email>", hmac_key)` for exact indexed search (`identifier_hmac`) without storing plaintext PII.
- **Zero Hardcoded Keys**: Keys are read exclusively from environment variables (`PRIVACYHQ_ENC_KEY`, `PRIVACYHQ_HMAC_KEY`, `PRIVACYHQ_ENC_KEYS_JSON`) or an external JSON key file (`PRIVACYHQ_KEY_FILE`) outside web root and source control.

## 2. Encrypted Columns Covered
- `data_subjects`: `name_encrypted`, `email_encrypted`, `phone_encrypted` (+ `identifier_hmac`)
- `parental_consent_verifications`: `guardian_name_encrypted`, `guardian_email_encrypted` (+ `guardian_identifier_hmac`)
- `dsr_nominations`: `nominee_name_encrypted`, `nominee_email_encrypted`, `nominee_phone_encrypted`
- `webhook_subscriptions`: `secret_encrypted`
- `sso_providers`: `client_secret_encrypted`

## 3. Key Rotation Procedure (`database/rotate_keys.php`)
1. Generate a new 32-byte key (`v2`), add it to your external `PRIVACYHQ_KEY_FILE` while retaining `v1` in `keys` so existing ciphertexts remain readable, and bump `"active_version": 2`.
2. Preview scope safely:
   ```bash
   C:\xampp\php\php.exe database/rotate_keys.php --dry-run
   ```
3. Execute rotation:
   ```bash
   C:\xampp\php\php.exe database/rotate_keys.php
   ```
4. Verify application decryption before retiring `v1`.
