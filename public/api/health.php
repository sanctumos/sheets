<?php
require_once __DIR__ . '/../includes/security_headers.php';
require_once __DIR__ . '/../includes/database.php';

sheetsSendSecurityHeaders(true);
header('Content-Type: application/json; charset=utf-8');

try {
    $db = sheetsGetDb();
    $db->query('SELECT 1 FROM users LIMIT 1');
    $db->query('SELECT COUNT(*) FROM sheets_fts');
    echo json_encode([
        'status' => 'ok',
        'app' => 'sanctum-sheets',
        'version' => SHEETS_APP_VERSION,
        'db_ok' => true,
        'fts5_ok' => true,
    ]);
} catch (Throwable $e) {
    http_response_code(503);
    echo json_encode([
        'status' => 'error',
        'app' => 'sanctum-sheets',
        'version' => SHEETS_APP_VERSION,
        'db_ok' => false,
        'fts5_ok' => false,
    ]);
}
