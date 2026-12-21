<?php
require_once __DIR__ . '/../includes/workbooks.php';
sheetsSendSecurityHeaders(true);

try {
    sheetsRequireMethod('GET');
    sheetsRequireApiAuth();
    $tableId = sheetsApiId($_GET, 'table_id', 'id');
    sheetsEntityWorkbookId('table', $tableId);
    $cols = sheetsListColumns($tableId);
    sheetsApiSuccess(['columns' => $cols], ['count' => count($cols)]);
} catch (Throwable $e) {
    sheetsApiHandleException($e);
}
