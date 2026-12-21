<?php
require_once __DIR__ . '/../includes/workbooks.php';
sheetsSendSecurityHeaders(true);

try {
    sheetsRequireMethod('POST');
    $actor = sheetsRequireApiAuth();
    $in = sheetsRequestInput();
    $tableId = sheetsApiId($in, 'table_id');
    $wbId = sheetsEntityWorkbookId('table', $tableId, true);
    sheetsRequireCanonicalWrite($actor, $wbId);
    $row = sheetsCreateRow($tableId, $in, $actor['id']);
    sheetsAuditLog($actor['id'], 'row.create', 'row', $row['id'], [
        'workbook_id' => $wbId, 'table_id' => $tableId, 'cell_count' => is_array($in['cells'] ?? null) ? count($in['cells']) : 0,
    ]);
    sheetsApiSuccess(['row' => $row], [], 201);
} catch (Throwable $e) {
    sheetsApiHandleException($e);
}
