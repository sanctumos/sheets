<?php
require_once __DIR__ . '/../includes/workbooks.php';
sheetsSendSecurityHeaders(true);

try {
    sheetsRequireMethod('POST');
    $actor = sheetsRequireApiAuth();
    $in = sheetsRequestInput();
    $wbId = sheetsApiId($in, 'workbook_id');
    sheetsRequireWorkbook($wbId, true);
    sheetsRequireCanonicalWrite($actor, $wbId);
    $out = sheetsCreateTable($wbId, $in, $actor['id']);
    sheetsAuditLog($actor['id'], 'table.create', 'table', $out['table']['id'], ['workbook_id' => $wbId, 'version' => $out['workbook']['version']]);
    sheetsApiSuccess(['table' => $out['table'], 'workbook' => $out['workbook']], [], 201);
} catch (Throwable $e) {
    sheetsApiHandleException($e);
}
