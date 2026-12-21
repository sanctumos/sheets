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
    $version = sheetsApiId($in, 'version');
    $out = sheetsRestoreRevision($id, $version, $in, $actor['id']);
    sheetsAuditLog($actor['id'], 'workbook.revision_restore', 'workbook', $id, [
        'restored_version' => $version, 'version' => $out['workbook']['version'], 'snapshot_bytes' => $out['revision']['snapshot_bytes'],
    ]);
    sheetsApiSuccess(['workbook' => $out['workbook'], 'revision' => $out['revision']]);
} catch (Throwable $e) {
    sheetsApiHandleException($e);
}
