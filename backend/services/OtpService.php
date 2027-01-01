<?php
namespace Backend\Services;

use Backend\Core\CryptoService;
use Backend\Core\PublicBootstrap;
use Backend\Core\SchemaHelper;
use Backend\Core\TenantContext;
use Backend\Services\Otp\HttpGatewayOtpProvider;
use Backend\Services\Otp\OtpProviderInterface;
use Backend\Services\Otp\SandboxOtpProvider;

require_once __DIR__ . '/../core/CryptoService.php';
require_once __DIR__ . '/../core/PublicBootstrap.php';
require_once __DIR__ . '/../core/SchemaHelper.php';
require_once __DIR__ . '/../core/TenantContext.php';
require_once __DIR__ . '/Otp/OtpProviderInterface.php';
require_once __DIR__ . '/Otp/SandboxOtpProvider.php';
require_once __DIR__ . '/Otp/HttpGatewayOtpProvider.php';

/**
 * Citizen OTP verification service for self-service DSAR & consent portals.
 * Security controls:
 * - Pluggable OtpProviderInterface (fails closed in production unless live gateway configured).
 * - Zero raw OTP storage (bcrypt hashed, 10-minute expiry, max 5 failed attempts, 30s resend cooldown).
 * - Strict single-use verification (verified_at IS NULL required).
 * - Persistent IP & identifier rate limits.
 * - OTP preview NEVER returned unless both non-prod environment AND explicit PRIVACYHQ_OTP_DEV_PREVIEW=true.
 */
class OtpService
{
    private const RESEND_COOLDOWN_SECONDS = 30;
    private \PDO $pdo;
    private OtpProviderInterface $provider;

    public function __construct(\PDO $pdo, ?OtpProviderInterface $provider = null)
    {
        $this->pdo = $pdo;
        if ($provider !== null) {
            $this->provider = $provider;
        } else {
            $gw = new HttpGatewayOtpProvider();
            $this->provider = $gw->isConfigured() ? $gw : new SandboxOtpProvider();
        }
    }

    private function computeIdentifierHmac(string $identifier, int $tenantId): string
    {
        $norm = strtolower(trim($identifier));
        if (CryptoService::isConfigured()) {
            return CryptoService::blindIndex($norm, $tenantId);
        }
        return hash('sha256', $tenantId . '|' . $norm);
    }

    private function shouldExposeDevOtpPreview(): bool
    {
        if (PublicBootstrap::isProductionEnv()) {
            return false;
        }
        $raw = getenv('PRIVACYHQ_OTP_DEV_PREVIEW');
        if ($raw === false || $raw === '') {
            $raw = $_ENV['PRIVACYHQ_OTP_DEV_PREVIEW'] ?? ($_SERVER['PRIVACYHQ_OTP_DEV_PREVIEW'] ?? 'false');
        }
        $previewFlag = strtolower(trim((string)$raw));
        return $previewFlag === 'true' || $previewFlag === '1';
    }

