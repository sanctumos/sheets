<?php
require_once __DIR__ . '/../includes/workbooks.php';
sheetsSendSecurityHeaders(true);

try {
    sheetsRequireMethod('GET');
    sheetsRequireApiAuth();
    $tableId = sheetsApiId($_GET, 'table_id', 'id');
    sheetsEntityWorkbookId('table', $tableId);
    $rows = sheetsListRows($tableId, ['limit' => $_GET['limit'] ?? null, 'offset' => $_GET['offset'] ?? null]);
    sheetsApiSuccess(['rows' => $rows], ['count' => count($rows)]);
} catch (Throwable $e) {
    sheetsApiHandleException($e);
}
