<?php
declare(strict_types=1);

// Sanctum Sheets - /admin/export.php: the browser download behind tab ▾ → Export CSV / Export {n} shown rows
// (VISUAL-SPEC §7.2). A thin session-authenticated wrapper over the shipped sheetsExportCsv (the CSV engine is not
// changed): GET wb (workbook id), t (table slug; default the first table), shown=1 for the personal view (sort, f,
// hide in the list-rows wire format). Same hourly `export` rate limit and audit entry as /api/export-csv.php.
// Errors go back to the workbook page as a flash.
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/csv.php';
require_once __DIR__ . '/../includes/rate_limit.php';

$user = sheetsRequirePage();
$db = sheetsGetDb();
$wbId = isset($_GET['wb']) && ctype_digit((string)$_GET['wb']) ? (int)$_GET['wb'] : 0;
$back = $wbId > 0 ? '/admin/workbook.php?id=' . $wbId : '/admin/index.php';

try {
    $wb = $wbId > 0 ? sheetsGetWorkbook($wbId, true, $db) : null;
    if ($wb === null) {
        throw new SheetsNotFoundException('That workbook does not exist.', 'workbook.not_found');
    }
    $tables = sheetsListTables($wbId, $db);
    $slug = is_string($_GET['t'] ?? null) ? $_GET['t'] : '';
    $table = null;
    foreach ($tables as $t) {
        if ($slug === '' ? $table === null : $t['slug'] === $slug) {
            $table = $t;
        }
    }
    if ($table === null) {
        throw new SheetsNotFoundException('That table does not exist.', 'table.not_found');
    }
    $back .= '&t=' . rawurlencode($table['slug']);
    sheetsRequireUserHourlyLimit($db, 'export', (int)$user['id']);
    $shown = ($_GET['shown'] ?? '') === '1';
    $out = sheetsExportCsv($table['id'], $shown ? [
        'view' => 'shown',
        'sort' => $_GET['sort'] ?? null,
        'f' => sheetsQueryStringList((string)($_SERVER['QUERY_STRING'] ?? ''), 'f'),
        'hide' => $_GET['hide'] ?? null,
    ] : ['view' => 'all'], $db);
    sheetsAuditLog($user['id'], 'table.export_csv', 'table', $table['id'], ['view' => $out['view'], 'rows' => $out['row_count'], 'bytes' => strlen($out['body']), 'via' => 'admin'], null, $db);
} catch (SheetsDomainException $e) {
    sheetsFlash('danger', $e->getMessage());
    sheetsRedirect($back, 303);
    return; // @codeCoverageIgnore
}
sheetsSendSecurityHeaders(false);
sheetsRawResponse($out['body'], [
    'Content-Type' => 'text/csv; charset=utf-8',
    'Content-Disposition' => 'attachment; filename="' . $out['filename'] . '"',
    'Cache-Control' => 'no-store',
]);
