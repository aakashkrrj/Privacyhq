<?php
namespace Backend\Controllers;

use Backend\Core\BaseController;
use Backend\Core\ApiResponse;
use Backend\Models\ConsentPurpose;
use Backend\Services\ConsentNoticeService;
use Backend\Services\TranslationService;

class ConsentController extends BaseController
{
    private $consentService;

    public function __construct($consentService)
    {
        $this->consentService = $consentService;
    }

    public function create()
    {
        $this->checkPermission('manage_consents');
        try {
            $email = trim($_POST['user_identifier'] ?? '');
            $category = trim($_POST['category'] ?? '');
            $status = trim($_POST['status'] ?? 'Granted');
            $collectionMethod = trim($_POST['collection_method'] ?? 'web_portal');
            $source = trim($_POST['source'] ?? 'Manual');
            $ipAddress = $_SERVER['REMOTE_ADDR'] ?? null;
            $userAgent = isset($_SERVER['HTTP_USER_AGENT']) ? substr($_SERVER['HTTP_USER_AGENT'], 0, 255) : null;
            $expiresAt = !empty($_POST['expires_at']) ? trim($_POST['expires_at']) : null;

            $id = $this->consentService->createConsent(
                $email,
                $category,
                $status,
                $this->getUserId(),
                $collectionMethod,
                $source,
                $ipAddress,
                $userAgent,
                $expiresAt,
                $this->getTenantId()
            );
            ApiResponse::success('Consent logged successfully', ['consent_id' => $id]);
        } catch (\Exception $e) {
            ApiResponse::error($e->getMessage());
        }
    }

    public function captureGranular(\PDO $pdo)
    {
        $this->checkPermission('manage_consents');
        try {
            $raw = file_get_contents('php://input');
            $json = $raw ? json_decode($raw, true) : null;
            $payload = is_array($json) ? $json : $_POST;
            $result = $this->consentService->captureGranularConsents($payload, $this->getUserId(), $this->getTenantId());
            ApiResponse::success('Granular consent captured successfully', $result);
        } catch (\Throwable $e) {
            ApiResponse::error($e->getMessage());
        }
    }

    public function revoke()
    {
        $this->checkPermission('manage_consents');
        try {
            $id = filter_var($_POST['revoke_id'] ?? ($_GET['revoke_id'] ?? null), FILTER_VALIDATE_INT);
            if (!$id) {
                throw new \Exception("Invalid request ID");
            }
            $reason = trim((string)($_POST['reason'] ?? 'Manual Revocation'));
            $options = [
                'channel' => trim((string)($_POST['channel'] ?? 'admin_portal')),
                'lawful_basis_override' => trim((string)($_POST['lawful_basis_override'] ?? '')),
                'retention_justification' => trim((string)($_POST['retention_justification'] ?? '')),
                'statutory_retention_until' => !empty($_POST['statutory_retention_until']) ? trim((string)$_POST['statutory_retention_until']) : null,
            ];

            $this->consentService->revokeConsent($id, $this->getUserId(), $reason, $this->getTenantId(), $options);
            ApiResponse::success('Consent revoked successfully');
        } catch (\Exception $e) {
            ApiResponse::error($e->getMessage());
        }
    }

    public function withdrawOneClick()
    {
        $this->checkPermission('manage_consents');
        try {
            $raw = file_get_contents('php://input');
            $json = $raw ? json_decode($raw, true) : null;
            $payload = is_array($json) ? $json : $_POST;
            $res = $this->consentService->withdrawOneClick($payload, $this->getUserId(), $this->getTenantId());
            ApiResponse::success('Consent withdrawn successfully', $res);
        } catch (\Throwable $e) {
            ApiResponse::error($e->getMessage());
        }
    }

    public function listConsents()
    {
        $this->checkPermission('view_dashboard');
        try {
            $search = trim($_GET['search'] ?? '');
            $statusFilter = trim($_GET['status'] ?? '');
            $categoryFilter = trim($_GET['category'] ?? '');
            $dateFilter = trim($_GET['date'] ?? '');
            $page = filter_var($_GET['p'] ?? 1, FILTER_VALIDATE_INT) ?: 1;
            $pageSize = filter_var($_GET['limit'] ?? 10, FILTER_VALIDATE_INT) ?: 10;
            if ($pageSize < 1) {
                $pageSize = 10;
            }
            if ($pageSize > 100) {
                $pageSize = 100;
            }

            $data = $this->consentService->getList($search, $statusFilter, $categoryFilter, $dateFilter, $page, $pageSize, $this->getTenantId());
            ApiResponse::success('Success', $data);
        } catch (\Exception $e) {
            ApiResponse::error($e->getMessage());
        }
    }

