<?php

declare(strict_types=1);

use Brunoggdev\LoggingExtended\Filters\LogApiAuth;

$logViewerConfig = config('LoggingExtended');
$logViewerApi    = $logViewerConfig->apiConfig();
$lvPath          = trim($logViewerConfig->viewer['routes']['path'], '/');
$lvNamespace     = 'Brunoggdev\LoggingExtended\Controllers';

// Array filters on CI4 < 4.5 need Config\Feature::$multipleFilters = true.
$lvOptions = static function (array $filters) use ($lvNamespace): array {
    $filters = array_values($filters);

    return match (count($filters)) {
        0       => ['namespace' => $lvNamespace],
        1       => ['namespace' => $lvNamespace, 'filter' => $filters[0]],
        default => ['namespace' => $lvNamespace, 'filter' => $filters],
    };
};

// API first, so the UI's (:segment) route never captures "api".
if ($logViewerApi['enabled']) {
    $routes->group($lvPath . '/api', $lvOptions([LogApiAuth::class, ...(array) $logViewerApi['filters']]), static function ($routes) {
        $routes->get('files', 'LogApiController::files');
        $routes->get('files/(:segment)', 'LogApiController::entries/$1');
    });
}

if ($logViewerConfig->viewer['enabled']) {
    $routes->group($lvPath, $lvOptions($logViewerConfig->viewer['routes']['filters']), static function ($routes) {
        $routes->get('/', 'LogViewerController::index');
        $routes->get('login', 'LogViewerController::login');
        $routes->post('login', 'LogViewerController::login');
        $routes->get('stream', 'LogViewerController::stream');
        $routes->get('(:segment)', 'LogViewerController::show/$1');
        $routes->get('(:segment)/download', 'LogViewerController::download/$1');
        $routes->post('(:segment)/delete', 'LogViewerController::delete/$1');
        $routes->post('delete-multiple', 'LogViewerController::deleteMultiple');
    });
}
