<?php
require_once __DIR__ . '/../includes/workbooks.php';
sheetsSendSecurityHeaders(true);

try {
    sheetsRequireMethod('POST');
    $actor = sheetsRequireApiAuth();
    $in = sheetsRequestInput();
    $tableId = sheetsApiId($in, 'table_id');
    $wbId = sheetsEntityWorkbookId('table', $tableId, true);
    sheetsRequireCanonicalWrite($actor, $wbId);
    $out = sheetsCreateColumn($tableId, $in, $actor['id']);
    sheetsAuditLog($actor['id'], 'column.create', 'column', $out['column']['id'], [
        'workbook_id' => $wbId, 'table_id' => $tableId, 'col_type' => $out['column']['col_type'],
        'backfilled_rows' => $out['backfilled_rows'], 'version' => $out['workbook']['version'],
    ]);
    sheetsApiSuccess(['column' => $out['column'], 'workbook' => $out['workbook']], [], 201);
} catch (Throwable $e) {
    sheetsApiHandleException($e);
}
