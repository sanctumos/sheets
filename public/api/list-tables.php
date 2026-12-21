<?php
require_once __DIR__ . '/../includes/workbooks.php';
sheetsSendSecurityHeaders(true);

try {
    sheetsRequireMethod('GET');
    sheetsRequireApiAuth();
    $wbId = sheetsApiId($_GET, 'workbook_id', 'id');
    sheetsRequireWorkbook($wbId);
    $tables = sheetsListTables($wbId);
    sheetsApiSuccess(['tables' => $tables], ['count' => count($tables)]);
} catch (Throwable $e) {
    sheetsApiHandleException($e);
}
