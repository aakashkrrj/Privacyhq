<?php
// governance/includes/db.php
$host   = getenv('DB_HOST')     ?: "127.0.0.1";
$user   = getenv('DB_USER')    
 ?: "root";
$pass   = getenv('DB_PASS') !== false ? getenv('DB_PASS') : "";
$dbname = getenv('DB_NAME')     ?: "privacyhq";
$port   = (int)(getenv('DB_PORT') ?: 3306);

mysqli_report(MYSQLI_REPORT_OFF);
$conn = @new mysqli($host, $user, $pass, $dbname, $port);
if ($conn->connect_error && $port === 3306) {
    $conn = @new mysqli($host, $user, $pass, $dbname, 3307);
    if (!$conn->connect_error) {
        $port = 3307;
    }
}

try {
    $pdo = new PDO("mysql:host=$host;port=$port;dbname=$dbname;charset=utf8mb4", $user, $pass);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
} catch (PDOException $e) {
    die(json_encode([
        "status" => "error",
        "message" => "PDO connection failed: " . $e->getMessage()
    ]));
}

if ($conn->connect_error) {
    die(json_encode([
        "status" => "error",
        "message" => "Database connection failed: " . $conn->connect_error
    ]));
}

require_once __DIR__ . '/../core/SchemaHelper.php';
require_once __DIR__ . '/../core/TenantContext.php';
require_once __DIR__ . '/../core/CryptoService.php';
require_once __DIR__ . '/../core/AuditChainService.php';

// Baseline HTTP Security Headers (non-CLI requests)
if (PHP_SAPI !== 'cli' && !headers_sent()) {
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: strict-origin-when-cross-origin');
}

// Session Management & CSRF Token
if (session_status() === PHP_SESSION_NONE) {
    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https');
    if (!headers_sent()) {
        @session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/',
            'httponly' => true,
            'secure' => $isHttps,
            'samesite' => 'Lax',
        ]);
    }
    @session_start();
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

function verify_csrf_token($token) {
    return hash_equals($_SESSION['csrf_token'] ?? '', $token);
}

if (!function_exists('get_current_tenant_id')) {
    function get_current_tenant_id(): int {
        return \Backend\Core\TenantContext::getCurrentTenantId();
    }
}

