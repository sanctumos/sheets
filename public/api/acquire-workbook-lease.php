<?php
require_once __DIR__ . '/../includes/workbooks.php';
sheetsSendSecurityHeaders(true);

try {
    sheetsRequireMethod('POST');
    $actor = sheetsRequireApiAuth();
    $in = sheetsRequestInput();
    $id = sheetsApiId($in, 'id', 'workbook_id');
    sheetsRequireWorkbook($id);
    sheetsRequireCanonicalWrite($actor, $id);
    $wb = sheetsAcquireLease($id, $actor['id'], sheetsInputBool($in['force'] ?? false));
    sheetsAuditLog($actor['id'], 'workbook.lease_acquire', 'workbook', $id, ['lock_expires_at' => $wb['lease']['lock_expires_at']]);
    sheetsApiSuccess(['workbook' => $wb, 'lease' => $wb['lease']]);
} catch (Throwable $e) {
    sheetsApiHandleException($e);
}
