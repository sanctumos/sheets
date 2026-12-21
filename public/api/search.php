<?php
require_once __DIR__ . '/../includes/search.php';
sheetsSendSecurityHeaders(true);

try {
    sheetsRequireMethod('GET');
    // Read-only: humans and agents at every policy level may search.
    sheetsRequireApiAuth();
    $q = $_GET['q'] ?? '';
    $opts = array_filter(
        array_intersect_key($_GET, array_flip(['workbook_id', 'limit', 'offset'])),
        static fn($v): bool => is_string($v)
    );
    $r = sheetsSearch(is_string($q) ? $q : '', $opts);
    sheetsApiSuccess(['workbooks' => $r['workbooks'], 'rows' => $r['rows']], [
        'query' => $r['query'],
        'workbook_id' => $r['workbook_id'],
        'count' => count($r['workbooks']) + count($r['rows']),
        'total_workbooks' => $r['total_workbooks'],
        'total_rows' => $r['total_rows'],
        'limit' => $r['limit'],
        'offset' => $r['offset'],
    ]);
} catch (Throwable $e) {
    sheetsApiHandleException($e);
}
