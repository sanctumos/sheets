<?php
require_once __DIR__ . '/../includes/workbooks.php';
sheetsSendSecurityHeaders(true);

try {
    sheetsRequireMethod('GET');
    sheetsRequireApiAuth();
    $id = sheetsApiId($_GET, 'workbook_id', 'id');
    sheetsRequireWorkbook($id, true);
    $revs = sheetsListRevisions($id, (int)($_GET['limit'] ?? 50), (int)($_GET['offset'] ?? 0));
    sheetsApiSuccess(['revisions' => $revs], ['count' => count($revs)]);
} catch (Throwable $e) {
    sheetsApiHandleException($e);
}
