<?php
namespace Backend\Services\AgeVerification;

class SandboxAgeAdapter implements AgeVerificationProviderInterface
{
    public function getProviderName(): string
    {
        return 'sandbox';
    }

    public function isConfigured(): bool
    {
        return true;
    }

    public function isSandboxMode(): bool
    {
        return true;
    }

    public function getConfigurationRequirements(): array
    {
        return [
            'mode' => 'Local Development Sandbox Adapter (simulated verification — not valid for live production compliance)',
            'required_env' => [],
        ];
    }

    public function verifyGuardian(array $request): array
    {
        $guardianEmail = strtolower(trim((string)($request['guardian_email'] ?? '')));
        $guardianName = trim((string)($request['guardian_name'] ?? ''));

        if ($guardianEmail === '' || $guardianName === '') {
            return [
                'verified' => false,
                'provider' => 'sandbox',
                'provider_reference' => '',
                'method' => 'sandbox_simulation',
                'is_sandbox' => true,
                'evidence_hash' => '',
                'message' => 'Guardian name and email are required for verification.',
            ];
        }

        if (!empty($request['force_fail']) || str_ends_with($guardianEmail, '@fail.test')) {
            $ref = 'SBX-FAIL-' . strtoupper(bin2hex(random_bytes(4)));
            return [
                'verified' => false,
                'provider' => 'sandbox',
                'provider_reference' => $ref,
                'method' => 'sandbox_simulation',
                'is_sandbox' => true,
                'evidence_hash' => hash('sha256', $ref . '|' . $guardianEmail),
                'message' => 'Sandbox adapter simulated verification failure.',
            ];
        }

        $ref = 'SBX-AGE-' . strtoupper(bin2hex(random_bytes(5)));
        // Never include raw identity numbers in evidence payload
        $evidenceHash = hash('sha256', $ref . '|sandbox|' . $guardianEmail . '|' . gmdate('c'));

        return [
            'verified' => true,
            'provider' => 'sandbox',
            'provider_reference' => $ref,
            'method' => 'sandbox_simulation',
            'is_sandbox' => true,
            'evidence_hash' => $evidenceHash,
            'message' => 'Verified via local Sandbox Age Adapter (for development testing only).',
        ];
    }
}
