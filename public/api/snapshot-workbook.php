<?php
require_once __DIR__ . '/../includes/workbooks.php';
sheetsSendSecurityHeaders(true);

try {
    sheetsRequireMethod('POST');
    $actor = sheetsRequireApiAuth();
    $in = sheetsRequestInput();
    $id = sheetsApiId($in, 'workbook_id', 'id');
    sheetsRequireWorkbook($id, true);
    sheetsRequireCanonicalWrite($actor, $id);
    $out = sheetsSnapshotWorkbook($id, $in, $actor['id']);
    sheetsAuditLog($actor['id'], 'workbook.snapshot', 'workbook', $id, [
        'version' => $out['workbook']['version'], 'snapshot_bytes' => $out['revision']['snapshot_bytes'],
    ]);
    sheetsApiSuccess(['workbook' => $out['workbook'], 'revision' => $out['revision']], [], 201);
} catch (Throwable $e) {
    sheetsApiHandleException($e);
}
