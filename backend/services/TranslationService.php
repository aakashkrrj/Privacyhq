<?php
namespace Backend\Services;

use Backend\Core\SchemaHelper;
use Backend\Core\TenantContext;

require_once __DIR__ . '/../core/SchemaHelper.php';
require_once __DIR__ . '/../core/TenantContext.php';

/**
 * TranslationService manages Hindi, English, and all 22 Eighth Schedule languages.
 * Enforces explicit legal approval before displaying localized consent notices.
 */
class TranslationService
{
    private \PDO $pdo;
    private string $i18nDir;
    private ?array $languagesCache = null;

    public function __construct(\PDO $pdo, ?string $i18nDir = null)
    {
        $this->pdo = $pdo;
        $this->i18nDir = $i18nDir ?: (__DIR__ . '/../../assets/i18n');
    }

    public function getSupportedLanguages(): array
    {
        if ($this->languagesCache !== null) {
            return $this->languagesCache;
        }
        $file = $this->i18nDir . '/languages.json';
        if (!is_file($file)) {
            return [];
        }
        $decoded = json_decode((string)file_get_contents($file), true);
        $this->languagesCache = is_array($decoded['languages'] ?? null) ? $decoded['languages'] : [];
        return $this->languagesCache;
    }

    public function isSupportedLanguage(string $code): bool
    {
        $norm = strtolower(trim($code));
        foreach ($this->getSupportedLanguages() as $lang) {
            if (strtolower((string)$lang['code']) === $norm) {
                return true;
            }
        }
        return false;
    }

    public function getLanguageMetadata(string $code): ?array
    {
        $norm = strtolower(trim($code));
        foreach ($this->getSupportedLanguages() as $lang) {
            if (strtolower((string)$lang['code']) === $norm) {
                return $lang;
            }
        }
        return null;
    }

    public function loadUiPack(string $lang = 'en'): array
    {
        $code = $this->isSupportedLanguage($lang) ? strtolower(trim($lang)) : 'en';
        $enFile = $this->i18nDir . '/packs/en.json';
        $enPack = is_file($enFile) ? json_decode((string)file_get_contents($enFile), true) : [];
        $enKeys = is_array($enPack['keys'] ?? null) ? $enPack['keys'] : [];

        $targetFile = $this->i18nDir . '/packs/' . $code . '.json';
        $targetPack = is_file($targetFile) ? json_decode((string)file_get_contents($targetFile), true) : null;

        if (!is_array($targetPack) || empty($targetPack['approved'])) {
            return [
                'requested_language' => $code,
                'served_language' => 'en',
                'is_approved_translation' => ($code === 'en'),
                'fallback_used' => ($code !== 'en'),
                'rtl' => false,
                'status' => $targetPack['status'] ?? 'pending_official_translation',
                'keys' => $enKeys,
            ];
        }

        $meta = $this->getLanguageMetadata($code);
        return [
            'requested_language' => $code,
            'served_language' => $code,
            'is_approved_translation' => true,
            'fallback_used' => false,
            'rtl' => !empty($meta['rtl']),
            'status' => 'approved',
            'keys' => array_merge($enKeys, is_array($targetPack['keys'] ?? null) ? $targetPack['keys'] : []),
        ];
    }

