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
    $wb = sheetsRestoreWorkbook($id, $actor['id']);
    sheetsAuditLog($actor['id'], 'workbook.restore', 'workbook', $id, ['version' => $wb['version']]);
    sheetsApiSuccess(['workbook' => $wb]);
} catch (Throwable $e) {
    sheetsApiHandleException($e);
}
