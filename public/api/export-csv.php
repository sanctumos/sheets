<?php
require_once __DIR__ . '/../includes/csv.php';
require_once __DIR__ . '/../includes/rate_limit.php';
sheetsSendSecurityHeaders(true);

try {
    sheetsRequireMethod('GET');
    $actor = sheetsRequireApiAuth();
    $tableId = sheetsApiId($_GET, 'table_id');
    // Any authenticated actor that can read the workbook may export (read_only agents included).
    sheetsRequireUserHourlyLimit(sheetsGetDb(), 'export', (int)$actor['id']);
    $out = sheetsExportCsv($tableId, [
        'view' => $_GET['view'] ?? null,
        'sort' => $_GET['sort'] ?? null,
        'f' => sheetsQueryStringList((string)($_SERVER['QUERY_STRING'] ?? ''), 'f'),
        'hide' => $_GET['hide'] ?? null,
    ]);
    sheetsAuditLog($actor['id'], 'table.export_csv', 'table', $tableId, ['view' => $out['view'], 'rows' => $out['row_count'], 'bytes' => strlen($out['body'])]);
    sheetsRawResponse($out['body'], [
        'Content-Type' => 'text/csv; charset=utf-8',
        'Content-Disposition' => 'attachment; filename="' . $out['filename'] . '"',
    ]);
} catch (Throwable $e) {
    sheetsApiHandleExceptionRl($e);
}
