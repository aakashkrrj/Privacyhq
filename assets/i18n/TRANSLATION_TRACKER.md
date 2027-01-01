# PrivacyHQ — Multilingual Translation Tracker (Eighth Schedule + English)

This tracker records the exact verification and approval status of all **23 supported languages** defined in `assets/i18n/languages.json` and served via `Backend\Services\TranslationService`.

| Code | Language | Native Name | Eighth Schedule | RTL | UI Keys | Approval Status | Fallback Behavior |
|---|---|---|---|---|---|---|---|
| `en` | English | English | No | No | 44 / 44 | **APPROVED (Mandatory)** | Primary default |
| `hi` | Hindi | हिन्दी | Yes | No | 44 / 44 | **APPROVED (Mandatory)** | Native active pack |
| `as` | Assamese | অসমীয়া | Yes | No | 44 / 44 | PENDING LEGAL REVIEW | Serves `en` safely until approved |
| `bn` | Bengali | বাংলা | Yes | No | 44 / 44 | PENDING LEGAL REVIEW | Serves `en` safely until approved |
| `brx` | Bodo | बड़ो | Yes | No | 44 / 44 | PENDING LEGAL REVIEW | Serves `en` safely until approved |
| `doi` | Dogri | डोगरी | Yes | No | 44 / 44 | PENDING LEGAL REVIEW | Serves `en` safely until approved |
| `gu` | Gujarati | ગુજરાતી | Yes | No | 44 / 44 | PENDING LEGAL REVIEW | Serves `en` safely until approved |
| `kn` | Kannada | ಕನ್ನಡ | Yes | No | 44 / 44 | PENDING LEGAL REVIEW | Serves `en` safely until approved |
| `ks` | Kashmiri | کٲشُر | Yes | **Yes** | 44 / 44 | PENDING LEGAL REVIEW | Serves `en` safely until approved |
| `kok` | Konkani | कोंकणी | Yes | No | 44 / 44 | PENDING LEGAL REVIEW | Serves `en` safely until approved |
| `mai` | Maithili | मैथिली | Yes | No | 44 / 44 | PENDING LEGAL REVIEW | Serves `en` safely until approved |
| `ml` | Malayalam | മലയാളം | Yes | No | 44 / 44 | PENDING LEGAL REVIEW | Serves `en` safely until approved |
| `mni` | Manipuri | ꯃꯩꯇꯩꯂꯣꯟ | Yes | No | 44 / 44 | PENDING LEGAL REVIEW | Serves `en` safely until approved |
| `mr` | Marathi | मराठी | Yes | No | 44 / 44 | PENDING LEGAL REVIEW | Serves `en` safely until approved |
| `ne` | Nepali | नेपाली | Yes | No | 44 / 44 | PENDING LEGAL REVIEW | Serves `en` safely until approved |
| `or` | Odia | ଓଡ଼ିଆ | Yes | No | 44 / 44 | PENDING LEGAL REVIEW | Serves `en` safely until approved |
| `pa` | Punjabi | ਪੰਜਾਬੀ | Yes | No | 44 / 44 | PENDING LEGAL REVIEW | Serves `en` safely until approved |
| `sa` | Sanskrit | संस्कृतम् | Yes | No | 44 / 44 | PENDING LEGAL REVIEW | Serves `en` safely until approved |
| `sat` | Santali | ᱥᱟᱱᱛᱟᱲᱤ | Yes | No | 44 / 44 | PENDING LEGAL REVIEW | Serves `en` safely until approved |
| `sd` | Sindhi | سنڌي | Yes | **Yes** | 44 / 44 | PENDING LEGAL REVIEW | Serves `en` safely until approved |
| `ta` | Tamil | தமிழ் | Yes | No | 44 / 44 | PENDING LEGAL REVIEW | Serves `en` safely until approved |
| `te` | Telugu | తెలుగు | Yes | No | 44 / 44 | PENDING LEGAL REVIEW | Serves `en` safely until approved |
| `ur` | Urdu | اردو | Yes | **Yes** | 44 / 44 | PENDING LEGAL REVIEW | Serves `en` safely until approved |

## Promotion Workflow for Legal / Institutional Review

1. Replace the `[PENDING LEGAL REVIEW]` values under `keys` in `assets/i18n/packs/<code>.json` with officially vetted legal translations (or import via `assets/i18n/consent_translations_template.csv`).
2. Update `"approved": true`, `"status": "approved"`, and `"legal_review_status": "APPROVED"` in the language pack JSON and `"pack_status": "approved"` in `assets/i18n/languages.json`.
3. Re-run automated verification (`verify-integrations-and-i18n.mjs`) and inspect RTL rendering for `ks`, `sd`, and `ur`.
