<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === realpath(__FILE__)) {
    http_response_code(403);
    exit('Direct access forbidden.');
}

require_once dirname(__DIR__) . '/config/config.php';
require_once dirname(__DIR__) . '/config/database.php';
require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/date_filter_helpers.php';
require_once __DIR__ . '/session.php';
require_once __DIR__ . '/csrf.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/practice_helpers.php';
require_once __DIR__ . '/billing_helpers.php';
require_once __DIR__ . '/clinical_helpers.php';

if (PHP_SAPI !== 'cli') {
    set_exception_handler(static function (Throwable $e): void {
        app_log_error('UNCAUGHT_EXCEPTION', $e);
        if (!headers_sent()) {
            http_response_code(500);
            header('Content-Type: text/html; charset=utf-8');
        }
        echo '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
            . '<title>Service Error — ' . e(APP_NAME) . '</title>'
            . '<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">'
            . '</head><body class="bg-light d-flex align-items-center justify-content-center min-vh-100 p-3">'
            . '<div class="card shadow-sm border-0 p-4" style="max-width:480px;">'
            . '<h1 class="h5 fw-bold text-danger mb-2">Unexpected Application Error</h1>'
            . '<p class="text-muted small mb-3">An unexpected error occurred while processing your request. Details have been recorded securely in the server log.</p>'
            . '<a href="' . e(url('index.php')) . '" class="btn btn-primary btn-sm">Return to Home</a>'
            . '</div></body></html>';
        exit;
    });
}

init_secure_session();
