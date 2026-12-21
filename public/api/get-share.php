<?php
require_once __DIR__ . '/../includes/sharing.php';
sheetsSendSecurityHeaders(true);

try {
    sheetsRequireMethod('GET');
    sheetsRequireApiAuth();
    sheetsApiSuccess(['share' => sheetsGetShare(sheetsGetDb(), sheetsApiId($_GET, 'workbook_id', 'id'))]);
} catch (Throwable $e) {
    sheetsApiHandleException($e);
}
