<?php
require_once __DIR__ . '/../includes/formula.php';
sheetsSendSecurityHeaders(true);

try {
    sheetsRequireMethod('POST');
    // Dry run: parses and validates only, never writes. Any authenticated reader of the table may call it.
    sheetsRequireApiAuth();
    $in = sheetsRequestInput();
    $tableId = sheetsApiId($in, 'table_id');
    sheetsEntityWorkbookId('table', $tableId);
    // {valid: true, formula (stored, id-keyed), display (by name), references} or {valid: false, error{code, message, reason}}
    sheetsApiSuccess(sheetsValidateFormula($tableId, $in));
} catch (Throwable $e) {
    sheetsApiHandleException($e);
}
