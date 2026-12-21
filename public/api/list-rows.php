<?php
require_once __DIR__ . '/../includes/query.php';
sheetsSendSecurityHeaders(true);

try {
    sheetsRequireMethod('GET');
    sheetsRequireApiAuth();
    $tableId = sheetsApiId($_GET, 'table_id', 'id');
    sheetsEntityWorkbookId('table', $tableId);
    // Personal view (query.php): sort=[-]slug, repeated f=slug:op:value. Never persisted.
    $result = sheetsQueryRows($tableId, [
        'limit' => $_GET['limit'] ?? null,
        'offset' => $_GET['offset'] ?? null,
        'sort' => $_GET['sort'] ?? null,
        'f' => sheetsQueryStringList((string)($_SERVER['QUERY_STRING'] ?? ''), 'f'),
    ]);
    sheetsApiSuccess(['rows' => $result['rows']], [
        'count' => count($result['rows']),
        'total' => $result['total'],
        'matched' => $result['matched'],
        'limit' => $result['limit'],
        'offset' => $result['offset'],
        'sort' => $result['sort'],
        'filters' => $result['filters'],
    ]);
} catch (Throwable $e) {
    sheetsApiHandleException($e);
}
