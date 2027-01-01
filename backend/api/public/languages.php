<?php
use Backend\Core\PublicBootstrap;
use Backend\Core\ApiResponse;
use Backend\Services\TranslationService;

require_once __DIR__ . '/../../../backend/core/PublicBootstrap.php';
require_once __DIR__ . '/../../../backend/services/TranslationService.php';

PublicBootstrap::requireMethod('GET');
PublicBootstrap::enforceRateLimit('public_languages', 120, 60);

try {
    $svc = new TranslationService($pdo);
    $lang = trim((string)($_GET['lang'] ?? 'en'));
    $pack = $svc->loadUiPack($lang);
    ApiResponse::success('Languages & localization pack loaded', [
        'languages' => $svc->getSupportedLanguages(),
        'ui_pack' => $pack,
    ]);
} catch (\Throwable $e) {
    ApiResponse::error($e->getMessage(), [], 500);
}