    public function dashboard()
    {
        $this->checkPermission('view_dashboard');
        try {
            $data = $this->consentService->getDashboardMetrics($this->getTenantId());
            ApiResponse::success('Success', $data);
        } catch (\Exception $e) {
            ApiResponse::error($e->getMessage());
        }
    }

    public function history()
    {
        $this->checkPermission('view_dashboard');
        try {
            $id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
            if (!$id) {
                throw new \Exception("Valid Consent ID is required.");
            }
            $data = $this->consentService->getConsentHistory($id, $this->getTenantId());
            ApiResponse::success('Consent history fetched successfully', $data);
        } catch (\Throwable $e) {
            ApiResponse::error($e->getMessage());
        }
    }

    public function updatePreference()
    {
        $this->checkPermission('manage_consents');
        try {
            $id = filter_var($_POST['consent_id'] ?? null, FILTER_VALIDATE_INT);
            if (!$id) {
                throw new \Exception("Valid Consent ID is required.");
            }
            $status = trim($_POST['status'] ?? '');
            $reason = trim($_POST['reason'] ?? '');
            $options = [
                'channel' => trim((string)($_POST['channel'] ?? 'admin_portal')),
                'lawful_basis_override' => trim((string)($_POST['lawful_basis_override'] ?? '')),
                'retention_justification' => trim((string)($_POST['retention_justification'] ?? '')),
                'statutory_retention_until' => !empty($_POST['statutory_retention_until']) ? trim((string)$_POST['statutory_retention_until']) : null,
            ];

            $this->consentService->updatePreference($id, $status, $this->getUserId(), $reason, $this->getTenantId(), $options);
            ApiResponse::success('Consent preference updated successfully');
        } catch (\Throwable $e) {
            ApiResponse::error($e->getMessage());
        }
    }

    public function handlePurposes(\PDO $pdo)
    {
        require_once __DIR__ . '/../models/ConsentPurpose.php';
        $model = new ConsentPurpose($pdo);
        $tid = $this->getTenantId();
        $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');

        try {
            if ($method === 'GET') {
                $this->checkPermission('view_dashboard');
                $activeOnly = isset($_GET['active_only']) && $_GET['active_only'] === '1';
                ApiResponse::success('Consent purposes fetched', $model->listAll($tid, $activeOnly));
            }
            $this->checkPermission('manage_consents');
            $raw = file_get_contents('php://input');
            $payload = ($raw && ($decoded = json_decode($raw, true)) && is_array($decoded)) ? $decoded : $_POST;
            $action = trim((string)($payload['action'] ?? 'create'));

            if ($action === 'create') {
                $id = $model->createRich($payload, $tid);
                ApiResponse::success('Consent purpose created', ['id' => $id]);
            }
            if ($action === 'update') {
                $id = (int)($payload['id'] ?? 0);
                if ($id <= 0) {
                    throw new \InvalidArgumentException("Valid purpose id is required.");
                }
                $model->update($id, $payload, $tid);
                ApiResponse::success('Consent purpose updated');
            }
            if ($action === 'delete') {
                $id = (int)($payload['id'] ?? 0);
                if ($id <= 0) {
                    throw new \InvalidArgumentException("Valid purpose id is required.");
                }
                $model->softDelete($id, $tid);
                ApiResponse::success('Consent purpose deactivated');
            }
            throw new \InvalidArgumentException("Unknown purpose action.");
        } catch (\Throwable $e) {
            ApiResponse::error($e->getMessage());
        }
    }

