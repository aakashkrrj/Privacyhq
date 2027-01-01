<?php
namespace Backend\Core;

/**
 * Resolves and enforces tenant isolation across shared-database SaaS
 * and single-tenant on-premise deployments.
 * Supports both PRIVACYHQ_* (documented in .env.example) and APP_* environment variables.
 */
class TenantContext
{
    public const DEFAULT_TENANT_ID = 1;

    private static function readEnv(string ...$keys): ?string
    {
        foreach ($keys as $k) {
            $val = getenv($k);
            if ($val !== false && trim((string)$val) !== '') {
                return trim((string)$val);
            }
            if (!empty($_ENV[$k])) {
                return trim((string)$_ENV[$k]);
            }
            if (!empty($_SERVER[$k])) {
                return trim((string)$_SERVER[$k]);
            }
        }
        return null;
    }

    public static function isSingleTenantMode(): bool
    {
        $mode = strtolower((string)(self::readEnv('PRIVACYHQ_DEPLOYMENT_MODE', 'APP_DEPLOYMENT_MODE') ?: 'shared_saas'));
        return in_array($mode, ['single_tenant', 'on_premise', 'on_prem'], true);
    }

    public static function getCurrentTenantId(?int $overrideTenantId = null): int
    {
        if ($overrideTenantId !== null && $overrideTenantId > 0) {
            return $overrideTenantId;
        }

        if (self::isSingleTenantMode()) {
            $configured = (int)(self::readEnv('PRIVACYHQ_DEFAULT_TENANT_ID', 'APP_SINGLE_TENANT_ID') ?: self::DEFAULT_TENANT_ID);
            return $configured > 0 ? $configured : self::DEFAULT_TENANT_ID;
        }

        if (session_status() === PHP_SESSION_ACTIVE && !empty($_SESSION['tenant_id'])) {
            $sessionTenantId = (int)$_SESSION['tenant_id'];
            if ($sessionTenantId > 0) {
                return $sessionTenantId;
            }
        }

        return self::DEFAULT_TENANT_ID;
    }

    public static function setSessionTenantId(int $tenantId): void
    {
        if ($tenantId <= 0) {
            throw new \InvalidArgumentException('Tenant ID must be a positive integer.');
        }
        if (session_status() === PHP_SESSION_ACTIVE) {
            $_SESSION['tenant_id'] = $tenantId;
        }
    }

    public static function assertRecordBelongsToTenant(?array $record, int $tenantId, string $entityLabel = 'Record'): void
    {
        if (!$record) {
            return;
        }
        if (array_key_exists('tenant_id', $record) && $record['tenant_id'] !== null) {
            if ((int)$record['tenant_id'] !== $tenantId) {
                throw new \RuntimeException("{$entityLabel} access denied for current tenant.");
            }
        }
    }
}
