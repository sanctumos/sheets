<?php
require_once __DIR__ . '/../includes/workbooks.php';
sheetsSendSecurityHeaders(true);

try {
    sheetsRequireMethod('POST');
    $actor = sheetsRequireApiAuth();
    $in = sheetsRequestInput();
    $id = sheetsApiId($in, 'id', 'column_id');
    $wbId = sheetsEntityWorkbookId('column', $id, true);
    sheetsRequireCanonicalWrite($actor, $wbId);
    $out = sheetsDeleteColumn($id, $in, $actor['id']);
    sheetsAuditLog($actor['id'], 'column.delete', 'column', $id, ['workbook_id' => $wbId, 'table_id' => $out['column']['table_id'], 'version' => $out['workbook']['version']]);
    sheetsApiSuccess(['deleted' => true, 'column' => $out['column'], 'workbook' => $out['workbook']]);
} catch (Throwable $e) {
    sheetsApiHandleException($e);
}
