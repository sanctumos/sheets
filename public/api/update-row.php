<?php
require_once __DIR__ . '/../includes/workbooks.php';
sheetsSendSecurityHeaders(true);

try {
    sheetsRequireMethod('POST');
    $actor = sheetsRequireApiAuth();
    $in = sheetsRequestInput();
    $id = sheetsApiId($in, 'id', 'row_id');
    $wbId = sheetsEntityWorkbookId('row', $id, true);
    sheetsRequireCanonicalWrite($actor, $wbId);
    $row = sheetsUpdateRow($id, $in, $actor['id']);
    sheetsAuditLog($actor['id'], 'row.update', 'row', $id, [
        'workbook_id' => $wbId, 'table_id' => $row['table_id'], 'version' => $row['version'], 'cell_count' => count($in['cells']),
    ]);
    sheetsApiSuccess(['row' => $row]);
} catch (Throwable $e) {
    sheetsApiHandleException($e);
}
