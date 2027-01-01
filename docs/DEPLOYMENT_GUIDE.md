# Deployment & State Data Centre (SDC) Readiness Guide

## 1. Supported Topologies
- **On-Premise / Single-Tenant SDC Mode**: `PRIVACYHQ_DEPLOYMENT_MODE=single_tenant`, `PRIVACYHQ_DEFAULT_TENANT_ID=1`.
- **Multi-Tenant SaaS Mode**: `PRIVACYHQ_DEPLOYMENT_MODE=saas_multi_tenant`.
- **Air-Gapped SDC Fallback**: `assets/css/sdc-fallback.css` provides baseline layout styles when external CDNs (`cdn.tailwindcss.com`, `fonts.googleapis.com`) are unreachable; compile local CSS assets into `assets/css/` for full offline Tailwind builds.

## 2. Readiness Probe
- `GET /backend/api/health.php` returns HTTP `200` (`healthy`) or `503` (`degraded`) reporting DB connectivity, active migration version (`026`), upload directory writability, encryption key readiness, deployment mode, and `PRIVACYHQ_DATA_RESIDENCY`.

## 3. Apache / Reverse Proxy & TLS 1.3 Configuration Template
Apply at the production Apache VirtualHost / Nginx reverse-proxy layer (external host verification required):

```apache
<VirtualHost *:443>
    ServerName privacyhq.example.gov.in
    DocumentRoot /var/www/html/governance

    SSLEngine on
    SSLProtocol -all +TLSv1.3 +TLSv1.2
    Header always set Strict-Transport-Security "max-age=31536000; includeSubDomains"
    Header always set X-Content-Type-Options "nosniff"
    Header always set X-Frame-Options "SAMEORIGIN"
    Header always set Referrer-Policy "strict-origin-when-cross-origin"

    # PHP environment injection outside web root (never commit real values)
    SetEnv PRIVACYHQ_ENV "production"
    SetEnv PRIVACYHQ_OTP_DEV_PREVIEW "false"
    SetEnv PRIVACYHQ_ALLOW_PRIVATE_WEBHOOKS "false"
    SetEnv PRIVACYHQ_KEY_FILE "/etc/privacyhq/encryption_keys.json"
</VirtualHost>
```

Notice that application runtime (`backend/config/db.php`, `index.php`, `login.php`) also sets `X-Content-Type-Options: nosniff`, `Referrer-Policy: strict-origin-when-cross-origin`, `X-Frame-Options: SAMEORIGIN`, and `HttpOnly`/`SameSite=Lax`/`Secure` session cookie attributes when TLS is present.

## 4. Storage & Directory Isolation
- `uploads/.htaccess` disables PHP execution (`php_flag engine off`), denies executable extensions, and disables directory indexes (`Options -Indexes`).
- `uploads/profile/.htaccess` permits safe image rendering while blocking PHP, HTML, and SVG execution.
- `uploads/documents/.htaccess`, `uploads/dsr/.htaccess`, `uploads/policies/.htaccess`, and `uploads/evidence/.htaccess` enforce `Require all denied` so files are served exclusively through authenticated/authorized PHP download handlers with `realpath` containment and `X-Content-Type-Options: nosniff`.
- **Recommendation for Production Linux/SDC**: Move upload storage directory outside Apache `DocumentRoot` alongside `/etc/privacyhq/encryption_keys.json`.

## 5. Production Infrastructure Controls Pending Target Provisioning
- MeitY-empaneled Cloud or NIC State Data Centre hosting within India borders (`PRIVACYHQ_DATA_RESIDENCY=IN`).
- External TLS 1.3 termination certificate & WAF rules.
- Redundant Web + MariaDB active/standby cluster + uptime monitoring to validate **99.5% availability SLA**.
