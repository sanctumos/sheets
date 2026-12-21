<?php
require_once __DIR__ . '/../includes/workbooks.php';
sheetsSendSecurityHeaders(true);

try {
    sheetsRequireMethod('GET');
    sheetsRequireApiAuth();
    $id = sheetsApiId($_GET, 'id', 'row_id');
    sheetsEntityWorkbookId('row', $id);
    sheetsApiSuccess(['row' => sheetsRequireRow($id)]);
} catch (Throwable $e) {
    sheetsApiHandleException($e);
}
