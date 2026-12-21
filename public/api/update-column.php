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
    $out = sheetsUpdateColumn($id, $in, $actor['id']);
    sheetsAuditLog($actor['id'], 'column.update', 'column', $id, [
        'workbook_id' => $wbId, 'fields' => $out['changed'], 'cleared_cells' => $out['cleared_cells'],
        'version' => $out['workbook']['version'],
    ]);
    sheetsApiSuccess(['column' => $out['column'], 'workbook' => $out['workbook'], 'cleared_cells' => $out['cleared_cells']]);
} catch (Throwable $e) {
    sheetsApiHandleException($e);
}
