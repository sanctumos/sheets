<?php
require_once __DIR__ . '/../includes/sharing.php';
sheetsSendSecurityHeaders(true);

try {
    sheetsRequireMethod('POST');
    $actor = sheetsRequireApiAuth();
    $in = sheetsRequestInput();
    sheetsApiSuccess(sheetsRevokeShare(sheetsGetDb(), $actor, sheetsApiId($in, 'workbook_id')));
} catch (Throwable $e) {
    sheetsApiHandleException($e);
}