    public function resolveEntityTranslation(
        string $entityType,
        int $entityId,
        string $lang,
        string $version,
        array $englishFallback,
        ?int $tenantId = null
    ): array {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $code = $this->isSupportedLanguage($lang) ? strtolower(trim($lang)) : 'en';

        if (SchemaHelper::hasTable($this->pdo, 'consent_translations')) {
            $stmt = $this->pdo->prepare("
                SELECT * FROM consent_translations
                WHERE tenant_id = ? AND entity_type = ? AND entity_id = ?
                  AND language_code = ? AND approval_status = 'approved'
                ORDER BY (version = ?) DESC, approved_at DESC, id DESC
                LIMIT 1
            ");
            $stmt->execute([$tid, $entityType, $entityId, $code, $version]);
            $row = $stmt->fetch(\PDO::FETCH_ASSOC);

            if ($row) {
                return [
                    'served_language' => $code,
                    'is_approved_translation' => true,
                    'fallback_used' => false,
                    'title' => $row['title'] ?: ($englishFallback['title'] ?? ''),
                    'summary_text' => $row['summary_text'] ?? ($englishFallback['summary_text'] ?? ''),
                    'purpose_description' => $row['purpose_description'] ?? ($englishFallback['purpose_description'] ?? ''),
                    'data_categories_text' => $row['data_categories_text'] ?? ($englishFallback['data_categories_text'] ?? ''),
                    'retention_text' => $row['retention_text'] ?? ($englishFallback['retention_text'] ?? ''),
                    'withdrawal_instructions' => $row['withdrawal_instructions'] ?? ($englishFallback['withdrawal_instructions'] ?? ''),
                ];
            }
        }

        // Fallback to approved English source; never misrepresent unapproved text as legally approved
        return [
            'served_language' => 'en',
            'is_approved_translation' => ($code === 'en'),
            'fallback_used' => ($code !== 'en'),
            'title' => (string)($englishFallback['title'] ?? ''),
            'summary_text' => (string)($englishFallback['summary_text'] ?? ''),
            'purpose_description' => (string)($englishFallback['purpose_description'] ?? ''),
            'data_categories_text' => (string)($englishFallback['data_categories_text'] ?? ''),
            'retention_text' => (string)($englishFallback['retention_text'] ?? ''),
            'withdrawal_instructions' => (string)($englishFallback['withdrawal_instructions'] ?? ''),
        ];
    }

    public function upsertTranslation(array $data, int $userId, ?int $tenantId = null): int
    {
        if (!SchemaHelper::hasTable($this->pdo, 'consent_translations')) {
            throw new \RuntimeException("consent_translations table is not available. Apply migration 023 first.");
        }
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $entityType = trim((string)($data['entity_type'] ?? ''));
        $entityId = (int)($data['entity_id'] ?? 0);
        $lang = strtolower(trim((string)($data['language_code'] ?? '')));
        $version = trim((string)($data['version'] ?? '1.0'));

        if (!in_array($entityType, ['notice', 'purpose', 'ui'], true)) {
            throw new \InvalidArgumentException("Invalid translation entity_type.");
        }
        if ($entityId <= 0) {
            throw new \InvalidArgumentException("Invalid entity_id for translation.");
        }
        if (!$this->isSupportedLanguage($lang)) {
            throw new \InvalidArgumentException("Unsupported language code: {$lang}");
        }

        $status = $data['approval_status'] ?? 'pending';
        if (!in_array($status, ['pending', 'approved', 'rejected'], true)) {
            $status = 'pending';
        }
        $approvedBy = ($status === 'approved') ? $userId : null;
        $approvedAt = ($status === 'approved') ? date('Y-m-d H:i:s') : null;

        $check = $this->pdo->prepare("
            SELECT id FROM consent_translations
            WHERE tenant_id = ? AND entity_type = ? AND entity_id = ? AND language_code = ? AND version = ?
            LIMIT 1
        ");
        $check->execute([$tid, $entityType, $entityId, $lang, $version]);
        $existingId = $check->fetchColumn();

        if ($existingId) {
            $upd = $this->pdo->prepare("
                UPDATE consent_translations
                SET title = ?, summary_text = ?, purpose_description = ?, data_categories_text = ?,
                    retention_text = ?, withdrawal_instructions = ?, approval_status = ?,
                    translated_by = ?, approved_by = ?, approved_at = ?
                WHERE id = ? AND tenant_id = ?
            ");
            $upd->execute([
                $data['title'] ?? null,
                $data['summary_text'] ?? null,
                $data['purpose_description'] ?? null,
                $data['data_categories_text'] ?? null,
                $data['retention_text'] ?? null,
                $data['withdrawal_instructions'] ?? null,
                $status,
                $userId,
                $approvedBy,
                $approvedAt,
                (int)$existingId,
                $tid,
            ]);
            return (int)$existingId;
        }

        $ins = $this->pdo->prepare("
            INSERT INTO consent_translations
            (tenant_id, entity_type, entity_id, language_code, version, title, summary_text,
             purpose_description, data_categories_text, retention_text, withdrawal_instructions,
             approval_status, translated_by, approved_by, approved_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $ins->execute([
            $tid,
            $entityType,
            $entityId,
            $lang,
            $version,
            $data['title'] ?? null,
            $data['summary_text'] ?? null,
            $data['purpose_description'] ?? null,
            $data['data_categories_text'] ?? null,
            $data['retention_text'] ?? null,
            $data['withdrawal_instructions'] ?? null,
            $status,
            $userId,
            $approvedBy,
            $approvedAt,
        ]);
        return (int)$this->pdo->lastInsertId();
    }

    public function approveTranslation(int $translationId, int $approverUserId, ?int $tenantId = null): bool
    {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $stmt = $this->pdo->prepare("
            UPDATE consent_translations
            SET approval_status = 'approved', approved_by = ?, approved_at = NOW()
            WHERE id = ? AND tenant_id = ?
        ");
        $stmt->execute([$approverUserId, $translationId, $tid]);
        $ok = $stmt->rowCount() > 0;
        if ($ok && function_exists('log_audit_event')) {
            log_audit_event($this->pdo, 'Consent Translations', 'Approve Translation', $approverUserId, $translationId, null, json_encode(['approval_status' => 'approved']));
        }
        return $ok;
    }

    public function rejectTranslation(int $translationId, int $approverUserId, ?int $tenantId = null): bool
    {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $stmt = $this->pdo->prepare("
            UPDATE consent_translations
            SET approval_status = 'rejected', approved_by = ?, approved_at = NOW()
            WHERE id = ? AND tenant_id = ?
        ");
        $stmt->execute([$approverUserId, $translationId, $tid]);
        return $stmt->rowCount() > 0;
    }

    public function listTranslations(
        ?int $tenantId = null,
        ?string $entityType = null,
        ?int $entityId = null,
        ?string $languageCode = null,
        ?string $approvalStatus = null
    ): array {
        if (!SchemaHelper::hasTable($this->pdo, 'consent_translations')) {
            return [];
        }
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $sql = "SELECT * FROM consent_translations WHERE tenant_id = ?";
        $params = [$tid];
        if ($entityType) {
            $sql .= " AND entity_type = ?";
            $params[] = $entityType;
        }
        if ($entityId !== null && $entityId > 0) {
            $sql .= " AND entity_id = ?";
            $params[] = $entityId;
        }
        if ($languageCode) {
            $sql .= " AND language_code = ?";
            $params[] = strtolower(trim($languageCode));
        }
        if ($approvalStatus) {
            $sql .= " AND approval_status = ?";
            $params[] = $approvalStatus;
        }
        $sql .= " ORDER BY updated_at DESC, id DESC";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    public function exportPackCsv(string $lang = 'hi', ?int $tenantId = null): string
    {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $rows = $this->listTranslations($tid, null, null, $lang, null);
        $fh = fopen('php://temp', 'r+');
        fputcsv($fh, ['entity_type', 'entity_id', 'language_code', 'version', 'title', 'summary_text', 'purpose_description', 'data_categories_text', 'retention_text', 'withdrawal_instructions', 'approval_status']);
        foreach ($rows as $r) {
            fputcsv($fh, [
                $r['entity_type'],
                $r['entity_id'],
                $r['language_code'],
                $r['version'],
                $r['title'],
                $r['summary_text'],
                $r['purpose_description'],
                $r['data_categories_text'],
                $r['retention_text'],
                $r['withdrawal_instructions'],
                $r['approval_status'],
            ]);
        }
        rewind($fh);
        $csv = (string)stream_get_contents($fh);
        fclose($fh);
        return $csv;
    }

    public function importTranslationsCsv(string $csvContent, int $userId, ?int $tenantId = null, bool $allowDirectApproval = false): array
    {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $fh = fopen('php://temp', 'r+');
        fwrite($fh, $csvContent);
        rewind($fh);
        $header = fgetcsv($fh);
        if (!$header || count($header) < 5) {
            fclose($fh);
            throw new \InvalidArgumentException("Invalid CSV header for translation import.");
        }
        $imported = 0;
        $errors = [];
        $lineNo = 1;
        while (($row = fgetcsv($fh)) !== false) {
            $lineNo++;
            if (count($row) < count($header)) {
                $row = array_pad($row, count($header), '');
            }
            $assoc = array_combine($header, array_slice($row, 0, count($header)));
            if (!$assoc) {
                continue;
            }
            if (!$allowDirectApproval) {
                $assoc['approval_status'] = 'pending';
            }
            try {
                $this->upsertTranslation($assoc, $userId, $tid);
                $imported++;
            } catch (\Throwable $e) {
                $errors[] = "Line {$lineNo}: " . $e->getMessage();
            }
        }
        fclose($fh);
        return ['imported' => $imported, 'errors' => $errors];
    }

    public function importTranslationsJson(string $jsonContent, int $userId, ?int $tenantId = null, bool $allowDirectApproval = false): array
    {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $items = json_decode($jsonContent, true);
        if (!is_array($items)) {
            throw new \InvalidArgumentException("Invalid JSON array for translation import.");
        }
        if (isset($items['translations']) && is_array($items['translations'])) {
            $items = $items['translations'];
        }
        $imported = 0;
        $errors = [];
        foreach ($items as $idx => $item) {
            if (!is_array($item)) {
                continue;
            }
            if (!$allowDirectApproval) {
                $item['approval_status'] = 'pending';
            }
            try {
                $this->upsertTranslation($item, $userId, $tid);
                $imported++;
            } catch (\Throwable $e) {
                $errors[] = "Item {$idx}: " . $e->getMessage();
            }
        }
        return ['imported' => $imported, 'errors' => $errors];
    }
}
