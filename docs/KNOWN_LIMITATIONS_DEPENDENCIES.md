# Known Limitations & External Dependencies

1. **External Regulatory & Government APIs (Pending Credentials / Onboarding)**:
   - **UIDAI AUA/KUA Aadhaar Verification**: `UidaiAgeAdapter` implemented; fails closed when unconfigured. Requires authorized UIDAI license key, AUA code, ASA gateway, and digital signing certificate.
   - **DigiLocker Verification**: `DigiLockerAdapter` implemented; fails closed when unconfigured. Requires NeGD/MeitY OAuth2 client registration and credentials.
   - **DPBI Consent Manager Live Interoperability**: `ConsentManagerService` & artefact sync endpoints implemented; live regulatory network integration depends on DPBI registration and endpoint/JWKS exchange.
   - **NIC Parichay / State SSO**: `SsoService` (OIDC PKCE + RSA JWKS + SAML 2.0 XML-DSig) implemented; requires registered agency client metadata, callback URIs, and official IdP X.509/JWKS trust.
   - **Email / SMS OTP Gateway**: `OtpProviderInterface` + `HttpGatewayOtpProvider` + `SandboxOtpProvider` implemented (`OTP_PROVIDER_ENDPOINT`, `OTP_PROVIDER_API_KEY`, `OTP_SENDER_ID`); production delivery requires an external NIC/MeitY/SMTP gateway endpoint (fails closed in `production` until configured).
2. **Eighth Schedule Language Legal Sign-Off**:
   - Approved English (`en`) and Hindi (`hi`) packs and notice translation workflows are active. All remaining 21 Eighth Schedule language pack JSONs (`as`, `bn`, `brx`, `doi`, `gu`, `kn`, `ks`, `kok`, `mai`, `ml`, `mni`, `mr`, `ne`, `or`, `pa`, `sa`, `sat`, `sd`, `ta`, `te`, `ur`) carry all 44 structured keys tagged `[PENDING LEGAL REVIEW]` (`"approved": false`) and safely serve English until qualified legal translators sign off.
3. **Infrastructure & Hosting SLAs (External Provisioning Required)**:
   - Runtime health probe (`/backend/api/health.php`), offline CSS fallback (`assets/css/sdc-fallback.css`), `.htaccess` upload restrictions, security headers, and backup/DR guides are present. Actual **TLS 1.3**, **MeitY/NIC India residency**, **non-privileged DB runtime user**, **off-host WORM Object Lock storage**, **99.5% uptime**, and production **RTO <= 4h / RPO <= 1h** require target server provisioning.
4. **Live Local `privacyhq` Database Status**:
   - Live local `privacyhq` database already runs schema migrations `020`–`026`, while its `role_permissions` table still contains the original `27` baseline assignments (pending explicit DBA review and execution of `database/rbac_live_sync_proposal.sql`). All QA/security/Tampering/RBAC tests execute exclusively against isolated snapshot `privacyhq_master_qa`.
