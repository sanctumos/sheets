<?php
require_once __DIR__ . '/../includes/workbooks.php';
sheetsSendSecurityHeaders(true);

try {
    sheetsRequireMethod('POST');
    $actor = sheetsRequireApiAuth();
    $in = sheetsRequestInput();
    $id = sheetsApiId($in, 'id', 'workbook_id');
    sheetsRequireWorkbook($id, true);
    sheetsRequireCanonicalWrite($actor, $id);
    $wb = sheetsUpdateWorkbook($id, $in, $actor['id']);
    sheetsAuditLog($actor['id'], 'workbook.update', 'workbook', $id, [
        'fields' => array_values(array_intersect(['title', 'slug'], array_keys($in))), 'version' => $wb['version'],
    ]);
    sheetsApiSuccess(['workbook' => $wb]);
} catch (Throwable $e) {
    sheetsApiHandleException($e);
}
