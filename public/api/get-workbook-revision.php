<?php
require_once __DIR__ . '/../includes/workbooks.php';
sheetsSendSecurityHeaders(true);

try {
    sheetsRequireMethod('GET');
    sheetsRequireApiAuth();
    $id = sheetsApiId($_GET, 'workbook_id', 'id');
    sheetsRequireWorkbook($id, true);
    $rev = sheetsRequireRevision($id, sheetsApiId($_GET, 'version'));
    sheetsApiSuccess(['revision' => $rev]);
} catch (Throwable $e) {
    sheetsApiHandleException($e);
}
