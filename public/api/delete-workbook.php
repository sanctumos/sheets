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
    $expected = isset($in['expected_version']) && $in['expected_version'] !== '' ? sheetsExpectedVersion($in) : null;
    $wb = sheetsTrashWorkbook($id, $actor['id'], $expected);
    sheetsAuditLog($actor['id'], 'workbook.trash', 'workbook', $id, ['version' => $wb['version']]);
    sheetsApiSuccess(['workbook' => $wb]);
} catch (Throwable $e) {
    sheetsApiHandleException($e);
}
