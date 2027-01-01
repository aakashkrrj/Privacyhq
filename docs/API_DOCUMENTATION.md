# PrivacyHQ REST API v1 & Public Portal API Documentation

## 1. Machine-Readable OpenAPI Specification
- `GET /backend/api/v1/openapi.php` returns OpenAPI `3.0.3` JSON.

## 2. Authentication, Rate Limiting & Idempotency (REST v1)
- **Auth Headers**: `Authorization: Bearer <API_KEY>` or `X-API-Key: <API_KEY>` (SHA-256 verified against `api_keys` with active/expiry & optional `allowed_ips` check).
- **Rate Limiting**: Returns `429 Too Many Requests` with `X-RateLimit-Limit` and `X-RateLimit-Remaining`.
- **Idempotency**: Send `Idempotency-Key: <unique-id>` on `POST /v1/consents.php`, `POST /v1/consents-withdraw.php`, `POST /v1/dsar.php`, and `POST /v1/consent-manager.php`. Replays return `X-Idempotent-Replay: true`; payload mismatch returns `409 Conflict`.

## 3. REST v1 Endpoints
| Endpoint | Methods | Scopes | Purpose |
|---|---|---|---|
| `/backend/api/v1/consents.php` | `GET`, `POST`, `PATCH`, `PUT` | `read`/`consent:read`, `write`/`consent:write` | List/inspect consents & history, capture granular multi-purpose consent receipts, update preferences |
| `/backend/api/v1/consents-withdraw.php` | `POST` | `write`/`consent:write` | One-click withdrawal via `withdrawal_token`, `consent_id`, or `email` (+ optional `purpose_id` & `lawful_basis_override`) |
| `/backend/api/v1/purposes.php` | `GET`, `POST`, `PUT` | `read`, `write` | List, create, update processing purposes |
| `/backend/api/v1/notices.php` | `GET`, `POST` | `read`, `write` | List Rule 3 notices or fetch localized notice (`?localized=1&lang=hi`), create/publish notices |
| `/backend/api/v1/guardian.php` | `GET`, `POST` | `read`, `write` | List minor/guardian verifications, verify via Sandbox/DigiLocker/UIDAI adapters, revoke verification |
| `/backend/api/v1/consent-manager.php` | `GET`, `POST` | `read`, `write` | List onboarded Consent Managers & artefacts, synchronize inbound/outbound Consent Artefacts |
| `/backend/api/v1/dsar.php` | `GET`, `POST`, `PATCH` | `read`/`dsar:read`, `write`/`dsar:write` | List DSARs, submit Access/Correction/Erasure/Nomination/Grievance requests, fulfil/close requests |
| `/backend/api/v1/webhooks.php` | `GET`, `POST` | `read`, `write`/`admin` | Subscribe to HMAC-SHA256 signed webhook events (`*`, `consent.captured`, `consent.withdrawn`) & inspect deliveries |

### Example Request: Granular Consent Capture
```http
POST /backend/api/v1/consents.php HTTP/1.1
Authorization: Bearer <API_KEY>
Idempotency-Key: req-9012
Content-Type: application/json

{
  "email": "citizen@example.in",
  "language": "hi",
  "declared_age": 24,
  "channel": "web_portal",
  "decisions": [
    { "purpose_id": 1, "decision": "opt_in" },
    { "purpose_id": 2, "decision": "opt_out" }
  ]
}
```
Response (`201 Created`): returns `receipt_code`, `notice_version`, `notice_snapshot_hash`, and per-purpose `withdrawal_token` values.

## 4. Citizen Public Endpoints (`PublicBootstrap` — Rate Limited, No Admin Session)
- `GET /backend/api/public/languages.php?lang=hi`
- `GET /backend/api/public/consent-notice.php?lang=hi`
- `POST /backend/api/public/consent-capture.php`
- `GET|POST /backend/api/public/consent-withdraw.php`
- `GET|POST /backend/api/public/age-verify.php`
- `POST /backend/api/public/dsar-verify-otp.php` (`action=send|verify`)
- `POST /backend/api/public/dsar-submit.php`
- `POST /backend/api/public/dsar-status.php`
