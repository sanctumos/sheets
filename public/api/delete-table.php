<?php
require_once __DIR__ . '/../includes/workbooks.php';
sheetsSendSecurityHeaders(true);

try {
    sheetsRequireMethod('POST');
    $actor = sheetsRequireApiAuth();
    $in = sheetsRequestInput();
    $id = sheetsApiId($in, 'id', 'table_id');
    $wbId = sheetsEntityWorkbookId('table', $id, true);
    sheetsRequireCanonicalWrite($actor, $wbId);
    $out = sheetsDeleteTable($id, $in, $actor['id']);
    sheetsAuditLog($actor['id'], 'table.delete', 'table', $id, [
        'workbook_id' => $wbId, 'deleted_rows' => $out['deleted_rows'], 'version' => $out['workbook']['version'],
    ]);
    sheetsApiSuccess(['deleted' => true, 'table' => $out['table'], 'workbook' => $out['workbook']]);
} catch (Throwable $e) {
    sheetsApiHandleException($e);
}
