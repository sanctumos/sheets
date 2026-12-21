<?php
require_once __DIR__ . '/../includes/csv.php';
require_once __DIR__ . '/../includes/rate_limit.php';
sheetsSendSecurityHeaders(true);

try {
    sheetsRequireMethod('POST');
    $actor = sheetsRequireApiAuth();
    $in = sheetsCsvRequestInput();
    sheetsRequireUserHourlyLimit(sheetsGetDb(), 'preview', (int)$actor['id']);
    // Read-only: detection, mapping, first 20 rows and issue counts. Never writes.
    sheetsApiSuccess(['preview' => sheetsCsvPreview($in)]);
} catch (Throwable $e) {
    sheetsApiHandleExceptionRl($e);
}
