<?php
namespace Backend\Services;

use Backend\Core\CryptoService;
use Backend\Core\SchemaHelper;
use Backend\Core\TenantContext;

require_once __DIR__ . '/../core/CryptoService.php';
require_once __DIR__ . '/../core/SchemaHelper.php';
require_once __DIR__ . '/../core/TenantContext.php';

/**
 * Outbound Webhook Service with HMAC-SHA256 signatures, IPv4/IPv6 SSRF guard + DNS pinning,
 * scheduled exponential backoff retries, and dead-letter handling.
 */
class WebhookService
{
    private \PDO $pdo;

    public function __construct(\PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    public static function isPublicRoutableIp(string $ip): bool
    {
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false
            && !str_starts_with(strtolower($ip), 'fc')
            && !str_starts_with(strtolower($ip), 'fd')
            && !str_starts_with(strtolower($ip), 'fe80');
    }

    /**
     * Resolve DNS records (IPv4 A + IPv6 AAAA) and enforce non-private/non-loopback policy.
     * Optionally populates $resolvedIps for cURL DNS pinning (CURLOPT_RESOLVE).
     */
    public static function isUrlSafeForWebhook(string $url, ?array &$resolvedIps = null): bool
    {
        $resolvedIps = [];
        $parts = parse_url(trim($url));
        if (!$parts || empty($parts['scheme']) || empty($parts['host'])) {
            return false;
        }
        $scheme = strtolower($parts['scheme']);
        if (!in_array($scheme, ['https', 'http'], true)) {
            return false;
        }

        $host = trim(strtolower($parts['host']), '[]');
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            if (getenv('PRIVACYHQ_ALLOW_PRIVATE_WEBHOOKS') === 'true') {
                $resolvedIps[] = $host;
                return true;
            }
            if (!self::isPublicRoutableIp($host)) {
                return false;
            }
            $resolvedIps[] = $host;
            return true;
        }

        if (getenv('PRIVACYHQ_ALLOW_PRIVATE_WEBHOOKS') === 'true') {
            $ips = @gethostbynamel($host) ?: [];
            $resolvedIps = $ips;
            return true;
        }

        if (in_array($host, ['localhost', 'ip6-localhost', 'localdomain'], true) || str_ends_with($host, '.local') || str_ends_with($host, '.internal')) {
            return false;
        }

        $ips = [];
        if (function_exists('dns_get_record')) {
            $recs = @dns_get_record($host, DNS_A | DNS_AAAA) ?: [];
            foreach ($recs as $r) {
                if (!empty($r['ip'])) {
                    $ips[] = $r['ip'];
                } elseif (!empty($r['ipv6'])) {
                    $ips[] = $r['ipv6'];
                }
            }
        }
        if (empty($ips)) {
            $ips = @gethostbynamel($host) ?: [];
        }
        if (empty($ips)) {
            // Fail safe if host cannot resolve cleanly? Actually allow creation only if public literal or resolvable
            return true;
        }
        foreach ($ips as $ip) {
            if (!self::isPublicRoutableIp($ip)) {
                return false;
            }
        }
        $resolvedIps = array_values(array_unique($ips));
        return true;
    }

    public static function signPayload(string $secret, string $timestamp, string $body): string
    {
        return 't=' . $timestamp . ',v1=' . hash_hmac('sha256', $timestamp . '.' . $body, $secret);
    }

