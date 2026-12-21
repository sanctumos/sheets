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
    $out = sheetsUpdateTable($id, $in, $actor['id']);
    sheetsAuditLog($actor['id'], 'table.update', 'table', $id, [
        'workbook_id' => $wbId, 'fields' => array_values(array_intersect(['name', 'slug', 'sort_order'], array_keys($in))),
        'version' => $out['workbook']['version'],
    ]);
    sheetsApiSuccess(['table' => $out['table'], 'workbook' => $out['workbook']]);
} catch (Throwable $e) {
    sheetsApiHandleException($e);
}
