<?php
require_once __DIR__ . '/../includes/grid.php';
sheetsSendSecurityHeaders(true);

try {
    sheetsRequireMethod('POST');
    $actor = sheetsRequireApiAuth();
    $in = sheetsRequestInput();
    $tableId = sheetsApiId($in, 'table_id');
    $wbId = sheetsEntityWorkbookId('table', $tableId, true);
    sheetsRequireCanonicalWrite($actor, $wbId);
    // Paste / cut / clear / multi-cell undo as ONE request (VISUAL-SPEC §5.5); see sheetsBatchWriteRows.
    $out = sheetsBatchWriteRows($tableId, $in, $actor['id']);
    sheetsAuditLog($actor['id'], 'rows.batch_update', 'table', $tableId, [
        'workbook_id' => $wbId, 'operation' => $in['operation'] ?? 'edit', 'rows' => count($out['rows']), 'created' => count($out['created']),
        'conflicts' => count($out['conflicts']), 'changed_cells' => $out['changed_cells'], 'revision_before' => $out['revision_before']['version'] ?? null,
    ]);
    sheetsApiSuccess([
        'rows' => $out['rows'], 'created' => $out['created'], 'conflicts' => $out['conflicts'], 'errors' => (object)$out['errors'],
        'changed_cells' => $out['changed_cells'], 'revision_before' => $out['revision_before'], 'workbook' => $out['workbook'],
    ]);
} catch (Throwable $e) {
    sheetsApiHandleException($e);
}
