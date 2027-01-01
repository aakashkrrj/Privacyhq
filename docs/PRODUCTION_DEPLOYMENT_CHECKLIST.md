# Production Deployment & Go-Live Checklist

Complete every item before pointing citizen or agency traffic to a live PrivacyHQ deployment:

## Database & Migrations
- [ ] Take a full verified dump of live DB (`mysqldump --single-transaction --routines --triggers`).
- [ ] If adopting migrations `020`–`026` on an existing pre-SL03 schema, run `php database/migrate.php --baseline-legacy` followed by `php database/migrate.php` and verify migration level `026` via `/backend/api/health.php`.
- [ ] Apply least-privilege RBAC sync (`database/rbac_live_sync_proposal.sql`) after operator backup & approval.
- [ ] Provision restricted DB user without `UPDATE`, `DELETE`, `DROP`, `TRIGGER`, or `SUPER` on `audit_logs` and `consent_history`.

## Environment & Cryptographic Secrets
- [ ] Set `PRIVACYHQ_ENV=production` and `PRIVACYHQ_OTP_DEV_PREVIEW=false`.
- [ ] Set `PRIVACYHQ_ALLOW_PRIVATE_WEBHOOKS=false` and restrict `SSO_CALLBACK_ALLOWED_ORIGINS`.
- [ ] Store `PRIVACYHQ_KEY_FILE` outside Apache `DocumentRoot` (readable only by PHP runtime user; strict file permissions `0400`/`0600`).
- [ ] Store `.env` / secrets outside web root and verify `env.example` contains placeholders only.

## Infrastructure, Hosting & Security Headers
- [ ] Deploy in MeitY-empaneled Cloud or NIC State Data Centre within India (`PRIVACYHQ_DATA_RESIDENCY=IN`).
- [ ] Terminate **TLS 1.3** at load balancer / reverse proxy and enable HSTS.
- [ ] Confirm Apache `.htaccess` overrides are active (`AllowOverride All`) or move rules into main `httpd.conf` so `uploads/` cannot execute scripts and protected upload folders return HTTP `403` to direct URL requests.
- [ ] Move `uploads/` outside web root if required by host hardening policy.

## External Integrations & Compliance Sign-Off
- [ ] Configure live OTP gateway (`OTP_PROVIDER_ENDPOINT`, `OTP_PROVIDER_API_KEY`, `OTP_SENDER_ID`).
- [ ] Configure authorized UIDAI AUA/KUA keys & DigiLocker NeGD credentials.
- [ ] Register agency client and IdP X.509/JWKS trust for NIC Parichay SSO.
- [ ] Complete DPBI Consent Manager onboarding & client key binding.
- [ ] Legal review and approval sign-off for any Eighth Schedule language packs beyond `en` and `hi` (`assets/i18n/TRANSLATION_TRACKER.md`).
- [ ] Validate production failover/backup restore timing (**RTO <= 4h**, **RPO <= 1h**) and uptime monitoring (**99.5% SLA**).
