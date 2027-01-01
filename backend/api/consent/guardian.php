<?php
require_once __DIR__ . '/../../../backend/core/ApiBootstrap.php';
require_once __DIR__ . '/../../../backend/services/ParentalConsentService.php';
require_once __DIR__ . '/../../../backend/controllers/ParentalConsentController.php';

$controller = new \Backend\Controllers\ParentalConsentController(new \Backend\Services\ParentalConsentService($pdo));
$controller->handleAdmin();
