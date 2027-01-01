<?php
namespace Backend\Models;

use Backend\Core\CryptoService;
use Backend\Core\SchemaHelper;
use Backend\Core\TenantContext;

class DataSubject
{
    private $pdo;

    public function __construct(\PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    public static function resolveField(?array $row, string $plainKey, string $encKey, string $fallback = ''): string
    {
        if (!$row) {
            return $fallback;
        }
        $hasCiphertext = !empty($row[$encKey]);
        if ($hasCiphertext) {
            if (CryptoService::isConfigured()) {
                try {
                    $aad = 'tenant:' . (int)($row['tenant_id'] ?? TenantContext::DEFAULT_TENANT_ID);
                    $decrypted = CryptoService::decrypt((string)$row[$encKey], $aad);
                    if ($decrypted !== null && $decrypted !== '') {
                        return $decrypted;
                    }
                } catch (\Throwable $e) {
                    // Do not fall back to HMAC/ciphertext when encrypted payload cannot be decrypted
                }
            }
            if (!empty($row[$plainKey]) && !preg_match('/^v\d+:/', (string)$row[$plainKey])) {
                return (string)$row[$plainKey];
            }
            return '[Encrypted]';
        }
        if (!empty($row[$plainKey])) {
            return (string)$row[$plainKey];
        }
        if (!empty($row['identifier_hmac']) && $fallback === $row['identifier_hmac']) {
            return '[Encrypted]';
        }
        return $fallback;
    }

    public static function decryptRow(?array $row): ?array
    {
        if (!$row) {
            return $row;
        }
        $row['email'] = self::resolveField($row, 'email', 'email_encrypted', (string)($row['identifier_hash'] ?? ''));
        $row['name'] = self::resolveField($row, 'name', 'name_encrypted', '');
        $row['phone'] = self::resolveField($row, 'phone', 'phone_encrypted', '');
        return $row;
    }

    public function findByEmail($email, ?int $tenantId = null)
    {
        $email = trim((string)$email);
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $hasTenant = SchemaHelper::hasColumn($this->pdo, 'data_subjects', 'tenant_id');
        $hasHmac = SchemaHelper::hasColumn($this->pdo, 'data_subjects', 'identifier_hmac');

        $where = ["deleted_at IS NULL"];
        $params = [];

        if ($hasTenant) {
            $where[] = "tenant_id = ?";
            $params[] = $tid;
        }

        if ($hasHmac && CryptoService::isConfigured()) {
            $hmac = CryptoService::blindIndex($email, $tid);
            $where[] = "(identifier_hmac = ? OR email = ? OR identifier_hash = ?)";
            $params[] = $hmac;
            $params[] = $email;
            $params[] = $email;
        } else {
            $where[] = "(email = ? OR identifier_hash = ?)";
            $params[] = $email;
            $params[] = $email;
        }

        $sql = "SELECT * FROM data_subjects WHERE " . implode(' AND ', $where) . " LIMIT 1";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return self::decryptRow($stmt->fetch(\PDO::FETCH_ASSOC) ?: null);
    }

    public function findById($id, ?int $tenantId = null)
    {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $hasTenant = SchemaHelper::hasColumn($this->pdo, 'data_subjects', 'tenant_id');

        $sql = "SELECT * FROM data_subjects WHERE id = ? AND deleted_at IS NULL" . ($hasTenant ? " AND tenant_id = ?" : "") . " LIMIT 1";
        $params = $hasTenant ? [(int)$id, $tid] : [(int)$id];

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return self::decryptRow($stmt->fetch(\PDO::FETCH_ASSOC) ?: null);
    }

    public function create($email, $name = null, $phone = null, $department = null, $type = 'customer', ?int $tenantId = null)
    {
        $email = trim((string)$email);
        $nameStr = $name !== null && trim((string)$name) !== '' ? trim((string)$name) : $email;
        $phoneStr = $phone !== null && trim((string)$phone) !== '' ? trim((string)$phone) : null;
        $tid = TenantContext::getCurrentTenantId($tenantId);

        $hasTenant = SchemaHelper::hasColumn($this->pdo, 'data_subjects', 'tenant_id');
        $hasEncrypted = SchemaHelper::hasColumn($this->pdo, 'data_subjects', 'email_encrypted');
        $useCrypto = $hasEncrypted && CryptoService::isConfigured();

        if ($useCrypto) {
            $aad = 'tenant:' . $tid;
            $hmac = CryptoService::blindIndex($email, $tid);
            $emailEnc = CryptoService::encrypt($email, $aad);
            $nameEnc = CryptoService::encrypt($nameStr, $aad);
            $phoneEnc = $phoneStr !== null ? CryptoService::encrypt($phoneStr, $aad) : null;
            $keyVer = CryptoService::getActiveKeyVersion();

            if ($hasTenant) {
                $stmt = $this->pdo->prepare("
                    INSERT INTO data_subjects
                        (tenant_id, identifier_hash, identifier_hmac, name, email, phone, name_encrypted, email_encrypted, phone_encrypted, encryption_key_version, department, type, status)
                    VALUES (?, ?, ?, NULL, NULL, NULL, ?, ?, ?, ?, ?, ?, 'active')
                ");
                $stmt->execute([$tid, $hmac, $hmac, $nameEnc, $emailEnc, $phoneEnc, $keyVer, $department, $type ?: 'customer']);
            } else {
                $stmt = $this->pdo->prepare("
                    INSERT INTO data_subjects
                        (identifier_hash, identifier_hmac, name, email, phone, name_encrypted, email_encrypted, phone_encrypted, encryption_key_version, department, type, status)
                    VALUES (?, ?, NULL, NULL, NULL, ?, ?, ?, ?, ?, ?, 'active')
                ");
                $stmt->execute([$hmac, $hmac, $nameEnc, $emailEnc, $phoneEnc, $keyVer, $department, $type ?: 'customer']);
            }
        } elseif ($hasTenant) {
            $stmt = $this->pdo->prepare("
                INSERT INTO data_subjects (tenant_id, identifier_hash, name, email, phone, department, type, status)
                VALUES (?, ?, ?, ?, ?, ?, ?, 'active')
            ");
            $stmt->execute([$tid, $email, $nameStr, $email, $phoneStr, $department, $type ?: 'customer']);
        } else {
            $stmt = $this->pdo->prepare("
                INSERT INTO data_subjects (identifier_hash, name, email, phone, department, type, status)
                VALUES (?, ?, ?, ?, ?, ?, 'active')
            ");
            $stmt->execute([$email, $nameStr, $email, $phoneStr, $department, $type ?: 'customer']);
        }

        return $this->pdo->lastInsertId();
    }

    public function update($id, $name, $email, $phone, $department, $type, ?int $tenantId = null)
    {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $hasTenant = SchemaHelper::hasColumn($this->pdo, 'data_subjects', 'tenant_id');
        $hasEncrypted = SchemaHelper::hasColumn($this->pdo, 'data_subjects', 'email_encrypted');
        $useCrypto = $hasEncrypted && CryptoService::isConfigured();

        $email = trim((string)$email);
        $nameStr = trim((string)$name);
        $phoneStr = $phone !== null && trim((string)$phone) !== '' ? trim((string)$phone) : null;

        if ($useCrypto) {
            $aad = 'tenant:' . $tid;
            $hmac = CryptoService::blindIndex($email, $tid);
            $emailEnc = CryptoService::encrypt($email, $aad);
            $nameEnc = CryptoService::encrypt($nameStr, $aad);
            $phoneEnc = $phoneStr !== null ? CryptoService::encrypt($phoneStr, $aad) : null;
            $keyVer = CryptoService::getActiveKeyVersion();

            $sql = "
                UPDATE data_subjects
                SET name = NULL, email = NULL, phone = NULL,
                    identifier_hash = ?, identifier_hmac = ?,
                    name_encrypted = ?, email_encrypted = ?, phone_encrypted = ?, encryption_key_version = ?,
                    department = ?, type = ?, updated_at = NOW()
                WHERE id = ?
            " . ($hasTenant ? " AND tenant_id = ?" : "");
            $params = [$hmac, $hmac, $nameEnc, $emailEnc, $phoneEnc, $keyVer, $department, $type, (int)$id];
            if ($hasTenant) {
                $params[] = $tid;
            }
            $stmt = $this->pdo->prepare($sql);
            return $stmt->execute($params);
        }

        $sql = "
            UPDATE data_subjects
            SET name = ?, email = ?, identifier_hash = ?, phone = ?, department = ?, type = ?, updated_at = NOW()
            WHERE id = ?
        " . ($hasTenant ? " AND tenant_id = ?" : "");
        $params = [$nameStr, $email, $email, $phoneStr, $department, $type, (int)$id];
        if ($hasTenant) {
            $params[] = $tid;
        }
        $stmt = $this->pdo->prepare($sql);
        return $stmt->execute($params);
    }
}
