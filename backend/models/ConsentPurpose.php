<?php
namespace Backend\Models;

use Backend\Core\SchemaHelper;
use Backend\Core\TenantContext;

class ConsentPurpose
{
    private $pdo;

    public function __construct(\PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    public function findByName($name, ?int $tenantId = null)
    {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $hasTenant = SchemaHelper::hasColumn($this->pdo, 'consent_purposes', 'tenant_id');

        if ($hasTenant) {
            $stmt = $this->pdo->prepare("SELECT id FROM consent_purposes WHERE purpose_name = ? AND tenant_id = ? AND deleted_at IS NULL LIMIT 1");
            $stmt->execute([$name, $tid]);
        } else {
            $stmt = $this->pdo->prepare("SELECT id FROM consent_purposes WHERE purpose_name = ? AND deleted_at IS NULL LIMIT 1");
            $stmt->execute([$name]);
        }
        return $stmt->fetch(\PDO::FETCH_ASSOC);
    }

    public function create($name, ?int $tenantId = null)
    {
        return $this->createRich(['purpose_name' => $name], $tenantId);
    }

    public function findById($id, ?int $tenantId = null)
    {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $hasTenant = SchemaHelper::hasColumn($this->pdo, 'consent_purposes', 'tenant_id');
        $stmt = $this->pdo->prepare(
            "SELECT * FROM consent_purposes WHERE id = ? AND deleted_at IS NULL"
            . ($hasTenant ? " AND tenant_id = ?" : "") . " LIMIT 1"
        );
        $stmt->execute($hasTenant ? [(int)$id, $tid] : [(int)$id]);
        return $stmt->fetch(\PDO::FETCH_ASSOC);
    }

    public function findByCode(string $code, ?int $tenantId = null)
    {
        if (!SchemaHelper::hasColumn($this->pdo, 'consent_purposes', 'purpose_code')) {
            return false;
        }
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $hasTenant = SchemaHelper::hasColumn($this->pdo, 'consent_purposes', 'tenant_id');
        $stmt = $this->pdo->prepare(
            "SELECT * FROM consent_purposes WHERE purpose_code = ? AND deleted_at IS NULL"
            . ($hasTenant ? " AND tenant_id = ?" : "") . " LIMIT 1"
        );
        $stmt->execute($hasTenant ? [$code, $tid] : [$code]);
        return $stmt->fetch(\PDO::FETCH_ASSOC);
    }

    public function listAll(?int $tenantId = null, bool $activeOnly = true): array
    {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $hasTenant = SchemaHelper::hasColumn($this->pdo, 'consent_purposes', 'tenant_id');
        $hasActive = SchemaHelper::hasColumn($this->pdo, 'consent_purposes', 'is_active');
        $where = ["deleted_at IS NULL"];
        $params = [];
        if ($hasTenant) {
            $where[] = "tenant_id = ?";
            $params[] = $tid;
        }
        if ($activeOnly && $hasActive) {
            $where[] = "is_active = 1";
        }
        $stmt = $this->pdo->prepare("SELECT * FROM consent_purposes WHERE " . implode(' AND ', $where) . " ORDER BY id ASC");
        $stmt->execute($params);
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    public function createRich(array $data, ?int $tenantId = null)
    {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $name = trim((string)($data['purpose_name'] ?? ''));
        if ($name === '') {
            throw new \InvalidArgumentException("Purpose name is required.");
        }
        $code = trim((string)($data['purpose_code'] ?? ''));
        if ($code === '') {
            $code = strtolower(trim((string)preg_replace('/[^A-Za-z0-9_]+/', '_', $name), '_'));
        }

        $cols = [];
        $vals = [];
        if (SchemaHelper::hasColumn($this->pdo, 'consent_purposes', 'tenant_id')) {
            $cols[] = '`tenant_id`';
            $vals[] = $tid;
        }
        $cols[] = '`purpose_name`';
        $vals[] = $name;

        $optional = [
            'purpose_code' => $code,
            'description' => $data['description'] ?? null,
            'processing_description' => $data['processing_description'] ?? ($data['description'] ?? null),
            'personal_data_categories' => $data['personal_data_categories'] ?? null,
            'is_essential' => !empty($data['is_essential']) ? 1 : 0,
            'retention_days' => isset($data['retention_days']) && $data['retention_days'] !== '' ? (int)$data['retention_days'] : null,
            'lawful_basis_default' => $data['lawful_basis_default'] ?? 'Consent',
            'is_active' => array_key_exists('is_active', $data) ? (!empty($data['is_active']) ? 1 : 0) : 1,
        ];
        foreach ($optional as $col => $val) {
            if (SchemaHelper::hasColumn($this->pdo, 'consent_purposes', $col)) {
                $cols[] = "`{$col}`";
                $vals[] = $val;
            }
        }

        $ph = implode(', ', array_fill(0, count($cols), '?'));
        $stmt = $this->pdo->prepare("INSERT INTO `consent_purposes` (" . implode(', ', $cols) . ") VALUES ({$ph})");
        $stmt->execute($vals);
        return $this->pdo->lastInsertId();
    }

    public function update(int $id, array $data, ?int $tenantId = null): bool
    {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $hasTenant = SchemaHelper::hasColumn($this->pdo, 'consent_purposes', 'tenant_id');
        $sets = [];
        $params = [];
        $allowed = ['purpose_name', 'purpose_code', 'description', 'processing_description', 'personal_data_categories', 'is_essential', 'retention_days', 'lawful_basis_default', 'is_active'];
        foreach ($allowed as $col) {
            if (array_key_exists($col, $data) && SchemaHelper::hasColumn($this->pdo, 'consent_purposes', $col)) {
                $sets[] = "`{$col}` = ?";
                if (in_array($col, ['is_essential', 'is_active'], true)) {
                    $params[] = !empty($data[$col]) ? 1 : 0;
                } elseif ($col === 'retention_days') {
                    $params[] = ($data[$col] !== '' && $data[$col] !== null) ? (int)$data[$col] : null;
                } else {
                    $params[] = $data[$col];
                }
            }
        }
        if (empty($sets)) {
            return false;
        }
        $params[] = $id;
        if ($hasTenant) {
            $params[] = $tid;
        }
        $sql = "UPDATE `consent_purposes` SET " . implode(', ', $sets) . " WHERE `id` = ? AND `deleted_at` IS NULL" . ($hasTenant ? " AND `tenant_id` = ?" : "");
        return $this->pdo->prepare($sql)->execute($params);
    }

    public function softDelete(int $id, ?int $tenantId = null): bool
    {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $hasTenant = SchemaHelper::hasColumn($this->pdo, 'consent_purposes', 'tenant_id');
        $stmt = $this->pdo->prepare("UPDATE consent_purposes SET deleted_at = NOW() WHERE id = ?" . ($hasTenant ? " AND tenant_id = ?" : ""));
        return $stmt->execute($hasTenant ? [$id, $tid] : [$id]);
    }
}