    public function generateOtp(string $identifier, string $purpose = 'dsar', string $channel = 'email', ?int $tenantId = null): array
    {
        if (!SchemaHelper::hasTable($this->pdo, 'citizen_verification_otps')) {
            throw new \RuntimeException("citizen_verification_otps table missing. Apply migration 025 first.");
        }
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $cleanId = trim($identifier);
        if ($cleanId === '') {
            throw new \InvalidArgumentException("Identifier is required for OTP verification.");
        }
        $purpose = preg_replace('/[^a-z0-9_-]/', '', strtolower(trim($purpose))) ?: 'dsar';
        $channel = in_array($channel, ['email', 'sms', 'digilocker'], true) ? $channel : 'email';
        $hmac = $this->computeIdentifierHmac($cleanId, $tid);

        // Persistent DB rate limiting per IP & identifier
        if (SchemaHelper::hasTable($this->pdo, 'public_rate_limits')) {
            PublicBootstrap::enforceRateLimit('otp_send:' . $purpose, 5, 600, $this->pdo, $hmac);
        }

        // Per-identifier resend cooldown (30 seconds between active sends)
        $recentStmt = $this->pdo->prepare("
            SELECT TIMESTAMPDIFF(SECOND, created_at, NOW()) AS age_s
            FROM citizen_verification_otps
            WHERE tenant_id = ? AND identifier_hmac = ? AND purpose = ?
              AND created_at >= DATE_SUB(NOW(), INTERVAL " . self::RESEND_COOLDOWN_SECONDS . " SECOND)
            ORDER BY id DESC
            LIMIT 1
        ");
        $recentStmt->execute([$tid, $hmac, $purpose]);
        $age = $recentStmt->fetchColumn();
        if ($age !== false && (int)$age < self::RESEND_COOLDOWN_SECONDS) {
            $wait = max(1, self::RESEND_COOLDOWN_SECONDS - (int)$age);
            throw new \RuntimeException("Please wait {$wait} second(s) before requesting another OTP.");
        }

        // Per-identifier database cooldown (max 5 sends per 10 mins)
        $cntStmt = $this->pdo->prepare("
            SELECT COUNT(*) FROM citizen_verification_otps
            WHERE tenant_id = ? AND identifier_hmac = ? AND purpose = ?
              AND created_at >= DATE_SUB(NOW(), INTERVAL 10 MINUTE)
        ");
        $cntStmt->execute([$tid, $hmac, $purpose]);
        if ((int)$cntStmt->fetchColumn() >= 5) {
            throw new \RuntimeException("Too many OTP requests. Please wait 10 minutes.");
        }

        // Invalidate any older unverified OTPs for the same tenant + identifier + purpose
        $this->pdo->prepare("
            UPDATE citizen_verification_otps
            SET expires_at = DATE_SUB(NOW(), INTERVAL 1 SECOND)
            WHERE tenant_id = ? AND identifier_hmac = ? AND purpose = ? AND verified_at IS NULL
        ")->execute([$tid, $hmac, $purpose]);

        $otpCode = (string)random_int(100000, 999999);
        $otpHash = password_hash($otpCode, PASSWORD_BCRYPT);

        $stmt = $this->pdo->prepare("
            INSERT INTO citizen_verification_otps (tenant_id, identifier_hmac, channel, otp_hash, purpose, expires_at)
            VALUES (?, ?, ?, ?, ?, DATE_ADD(NOW(), INTERVAL 10 MINUTE))
        ");
        $stmt->execute([$tid, $hmac, $channel, $otpHash, $purpose]);
        $otpId = (int)$this->pdo->lastInsertId();

        $dispatch = $this->provider->sendOtp($cleanId, $otpCode, $channel, $purpose, 600);
        if (empty($dispatch['sent'])) {
            $this->pdo->prepare("
                UPDATE citizen_verification_otps
                SET expires_at = DATE_SUB(NOW(), INTERVAL 1 SECOND)
                WHERE id = ? AND tenant_id = ?
            ")->execute([$otpId, $tid]);
            if (function_exists('log_audit_event')) {
                log_audit_event($this->pdo, 'Citizen OTP', 'OTP Dispatch Failed', null, $otpId, null, json_encode(['provider' => $dispatch['provider'] ?? 'unknown', 'channel' => $channel, 'purpose' => $purpose]));
            }
            throw new \RuntimeException((string)($dispatch['error'] ?? 'OTP delivery provider failed.'));
        }

        if (function_exists('log_audit_event')) {
            log_audit_event($this->pdo, 'Citizen OTP', 'OTP Dispatched', null, $otpId, null, json_encode(['provider' => $dispatch['provider'] ?? 'unknown', 'channel' => $channel, 'purpose' => $purpose, 'message_id' => $dispatch['message_id'] ?? null]));
        }

        $response = [
            'otp_id' => $otpId,
            'channel' => $channel,
            'provider' => $dispatch['provider'] ?? $this->provider->getProviderName(),
            'expires_in_seconds' => 600,
            'sandbox_delivery' => $this->shouldExposeDevOtpPreview(),
        ];
        if ($this->shouldExposeDevOtpPreview()) {
            $response['dev_otp_preview'] = $otpCode;
        }
        return $response;
    }

    public function verifyOtp(string $identifier, string $otpCode, string $purpose = 'dsar', ?int $tenantId = null): array
    {
        if (!SchemaHelper::hasTable($this->pdo, 'citizen_verification_otps')) {
            throw new \RuntimeException("citizen_verification_otps table missing.");
        }
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $purpose = preg_replace('/[^a-z0-9_-]/', '', strtolower(trim($purpose))) ?: 'dsar';
        $hmac = $this->computeIdentifierHmac($identifier, $tid);

        if (SchemaHelper::hasTable($this->pdo, 'public_rate_limits')) {
            PublicBootstrap::enforceRateLimit('otp_verify:' . $purpose, 15, 600, $this->pdo, $hmac);
        }

        // Single-use gate: ONLY look up unverified (verified_at IS NULL) active OTP rows
        $stmt = $this->pdo->prepare("
            SELECT * FROM citizen_verification_otps
            WHERE tenant_id = ? AND identifier_hmac = ? AND purpose = ?
              AND verified_at IS NULL AND expires_at > NOW()
            ORDER BY id DESC
            LIMIT 1
        ");
        $stmt->execute([$tid, $hmac, $purpose]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        if (!$row) {
            throw new \RuntimeException("No active unverified OTP found or OTP has expired.");
        }
        if ((int)$row['attempts'] >= 5) {
            throw new \RuntimeException("Maximum verification attempts exceeded for this OTP.");
        }
        if (!password_verify(trim($otpCode), (string)$row['otp_hash'])) {
            $this->pdo->prepare("UPDATE citizen_verification_otps SET attempts = attempts + 1 WHERE id = ?")->execute([(int)$row['id']]);
            throw new \InvalidArgumentException("Invalid verification OTP.");
        }

        $sessionToken = 'cver_' . bin2hex(random_bytes(24));
        $tokenHash = hash('sha256', $sessionToken);

        $this->pdo->prepare("
            UPDATE citizen_verification_otps
            SET verified_at = NOW(), session_token_hash = ?, expires_at = DATE_ADD(NOW(), INTERVAL 30 MINUTE)
            WHERE id = ? AND tenant_id = ? AND verified_at IS NULL
        ")->execute([$tokenHash, (int)$row['id'], $tid]);

        return [
            'verified' => true,
            'verification_token' => $sessionToken,
            'expires_in_seconds' => 1800,
        ];
    }

    public function validateVerificationToken(string $identifier, string $verificationToken, string $purpose = 'dsar', ?int $tenantId = null): bool
    {
        if (trim($verificationToken) === '' || !SchemaHelper::hasTable($this->pdo, 'citizen_verification_otps')) {
            return false;
        }
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $purpose = preg_replace('/[^a-z0-9_-]/', '', strtolower(trim($purpose))) ?: 'dsar';
        $hmac = $this->computeIdentifierHmac($identifier, $tid);
        $tokenHash = hash('sha256', trim($verificationToken));

        $stmt = $this->pdo->prepare("
            SELECT id FROM citizen_verification_otps
            WHERE tenant_id = ? AND identifier_hmac = ? AND purpose = ?
              AND session_token_hash = ? AND verified_at IS NOT NULL AND expires_at > NOW()
            LIMIT 1
        ");
        $stmt->execute([$tid, $hmac, $purpose, $tokenHash]);
        return (bool)$stmt->fetchColumn();
    }
}
