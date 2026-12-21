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
    $row = sheetsDeleteRow($id, $in, $actor['id']);
    sheetsAuditLog($actor['id'], 'row.delete', 'row', $id, ['workbook_id' => $wbId, 'table_id' => $row['table_id'], 'version' => $row['version']]);
    sheetsApiSuccess(['deleted' => true, 'row' => ['id' => $row['id'], 'table_id' => $row['table_id'], 'version' => $row['version']]]);
} catch (Throwable $e) {
    sheetsApiHandleException($e);
}
