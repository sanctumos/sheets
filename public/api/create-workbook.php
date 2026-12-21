<?php
require_once __DIR__ . '/../includes/workbooks.php';
sheetsSendSecurityHeaders(true);

try {
    sheetsRequireMethod('POST');
    $actor = sheetsRequireApiAuth();
    $in = sheetsRequestInput();
    sheetsRequireCanonicalWrite($actor, null);
    $wb = sheetsCreateWorkbook($in, $actor['id']);
    sheetsAuditLog($actor['id'], 'workbook.create', 'workbook', $wb['id'], ['slug' => $wb['slug'], 'version' => $wb['version']]);
    sheetsApiSuccess(['workbook' => $wb], [], 201);
} catch (Throwable $e) {
    sheetsApiHandleException($e);
}
