<?php
namespace Backend\Core;

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/ApiResponse.php';
require_once __DIR__ . '/TenantContext.php';
require_once __DIR__ . '/SchemaHelper.php';

if (session_status() === PHP_SESSION_NONE && !headers_sent()) {
    @session_start();
}

/**
 * Bootstrap for Citizen-facing public portals and endpoints.
 * Enforces HTTP method checks, JSON parsing, tenant resolution (including JSON body),
 * fail-closed environment mode checks, and persistent DB-backed IP/identifier rate limiting.
 */
class PublicBootstrap
{
    private static ?string $rawBodyCache = null;
    private static ?array $jsonBodyCache = null;

    public static function isProductionEnv(): bool
    {
        $raw = getenv('PRIVACYHQ_ENV');
        if ($raw === false || $raw === '') {
            $raw = $_ENV['PRIVACYHQ_ENV'] ?? ($_SERVER['PRIVACYHQ_ENV'] ?? 'production');
        }
        $env = strtolower(trim((string)$raw));
        return !in_array($env, ['local', 'development', 'dev', 'testing', 'sandbox'], true);
    }

    public static function allowSandboxAdapters(): bool
    {
        if (self::isProductionEnv()) {
            return false;
        }
        $raw = getenv('PRIVACYHQ_ALLOW_SANDBOX_ADAPTERS');
        if ($raw === false || $raw === '') {
            $raw = $_ENV['PRIVACYHQ_ALLOW_SANDBOX_ADAPTERS'] ?? ($_SERVER['PRIVACYHQ_ALLOW_SANDBOX_ADAPTERS'] ?? 'true');
        }
        $flag = strtolower(trim((string)$raw));
        return $flag !== 'false' && $flag !== '0';
    }

    public static function requireMethod(string $method): void
    {
        $currentMethod = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
        if ($currentMethod !== strtoupper($method)) {
            ApiResponse::error("Invalid request method. Expected " . strtoupper($method), [], 405);
        }
    }

    public static function getJsonBody(): array
    {
        if (self::$jsonBodyCache !== null) {
            return self::$jsonBodyCache;
        }
        if (self::$rawBodyCache === null) {
            self::$rawBodyCache = (string)file_get_contents('php://input');
        }
        $raw = trim(self::$rawBodyCache);
        if ($raw === '') {
            self::$jsonBodyCache = $_POST ?: [];
            return self::$jsonBodyCache;
        }
        $decoded = json_decode($raw, true);
        self::$jsonBodyCache = is_array($decoded) ? $decoded : ($_POST ?: []);
        return self::$jsonBodyCache;
    }

    public static function resolveTenantId(\PDO $pdo, array $bodyOverride = []): int
    {
        $body = !empty($bodyOverride) ? $bodyOverride : self::getJsonBody();
        $slug = trim((string)($_GET['tenant'] ?? ($_POST['tenant'] ?? ($body['tenant'] ?? ($_SERVER['HTTP_X_TENANT_SLUG'] ?? '')))));
        $idParam = (int)($_GET['tenant_id'] ?? ($_POST['tenant_id'] ?? ($body['tenant_id'] ?? 0)));

        if ($slug !== '' && SchemaHelper::hasTable($pdo, 'tenants')) {
            $stmt = $pdo->prepare("SELECT id FROM tenants WHERE tenant_code = ? AND status = 'active' LIMIT 1");
            $stmt->execute([$slug]);
            $found = $stmt->fetchColumn();
            if ($found) {
                return (int)$found;
            }
        }
        if ($idParam > 0 && SchemaHelper::hasTable($pdo, 'tenants')) {
            $stmt = $pdo->prepare("SELECT id FROM tenants WHERE id = ? AND status = 'active' LIMIT 1");
            $stmt->execute([$idParam]);
            $found = $stmt->fetchColumn();
            if ($found) {
                return (int)$found;
            }
        }
        if (!empty($_SESSION['tenant_id'])) {
            return (int)$_SESSION['tenant_id'];
        }
        return TenantContext::getCurrentTenantId();
    }

    /**
     * Persistent DB-backed IP + optional identifier rate limit.
     * Falls back to session counter only if migration 026 has not yet created public_rate_limits.
     */
    public static function enforceRateLimit(
        string $bucket,
        int $maxRequests = 60,
        int $windowSeconds = 60,
        ?\PDO $pdoConn = null,
        string $identifier = ''
    ): void {
        $pdo = $pdoConn ?: ($GLOBALS['pdo'] ?? null);
        $ip = trim((string)($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1'));
        $normId = strtolower(trim($identifier));
        $bucketKey = hash('sha256', $bucket . '|' . $ip . '|' . $normId);

        if ($pdo instanceof \PDO && SchemaHelper::hasTable($pdo, 'public_rate_limits')) {
            $winSec = max(1, $windowSeconds);
            $pdo->prepare("
                INSERT INTO public_rate_limits (bucket_key, request_count, window_start, expires_at)
                VALUES (?, 1, NOW(), DATE_ADD(NOW(), INTERVAL ? SECOND))
                ON DUPLICATE KEY UPDATE
                    request_count = IF(expires_at <= NOW(), 1, request_count + 1),
                    window_start = IF(expires_at <= NOW(), NOW(), window_start),
                    expires_at = IF(expires_at <= NOW(), DATE_ADD(NOW(), INTERVAL ? SECOND), expires_at)
            ")->execute([$bucketKey, $winSec, $winSec]);

            $stmt = $pdo->prepare("SELECT request_count FROM public_rate_limits WHERE bucket_key = ? LIMIT 1");
            $stmt->execute([$bucketKey]);
            $count = (int)$stmt->fetchColumn();

            if (!headers_sent()) {
                header('X-RateLimit-Limit: ' . $maxRequests);
                header('X-RateLimit-Remaining: ' . max(0, $maxRequests - $count));
            }
            if ($count > $maxRequests) {
                ApiResponse::error("Rate limit exceeded. Please try again shortly.", [], 429);
            }
            return;
        }

        // Pre-migration 026 fallback
        $key = 'pub_rl_' . $bucketKey;
        $now = time();
        if (!isset($_SESSION[$key]) || !is_array($_SESSION[$key])) {
            $_SESSION[$key] = ['start' => $now, 'count' => 0];
        }
        if (($now - (int)$_SESSION[$key]['start']) >= $windowSeconds) {
            $_SESSION[$key] = ['start' => $now, 'count' => 0];
        }
        $_SESSION[$key]['count']++;
        if ((int)$_SESSION[$key]['count'] > $maxRequests) {
            ApiResponse::error("Rate limit exceeded. Please try again shortly.", [], 429);
        }
    }
}
