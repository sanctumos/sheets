<?php
require_once __DIR__ . '/../includes/grid.php';
sheetsSendSecurityHeaders(true);

try {
    sheetsRequireMethod('GET');
    sheetsRequireApiAuth();
    $tableId = sheetsApiId($_GET, 'table_id', 'id');
    sheetsEntityWorkbookId('table', $tableId, true);
    // The grid's window (VISUAL-SPEC §5.15): list-rows semantics (limit/offset/sort/repeated f=) or explicit row_id=
    // values, plus read-time formula error messages (errors are never stored, §6.4). Personal view, never persisted.
    $qs = (string)($_SERVER['QUERY_STRING'] ?? '');
    $ids = sheetsQueryStringList($qs, 'row_id');
    $params = $ids !== []
        ? ['row_ids' => array_map('intval', explode(',', implode(',', $ids)))]
        : ['limit' => $_GET['limit'] ?? null, 'offset' => $_GET['offset'] ?? null, 'sort' => $_GET['sort'] ?? null, 'f' => sheetsQueryStringList($qs, 'f')];
    $meta = [];
    if (isset($_GET['locate']) && $_GET['locate'] !== '') {
        // Where a row sits in this view (null = the filter hides it); used by search hits (§15).
        $meta['position'] = sheetsGridLocateRow($tableId, sheetsApiId($_GET, 'locate'), ['sort' => $params['sort'] ?? null, 'f' => $params['f'] ?? []]);
    }
    if (isset($_GET['count_column']) && $_GET['count_column'] !== '') {
        $colId = sheetsApiId($_GET, 'count_column');
        if (sheetsRequireColumn($colId)['table_id'] !== $tableId) {
            throw new SheetsNotFoundException('Column not found.', 'column.not_found');
        }
        $meta['column_values'] = sheetsColumnValueCount($colId, sheetsGetDb());
    }
    $w = sheetsGridWindow($tableId, $params);
    sheetsApiSuccess(['rows' => $w['rows'], 'errors' => (object)$w['errors']], $meta + [
        'count' => count($w['rows']), 'total' => $w['total'], 'matched' => $w['matched'], 'offset' => $w['offset'], 'limit' => $w['limit'],
    ]);
} catch (Throwable $e) {
    sheetsApiHandleException($e);
}
