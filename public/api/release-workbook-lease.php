<?php
require_once __DIR__ . '/../includes/workbooks.php';
sheetsSendSecurityHeaders(true);

try {
    sheetsRequireMethod('POST');
    $actor = sheetsRequireApiAuth();
    $in = sheetsRequestInput();
    $id = sheetsApiId($in, 'id', 'workbook_id');
    $isAdmin = $actor['role'] === 'admin' && $actor['account_type'] === 'human';
    $wb = sheetsReleaseLease($id, $actor['id'], $isAdmin);
    sheetsAuditLog($actor['id'], 'workbook.lease_release', 'workbook', $id);
    sheetsApiSuccess(['workbook' => $wb, 'lease' => $wb['lease']]);
} catch (Throwable $e) {
    sheetsApiHandleException($e);
}
