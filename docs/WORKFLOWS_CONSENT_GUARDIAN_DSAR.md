# Consent, Guardian & Citizen DSAR Operational Workflows

## 1. Granular Consent & Rule 3 Notice Lifecycle
1. Admin/DPO creates active Consent Purposes (`ConsentPurpose`) and builds a Rule 3 Consent Notice (`ConsentNoticeService`), linking at least one active purpose (`consent_notice_purposes`). Publishing a notice with zero linked active purposes is rejected server-side.
2. Citizen visits `public/consent-preference.php`, selects language (`en`, `hi`, or pending packs safely falling back to `en` without legal sign-off claim), and records explicit per-purpose decisions (`opt_in` / `opt_out`).
3. Server writes SHA-256 notice snapshot hash, per-purpose consent receipt (`PHQ-CR-*`), and cryptographic `withdrawal_token` (>=32 chars) + appends hash-chained `consent_history` (`chain_version=2`).
4. **One-Click Withdrawal**: Public withdrawal (`consent-withdraw.php`) requires valid `withdrawal_token` or OTP-verified `verification_token`; email-only unauthenticated withdrawal attempts return `401`. Statutory retention overrides (`lawful_basis_override`) require non-empty `retention_justification`.

## 2. Verifiable Parental / Guardian Consent (`ParentalConsentService`)
1. When `declared_age < 18`, consent records enter `pending_verification` instead of active grant.
2. In production (`PRIVACYHQ_ENV=production`), `SandboxAgeAdapter` is blocked (`403`); verification requires configured `DigiLockerAdapter` or `UidaiAgeAdapter`. Raw Aadhaar numbers are never persisted.
3. Once verified (`verified`), minor consent activates. Revoking guardian verification automatically cascades withdrawal across dependent active child consents and records `consent_history`.

## 3. Citizen Self-Service DSAR & Nomination Portal (`public/dsar-portal.php`)
1. Citizen initiates email/phone verification via `OtpService` (6-digit hashed OTP, 30s resend cooldown, rate-limited per IP/identifier, single-use `verification_token`).
2. Citizen submits `Access`, `Correction` (field diffs), `Erasure` (validating retention exception reason if rejected/deferred), `Nomination` (Section 14 encrypted nominee fields in `dsr_nominations`), or `Grievance`.
3. SLA tracking, overdue alerts, fulfilment summary, and status lookup (`PHQ` tracking reference) are monitored on the DSAR Management console and **DPO Dashboard** (`pages/dpo-dashboard.php`).
