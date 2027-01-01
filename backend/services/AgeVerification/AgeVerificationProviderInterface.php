<?php
namespace Backend\Services\AgeVerification;

interface AgeVerificationProviderInterface
{
    public function getProviderName(): string;

    public function isConfigured(): bool;

    public function isSandboxMode(): bool;

    public function getConfigurationRequirements(): array;

    /**
     * Perform verifiable age / guardian check without storing raw Aadhaar or ID documents.
     *
     * @return array{verified:bool,provider:string,provider_reference:string,method:string,is_sandbox:bool,evidence_hash:string,message:string}
     */
    public function verifyGuardian(array $request): array;
}
