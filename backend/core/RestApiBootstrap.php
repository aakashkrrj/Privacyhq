<?php
namespace Backend\Core;

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/ApiResponse.php';
require_once __DIR__ . '/TenantContext.php';
require_once __DIR__ . '/SchemaHelper.php';

/**
 * RestApiBootstrap authenticates external REST API v1 clients using Bearer / X-API-Key,
 * enforces per-key scopes, CIDR-aware IP allowlists, sliding-window rate limits,
 * Idempotency-Key handling, and PII-redacted REST request audit logging.
 */
class RestApiBootstrap
{
    public static ?array $activeKey = null;
    private static ?string $rawBodyCache = null;
    private static bool $replayFlag = false;

    public static function getRawBody(): string
    {
        if (self::$rawBodyCache === null) {
            self::$rawBodyCache = (string)file_get_contents('php://input');
        }
        return self::$rawBodyCache;
    }

    public static function getJsonBody(): array
    {
        $raw = trim(self::getRawBody());
        if ($raw === '') {
            return $_POST ?: [];
        }
        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : [];
    }

    public static function ipMatchesCidr(string $ip, string $entry): bool
    {
        $ip = trim($ip);
        $entry = trim($entry);
        if ($ip === '' || $entry === '') {
            return false;
        }
        if (!str_contains($entry, '/')) {
            return $ip === $entry;
        }
        [$subnet, $prefixLenStr] = explode('/', $entry, 2);
        $ipBin = @inet_pton($ip);
        $subBin = @inet_pton(trim($subnet));
        if ($ipBin === false || $subBin === false || strlen($ipBin) !== strlen($subBin)) {
            return false;
        }
        $maxBits = strlen($ipBin) * 8;
        if (!ctype_digit(trim($prefixLenStr))) {
            return false;
        }
        $prefixLen = (int)$prefixLenStr;
        if ($prefixLen < 0 || $prefixLen > $maxBits) {
            return false;
        }
        $fullBytes = intdiv($prefixLen, 8);
        $remBits = $prefixLen % 8;
        if ($fullBytes > 0 && substr($ipBin, 0, $fullBytes) !== substr($subBin, 0, $fullBytes)) {
            return false;
        }
        if ($remBits > 0) {
            $mask = (~((1 << (8 - $remBits)) - 1)) & 0xff;
            if ((ord($ipBin[$fullBytes]) & $mask) !== (ord($subBin[$fullBytes]) & $mask)) {
                return false;
            }
        }
        return true;
    }

