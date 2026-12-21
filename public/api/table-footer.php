<?php
require_once __DIR__ . '/../includes/formula.php';
sheetsSendSecurityHeaders(true);

try {
    sheetsRequireMethod('GET');
    sheetsRequireApiAuth();
    $tableId = sheetsApiId($_GET, 'table_id', 'id');
    sheetsEntityWorkbookId('table', $tableId);
    // Same personal filter as list-rows.php (repeated f=slug:op:value); aggregates cover every matched row.
    $r = sheetsTableFooter($tableId, ['f' => sheetsQueryStringList((string)($_SERVER['QUERY_STRING'] ?? ''), 'f')]);
    sheetsApiSuccess(['footers' => $r['footers']], ['matched' => $r['matched'], 'total' => $r['total'], 'filters' => $r['filters']]);
} catch (Throwable $e) {
    sheetsApiHandleException($e);
}
