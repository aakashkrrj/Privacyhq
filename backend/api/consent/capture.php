<?php
use Backend\Core\ApiBootstrap;

require_once __DIR__ . '/../../../backend/core/ApiBootstrap.php';
require_once __DIR__ . '/../../../backend/models/Consent.php';
require_once __DIR__ . '/../../../backend/models/DataSubject.php';
require_once __DIR__ . '/../../../backend/models/ConsentPurpose.php';
require_once __DIR__ . '/../../../backend/models/ConsentHistory.php';
require_once __DIR__ . '/../../../backend/services/ConsentService.php';
require_once __DIR__ . '/../../../backend/controllers/ConsentController.php';

ApiBootstrap::requireMethod('POST');
ApiBootstrap::requireCsrf();

$consentService = new \Backend\Services\ConsentService(
    $pdo,
    new \Backend\Models\Consent($pdo),
    new \Backend\Models\DataSubject($pdo),
    new \Backend\Models\ConsentPurpose($pdo),
    new \Backend\Models\ConsentHistory($pdo)
);
$controller = new \Backend\Controllers\ConsentController($consentService);
$controller->captureGranular($pdo);
