<?php
namespace Backend\Controllers;

use Backend\Core\ApiResponse;
use Backend\Core\BaseController;
use Backend\Services\ParentalConsentService;

class ParentalConsentController extends BaseController
{
    private ParentalConsentService $service;

    public function __construct(ParentalConsentService $service)
    {
        $this->service = $service;
    }

    public function handleAdmin(): void
    {
        $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
        $tid = $this->getTenantId();
        try {
            if ($method === 'GET') {
                $this->checkPermission('view_dashboard');
                if (isset($_GET['providers'])) {
                    ApiResponse::success('Age verification providers', $this->service->getProviderStatuses());
                }
                ApiResponse::success('Guardian verifications fetched', $this->service->listVerifications($tid));
            }

            $this->checkPermission('manage_consents');
            $raw = file_get_contents('php://input');
            $payload = ($raw && ($decoded = json_decode($raw, true)) && is_array($decoded)) ? $decoded : $_POST;
            $action = trim((string)($payload['action'] ?? 'verify'));

            if ($action === 'verify') {
                $res = $this->service->verifyAndRecordGuardian($payload, $this->getUserId(), $tid);
                ApiResponse::success('Parental/guardian verification processed', $res);
            }
            if ($action === 'revoke') {
                $id = (int)($payload['id'] ?? 0);
                if ($id <= 0) {
                    throw new \InvalidArgumentException("Valid verification id is required.");
                }
                $reason = trim((string)($payload['reason'] ?? 'Revoked by administrator'));
                $revokedCount = $this->service->revokeVerification($id, $this->getUserId(), $reason, $tid);
                ApiResponse::success("Guardian verification revoked ({$revokedCount} dependent consent(s) withdrawn)", ['revoked_consents' => $revokedCount]);
            }
            throw new \InvalidArgumentException("Unsupported guardian action.");
        } catch (\Throwable $e) {
            ApiResponse::error($e->getMessage());
        }
    }
}
