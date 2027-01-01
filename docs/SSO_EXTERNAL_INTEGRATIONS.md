# SSO & External Integrations Readiness Guide

> **Operational Status Notice**: All external adapters are **implemented and verified locally/against sandbox tests**. Live production interoperability remains explicitly **blocked on authorized government/institutional credentials, agency onboarding, and firewall allowlisting**, and runs fail-closed when unconfigured.

## 1. NIC Parichay / State SSO (`Backend\Services\SsoService`)
- **Protocols Supported**: OIDC (`PKCE S256`, pure-PHP `JWKS` RSA `RS256/384/512` verification, `iss`/`aud`/`exp`/`nbf`/`nonce`/`state` enforcement) and SAML 2.0 (`DOMDocument` with `LIBXML_NONET`, `XML-DSig` `C14N` DigestValue + `<ds:Signature>` + X.509 certificate verification, anti-XSW single-ID check).
- **Endpoints & Admin Control**: `backend/api/auth/sso-login.php`, `backend/api/auth/sso-callback.php`, `backend/api/auth/sso-config.php` (`manage_users` permission enforced).
- **Production Safeguards**: Sandbox SSO mode is rejected in production (`PRIVACYHQ_ENV=production`); `SSO_CALLBACK_ALLOWED_ORIGINS` restricts redirect origins; `session_regenerate_id(true)` executes on login.
- **Pending Onboarding Requirements**: Agency client ID/secret, approved redirect URI registration, and official Parichay JWKS URI or X.509 IdP certificate.

## 2. UIDAI Age & Guardian Verification (`UidaiAgeAdapter`)
- Implements `AgeVerificationProviderInterface` (`verifyGuardian`, `isConfigured`, `getProviderName`).
- Requires `UIDAI_AUA_CODE`, `UIDAI_LICENSE_KEY`, and `UIDAI_SIGNING_CERT_PATH` (plus ASA endpoint).
- Never persists raw 12-digit Aadhaar numbers; fails closed (`verified = false`) when unconfigured.
- Local testing uses `SandboxAgeAdapter` (blocked when `PRIVACYHQ_ENV` is unset or `production`).

## 3. DigiLocker (`DigiLockerAdapter`)
- Implements OAuth/credential checks (`DIGILOCKER_CLIENT_ID`, `DIGILOCKER_CLIENT_SECRET`, `DIGILOCKER_REDIRECT_URI`).
- Fails closed when unconfigured; zero unneeded document retention beyond verification token/reference.
- Pending NeGD/MeitY client onboarding.

## 4. Email / SMS OTP Gateway (`OtpService` + `Backend\Services\Otp\*`)
- **Provider Abstraction**: `OtpProviderInterface`, `SandboxOtpProvider` (local QA only), `HttpGatewayOtpProvider` (`OTP_PROVIDER_ENDPOINT`, `OTP_PROVIDER_API_KEY`, `OTP_SENDER_ID`).
- **Hardened Controls**: 30-second resend cooldown, attempt limit, single-use (`verified_at IS NULL`), DB-backed rate limits (`public_rate_limits`), OTP invalidation upon gateway delivery failure, and audit logging.
- **Production Rule**: `PRIVACYHQ_ENV=production` rejects unconfigured providers (fail-closed) and suppresses `dev_otp_preview` regardless of `PRIVACYHQ_OTP_DEV_PREVIEW`.

## 5. DPBI Consent Manager (`ConsentManagerService`)
- Supports registration (`consent_managers`), bcrypt `client_secret_hash` authentication, key binding (`authorized_api_key_ids` or `admin` scope), IPv4/IPv6 CIDR allowlisting, and Consent Artefact sync (`consent_manager_artefacts`) via `/backend/api/v1/consent-manager.php`.
- Pending live DPBI regulatory onboarding, mutual TLS/JWKS trust, and live endpoint endpoints.

## 6. Outbound Webhooks (`WebhookService`)
- Signs payloads with `X-PrivacyHQ-Signature: t=<ts>,v1=<hmac_sha256>`.
- Rejects private/loopback/link-local/metadata IPs (`127.0.0.1`, `[::1]`, `169.254.169.254`, `localhost`) via `isUrlSafeForWebhook()`, pins resolved IP (`CURLOPT_RESOLVE`), disables redirects (`CURLOPT_FOLLOWLOCATION=false`), and implements exponential backoff retries + dead-lettering (`status='failed'`).