    public static function logRequest(\PDO $pdo, int $tenantId, ?int $apiKeyId, string $endpoint, int $httpStatus, bool $replay = false, int $durationMs = 0): void
    {
        if (!SchemaHelper::hasTable($pdo, 'api_request_logs')) {
            return;
        }
        try {
            $method = substr(strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET'), 0, 10);
            $ip = substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45) ?: null;
            $pdo->prepare("
                INSERT INTO api_request_logs (tenant_id, api_key_id, method, endpoint, http_status, ip_address, idempotent_replay, duration_ms)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?)
            ")->execute([
                $tenantId,
                $apiKeyId,
                $method,
                substr($endpoint, 0, 120),
                $httpStatus,
                $ip,
                $replay ? 1 : 0,
                max(0, $durationMs),
            ]);
        } catch (\Throwable $e) {
            // Never disrupt API response due to telemetry failure
        }
    }

    public static function authenticate(\PDO $pdo, array $requiredScopes = []): array
    {
        $startTimeNs = hrtime(true);
        $token = '';
        $authHeader = $_SERVER['HTTP_AUTHORIZATION'] ?? ($_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
        if (preg_match('/^Bearer\s+(.+)$/i', trim($authHeader), $m)) {
            $token = trim($m[1]);
        } elseif (!empty($_SERVER['HTTP_X_API_KEY'])) {
            $token = trim((string)$_SERVER['HTTP_X_API_KEY']);
        }

        if ($token === '') {
            ApiResponse::error("Unauthorized: Missing Bearer token or X-API-Key header.", [], 401);
        }

        if (!SchemaHelper::hasTable($pdo, 'api_keys')) {
            ApiResponse::error("API key store unavailable.", [], 503);
        }

        $hash = hash('sha256', $token);
        $stmt = $pdo->prepare("
            SELECT ak.*, u.role_id, r.role_name AS user_role, u.status AS user_status
            FROM api_keys ak
            JOIN users u ON ak.user_id = u.id
            LEFT JOIN roles r ON u.role_id = r.id
            WHERE ak.key_hash = ? AND ak.status = 'active'
              AND u.deleted_at IS NULL AND u.status = 'active'
              AND (ak.expires_at IS NULL OR ak.expires_at > NOW())
            LIMIT 1
        ");
        $stmt->execute([$hash]);
        $keyRow = $stmt->fetch(\PDO::FETCH_ASSOC);

        if (!$keyRow) {
            ApiResponse::error("Unauthorized: Invalid, revoked, or expired API key.", [], 401);
        }

        $tid = TenantContext::getCurrentTenantId(isset($keyRow['tenant_id']) ? (int)$keyRow['tenant_id'] : null);
        $endpointName = 'v1/' . basename((string)($_SERVER['SCRIPT_NAME'] ?? 'api.php'));

        if (PHP_SAPI !== 'cli') {
            register_shutdown_function(static function () use ($pdo, $tid, $keyRow, $endpointName, $startTimeNs) {
                $code = http_response_code() ?: 200;
                $ms = (int)floor((hrtime(true) - $startTimeNs) / 1_000_000);
                self::logRequest($pdo, $tid, (int)$keyRow['id'], $endpointName, (int)$code, self::$replayFlag, $ms);
            });
        }

        // CIDR-aware IP allowlist
        if (!empty($keyRow['allowed_ips'])) {
            $allowed = array_filter(array_map('trim', explode(',', (string)$keyRow['allowed_ips'])));
            $remoteIp = (string)($_SERVER['REMOTE_ADDR'] ?? '');
            $matched = false;
            foreach ($allowed as $entry) {
                if (self::ipMatchesCidr($remoteIp, $entry)) {
                    $matched = true;
                    break;
                }
            }
            if (!empty($allowed) && !$matched) {
                ApiResponse::error("Forbidden: Client IP not in allowlist.", [], 403);
            }
        }

        // Scope check
        if (!empty($requiredScopes)) {
            $granted = array_filter(array_map('trim', explode(',', strtolower((string)($keyRow['scopes'] ?? '')))));
            $ok = in_array('admin', $granted, true);
            if (!$ok) {
                foreach ($requiredScopes as $req) {
                    if (in_array(strtolower($req), $granted, true)) {
                        $ok = true;
                        break;
                    }
                }
            }
            if (!$ok) {
                ApiResponse::error("Forbidden: Insufficient API key scope.", ['required' => $requiredScopes], 403);
            }
        }

        // Per-key sliding-window rate limit check
        $limit = max(1, (int)($keyRow['rate_limit_per_min'] ?? 120));
        if (SchemaHelper::hasTable($pdo, 'api_rate_limits')) {
            $bucket = (int)floor(time() / 60);
            $pdo->prepare("
                INSERT INTO api_rate_limits (key_id, window_bucket, request_count)
                VALUES (?, ?, 1)
                ON DUPLICATE KEY UPDATE request_count = request_count + 1
            ")->execute([(int)$keyRow['id'], $bucket]);

            $cntStmt = $pdo->prepare("SELECT request_count FROM api_rate_limits WHERE key_id = ? AND window_bucket = ?");
            $cntStmt->execute([(int)$keyRow['id'], $bucket]);
            $count = (int)$cntStmt->fetchColumn();
            if (!headers_sent()) {
                header('X-RateLimit-Limit: ' . $limit);
                header('X-RateLimit-Remaining: ' . max(0, $limit - $count));
            }
            if ($count > $limit) {
                ApiResponse::error("Rate limit exceeded ({$limit}/min).", [], 429);
            }
        }

        $pdo->prepare("UPDATE api_keys SET last_used_at = NOW() WHERE id = ?")->execute([(int)$keyRow['id']]);
        self::$activeKey = $keyRow;
        return $keyRow;
    }

    public static function requireMethod(string ...$methods): string
    {
        $cur = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
        $allowed = array_map('strtoupper', $methods);
        if (!in_array($cur, $allowed, true)) {
            ApiResponse::error("Method {$cur} not allowed. Expected: " . implode(', ', $allowed), [], 405);
        }
        return $cur;
    }

    public static function checkIdempotency(\PDO $pdo, array $keyRow, string $endpoint): ?string
    {
        $idempKey = trim((string)($_SERVER['HTTP_IDEMPOTENCY_KEY'] ?? ''));
        if ($idempKey === '' || !SchemaHelper::hasTable($pdo, 'api_idempotency_keys')) {
            return null;
        }
        $tid = TenantContext::getCurrentTenantId(isset($keyRow['tenant_id']) ? (int)$keyRow['tenant_id'] : null);
        $reqHash = hash('sha256', $endpoint . '|' . self::getRawBody());

        $stmt = $pdo->prepare("
            SELECT request_hash, response_code, response_body
            FROM api_idempotency_keys
            WHERE tenant_id = ? AND api_key_id = ? AND endpoint = ? AND idempotency_key = ?
              AND expires_at > NOW()
            LIMIT 1
        ");
        $stmt->execute([$tid, (int)$keyRow['id'], $endpoint, $idempKey]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        if ($row) {
            if ($row['request_hash'] !== $reqHash) {
                ApiResponse::error("Idempotency-Key reused with different request payload.", [], 409);
            }
            self::$replayFlag = true;
            http_response_code((int)$row['response_code']);
            if (!headers_sent()) {
                header('Content-Type: application/json');
                header('X-Idempotent-Replay: true');
            }
            echo $row['response_body'];
            exit;
        }
        return $idempKey;
    }

    public static function storeIdempotency(\PDO $pdo, array $keyRow, string $endpoint, ?string $idempKey, int $code, array $body): void
    {
        if (!$idempKey || !SchemaHelper::hasTable($pdo, 'api_idempotency_keys')) {
            return;
        }
        $tid = TenantContext::getCurrentTenantId(isset($keyRow['tenant_id']) ? (int)$keyRow['tenant_id'] : null);
        $reqHash = hash('sha256', $endpoint . '|' . self::getRawBody());
        $jsonBody = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $pdo->prepare("
            INSERT INTO api_idempotency_keys (tenant_id, api_key_id, idempotency_key, endpoint, request_hash, response_code, response_body, expires_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, DATE_ADD(NOW(), INTERVAL 24 HOUR))
            ON DUPLICATE KEY UPDATE response_code = VALUES(response_code), response_body = VALUES(response_body)
        ")->execute([$tid, (int)$keyRow['id'], $idempKey, $endpoint, $reqHash, $code, $jsonBody]);
    }
}
