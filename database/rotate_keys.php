<?php
// database/rotate_keys.php
// Offline-safe batch AES-256-GCM key rotation utility.
// Re-encrypts sensitive columns across active key versions using CryptoService.
// Usage: php database/rotate_keys.php [--dry-run] [--tenant=1]

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "This utility must be run via CLI only.\n");
    exit(1);
}

require_once __DIR__ . '/../backend/config/db.php';
require_once __DIR__ . '/../backend/core/CryptoService.php';
require_once __DIR__ . '/../backend/core/SchemaHelper.php';

use Backend\Core\CryptoService;
use Backend\Core\SchemaHelper;

if (!CryptoService::isConfigured()) {
    fwrite(STDERR, "CryptoService is not configured. Set PRIVACYHQ_KEY_FILE or PRIVACYHQ_ENC_KEY / PRIVACYHQ_HMAC_KEY first.\n");
    exit(1);
}

$dryRun = in_array('--dry-run', $argv, true);
$activeVer = CryptoService::getActiveKeyVersion();
echo "Key Rotation Utility -> Target Key Version: v{$activeVer}" . ($dryRun ? " [DRY RUN]\n" : "\n");

$reencryptVal = function (?string $val, string $aad) use ($activeVer): ?string {
    if ($val === null || $val === '') {
        return null;
    }
    if (preg_match('/^v(\d+):/', $val, $m) && (int)$m[1] === $activeVer) {
        return null; // already on active version
    }
    $plain = preg_match('/^v\d+:/', $val) ? CryptoService::decrypt($val, $aad) : $val;
    return CryptoService::encrypt($plain, $aad);
};

$rotatedCount = 0;

// 1. data_subjects
if (SchemaHelper::hasColumn($pdo, 'data_subjects', 'email_encrypted')) {
    $rows = $pdo->query("SELECT id, tenant_id, name_encrypted, email_encrypted, phone_encrypted, encryption_key_version FROM data_subjects")->fetchAll(PDO::FETCH_ASSOC);
    $upd = $pdo->prepare("UPDATE data_subjects SET name_encrypted = ?, email_encrypted = ?, phone_encrypted = ?, encryption_key_version = ? WHERE id = ?");
    foreach ($rows as $r) {
        $aad = 'tenant:' . (int)($r['tenant_id'] ?? 1);
        $newEmail = $reencryptVal($r['email_encrypted'], $aad);
        $newName = $reencryptVal($r['name_encrypted'], $aad);
        $newPhone = $reencryptVal($r['phone_encrypted'], $aad);
        if ($newEmail !== null || $newName !== null || $newPhone !== null) {
            if (!$dryRun) {
                $upd->execute([
                    $newName ?? $r['name_encrypted'],
                    $newEmail ?? $r['email_encrypted'],
                    $newPhone ?? $r['phone_encrypted'],
                    $activeVer,
                    (int)$r['id'],
                ]);
            }
            $rotatedCount++;
        }
    }
}

// 2. dsr_nominations, parental_consent_verifications, webhook_subscriptions, sso_providers
$tableColumns = [
    'dsr_nominations' => ['nominee_name_encrypted', 'nominee_email_encrypted', 'nominee_phone_encrypted'],
    'parental_consent_verifications' => ['guardian_name_encrypted', 'guardian_email_encrypted'],
    'webhook_subscriptions' => ['secret_encrypted'],
    'sso_providers' => ['client_secret_encrypted'],
];

foreach ($tableColumns as $table => $cols) {
    if (!SchemaHelper::hasTable($pdo, $table)) {
        continue;
    }
    $selCols = implode(', ', $cols);
    $rows = $pdo->query("SELECT id, tenant_id, {$selCols} FROM `{$table}`")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as $r) {
        $aad = 'tenant:' . (int)($r['tenant_id'] ?? 1);
        $sets = [];
        $params = [];
        foreach ($cols as $col) {
            $newCipher = $reencryptVal($r[$col] ?? null, $aad);
            if ($newCipher !== null) {
                $sets[] = "`{$col}` = ?";
                $params[] = $newCipher;
            }
        }
        if (!empty($sets)) {
            if (!$dryRun) {
                $params[] = (int)$r['id'];
                $pdo->prepare("UPDATE `{$table}` SET " . implode(', ', $sets) . " WHERE id = ?")->execute($params);
            }
            $rotatedCount++;
        }
    }
}

echo ($dryRun ? "[DRY RUN] Would rotate " : "Rotated ") . "{$rotatedCount} record(s) to key version v{$activeVer}.\n";