    public function handleNotices(\PDO $pdo)
    {
        require_once __DIR__ . '/../services/ConsentNoticeService.php';
        $service = new ConsentNoticeService($pdo);
        $tid = $this->getTenantId();
        $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');

        try {
            if ($method === 'GET') {
                $this->checkPermission('view_dashboard');
                if (!empty($_GET['preview'])) {
                    $lang = trim((string)($_GET['lang'] ?? 'en'));
                    $code = !empty($_GET['notice_code']) ? trim((string)$_GET['notice_code']) : null;
                    ApiResponse::success('Localized notice preview', $service->getLocalizedPublishedNotice($code, $lang, $tid));
                }
                $status = !empty($_GET['status']) ? trim((string)$_GET['status']) : null;
                ApiResponse::success('Consent notices fetched', $service->listNotices($tid, $status));
            }
            $this->checkPermission('manage_consents');
            $raw = file_get_contents('php://input');
            $payload = ($raw && ($decoded = json_decode($raw, true)) && is_array($decoded)) ? $decoded : $_POST;
            $action = trim((string)($payload['action'] ?? 'create'));

            if ($action === 'create') {
                $id = $service->createNotice($payload, $this->getUserId(), $tid);
                ApiResponse::success('Consent notice created', ['id' => $id]);
            }
            if ($action === 'publish') {
                if (isset($payload['purpose_ids']) && is_array($payload['purpose_ids'])) {
                    $service->syncPurposes((int)($payload['id'] ?? 0), $payload['purpose_ids'], $this->getUserId(), $tid);
                }
                $service->publishNotice((int)($payload['id'] ?? 0), $this->getUserId(), $tid);
                ApiResponse::success('Consent notice published');
            }
            if ($action === 'sync_purposes') {
                $service->syncPurposes((int)($payload['id'] ?? 0), is_array($payload['purpose_ids'] ?? null) ? $payload['purpose_ids'] : [], $this->getUserId(), $tid);
                ApiResponse::success('Notice purposes updated');
            }
            if ($action === 'archive') {
                $service->archiveNotice((int)($payload['id'] ?? 0), $this->getUserId(), $tid);
                ApiResponse::success('Consent notice archived');
            }
            throw new \InvalidArgumentException("Unknown notice action.");
        } catch (\Throwable $e) {
            ApiResponse::error($e->getMessage());
        }
    }

    public function handleTranslations(\PDO $pdo)
    {
        require_once __DIR__ . '/../services/TranslationService.php';
        $service = new TranslationService($pdo);
        $tid = $this->getTenantId();
        $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');

        try {
            if ($method === 'GET') {
                $this->checkPermission('view_dashboard');
                if (isset($_GET['export']) && $_GET['export'] === 'csv') {
                    $lang = trim((string)($_GET['lang'] ?? 'hi'));
                    $csv = $service->exportPackCsv($lang, $tid);
                    header('Content-Type: text/csv; charset=utf-8');
                    header('Content-Disposition: attachment; filename="privacyhq_translations_' . preg_replace('/[^a-z]/', '', $lang) . '.csv"');
                    echo $csv;
                    exit;
                }
                ApiResponse::success('Translations fetched', [
                    'languages' => $service->getSupportedLanguages(),
                    'translations' => $service->listTranslations(
                        $tid,
                        $_GET['entity_type'] ?? null,
                        isset($_GET['entity_id']) ? (int)$_GET['entity_id'] : null,
                        $_GET['language_code'] ?? null,
                        $_GET['approval_status'] ?? null
                    ),
                ]);
            }

            $this->checkPermission('manage_consents');
            $raw = file_get_contents('php://input');
            $payload = ($raw && ($decoded = json_decode($raw, true)) && is_array($decoded)) ? $decoded : $_POST;
            $action = trim((string)($payload['action'] ?? 'upsert'));

            if ($action === 'upsert') {
                $id = $service->upsertTranslation($payload, $this->getUserId(), $tid);
                ApiResponse::success('Translation saved', ['id' => $id]);
            }
            if ($action === 'approve') {
                $ok = $service->approveTranslation((int)($payload['id'] ?? 0), $this->getUserId(), $tid);
                if (!$ok) {
                    throw new \RuntimeException("Translation record not found for tenant.");
                }
                ApiResponse::success('Translation approved');
            }
            if ($action === 'reject') {
                $ok = $service->rejectTranslation((int)($payload['id'] ?? 0), $this->getUserId(), $tid);
                if (!$ok) {
                    throw new \RuntimeException("Translation record not found for tenant.");
                }
                ApiResponse::success('Translation rejected');
            }
            if ($action === 'import_csv') {
                $csv = !empty($_FILES['csv_file']['tmp_name'])
                    ? (string)file_get_contents($_FILES['csv_file']['tmp_name'])
                    : (string)($payload['csv_content'] ?? '');
                $res = $service->importTranslationsCsv($csv, $this->getUserId(), $tid, false);
                ApiResponse::success("Imported {$res['imported']} translation(s) as pending review", $res);
            }
            if ($action === 'import_json') {
                $json = (string)($payload['json_content'] ?? '');
                $res = $service->importTranslationsJson($json, $this->getUserId(), $tid, false);
                ApiResponse::success("Imported {$res['imported']} translation(s) as pending review", $res);
            }
            throw new \InvalidArgumentException("Unknown translation action.");
        } catch (\Throwable $e) {
            ApiResponse::error($e->getMessage());
        }
    }
}