// Audit Logging Helper
if (!function_exists('log_audit_event')) {
    function log_audit_event($pdo, $module, $action, $user_id, $record_id, $old_value = null, $new_value = null) {
        try {
            $ip = $_SERVER['REMOTE_ADDR'] ?? null;
            $ua = isset($_SERVER['HTTP_USER_AGENT']) ? substr($_SERVER['HTTP_USER_AGENT'], 0, 255) : null;
            $actorId = ((int)$user_id > 0) ? (int)$user_id : null;
            $recId = ($record_id !== null && $record_id !== '') ? (int)$record_id : null;
            $tenantId = \Backend\Core\TenantContext::getCurrentTenantId();

            $normalizeJson = static function ($val): ?string {
                if ($val === null || $val === '') {
                    return null;
                }
                if (is_array($val) || is_object($val)) {
                    $enc = json_encode($val, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
                    return $enc !== false ? $enc : null;
                }
                $str = (string)$val;
                json_decode($str);
                if (json_last_error() === JSON_ERROR_NONE) {
                    return $str;
                }
                $enc = json_encode(['value' => $str], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
                return $enc !== false ? $enc : null;
            };

            $oldJson = $normalizeJson($old_value);
            $newJson = $normalizeJson($new_value);

            $hasChain = \Backend\Core\SchemaHelper::hasColumn($pdo, 'audit_logs', 'entry_hash');
            $hasTenant = \Backend\Core\SchemaHelper::hasColumn($pdo, 'audit_logs', 'tenant_id');

            if ($hasChain && $hasTenant) {
                $createdAt = date('Y-m-d H:i:s');
                $retentionUntil = \Backend\Core\AuditChainService::computeRetentionUntil((string)$module, $createdAt);
                $prevHash = \Backend\Core\AuditChainService::getLastEntryHash($pdo, 'audit_logs');
                $entryHash = \Backend\Core\AuditChainService::computeAuditEntryHash(
                    $prevHash,
                    $tenantId,
                    $actorId,
                    (string)$module,
                    (string)$action,
                    $recId,
                    $oldJson,
                    $newJson,
                    $createdAt
                );
                $stmt = $pdo->prepare("
                    INSERT INTO audit_logs
                        (tenant_id, module, action, user_id, record_id, old_value, new_value, ip_address, user_agent, prev_hash, entry_hash, retention_until, created_at)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                ");
                $stmt->execute([$tenantId, $module, $action, $actorId, $recId, $oldJson, $newJson, $ip, $ua, $prevHash, $entryHash, $retentionUntil, $createdAt]);
            } elseif ($hasTenant) {
                $stmt = $pdo->prepare("INSERT INTO audit_logs (tenant_id, module, action, user_id, record_id, old_value, new_value, ip_address, user_agent) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)");
                $stmt->execute([$tenantId, $module, $action, $actorId, $recId, $oldJson, $newJson, $ip, $ua]);
            } else {
                $stmt = $pdo->prepare("INSERT INTO audit_logs (module, action, user_id, record_id, old_value, new_value, ip_address, user_agent) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
                $stmt->execute([$module, $action, $actorId, $recId, $oldJson, $newJson, $ip, $ua]);
            }
        } catch (\Throwable $e) {}
    }
}

if (!function_exists('has_permission')) {
    function has_permission($permission) {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        if (($_SESSION['role_id'] ?? null) == 1) {
            return true;
        }
        $permissions = $_SESSION['permissions'] ?? [];
        return in_array($permission, $permissions);
    }
}

if (!function_exists('require_permission')) {
    function require_permission($permission) {
        if (!has_permission($permission)) {
            if (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest' || strpos($_SERVER['REQUEST_URI'] ?? '', '/api/') !== false) {
                header('Content-Type: application/json');
                header('HTTP/1.1 403 Forbidden');
                echo json_encode([
                    "success" => false,
                    "status" => "error",
                    "message" => "Unauthorized access. Permission required: " . $permission
                ]);
                exit;
            } else {
                header('Location: index.php?page=dashboard&error=' . urlencode("Unauthorized access to that section."));
                exit;
            }
        }
    }
}

if (!function_exists('has_any_permission')) {
    function has_any_permission(array $permissions) {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        if (($_SESSION['role_id'] ?? null) == 1) {
            return true;
        }
        $userPerms = $_SESSION['permissions'] ?? [];
        foreach ($permissions as $p) {
            if (in_array($p, $userPerms)) {
                return true;
            }
        }
        return false;
    }
}

if (!function_exists('require_any_permission')) {
    function require_any_permission(array $permissions) {
        if (!has_any_permission($permissions)) {
            if (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest' || strpos($_SERVER['REQUEST_URI'] ?? '', '/api/') !== false) {
                header('Content-Type: application/json');
                header('HTTP/1.1 403 Forbidden');
                echo json_encode([
                    "success" => false,
                    "status" => "error",
                    "message" => "Unauthorized access. Any of the following permissions required: " . implode(', ', $permissions)
                ]);
                exit;
            } else {
                header('Location: index.php?page=dashboard&error=' . urlencode("Unauthorized access to that section."));
                exit;
            }
        }
    }
}

if (!function_exists('has_ownership')) {
    function has_ownership($record) {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        if (($_SESSION['role_id'] ?? null) == 1) {
            return true;
        }
        $currentUserId = $_SESSION['user_id'] ?? null;
        if ($currentUserId === null) {
            return false;
        }
        
        $ownerFields = ['created_by', 'assigned_to', 'reviewer_id', 'owner', 'user_id', 'answered_by', 'uploaded_by'];
        
        if (is_array($record)) {
            foreach ($ownerFields as $field) {
                if (isset($record[$field]) && (int)$record[$field] === (int)$currentUserId) {
                    return true;
                }
            }
        } elseif (is_object($record)) {
            foreach ($ownerFields as $field) {
                if (isset($record->$field) && (int)$record->$field === (int)$currentUserId) {
                    return true;
                }
            }
        }
        
        return false;
    }
}

if (!function_exists('require_ownership_or_permission')) {
    function require_ownership_or_permission($permission, $record) {
        if (has_permission($permission)) {
            return;
        }
        if (!has_ownership($record)) {
            if (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest' || strpos($_SERVER['REQUEST_URI'] ?? '', '/api/') !== false) {
                header('Content-Type: application/json');
                header('HTTP/1.1 403 Forbidden');
                echo json_encode([
                    "success" => false,
                    "status" => "error",
                    "message" => "Unauthorized access. Ownership or permission '" . $permission . "' required."
                ]);
                exit;
            } else {
                header('Location: index.php?page=dashboard&error=' . urlencode("Unauthorized access: ownership or permission required."));
                exit;
            }
        }
    }
}

if (!function_exists('getProfileImageUrl')) {
    function getProfileImageUrl($dbPath) {
        $defaultAvatar = 'https://images.unsplash.com/photo-1472099645785-5658abf4ff4e?auto=format&fit=facearea&facepad=2&w=256&h=256&q=80';
        if (empty($dbPath)) {
            return $defaultAvatar;
        }

        // If the database path is already an HTTP URL, return it
        if (preg_match('/^https?:\/\//i', $dbPath)) {
            return $dbPath;
        }

        // Decode any file:// URL if present
        if (strpos($dbPath, 'file://') === 0) {
            $dbPath = substr($dbPath, 7);
            $dbPath = ltrim($dbPath, '/');
            $dbPath = rawurldecode($dbPath);
        }

        // Normalize any absolute Windows paths to relative uploads paths if present
        $cleanPath = str_replace('\\', '/', $dbPath);
        if (preg_match('/uploads\/(.+)/i', $cleanPath, $matches)) {
            $relativePath = 'uploads/' . $matches[1];
        } else {
            $relativePath = ltrim($cleanPath, '/');
        }

        $fullLocalPath = dirname(dirname(__DIR__)) . '/' . $relativePath;
        if (file_exists($fullLocalPath) && is_readable($fullLocalPath)) {
            return $relativePath;
        }

        return $defaultAvatar;
    }
}
?>