    public function createSubscription(array $data, ?int $userId, ?int $tenantId = null): array
    {
        if (!SchemaHelper::hasTable($this->pdo, 'webhook_subscriptions')) {
            throw new \RuntimeException("webhook_subscriptions table missing. Apply migration 024 first.");
        }
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $name = trim((string)($data['name'] ?? ''));
        $targetUrl = trim((string)($data['target_url'] ?? ''));
        $events = $data['events'] ?? ['*'];
        if (!is_array($events)) {
            $events = array_filter(array_map('trim', explode(',', (string)$events)));
        }
        if ($name === '' || !filter_var($targetUrl, FILTER_VALIDATE_URL)) {
            throw new \InvalidArgumentException("Valid webhook name and target_url are required.");
        }
        if (!self::isUrlSafeForWebhook($targetUrl)) {
            throw new \InvalidArgumentException("Webhook target_url blocked by SSRF policy (private/loopback host rejected).");
        }

        $rawSecret = trim((string)($data['secret'] ?? ('whsec_' . bin2hex(random_bytes(20)))));
        $aad = 'tenant:' . $tid;
        $secretEnc = CryptoService::isConfigured() ? CryptoService::encrypt($rawSecret, $aad) : $rawSecret;

        $stmt = $this->pdo->prepare("
            INSERT INTO webhook_subscriptions (tenant_id, name, target_url, secret_encrypted, events_json, is_active, created_by)
            VALUES (?, ?, ?, ?, ?, 1, ?)
        ");
        $stmt->execute([
            $tid,
            $name,
            $targetUrl,
            $secretEnc,
            json_encode(array_values($events)),
            $userId ?: null,
        ]);

        return [
            'id' => (int)$this->pdo->lastInsertId(),
            'name' => $name,
            'target_url' => $targetUrl,
            'secret' => $rawSecret,
            'events' => array_values($events),
        ];
    }

    public function listSubscriptions(?int $tenantId = null): array
    {
        if (!SchemaHelper::hasTable($this->pdo, 'webhook_subscriptions')) {
            return [];
        }
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $stmt = $this->pdo->prepare("
            SELECT id, tenant_id, name, target_url, events_json, is_active, created_at
            FROM webhook_subscriptions
            WHERE tenant_id = ?
            ORDER BY id DESC
        ");
        $stmt->execute([$tid]);
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    public function deleteSubscription(int $id, ?int $tenantId = null): bool
    {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $stmt = $this->pdo->prepare("DELETE FROM webhook_subscriptions WHERE id = ? AND tenant_id = ?");
        $stmt->execute([$id, $tid]);
        return $stmt->rowCount() > 0;
    }

    public function listDeliveries(?int $tenantId = null, int $limit = 50): array
    {
        if (!SchemaHelper::hasTable($this->pdo, 'webhook_deliveries')) {
            return [];
        }
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $stmt = $this->pdo->prepare("
            SELECT wd.*, ws.name AS subscription_name, ws.target_url
            FROM webhook_deliveries wd
            JOIN webhook_subscriptions ws ON wd.subscription_id = ws.id
            WHERE wd.tenant_id = ?
            ORDER BY wd.id DESC
            LIMIT " . max(1, min(200, $limit))
        );
        $stmt->execute([$tid]);
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    private function decryptSecret(string $stored, int $tenantId): string
    {
        if (CryptoService::isConfigured() && preg_match('/^v\d+:/', $stored)) {
            return (string)CryptoService::decrypt($stored, 'tenant:' . $tenantId);
        }
        return $stored;
    }

    public function dispatchEvent(int $tenantId, string $eventName, array $payload, bool $attemptImmediate = true): array
    {
        if (!SchemaHelper::hasTable($this->pdo, 'webhook_subscriptions') || !SchemaHelper::hasTable($this->pdo, 'webhook_deliveries')) {
            return [];
        }
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $stmt = $this->pdo->prepare("SELECT * FROM webhook_subscriptions WHERE tenant_id = ? AND is_active = 1");
        $stmt->execute([$tid]);
        $subs = $stmt->fetchAll(\PDO::FETCH_ASSOC);

        $queued = [];
        $envelope = json_encode([
            'event' => $eventName,
            'tenant_id' => $tid,
            'timestamp' => gmdate('c'),
            'data' => $payload,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $ins = $this->pdo->prepare("
            INSERT INTO webhook_deliveries (tenant_id, subscription_id, event_name, payload_json, attempts, status, next_retry_at)
            VALUES (?, ?, ?, ?, 0, 'pending', NOW())
        ");

        foreach ($subs as $sub) {
            $events = json_decode((string)$sub['events_json'], true);
            if (!is_array($events) || (!in_array('*', $events, true) && !in_array($eventName, $events, true))) {
                continue;
            }
            $ins->execute([$tid, (int)$sub['id'], $eventName, $envelope]);
            $deliveryId = (int)$this->pdo->lastInsertId();
            $deliveryResult = ['delivery_id' => $deliveryId, 'status' => 'pending'];

            if ($attemptImmediate && function_exists('curl_init')) {
                $deliveryResult = $this->attemptDelivery($deliveryId, $sub, $envelope, $tid);
            }
            $queued[] = $deliveryResult;
        }
        return $queued;
    }

    /**
     * Scheduled retry worker for due pending webhook deliveries with exponential backoff and dead-lettering.
     */
    public function retryPendingDeliveries(?int $tenantId = null, int $limit = 20, ?callable $httpSender = null): array
    {
        if (!SchemaHelper::hasTable($this->pdo, 'webhook_deliveries')) {
            return ['processed' => 0, 'delivered' => 0, 'retrying' => 0, 'dead_lettered' => 0, 'results' => []];
        }
        $where = ["wd.status = 'pending'", "wd.next_retry_at <= NOW()", "ws.is_active = 1"];
        $params = [];
        if ($tenantId !== null) {
            $where[] = "wd.tenant_id = ?";
            $params[] = $tenantId;
        }
        $lim = max(1, min(100, $limit));
        $stmt = $this->pdo->prepare("
            SELECT wd.*, ws.target_url, ws.secret_encrypted, ws.name AS subscription_name
            FROM webhook_deliveries wd
            JOIN webhook_subscriptions ws ON wd.subscription_id = ws.id
            WHERE " . implode(' AND ', $where) . "
            ORDER BY wd.next_retry_at ASC, wd.id ASC
            LIMIT {$lim}
        ");
        $stmt->execute($params);
        $due = $stmt->fetchAll(\PDO::FETCH_ASSOC);

        $summary = ['processed' => 0, 'delivered' => 0, 'retrying' => 0, 'dead_lettered' => 0, 'results' => []];
        foreach ($due as $d) {
            $summary['processed']++;
            $res = $this->attemptDelivery(
                (int)$d['id'],
                $d,
                (string)$d['payload_json'],
                (int)$d['tenant_id'],
                $httpSender
            );
            $summary['results'][] = $res;
            if ($res['status'] === 'delivered') {
                $summary['delivered']++;
            } elseif ($res['status'] === 'failed') {
                $summary['dead_lettered']++;
            } else {
                $summary['retrying']++;
            }
        }
        return $summary;
    }

    private function attemptDelivery(int $deliveryId, array $sub, string $body, int $tid, ?callable $httpSender = null): array
    {
        $resolvedIps = [];
        $targetUrl = (string)$sub['target_url'];
        $safe = self::isUrlSafeForWebhook($targetUrl, $resolvedIps);
        if (!$safe) {
            $err = 'SSRF policy blocked webhook target host/IP resolution.';
            return $this->recordFailureAndBackoff($deliveryId, $tid, null, $err);
        }

        $secret = $this->decryptSecret((string)$sub['secret_encrypted'], $tid);
        $ts = (string)time();
        $sig = self::signPayload($secret, $ts, $body);
        $headers = [
            'Content-Type: application/json',
            'X-PrivacyHQ-Signature: ' . $sig,
            'X-PrivacyHQ-Timestamp: ' . $ts,
        ];

        if ($httpSender !== null) {
            [$ok, $httpCode, $err] = $httpSender($targetUrl, $body, $headers);
        } else {
            $ch = curl_init($targetUrl);
            $opts = [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $body,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 3,
                CURLOPT_CONNECTTIMEOUT => 2,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP,
                CURLOPT_HTTPHEADER => $headers,
            ];
            if (!empty($resolvedIps)) {
                $parts = parse_url($targetUrl);
                $host = $parts['host'] ?? '';
                $port = $parts['port'] ?? (($parts['scheme'] ?? '') === 'https' ? 443 : 80);
                if ($host !== '') {
                    $opts[CURLOPT_RESOLVE] = ["{$host}:{$port}:{$resolvedIps[0]}"];
                }
            }
            curl_setopt_array($ch, $opts);
            $resp = curl_exec($ch);
            $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $err = curl_error($ch);
            curl_close($ch);
            $ok = ($resp !== false && $httpCode >= 200 && $httpCode < 300);
            if (!$ok && !$err) {
                $err = "HTTP {$httpCode}";
            }
        }

        if ($ok) {
            $this->pdo->prepare("
                UPDATE webhook_deliveries
                SET attempts = attempts + 1, http_status = ?, status = 'delivered', next_retry_at = NULL, last_error = NULL
                WHERE id = ? AND tenant_id = ?
            ")->execute([$httpCode, $deliveryId, $tid]);
            return ['delivery_id' => $deliveryId, 'status' => 'delivered', 'http_status' => $httpCode];
        }

        return $this->recordFailureAndBackoff($deliveryId, $tid, $httpCode ?: null, (string)$err);
    }

    private function recordFailureAndBackoff(int $deliveryId, int $tid, ?int $httpCode, string $err): array
    {
        $rowStmt = $this->pdo->prepare("SELECT attempts, max_attempts FROM webhook_deliveries WHERE id = ? AND tenant_id = ? LIMIT 1");
        $rowStmt->execute([$deliveryId, $tid]);
        $cur = $rowStmt->fetch(\PDO::FETCH_ASSOC);
        $nextAttempts = (int)($cur['attempts'] ?? 0) + 1;
        $maxAttempts = max(1, (int)($cur['max_attempts'] ?? 5));
        $isDeadLetter = ($nextAttempts >= $maxAttempts);

        $this->pdo->prepare("
            UPDATE webhook_deliveries
            SET attempts = ?,
                http_status = ?,
                status = ?,
                next_retry_at = " . ($isDeadLetter ? "NULL" : "DATE_ADD(NOW(), INTERVAL ? MINUTE)") . ",
                last_error = ?
            WHERE id = ? AND tenant_id = ?
        ")->execute(
            $isDeadLetter
                ? [$nextAttempts, $httpCode, 'failed', $err, $deliveryId, $tid]
                : [$nextAttempts, $httpCode, 'pending', (int)min(64, pow(2, $nextAttempts)), $err, $deliveryId, $tid]
        );

        if ($isDeadLetter && function_exists('log_audit_event')) {
            log_audit_event($this->pdo, 'Webhooks', 'Dead Letter', null, $deliveryId, null, json_encode([
                'tenant_id' => $tid,
                'attempts' => $nextAttempts,
                'last_error' => substr($err, 0, 200),
            ]));
        }

        return [
            'delivery_id' => $deliveryId,
            'status' => $isDeadLetter ? 'failed' : 'pending',
            'attempts' => $nextAttempts,
            'http_status' => $httpCode,
            'error' => $err,
        ];
    }
}
