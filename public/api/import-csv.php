<?php
require_once __DIR__ . '/../includes/csv.php';
require_once __DIR__ . '/../includes/rate_limit.php';
sheetsSendSecurityHeaders(true);

try {
    sheetsRequireMethod('POST');
    $actor = sheetsRequireApiAuth();
    $in = sheetsCsvRequestInput();
    sheetsRequireUserHourlyLimit(sheetsGetDb(), 'import', (int)$actor['id']);
    $out = sheetsImportCsv($in, $actor);
    sheetsAuditLog($actor['id'], 'workbook.import_csv', 'workbook', $out['workbook']['id'], [
        'mode' => $out['mode'], 'filename' => $out['filename'], 'table_id' => $out['table']['id'],
        'imported_rows' => $out['imported_rows'], 'blank_values' => $out['blank_values'], 'version' => $out['workbook']['version'],
    ]);
    sheetsApiSuccess($out, [], $out['mode'] === 'append' ? 200 : 201);
} catch (Throwable $e) {
    sheetsApiHandleExceptionRl($e);
}
