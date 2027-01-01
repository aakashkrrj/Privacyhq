<?php
header('Content-Type: application/json; charset=utf-8');
echo json_encode([
    'openapi' => '3.0.3',
    'info' => [
        'title' => 'PrivacyHQ DPDP Consent Management Platform API (SL-03)',
        'version' => '1.0.0',
        'description' => 'Versioned multi-tenant REST API for granular consent capture, one-click withdrawal, Rule 3 localized notices, verifiable guardian consent, Consent Manager artefact sync, citizen DSAR rights, and signed webhooks.'
    ],
    'components' => [
        'securitySchemes' => [
            'bearerAuth' => ['type' => 'http', 'scheme' => 'bearer', 'description' => 'API Key generated in PrivacyHQ Settings'],
            'apiKeyHeader' => ['type' => 'apiKey', 'in' => 'header', 'name' => 'X-API-Key']
        ]
    ],
    'security' => [['bearerAuth' => []], ['apiKeyHeader' => []]],
    'paths' => [
        '/backend/api/v1/consents.php' => [
            'get' => ['summary' => 'List consent records or fetch consent history (?id=...&history=1)', 'responses' => ['200' => ['description' => 'JSON list/history']]],
            'post' => ['summary' => 'Capture granular multi-purpose consents (supports Idempotency-Key)', 'responses' => ['201' => ['description' => 'Receipt & withdrawal tokens']]],
            'patch' => ['summary' => 'Update consent preference with mandatory reason & lawful basis options', 'responses' => ['200' => ['description' => 'Updated']]],
        ],
        '/backend/api/v1/consents-withdraw.php' => [
            'post' => ['summary' => 'One-click withdrawal via withdrawal_token, consent_id, or email+purpose_id', 'responses' => ['200' => ['description' => 'Withdrawn']]],
        ],
        '/backend/api/v1/purposes.php' => [
            'get' => ['summary' => 'List processing purposes', 'responses' => ['200' => ['description' => 'Purposes']]],
            'post' => ['summary' => 'Create processing purpose', 'responses' => ['201' => ['description' => 'Created']]],
        ],
        '/backend/api/v1/notices.php' => [
            'get' => ['summary' => 'List consent notices or resolve localized notice (?localized=1&lang=hi)', 'responses' => ['200' => ['description' => 'Notice']]],
            'post' => ['summary' => 'Create or publish versioned consent notice', 'responses' => ['201' => ['description' => 'Notice saved']]],
        ],
        '/backend/api/v1/guardian.php' => [
            'get' => ['summary' => 'List guardian verifications or provider status (?providers=1)', 'responses' => ['200' => ['description' => 'List']]],
            'post' => ['summary' => 'Verify or revoke parental/guardian verification', 'responses' => ['200' => ['description' => 'Processed']]],
        ],
        '/backend/api/v1/consent-manager.php' => [
            'get' => ['summary' => 'List onboarded Consent Managers and artefact sync journal', 'responses' => ['200' => ['description' => 'List']]],
            'post' => ['summary' => 'Synchronize inbound/outbound DPDP Consent Manager artefact', 'responses' => ['200' => ['description' => 'Synced']]],
        ],
        '/backend/api/v1/dsar.php' => [
            'get' => ['summary' => 'List DSAR requests or track by reference_number', 'responses' => ['200' => ['description' => 'DSAR records']]],
            'post' => ['summary' => 'Create DSAR (access, correction, erasure, nomination, grievance)', 'responses' => ['201' => ['description' => 'Created']]],
        ],
        '/backend/api/v1/webhooks.php' => [
            'get' => ['summary' => 'List webhook subscriptions and signed deliveries (?deliveries=1)', 'responses' => ['200' => ['description' => 'Webhooks']]],
            'post' => ['summary' => 'Create HMAC-SHA256 webhook subscription', 'responses' => ['201' => ['description' => 'Subscribed']]],
        ],
    ]
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
